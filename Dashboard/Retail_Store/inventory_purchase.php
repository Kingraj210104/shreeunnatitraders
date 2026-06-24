<?php
// inventory_purchase.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$user_name = $_SESSION['user_name'] ?? 'Store Manager';

// Fetch vendors for auto-fill
$vendors_data = [];
$v_res = $conn->query("SELECT * FROM retail_vendors WHERE created_for = '$user_name' ORDER BY vendor_name ASC");
if ($v_res) {
    while($v_row = $v_res->fetch_assoc()) {
        $vendors_data[] = $v_row;
    }
}
$vendors_json = json_encode($vendors_data);

$vendors_json = json_encode($vendors_data);

// ================== TRANSACTION SYNC HELPER ==================
function logTransaction($conn, $date, $desc, $amount, $method, $status = 'Completed') {
    // 1. Map payment method to transactions enum: ['Bank Transfer','Cash','UPI','Cheque','Card']
    $method_map = [
        'Transfer' => 'Bank Transfer',
        'Bank Transfer' => 'Bank Transfer',
        'Cash' => 'Cash',
        'UPI' => 'UPI',
        'Cheque' => 'Cheque',
        'Card' => 'Card'
    ];
    $mapped_method = $method_map[$method] ?? 'Cash';

    // 2. Generate a new TRX ID
    $newTransactionId = 'TRX-001';
    $result = $conn->query("SELECT Transaction_ID FROM transactions ORDER BY CAST(SUBSTRING(Transaction_ID, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
    if ($result && $row = $result->fetch_assoc()) {
        $lastId = $row['Transaction_ID'];
        $num = (int) substr($lastId, 4);
        $newTransactionId = 'TRX-' . str_pad($num + 1, 3, '0', STR_PAD_LEFT);
    }

    // 3. Insert record
    $stmt = $conn->prepare("INSERT INTO transactions (Transaction_ID, Date, Description, Type, Amount, Status, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $type = "Purchase Payment";
    $stmt->bind_param("ssssdss", $newTransactionId, $date, $desc, $type, $amount, $status, $mapped_method);
    $stmt->execute();
    $stmt->close();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['whatAction'])) {

    // Basic Details
    $s_name    = mysqli_real_escape_string($conn, $_POST['s_name']    ?? '');
    $s_gst     = mysqli_real_escape_string($conn, $_POST['s_gst']     ?? '');
    $s_address = mysqli_real_escape_string($conn, $_POST['s_address'] ?? '');
    $s_phone   = mysqli_real_escape_string($conn, $_POST['s_phone']   ?? '');
    $bill_no   = mysqli_real_escape_string($conn, $_POST['bill_no']   ?? '');
    $bill_date = mysqli_real_escape_string($conn, $_POST['bill_date'] ?? date('Y-m-d'));
    $gst_type  = mysqli_real_escape_string($conn, $_POST['gst_type']  ?? 'with');
    $pay_method = mysqli_real_escape_string($conn, $_POST['payment_method'] ?? 'Cash');

    // Transport & Logistics locations
    $booking_location  = mysqli_real_escape_string($conn, $_POST['booking_location']  ?? '');
    $delivery_location = mysqli_real_escape_string($conn, $_POST['delivery_location'] ?? '');
    $vehicle_no        = mysqli_real_escape_string($conn, $_POST['v_no']             ?? '');
    $bilty_no          = mysqli_real_escape_string($conn, $_POST['bilty_no']          ?? '');
    $t_name            = mysqli_real_escape_string($conn, $_POST['transport_name']     ?? '');

    // Transport charge
    $t_charge  = (float)($_POST['t_charge'] ?? 0);

    // Other charges as structured array
    $other_charges = [];
    $other_total   = 0.0;

    $oc_names   = $_POST['other_charge_name']   ?? [];
    $oc_amounts = $_POST['other_charge_amount'] ?? [];

    foreach ($oc_amounts as $idx => $ocAmt) {
        $name = trim($oc_names[$idx] ?? '');
        $amt  = (float)$ocAmt;
        if ($amt <= 0 && $name === '') {
            continue;
        }
        $other_charges[] = [
            'name'   => $name,
            'amount' => $amt,
        ];
        $other_total += $amt;
    }

    $other_charges_json = json_encode($other_charges, JSON_UNESCAPED_UNICODE);

    // Build items array (with custom unit support)
    $items = [];
    if (!empty($_POST['item_name'])) {
        $units_custom = $_POST['unit_custom'] ?? [];

        foreach ($_POST['item_name'] as $index => $name) {
            $unit_raw    = $_POST['unit'][$index]      ?? '';
            $unit_custom = $units_custom[$index]       ?? '';

            if ($unit_raw === '__other__' && $unit_custom !== '') {
                $unit_final = trim($unit_custom);
            } else {
                $unit_final = trim($unit_raw);
            }

            $items[] = [
                'name'        => trim(preg_replace('/\s\([^)]+\)$/', '', $name ?? '')),
                'description' => trim($_POST['description'][$index] ?? ''),
                'unit'        => $unit_final,
                'qty'         => (float)($_POST['qty'][$index]   ?? 0),
                'price'       => (float)($_POST['price'][$index] ?? 0),
                'gst_rate'    => ($gst_type === 'without') ? 0.0 : (float)($_POST['gst_rate'][$index] ?? 0),
                'total'       => (float)($_POST['total'][$index] ?? 0),
            ];
        }
    }

    // PHP-side safe recompute of grand total
    $calculated_total = 0;
    if (!empty($_POST['total'])) {
        foreach ($_POST['total'] as $row_total) {
            $calculated_total += (float)$row_total;
        }
    }
    $final_total = $calculated_total + $t_charge + $other_total;

    $items_json = json_encode($items);

    if ($s_name !== '') {

        // Begin transaction
        $conn->begin_transaction();

        try {
            // --- VENDOR SYNC ---
            $v_stmt = $conn->prepare("SELECT id FROM retail_vendors WHERE vendor_name = ? AND created_for = ?");
            if ($v_stmt) {
                $v_stmt->bind_param("ss", $s_name, $user_name);
                $v_stmt->execute();
                $v_res = $v_stmt->get_result();
                if ($v_res->num_rows === 0) {
                    $v_ins = $conn->prepare("INSERT INTO retail_vendors (vendor_name, gstin, phone, address, created_for) VALUES (?, ?, ?, ?, ?)");
                    if ($v_ins) {
                        $v_ins->bind_param("sssss", $s_name, $s_gst, $s_phone, $s_address, $user_name);
                        $v_ins->execute();
                        $v_ins->close();
                    }
                }
                $v_stmt->close();
            }

            /* 1. Insert into purchase_history */
            $gst_type = $_POST['gst_type'] ?? 'with';
            $amt_paid = (float)($_POST['amount_paid'] ?? 0);
            $pay_status = ($amt_paid >= $final_total) ? 'Paid' : (($amt_paid > 0) ? 'Partially Paid' : 'Unpaid');

            $hStmt = $conn->prepare(
                "INSERT INTO purchase_history
                    (s_name, s_phone, s_address, s_gst, gst_type, bill_no, bill_date, booking_location, delivery_location, vehicle_no, bilty_no, transport_name, transport_charge, grand_total, amount_paid, payment_status, payment_method, items_json, other_charges_json, created_for)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            if (!$hStmt) throw new Exception("Prepare failed [history]: " . $conn->error);
            
            // Force full payment for non-BNPL
            if ($pay_method !== 'BNPL') {
                $amt_paid = $final_total;
                $pay_status = 'Paid';
            }

            $t_charge = (float)($_POST['t_charge'] ?? 0);
            $hStmt->bind_param('ssssssssssssdddsssss',
                $s_name, $s_phone, $s_address, $s_gst, $gst_type, $bill_no, $bill_date,
                $booking_location, $delivery_location, $vehicle_no, $bilty_no, $t_name, $t_charge, $final_total, $amt_paid, $pay_status, $pay_method, $items_json, $other_charges_json, $user_name
            );
            if (!$hStmt->execute()) {
                throw new Exception("purchase_history insert failed: " . $hStmt->error);
            }
            $purchase_id = $conn->insert_id;
            $hStmt->close();

            /* 1.1. Log initial payment if any */
            if ($amt_paid > 0) {
                $p_initial_method = mysqli_real_escape_string($conn, $_POST['initial_pay_method'] ?? $pay_method);
                $pStmt = $conn->prepare("INSERT INTO purchase_payments (purchase_id, payment_date, amount, payment_method, note) VALUES (?, ?, ?, ?, ?)");
                $p_note = "Initial Payment during purchase recording";
                $pStmt->bind_param("isdss", $purchase_id, $bill_date, $amt_paid, $p_initial_method, $p_note);
                $pStmt->execute();
                $pStmt->close();

                // SYNC WITH TRANSACTIONS
                $t_desc = "Initial Payment for Purchase Bill #" . ($bill_no ?: $purchase_id) . " (Supplier: $s_name)";
                logTransaction($conn, $bill_date, $t_desc, $amt_paid, $p_initial_method);
            }

            /* 1.2. Log transport charge as expense if > 0 */
            if ($t_charge > 0) {
                $e_res = $conn->query("SELECT id FROM expenses ORDER BY expense_id DESC LIMIT 1");
                $e_num = 1;
                if ($e_res && $eRow = $e_res->fetch_assoc()) {
                    $e_parts = explode('-', $eRow['id']);
                    $e_num = (int) end($e_parts) + 1;
                }
                $newExpId = 'EXP-' . date('Y', strtotime($bill_date)) . '-' . str_pad($e_num, 3, '0', STR_PAD_LEFT);
                $t_exp_desc = 'Transport - Bill #' . ($bill_no ?: $purchase_id) . ' (' . $s_name . ')';
                $t_exp_cat  = 'Transport';
                $t_exp_stat = 'Paid';
                $expStmt = $conn->prepare("INSERT INTO expenses (id, date, category, description, addedBy, amount, vendor, status, method, expense_note, purchase_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $expStmt->bind_param('sssssdssssi', $newExpId, $bill_date, $t_exp_cat, $t_exp_desc, $user_name, $t_charge, $s_name, $t_exp_stat, $pay_method, $t_exp_desc, $purchase_id);
                $expStmt->execute();
                $expStmt->close();
            }

            /* 2. Sync each item into retail_invetory */
            foreach ($items as $index => $item) {
                $item_name = trim($item['name']);
                $qty       = (float)$item['qty'];
                $unit      = trim($item['unit']);
                $gst_rate  = (float)$item['gst_rate'];

                // Skip blank / zero-qty rows
                if ($item_name === '' || $qty <= 0) continue;

                // Check if item already exists for this store
                $checkStmt = $conn->prepare(
                    "SELECT Id, stock FROM retail_invetory
                     WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ?
                     LIMIT 1"
                );
                if (!$checkStmt) throw new Exception("Prepare failed [check]: " . $conn->error);
                $checkStmt->bind_param('ssds', $item_name, $unit, $gst_rate, $user_name);
                $checkStmt->execute();
                $existing = $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();

                $purchase_price = (float)($item['price'] ?? 0);

                if ($existing) {
                    /* Item exists → add to stock */
                    $updStmt = $conn->prepare(
                        "UPDATE retail_invetory 
                         SET stock = stock + ?, last_updated = CURDATE(), price = ?, gst_rate = ?
                         WHERE Id = ?"
                    );
                    if (!$updStmt) throw new Exception("Prepare failed [update]: " . $conn->error);
                    $updStmt->bind_param('ddds', $qty, $purchase_price, $gst_rate, $existing['Id']);
                    if (!$updStmt->execute()) throw new Exception("Update failed: " . $updStmt->error);
                    $updStmt->close();

                } else {
                    /* Item does NOT exist → generate ID and insert */

                    // Get the last ITEM-XXX id for this store
                    $idResult = $conn->query(
                        "SELECT Id FROM retail_invetory
                         WHERE inventory_of = '$user_name'
                         ORDER BY CAST(SUBSTRING(Id, 6) AS UNSIGNED) DESC
                         LIMIT 1"
                    );
                    if ($idResult && $idRow = $idResult->fetch_assoc()) {
                        $newNum = (int)substr($idRow['Id'], 5) + 1;
                    } else {
                        $newNum = 1;
                    }
                    $newItemId = 'ITEM-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

                    $default_reorder  = 10;
                    $default_category = 'General';
                    $default_status   = 'In stock';
                    $today            = date('Y-m-d');

                    $insStmt = $conn->prepare(
                        "INSERT INTO retail_invetory
                         (Id, item_name, category, stock, unit, price, gst_rate,
                          reorder_point, last_updated, status, inventory_of)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    if (!$insStmt) throw new Exception("Prepare failed [insert]: " . $conn->error);

                    $purchase_price = (float)($item['price'] ?? 0);
                    $gst_rate       = (float)($item['gst_rate'] ?? 0);
                    $qty_float      = (float)($item['qty'] ?? 0);

                    $insStmt->bind_param(
                        'sssdsddisss',
                        $newItemId,
                        $item_name,
                        $default_category,
                        $qty_float,
                        $unit,
                        $purchase_price,
                        $gst_rate,
                        $default_reorder,
                        $today,
                        $default_status,
                        $user_name
                    );
                    if (!$insStmt->execute()) throw new Exception("Insert failed: " . $insStmt->error);
                    $insStmt->close();
                }
            }

            // Commit and redirect via JS (keeps dashboard layout)
            $conn->commit();

            $_SESSION['inv_purchase_success'] =
                "Bill Saved Successfully! Grand Total: ₹" . number_format($final_total, 2) .
                " (Inventory updated)";

            echo "<script>
                    window.location.href = 'store_dashboard.php?page=inventory_purchase';
                  </script>";
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            error_log("Inventory purchase error: " . $e->getMessage());
            $_SESSION['inv_purchase_error'] = "Error saving bill: " . $e->getMessage();
            echo "<script>
                    window.location.href = 'store_dashboard.php?page=inventory_purchase';
                  </script>";
            exit;
        }
    }
}

// ================== UPDATE LOGIC (POST - Edit Purchase) ==================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['whatAction']) && $_POST['whatAction'] === 'updatePurchase') {
    $edit_id   = (int)($_POST['edit_id'] ?? 0);
    $s_name    = mysqli_real_escape_string($conn, $_POST['s_name']    ?? '');
    $s_gst     = mysqli_real_escape_string($conn, $_POST['s_gst']     ?? '');
    $s_address = mysqli_real_escape_string($conn, $_POST['s_address'] ?? '');
    $s_phone   = mysqli_real_escape_string($conn, $_POST['s_phone']   ?? '');
    $bill_no   = mysqli_real_escape_string($conn, $_POST['bill_no']   ?? '');
    $bill_date = mysqli_real_escape_string($conn, $_POST['bill_date'] ?? date('Y-m-d'));
    $gst_type  = mysqli_real_escape_string($conn, $_POST['gst_type']  ?? 'with');
    $delivery_location = mysqli_real_escape_string($conn, $_POST['edit_delivery_location'] ?? '');
    $vehicle_no        = mysqli_real_escape_string($conn, $_POST['edit_v_no']              ?? '');
    $bilty_no          = mysqli_real_escape_string($conn, $_POST['edit_bilty_no']          ?? '');
    $t_name            = mysqli_real_escape_string($conn, $_POST['edit_transport_name']     ?? '');

    // Transport charge
    $t_charge  = (float)($_POST['t_charge'] ?? 0);

    // Other charges
    $other_charges = [];
    $other_total   = 0.0;
    $oc_names   = $_POST['other_charge_name']   ?? [];
    $oc_amounts = $_POST['other_charge_amount'] ?? [];
    foreach ($oc_amounts as $idx => $ocAmt) {
        $name = trim($oc_names[$idx] ?? '');
        $amt  = (float)$ocAmt;
        if ($amt <= 0 && $name === '') continue;
        $other_charges[] = ['name' => $name, 'amount' => $amt];
        $other_total += $amt;
    }
    $other_charges_json = mysqli_real_escape_string($conn, json_encode($other_charges, JSON_UNESCAPED_UNICODE));

    // Build items
    $items = [];
    $edit_item_names = $_POST['edit_item_name'] ?? [];
    if (!empty($edit_item_names)) {
        foreach ($edit_item_names as $index => $name) {
            $items[] = [
                'name'        => trim(preg_replace('/\s\([^)]+\)$/', '', $name ?? '')),
                'description' => trim($_POST['edit_description'][$index] ?? ''),
                'unit'        => trim($_POST['edit_unit'][$index] ?? 'PCS'),
                'qty'         => (float)($_POST['edit_qty'][$index]   ?? 0),
                'price'       => (float)($_POST['edit_price'][$index] ?? 0),
                'gst_rate'    => ($gst_type === 'without') ? 0.0 : (float)($_POST['edit_gst_rate'][$index] ?? 0),
                'total'       => (float)($_POST['edit_total'][$index] ?? 0),
            ];
        }
    }

    $calculated_total = 0;
    if (!empty($_POST['edit_total'])) {
        foreach ($_POST['edit_total'] as $row_total) {
            $calculated_total += (float)$row_total;
        }
    }
    $final_total = $calculated_total + $t_charge + $other_total;
    // Recalculate other charges for consistency
    $other_charges = [];
    $other_total   = 0.0;
    $oc_names   = $_POST['edit_other_charge_name']   ?? [];
    $oc_amounts = $_POST['edit_other_charge_amount'] ?? [];
    foreach ($oc_amounts as $idx => $ocAmt) {
        $name = trim($oc_names[$idx] ?? '');
        $amt  = (float)$ocAmt;
        if ($amt <= 0 && $name === '') continue;
        $other_charges[] = ['name' => $name, 'amount' => $amt];
        $other_total += $amt;
    }
    $final_total = $calculated_total + $t_charge + $other_total;
    $items_json = json_encode($items);
    $other_charges_json = json_encode($other_charges, JSON_UNESCAPED_UNICODE);

    if ($edit_id > 0 && $s_name !== '') {
        $conn->begin_transaction();
        try {
            // 1. Get old items & owner to reverse stock
            $oldStmt = $conn->prepare("SELECT items_json, created_for, amount_paid FROM purchase_history WHERE id = ? LIMIT 1");
            if (!$oldStmt) throw new Exception("Prepare failed [old_history]: " . $conn->error);
            $oldStmt->bind_param('i', $edit_id);
            $oldStmt->execute();
            $oldRow = $oldStmt->get_result()->fetch_assoc();
            $oldStmt->close();
            
            $orig_user = $oldRow['created_for'] ?? $user_name;

            if ($oldRow) {
                $oldItems = json_decode($oldRow['items_json'] ?: '[]', true) ?: [];
                // Reverse old stock
                foreach ($oldItems as $oldItem) {
                    $oName = trim($oldItem['name']);
                    $oQty  = (float)$oldItem['qty'];
                    $oUnit = trim($oldItem['unit'] ?? 'PCS');
                    $oGst  = (float)($oldItem['gst_rate'] ?? 0);
                    if ($oName === '' || $oQty <= 0) continue;
                    $revStmt = $conn->prepare(
                        "UPDATE retail_invetory 
                         SET stock = stock - ?, last_updated = CURDATE() 
                         WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ?"
                    );
                    if ($revStmt) {
                        $revStmt->bind_param('dssds', $oQty, $oName, $oUnit, $oGst, $orig_user);
                        $revStmt->execute();
                        $revStmt->close();
                    }
                }
            }

            // 2. Update purchase_history
            $updStmt = $conn->prepare("
                UPDATE purchase_history
                SET s_name = ?, s_phone = ?, s_address = ?, s_gst = ?, gst_type = ?, bill_no = ?, bill_date = ?,
                    booking_location = ?, delivery_location = ?, vehicle_no = ?, bilty_no = ?, transport_name = ?, transport_charge = ?, grand_total = ?, amount_paid = ?, payment_status = ?, payment_method = ?, items_json = ?, other_charges_json = ?
                WHERE id = ?"
            );
            if (!$updStmt) throw new Exception("Prepare failed [update_history]: " . $conn->error);
            
            $edit_pay_method = mysqli_real_escape_string($conn, $_POST['edit_payment_method'] ?? 'Cash');
            $edit_amt_paid = (float)($_POST['edit_amount_paid'] ?? 0);

            // Force full payment for non-BNPL
            if ($edit_pay_method !== 'BNPL') {
                $edit_amt_paid = $final_total;
                $edit_pay_status = 'Paid';
            } else {
                $edit_pay_status = ($edit_amt_paid >= $final_total) ? 'Paid' : (($edit_amt_paid > 0) ? 'Partially Paid' : 'Unpaid');
            }

            $t_charge = (float)($_POST['t_charge'] ?? 0);
            $updStmt->bind_param('ssssssssssssdddssssi', 
                $s_name, $s_phone, $s_address, $s_gst, $gst_type, $bill_no, $bill_date, 
                $booking_location, $delivery_location, $vehicle_no, $bilty_no, $t_name, $t_charge, $final_total, $edit_amt_paid, $edit_pay_status, $edit_pay_method, $items_json, $other_charges_json, $edit_id
            );
            if (!$updStmt->execute()) throw new Exception("Update failed: " . $updStmt->error);
            $updStmt->close();

            // Sync transport charge with expenses
            $chkExp = $conn->prepare("SELECT expense_id FROM expenses WHERE purchase_id = ? LIMIT 1");
            $chkExp->bind_param("i", $edit_id);
            $chkExp->execute();
            $expRow = $chkExp->get_result()->fetch_assoc();
            $chkExp->close();

            if ($t_charge > 0) {
                if ($expRow) {
                    $updExp = $conn->prepare("UPDATE expenses SET date = ?, amount = ?, price = ?, description = ?, vendor = ?, method = ?, expense_note = ? WHERE purchase_id = ?");
                    $t_exp_desc = 'Transport - Bill #' . ($bill_no ?: $edit_id) . ' (' . $s_name . ')';
                    $updExp->bind_param("sddssssi", $bill_date, $t_charge, $t_charge, $t_exp_desc, $s_name, $edit_pay_method, $t_exp_desc, $edit_id);
                    $updExp->execute();
                    $updExp->close();
                } else {
                    $e_res = $conn->query("SELECT id FROM expenses ORDER BY expense_id DESC LIMIT 1");
                    $e_num = 1;
                    if ($e_res && $eRow = $e_res->fetch_assoc()) {
                        $e_parts = explode('-', $eRow['id']);
                        $e_num = (int) end($e_parts) + 1;
                    }
                    $newExpId = 'EXP-' . date('Y', strtotime($bill_date)) . '-' . str_pad($e_num, 3, '0', STR_PAD_LEFT);
                    $t_exp_desc = 'Transport - Bill #' . ($bill_no ?: $edit_id) . ' (' . $s_name . ')';
                    $t_exp_cat  = 'Transport';
                    $t_exp_stat = 'Paid';
                    $expStmt = $conn->prepare("INSERT INTO expenses (id, date, category, description, addedBy, amount, vendor, status, method, expense_note, purchase_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $expStmt->bind_param('sssssdssssi', $newExpId, $bill_date, $t_exp_cat, $t_exp_desc, $user_name, $t_charge, $s_name, $t_exp_stat, $edit_pay_method, $t_exp_desc, $edit_id);
                    $expStmt->execute();
                    $expStmt->close();
                }
            } else {
                if ($expRow) {
                    $delExp = $conn->prepare("DELETE FROM expenses WHERE purchase_id = ?");
                    $delExp->bind_param("i", $edit_id);
                    $delExp->execute();
                    $delExp->close();
                }
            }

            // SYNC WITH TRANSACTIONS (If paid amount increased)
            if ($edit_amt_paid > (float)($oldRow['amount_paid'] ?? 0)) {
                $diff = $edit_amt_paid - (float)$oldRow['amount_paid'];
                $t_desc = "Adjustment/Payment for Purchase Bill #" . ($bill_no ?: $edit_id) . " (Supplier: $s_name)";
                logTransaction($conn, $bill_date, $t_desc, $diff, $_POST['edit_initial_pay_method'] ?? 'Cash');
            }

            // 3. Apply new stock
            foreach ($items as $index => $item) {
                $item_name = trim($item['name']);
                $unit      = trim($item['unit']);
                $qty       = (float)$item['qty'];
                $price     = (float)$item['price'];
                $gst_rate  = (float)$item['gst_rate'];
                if ($item_name === '' || $qty <= 0) continue;

                $checkStmt = $conn->prepare("SELECT Id, stock FROM retail_invetory WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ? LIMIT 1");
                $checkStmt->bind_param('ssds', $item_name, $unit, $gst_rate, $orig_user);
                $checkStmt->execute();
                $existing = $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();

                if ($existing) {
                    $addStmt = $conn->prepare("UPDATE retail_invetory SET stock = stock + ?, price = ?, gst_rate = ?, last_updated = CURDATE() WHERE Id = ?");
                    $addStmt->bind_param('ddds', $qty, $price, $gst_rate, $existing['Id']);
                    $addStmt->execute();
                    $addStmt->close();
                } else {
                    $idResult = $conn->query("SELECT Id FROM retail_invetory WHERE inventory_of = '$orig_user' ORDER BY CAST(SUBSTRING(Id, 6) AS UNSIGNED) DESC LIMIT 1");
                    $newNum = ($idResult && $idRow = $idResult->fetch_assoc()) ? (int)substr($idRow['Id'], 5) + 1 : 1;
                    $newItemId = 'ITEM-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);
                    $insStmt = $conn->prepare("INSERT INTO retail_invetory (Id, item_name, category, stock, unit, price, gst_rate, reorder_point, last_updated, status, inventory_of) VALUES (?, ?, 'General', ?, ?, ?, ?, 10, CURDATE(), 'In stock', ?)");
                    $insStmt->bind_param('ssdsdds', $newItemId, $item_name, $qty, $unit, $price, $gst_rate, $orig_user);
                    $insStmt->execute();
                    $insStmt->close();
                }
            }

            $conn->commit();
            $_SESSION['inv_purchase_success'] = "Purchase #$edit_id updated successfully! Grand Total: ₹" . number_format($final_total, 2);
        } catch (Exception $e) {
            $conn->rollback();
            $_SESSION['inv_purchase_error'] = "Error updating: " . $e->getMessage();
        }
        echo "<script>window.location.href = 'store_dashboard.php?page=inventory_purchase';</script>";
        exit;
    }
}

// ================== GET PURCHASE DATA (JSON - for Edit Modal) ==================
if (isset($_GET['get_purchase_json']) && is_numeric($_GET['get_purchase_json'])) {
    ob_clean(); // Clear any previous output
    header('Content-Type: application/json');
    try {
        $pid = (int)$_GET['get_purchase_json'];
        $stmt = $conn->prepare("SELECT * FROM purchase_history WHERE id = ? LIMIT 1");
        if (!$stmt) throw new Exception("Fetch prepare failed: " . $conn->error);
        $stmt->bind_param('i', $pid);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();
        
        if ($row) {
            $json = json_encode(['success' => true, 'data' => $row]);
            if ($json === false) {
                throw new Exception("JSON encoding error: " . json_last_error_msg());
            }
            echo $json;
        } else {
            echo json_encode(['success' => false, 'message' => 'Record not found']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ================== AJAX: QUICK ADD VENDOR ==================
if (isset($_GET['action']) && $_GET['action'] === 'quick_add_vendor') {
    ob_clean();
    header('Content-Type: application/json');
    try {
        $v_name    = mysqli_real_escape_string($conn, $_POST['vendor_name']  ?? '');
        $v_gstin   = mysqli_real_escape_string($conn, $_POST['gstin']        ?? '');
        $v_phone   = mysqli_real_escape_string($conn, $_POST['phone']        ?? '');
        $v_email   = mysqli_real_escape_string($conn, $_POST['email']        ?? '');
        $v_address = mysqli_real_escape_string($conn, $_POST['address']      ?? '');

        if (!$v_name) throw new Exception("Vendor name is required");

        $stmt = $conn->prepare("INSERT INTO retail_vendors (vendor_name, gstin, phone, email, address, created_for) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssss", $v_name, $v_gstin, $v_phone, $v_email, $v_address, $user_name);
        
        if ($stmt->execute()) {
            $new_id = $conn->insert_id;
            echo json_encode([
                'success' => true, 
                'vendor' => [
                    'id'    => $new_id,
                    'vendor_name' => $v_name,
                    'gstin' => $v_gstin,
                    'phone' => $v_phone,
                    'email' => $v_email,
                    'address' => $v_address
                ]
            ]);
        } else {
            throw new Exception("Database error: " . $stmt->error);
        }
        $stmt->close();
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ================== AJAX: RECORD PAYMENT ==================
if (isset($_GET['action']) && $_GET['action'] === 'record_payment') {
    ob_clean();
    header('Content-Type: application/json');
    try {
        $p_id     = (int)($_POST['purchase_id'] ?? 0);
        $p_date   = mysqli_real_escape_string($conn, $_POST['payment_date'] ?? date('Y-m-d'));
        $p_amt    = (float)($_POST['payment_amount'] ?? 0);
        $p_method = mysqli_real_escape_string($conn, $_POST['payment_method'] ?? 'Cash');
        $p_note   = mysqli_real_escape_string($conn, $_POST['payment_note'] ?? '');

        if ($p_id <= 0 || $p_amt <= 0) throw new Exception("Invalid payment data");

        $conn->begin_transaction();

        // 1. Log payment
        $stmt = $conn->prepare("INSERT INTO purchase_payments (purchase_id, payment_date, amount, payment_method, note) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("isdss", $p_id, $p_date, $p_amt, $p_method, $p_note);
        $stmt->execute();
        $stmt->close();

        // 2. Update purchase_history total paid
        $conn->query("UPDATE purchase_history SET amount_paid = amount_paid + $p_amt WHERE id = $p_id");

        // 3. Recalculate status
        $res = $conn->query("SELECT grand_total, amount_paid, s_name, bill_no FROM purchase_history WHERE id = $p_id");
        $row = $res->fetch_assoc();
        $g_total = (float)$row['grand_total'];
        $a_paid  = (float)$row['amount_paid'];
        $s_name  = $row['s_name'];
        $b_no    = $row['bill_no'];
        
        $new_status = ($a_paid >= $g_total) ? 'Paid' : (($a_paid > 0) ? 'Partially Paid' : 'Unpaid');
        $conn->query("UPDATE purchase_history SET payment_status = '$new_status' WHERE id = $p_id");

        // 4. SYNC WITH TRANSACTIONS
        $t_desc = "Installment for Purchase Bill #" . ($b_no ?: $p_id) . " (Supplier: $s_name)";
        logTransaction($conn, $p_date, $t_desc, $p_amt, $p_method);

        $conn->commit();
        echo json_encode(['success' => true, 'message' => 'Payment recorded successfully']);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ================== AJAX: FETCH PAYMENTS ==================
if (isset($_GET['action']) && $_GET['action'] === 'get_payment_history') {
    ob_clean();
    header('Content-Type: application/json');
    try {
        $p_id = (int)($_GET['purchase_id'] ?? 0);
        $res = $conn->query("SELECT * FROM purchase_payments WHERE purchase_id = $p_id ORDER BY payment_date DESC, id DESC");
        $payments = [];
        while($row = $res->fetch_assoc()) $payments[] = $row;
        echo json_encode(['success' => true, 'data' => $payments]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ================== AJAX: GET PR VENDORS ==================
if (isset($_GET['action']) && $_GET['action'] === 'get_pr_vendors') {
    ob_clean();
    header('Content-Type: application/json');
    try {
        $stmt = $conn->prepare("SELECT DISTINCT s_name FROM purchase_history WHERE created_for = ? ORDER BY s_name ASC");
        $stmt->bind_param("s", $user_name);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        echo json_encode(['success' => true, 'data' => $res]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ================== AJAX: GET PR BILLS ==================
if (isset($_GET['action']) && $_GET['action'] === 'get_pr_bills') {
    ob_clean();
    header('Content-Type: application/json');
    try {
        $vendor = $_GET['vendor_name'] ?? '';
        $stmt = $conn->prepare("SELECT id, bill_no, bill_date, grand_total FROM purchase_history WHERE s_name = ? AND created_for = ? ORDER BY bill_date DESC, id DESC");
        $stmt->bind_param("ss", $vendor, $user_name);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        echo json_encode(['success' => true, 'data' => $res]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ================== AJAX: GET PR BILL DATA ==================
if (isset($_GET['action']) && $_GET['action'] === 'get_pr_bill_data') {
    ob_clean();
    header('Content-Type: application/json');
    try {
        $billId = (int)($_GET['bill_id'] ?? 0);
        $stmt = $conn->prepare("SELECT * FROM purchase_history WHERE id = ? AND created_for = ? LIMIT 1");
        $stmt->bind_param("is", $billId, $user_name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        echo json_encode(['success' => !!$row, 'data' => $row]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ================== AJAX: CREATE PURCHASE RETURN ==================
if (isset($_GET['action']) && $_GET['action'] === 'create_purchase_return') {
    ob_clean();
    header('Content-Type: application/json');
    $conn->begin_transaction();
    try {
        $vendor_name = $_POST['vendor_name'] ?? '';
        $original_invoice_id = $_POST['original_invoice_id'] ?? '';
        $prDate = $_POST['date'] ?? date('Y-m-d');
        $tax_rate = $_POST['tax_rate'] ?? '18';
        $notes = $_POST['notes'] ?? '';
        $payment_method = $_POST['payment_method'] ?? 'Cash';
        $subtotal = (float)($_POST['subtotal'] ?? 0);
        $GST_amount = (float)($_POST['GST_amount'] ?? 0);
        $grand_total = (float)($_POST['grand_total'] ?? 0);
        
        $item_names = $_POST['item_names'] ?? '';
        $quantities = $_POST['quantities'] ?? '';
        $units = $_POST['units'] ?? '';
        $prices = $_POST['prices'] ?? '';
        $totals = $_POST['totals'] ?? '';
        $descriptions = $_POST['descriptions'] ?? '';
        
        if (empty($vendor_name) || empty($original_invoice_id)) {
            throw new Exception("Vendor and original invoice ID are required.");
        }
        
        // Generate PR ID
        $currentYear = date("Y");
        $stmtId = $conn->prepare("SELECT sales_return_id FROM purchase_return WHERE sales_return_id LIKE ? AND created_for = ? ORDER BY sales_return_id DESC LIMIT 1 FOR UPDATE");
        $pat = 'PR-' . $currentYear . '-%';
        $stmtId->bind_param("ss", $pat, $user_name);
        $stmtId->execute();
        $rowId = $stmtId->get_result()->fetch_assoc();
        $num = 1;
        if ($rowId) {
            $parts = explode('-', $rowId['sales_return_id']);
            $num = intval(end($parts)) + 1;
        }
        $newId = 'PR-' . $currentYear . '-' . str_pad($num, 4, '0', STR_PAD_LEFT);
        $stmtId->close();
        
        // Insert into purchase_return
        $sql = "INSERT INTO purchase_return (sales_return_id, original_invoice_id, customer_name, date, tax_rate, item, description, quantity, unit, price, total, notes, subtotal, GST_amount, Grand_total, payment_method, created_by, created_for) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $ins = $conn->prepare($sql);
        if (!$ins) throw new Exception("Prepare failed: " . $conn->error);
        
        $ins->bind_param("ssssssssssssdddsss", 
            $newId, $original_invoice_id, $vendor_name, $prDate, $tax_rate, 
            $item_names, $descriptions, $quantities, $units, $prices, $totals, 
            $notes, $subtotal, $GST_amount, $grand_total, $payment_method, $user_name, $user_name
        );
        if (!$ins->execute()) {
            throw new Exception("Execute failed: " . $ins->error);
        }
        $ins->close();
        
        // Deduct stock in retail_invetory
        $itemsArr = explode(',', $item_names);
        $qtysArr = explode(',', $quantities);
        $unitsArr = explode(',', $units);
        $pricesArr = explode(',', $prices);
        
        $orig_stmt = $conn->prepare("SELECT items_json FROM purchase_history WHERE id = ? OR bill_no = ? LIMIT 1");
        $orig_stmt->bind_param("ss", $original_invoice_id, $original_invoice_id);
        $orig_stmt->execute();
        $orig_row = $orig_stmt->get_result()->fetch_assoc();
        $orig_items = $orig_row ? json_decode($orig_row['items_json'], true) : [];
        $orig_stmt->close();
        
        for ($i = 0; $i < count($itemsArr); $i++) {
            $item_name = trim($itemsArr[$i]);
            $qty = (float)trim($qtysArr[$i] ?? 0);
            $unit = trim($unitsArr[$i] ?? 'PCS');
            
            if ($item_name === '' || $qty <= 0) continue;
            
            // Find the gst_rate of this item in the original bill
            $item_gst = 0.0;
            if (!empty($orig_items)) {
                foreach ($orig_items as $orig_item) {
                    if (trim($orig_item['name']) === $item_name && trim($orig_item['unit']) === $unit) {
                        $item_gst = (float)($orig_item['gst_rate'] ?? 0);
                        break;
                    }
                }
            }
            
            // Check stock
            $checkStmt = $conn->prepare("SELECT Id, stock FROM retail_invetory WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ? LIMIT 1 FOR UPDATE");
            $checkStmt->bind_param("ssds", $item_name, $unit, $item_gst, $user_name);
            $checkStmt->execute();
            $existing = $checkStmt->get_result()->fetch_assoc();
            $checkStmt->close();
            
            $avail_stock = $existing ? (float)$existing['stock'] : 0.0;
            if ($qty > $avail_stock) {
                throw new Exception("Insufficient stock for item '$item_name'. Available: $avail_stock $unit, trying to return: $qty $unit");
            }
            
            // Deduct
            $upd = $conn->prepare("UPDATE retail_invetory SET stock = stock - ?, last_updated = CURDATE() WHERE Id = ?");
            $upd->bind_param("ds", $qty, $existing['Id']);
            $upd->execute();
            $upd->close();
        }
        
        // Record in transactions
        // Generate new TRX ID
        $trxResult = $conn->query("SELECT Transaction_ID FROM transactions ORDER BY CAST(SUBSTRING(Transaction_ID, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
        if ($trxResult && $trxRow = $trxResult->fetch_assoc()) {
            $lastTrxId = $trxRow['Transaction_ID'];
            $trxNum = (int) substr($lastTrxId, 4);
            $newTrxNum = $trxNum + 1;
        } else {
            $newTrxNum = 1;
        }
        $newTrxId = 'TRX-' . str_pad($newTrxNum, 3, '0', STR_PAD_LEFT);
        
        $trxDesc = "Purchase Return $newId for Bill #$original_invoice_id ($vendor_name)";
        $trxType = "Purchase Return";
        $trxStatus = "Completed";
        
        // Map payment method to transactions enum
        $method_map = [
            'Transfer' => 'Bank Transfer',
            'Bank Transfer' => 'Bank Transfer',
            'Cash' => 'Cash',
            'UPI' => 'UPI',
            'Cheque' => 'Cheque',
            'Card' => 'Card'
        ];
        $mapped_method = $method_map[$payment_method] ?? 'Cash';
        
        $trxStmt = $conn->prepare("INSERT INTO transactions (Transaction_ID, Date, Description, Type, Amount, Status, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $trxStmt->bind_param("ssssdss", $newTrxId, $prDate, $trxDesc, $trxType, $grand_total, $trxStatus, $mapped_method);
        $trxStmt->execute();
        $trxStmt->close();
        
        $conn->commit();
        echo json_encode(['success' => true, 'message' => 'Purchase Return recorded successfully!']);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if (isset($_GET['del_return_id'])) {
    $ret_id = mysqli_real_escape_string($conn, $_GET['del_return_id']);
    
    $conn->begin_transaction();
    try {
        // 1. Fetch the return record
        $stmt = $conn->prepare("SELECT * FROM purchase_return WHERE sales_return_id = ? AND created_for = ? FOR UPDATE");
        $stmt->bind_param("ss", $ret_id, $user_name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        
        if (!$row) {
            throw new Exception("Purchase return record not found.");
        }
        
        // 2. Restore stock in retail_invetory (add back returned quantities)
        $ret_items = explode(',', $row['item']);
        $ret_qtys = explode(',', $row['quantity']);
        $ret_units = explode(',', $row['unit'] ?? '');
        
        $orig_stmt = $conn->prepare("SELECT items_json FROM purchase_history WHERE id = ? OR bill_no = ? LIMIT 1");
        $orig_stmt->bind_param("ss", $row['original_invoice_id'], $row['original_invoice_id']);
        $orig_stmt->execute();
        $orig_row = $orig_stmt->get_result()->fetch_assoc();
        $orig_items = $orig_row ? json_decode($orig_row['items_json'], true) : [];
        $orig_stmt->close();
        
        for ($i = 0; $i < count($ret_items); $i++) {
            $item_name = trim($ret_items[$i]);
            $qty = (float)trim($ret_qtys[$i] ?? 0);
            $unit = trim($ret_units[$i] ?? 'PCS');
            
            if ($item_name === '' || $qty <= 0) continue;
            
            $item_gst = 0.0;
            if (!empty($orig_items)) {
                foreach ($orig_items as $orig_item) {
                    if (trim($orig_item['name']) === $item_name && trim($orig_item['unit']) === $unit) {
                        $item_gst = (float)($orig_item['gst_rate'] ?? 0);
                        break;
                    }
                }
            }
            
            $checkStmt = $conn->prepare("SELECT Id FROM retail_invetory WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ? LIMIT 1 FOR UPDATE");
            $checkStmt->bind_param("ssds", $item_name, $unit, $item_gst, $user_name);
            $checkStmt->execute();
            $existing = $checkStmt->get_result()->fetch_assoc();
            $checkStmt->close();
            
            if ($existing) {
                $upd = $conn->prepare("UPDATE retail_invetory SET stock = stock + ?, last_updated = CURDATE() WHERE Id = ?");
                $upd->bind_param("ds", $qty, $existing['Id']);
                $upd->execute();
                $upd->close();
            } else {
                // If the item doesn't exist, we insert it
                $idResult = $conn->query("SELECT Id FROM retail_invetory WHERE inventory_of = '$user_name' ORDER BY CAST(SUBSTRING(Id, 6) AS UNSIGNED) DESC LIMIT 1");
                $newNum = ($idResult && $idRow = $idResult->fetch_assoc()) ? (int)substr($idRow['Id'], 5) + 1 : 1;
                $newItemId = 'ITEM-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);
                
                $ins = $conn->prepare("INSERT INTO retail_invetory (Id, item_name, category, stock, unit, price, gst_rate, reorder_point, last_updated, status, inventory_of) VALUES (?, ?, 'General', ?, ?, 0.0, ?, 10, CURDATE(), 'In stock', ?)");
                $ins->bind_param("ssdsds", $newItemId, $item_name, $qty, $unit, $item_gst, $user_name);
                $ins->execute();
                $ins->close();
            }
        }
        
        // 3. Delete from transactions
        $trx_desc = "Purchase Return " . $ret_id . "%";
        $del_trx = $conn->prepare("DELETE FROM transactions WHERE Description LIKE ?");
        $del_trx->bind_param("s", $trx_desc);
        $del_trx->execute();
        $del_trx->close();
        
        // 4. Delete the return record
        $del = $conn->prepare("DELETE FROM purchase_return WHERE sales_return_id = ? AND created_for = ?");
        $del->bind_param("ss", $ret_id, $user_name);
        $del->execute();
        $del->close();
        
        $conn->commit();
        $_SESSION['inv_purchase_success'] = "Purchase Return $ret_id deleted successfully. Stock has been restored.";
    } catch (Exception $e) {
        $conn->rollback();
        $_SESSION['inv_purchase_error'] = "Error deleting return: " . $e->getMessage();
    }
    
    echo "<script>window.location.href = 'store_dashboard.php?page=inventory_purchase';</script>";
    exit;
}

if (isset($_GET['del_id']) && is_numeric($_GET['del_id'])) {
    $id = mysqli_real_escape_string($conn, $_GET['del_id']);
    mysqli_query($conn, "DELETE FROM expenses WHERE purchase_id = '$id'");
    mysqli_query($conn, "DELETE FROM purchase_history WHERE id = '$id'");
    echo "<script>
            window.location.href = 'store_dashboard.php?page=inventory_purchase';
          </script>";
    exit;
}

?>

<style>
    .billing-card {
        background: #fff;
        border-radius: 12px;
        box-shadow: 0 10px 25px rgba(0,0,0,0.05);
        padding: 25px;
        border: none;
    }
    .section-title {
        font-size: 1.1rem;
        font-weight: 600;
        color: #4a63e7;
        border-bottom: 2px solid #f0f2f9;
        padding-bottom: 10px;
        margin-bottom: 20px;
        margin-top: 10px;
    }
    .table thead th {
        background-color: #4a63e7;
        color: white;
        font-weight: 500;
        border: none;
        text-align: center;
    }
    .form-control, .form-select {
        border: 1px solid #e1e5ef;
        border-radius: 8px;
        padding: 10px;
    }
    .form-control:focus {
        box-shadow: 0 0 0 3px rgba(74, 99, 231, 0.1);
        border-color: #4a63e7;
    }
    .summary-box {
        background: #f8faff;
        border-radius: 10px;
        padding: 20px;
        border: 1px solid #e1e5ef;
    }
    @media print {
        .sidebar, #_retail_nav, .btn, .no-print { display: none !important; }
        .main-content { margin-left: 0 !important; padding: 0 !important; }
        .billing-card { box-shadow: none; border: 1px solid #eee; }
    }

    /* ── Edit Purchase Modal fixes ── */
    #editPurchaseModal {
        position: fixed !important;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        z-index: 9999 !important;
        overflow-x: hidden;
        overflow-y: auto;
    }
    #editPurchaseModal .modal-dialog {
        max-width: 95%;
        margin: 20px auto;
    }
    #editPurchaseModal .modal-content {
        max-height: none;
    }
    #editPurchaseModal .modal-body {
        max-height: 70vh;
        overflow-y: auto;
        padding: 20px;
    }
    #editPurchaseModal .modal-backdrop {
        z-index: 9998 !important;
    }
    /* Edit modal table inputs */
    #editItemTable input,
    #editItemTable select {
        min-width: 80px;
    }
    #editItemTable input[name="item_name[]"] {
        min-width: 150px;
    }
    /* Responsive: stack fields on mobile */
    @media (max-width: 768px) {
        #editPurchaseModal .modal-dialog {
            max-width: 100%;
            margin: 10px;
        }
        #editPurchaseModal .modal-body {
            max-height: 75vh;
            padding: 12px;
        }
        #editPurchaseModal .row .col-md-3,
        #editPurchaseModal .row .col-md-4 {
            flex: 0 0 100%;
            max-width: 100%;
        }
        #editItemTable {
            font-size: 0.8rem;
        }
        #editItemTable input,
        #editItemTable select {
            min-width: 60px;
            font-size: 0.8rem;
            padding: 4px 6px;
        }
        #editPurchaseModal .summary-box {
            margin-top: 10px;
        }
    }
</style>

<div class="main-content">
    <div class="container-fluid">
        <?php if (!empty($_SESSION['inv_purchase_success'])): ?>
            <div class="alert alert-success alert-dismissible fade show no-print" role="alert">
                <?php echo htmlspecialchars($_SESSION['inv_purchase_success']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
            <?php unset($_SESSION['inv_purchase_success']); ?>
        <?php endif; ?>

        <?php if (!empty($_SESSION['inv_purchase_error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show no-print" role="alert">
                <?php echo htmlspecialchars($_SESSION['inv_purchase_error']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
            <?php unset($_SESSION['inv_purchase_error']); ?>
        <?php endif; ?>

        <!-- Header -->
        <div class="d-flex justify-content-between align-items-center mb-4 no-print">
            <div>
                <h2 class="fw-bold mb-1">
                    <i class="fas fa-file-invoice-dollar text-primary me-2"></i>
                    Purchase & Returns
                </h2>
                <p class="text-muted">Record supplier bills and debit notes</p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" onclick="openPurchaseReturnModal()" class="btn btn-danger shadow-sm">
                    <i class="fas fa-undo me-1"></i> New Purchase Return
                </button>
                <button onclick="window.print()" class="btn btn-success shadow-sm">
                    <i class="fas fa-print me-1"></i> Print Page
                </button>
            </div>
        </div>

        <!-- Tabs Navigation -->
        <ul class="nav nav-tabs mb-4 no-print" id="purchaseTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active fw-bold" id="bills-tab" data-bs-toggle="tab" data-bs-target="#bills-pane" type="button" role="tab" aria-controls="bills-pane" aria-selected="true"><i class="fas fa-file-invoice"></i> Purchase Bills</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link fw-bold" id="returns-tab" data-bs-toggle="tab" data-bs-target="#returns-pane" type="button" role="tab" aria-controls="returns-pane" aria-selected="false"><i class="fas fa-undo"></i> Purchase Returns</button>
            </li>
        </ul>

        <!-- Tabs Content -->
        <div class="tab-content" id="purchaseTabsContent">
            <!-- Purchase Bills Tab -->
            <div class="tab-pane fade show active" id="bills-pane" role="tabpanel" aria-labelledby="bills-tab">
                <!-- Purchase Form -->
                <form action="store_dashboard.php?page=inventory_purchase" method="POST">
            <div class="billing-card">

                <!-- Supplier Details -->
                <div class="section-title">
                    <i class="fas fa-user-tie me-2"></i> Supplier Details
                </div>
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Supplier Name</label>
                        <div class="input-group">
                            <select name="s_name" id="s_name" class="form-select" required onchange="autoFillVendor(this.value)">
                                <option value="">Select Supplier</option>
                                <?php foreach($vendors_data as $v): ?>
                                    <option value="<?= htmlspecialchars($v['vendor_name']) ?>"><?= htmlspecialchars($v['vendor_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#quickAddVendorModal" title="Add New Vendor">
                                <i class="fas fa-plus"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Supplier Phone</label>
                        <input type="text" name="s_phone" id="s_phone" class="form-control" placeholder="Phone No.">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">GST Number</label>
                        <input type="text" name="s_gst" id="s_gst" class="form-control" placeholder="Supplier GST No">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Supplier Address</label>
                        <input type="text" name="s_address" id="s_address" class="form-control" placeholder="Address">
                    </div>
                </div>
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Bill No</label>
                        <input type="text" name="bill_no" class="form-control" placeholder="Bill No">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Bill Date</label>
                        <input type="date" name="bill_date" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">GST Type</label>
                        <select id="gst_type" name="gst_type" class="form-select" onchange="toggleGST()">
                            <option value="with">With GST</option>
                            <option value="without">Without GST</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Payment Method</label>
                        <select name="payment_method" id="main_payment_method" class="form-select" onchange="handlePayMethodChange()">
                            <option value="Cash">Cash</option>
                            <option value="UPI">UPI / Digital</option>
                            <option value="BNPL">BNPL (Buy Now Pay Later)</option>
                        </select>
                    </div>
                </div>

                <!-- Transport -->
                <div class="section-title small">
                    <i class="fas fa-truck me-2"></i> Transport & Logistics
                </div>
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Vehicle Number</label>
                        <input type="text" name="v_no" class="form-control" placeholder="Vehicle Number">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Bilty Number</label>
                        <input type="text" name="bilty_no" class="form-control" placeholder="Bilty Number">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Transport Name</label>
                        <input type="text" name="transport_name" class="form-control" placeholder="Transport Name">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Booking Location</label>
                        <input type="text" name="booking_location" class="form-control" placeholder="Booking Location">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Delivery Location</label>
                        <input type="text" name="delivery_location" class="form-control" placeholder="Delivery Location">
                    </div>
                </div>
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Transport Charges</label>
                        <input type="number" id="transport_charge" name="t_charge" value="0"
                               class="form-control" oninput="calculateTotal()" placeholder="Transport Charges">
                    </div>
                </div>

                <!-- Item Details -->
                <div class="section-title">
                    <i class="fas fa-list me-2"></i> Item Details
                </div>
                <!-- Product Datalist -->
                <datalist id="inventoryProducts">
                    <?php
                    $prodRes = mysqli_query($conn, "SELECT item_name, unit, price, gst_rate FROM retail_invetory");
                    $inventoryLookup = [];
                    while($pRow = mysqli_fetch_assoc($prodRes)) {
                        $displayName = $pRow['item_name'] . " (" . $pRow['unit'] . ")";
                        echo "<option value='".htmlspecialchars($displayName)."'>";
                        $inventoryLookup[$displayName] = [
                            'name' => $pRow['item_name'],
                            'unit' => $pRow['unit'],
                            'price' => $pRow['price'],
                            'gst_rate' => $pRow['gst_rate']
                        ];
                    }
                    ?>
                </datalist>
                <script>const inventoryLookup = <?= json_encode($inventoryLookup) ?>;</script>
                <div class="table-responsive mb-3">
                    <table class="table table-bordered align-middle" id="itemTable">
                        <thead>
                            <tr>
                                <th style="width: 20%;">Item Name</th>
                                <th>Description</th>
                                <th>Unit</th>
                                <th>Qty</th>
                                <th>Price</th>
                                <th class="gst-col">GST %</th>
                                <th>Amount</th>
                                <th class="gst-col">GST Amt</th>
                                <th>Total</th>
                                <th class="no-print">Action</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <button type="button" class="btn btn-outline-primary btn-sm mb-4 no-print" onclick="addRow()">
                    <i class="fas fa-plus me-1"></i> Add New Item
                </button>

                <!-- Summary -->
                <div class="row justify-content-end">
                    <div class="col-md-4">
                        <div class="summary-box">
                            <!-- Other Charges block -->
                            <div id="otherChargesWrapper" class="mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold">Other Charges</span>
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            onclick="addOtherChargeRow()">Add Charge</button>
                                </div>
                                <div id="otherChargesContainer"></div>
                            </div>

                            <div class="d-flex justify-content-between mb-2">
                                <span>Subtotal (Items):</span>
                                <span class="fw-bold">₹ <span id="subtotal">0.00</span></span>
                            </div>
                            <div class="d-flex justify-content-between mb-2 gst-col">
                                <span>Total GST:</span>
                                <span class="fw-bold text-danger">₹ <span id="gstTotal">0.00</span></span>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Transport:</span>
                                <span class="fw-bold">₹ <span id="transportDisplay">0.00</span></span>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Other Charges:</span>
                                <span class="fw-bold">₹ <span id="otherChargesTotal">0.00</span></span>
                            </div>
                             <div class="d-flex justify-content-between mb-2">
                                <span>Amount Paid:</span>
                                <div class="d-flex gap-1" style="width: 220px;">
                                    <select name="initial_pay_method" class="form-select form-select-sm" style="width: 100px;">
                                        <option value="Cash">Cash</option>
                                        <option value="UPI">UPI</option>
                                        <option value="Card">Card</option>
                                        <option value="Transfer">Transfer</option>
                                    </select>
                                    <input type="number" step="0.01" name="amount_paid" id="amount_paid" class="form-control form-control-sm text-end fw-bold" value="0.00" oninput="updateBalance()">
                                </div>
                            </div>
                            <div class="d-flex justify-content-between mb-2 text-danger">
                                <span>Balance Due:</span>
                                <span class="fw-bold">₹ <span id="balanceDisplay">0.00</span></span>
                            </div>
                            <hr>
                            <div class="d-flex justify-content-between">
                                <span class="h5 fw-bold">Grand Total:</span>
                                <span class="h5 fw-bold text-primary">₹ <span id="grand">0.00</span></span>
                            </div>
                            <input type="hidden" name="final_grand_total" id="final_grand_total" value="0">
                        </div>
                        <button type="submit" class="btn btn-primary w-100 btn-lg mt-3 shadow no-print">
                            <i class="fas fa-save me-2"></i> Save & Update Inventory
                        </button>
                    </div>
                </div>

            </div>
        </form>

        <!-- Recent Purchase History -->
        <div class="billing-card mt-4 no-print">
            <?php
            // Calculate Totals for Purchase Bills & Returns
            $totBillSum = 0;
            $totPaidSum = 0;
            $totBalSum = 0;
            $totReturnSum = 0;

            $sumRes = mysqli_query($conn, "SELECT SUM(grand_total) AS total_bills, SUM(amount_paid) AS total_paid FROM purchase_history WHERE created_for = '$user_name'");
            if ($sumRes && $sumRow = mysqli_fetch_assoc($sumRes)) {
                $totBillSum = (float)$sumRow['total_bills'];
                $totPaidSum = (float)$sumRow['total_paid'];
                $totBalSum = $totBillSum - $totPaidSum;
            }

            $retSumRes = mysqli_query($conn, "SELECT SUM(Grand_total) AS total_returns FROM purchase_return WHERE created_for = '$user_name'");
            if ($retSumRes && $retSumRow = mysqli_fetch_assoc($retSumRes)) {
                $totReturnSum = (float)$retSumRow['total_returns'];
            }
            $netVendorAmt = $totBillSum - $totReturnSum;
            ?>
            <div class="row mb-4">
                <div class="col-md-4">
                    <div class="card bg-primary text-white border-0 shadow-sm">
                        <div class="card-body p-3">
                            <h6 class="opacity-75 mb-1 text-uppercase small">Total Purchase Bills</h6>
                            <h4 class="fw-bold mb-0">₹ <?= number_format($totBillSum, 2) ?></h4>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card bg-danger text-white border-0 shadow-sm">
                        <div class="card-body p-3">
                            <h6 class="opacity-75 mb-1 text-uppercase small">Total Purchase Returns</h6>
                            <h4 class="fw-bold mb-0">₹ <?= number_format($totReturnSum, 2) ?></h4>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card bg-success text-white border-0 shadow-sm">
                        <div class="card-body p-3">
                            <h6 class="opacity-75 mb-1 text-uppercase small">Net Vendor Purchases</h6>
                            <h4 class="fw-bold mb-0">₹ <?= number_format($netVendorAmt, 2) ?></h4>
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div class="section-title mb-0">
                    <i class="fas fa-history me-2"></i> Purchase History
                </div>
                <div class="search-box">
                    <div class="input-group">
                        <span class="input-group-text bg-white border-end-0"><i class="fas fa-search text-muted"></i></span>
                        <input type="text" id="purchaseSearch" class="form-control border-start-0 ps-0" placeholder="Search Supplier, Bill No, ID..." style="min-width: 250px;">
                    </div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle border">
                    <thead class="table-light">
                        <tr>
                            <th>ID</th>
                            <th>Bill Date</th>
                            <th>Bill No</th>
                            <th>Supplier Name</th>
                            <th>Materials & Rates</th>
                            <th class="text-end">Transport</th>
                            <th class="text-end">Other</th>
                            <th class="text-end">Total</th>
                            <th class="text-end">Paid</th>
                            <th class="text-end">Balance</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="purchaseHistoryBody">
                        <?php
                        $res = mysqli_query($conn, "SELECT * FROM purchase_history WHERE created_for = '$user_name' ORDER BY id DESC LIMIT 500");
                        if ($res && mysqli_num_rows($res) > 0) {
                            while ($row = mysqli_fetch_assoc($res)) {
                                echo "<tr>
                                    <td>#{$row['id']}</td>
                                    <td>" . date('d-M-Y', strtotime($row['bill_date'])) . "</td>
                                    <td>" . htmlspecialchars($row['bill_no']) . "</td>
                                    <td>" . htmlspecialchars($row['s_name']) . "</td>
                                    <td style='font-size: 0.85rem;'>";
                                    if (!empty($row['items_json'])) {
                                        $itemsArr = json_decode($row['items_json'], true);
                                        if (is_array($itemsArr)) {
                                            foreach ($itemsArr as $it) {
                                                echo "<div class='text-muted mb-1'>
                                                        <i class='fas fa-cube me-1 small'></i>" . htmlspecialchars($it['name']) . 
                                                        " <span class='badge bg-light text-dark fw-normal'>" . $it['qty'] . " " . htmlspecialchars($it['unit']) . "</span> 
                                                        <span class='text-primary fw-bold'>@ ₹" . number_format($it['price'], 2) . "</span>
                                                      </div>";
                                            }
                                        }
                                    }
                                    echo "</td>
                                    <td class='text-start text-muted' style='font-size: 0.85rem; line-height: 1.4;'>";
                                    if(!empty($row['transport_name'])) echo "<div><strong>" . htmlspecialchars($row['transport_name']) . "</strong></div>";
                                    if(!empty($row['bilty_no'])) echo "<div class='small text-muted'><i class='fas fa-receipt me-1'></i>Bilty: " . htmlspecialchars($row['bilty_no']) . "</div>";
                                    if(!empty($row['vehicle_no'])) echo "<div class='small text-muted'><i class='fas fa-truck me-1'></i>" . htmlspecialchars($row['vehicle_no']) . "</div>";
                                    echo "<div class='fw-bold text-dark mt-1'>₹ " . number_format($row['transport_charge'], 2) . "</div>";
                                    echo "</td>
                                    <td class='text-end text-muted' style='font-size: 0.9rem;'>";
                                    $oTotal = 0;
                                    if (!empty($row['other_charges_json'])) {
                                        $oArr = json_decode($row['other_charges_json'], true);
                                        if (is_array($oArr)) {
                                            foreach ($oArr as $oc) $oTotal += (float)($oc['amount'] ?? 0);
                                        }
                                    }
                                    echo "₹ " . number_format($oTotal, 2) . "</td>
                                    <td class='text-end fw-bold text-primary'>₹ " . number_format($row['grand_total'], 2) . "</td>
                                    <td class='text-end text-success fw-bold'>₹ " . number_format($row['amount_paid'], 2) . "</td>
                                    <td class='text-end text-danger fw-bold'>₹ " . number_format($row['grand_total'] - $row['amount_paid'], 2) . "</td>
                                    <td class='text-center'>
                                        ";
                                    $p_status = $row['payment_status'] ?: 'Unpaid';
                                    $badgeClass = ($p_status == 'Paid') ? 'bg-success' : (($p_status == 'Partially Paid') ? 'bg-warning text-dark' : 'bg-danger');
                                    echo "<span class='badge {$badgeClass} p-2' style='min-width: 80px;'>$p_status</span>";
                                    echo "</td>
                                    <td class='text-center'>
                                        <div class='btn-group'>
                                            <a href='view-purchase.php?id={$row['id']}' class='btn btn-outline-primary btn-sm' target='_blank' title='View Purchase Bill'>
                                                <i class='fas fa-eye'></i>
                                            </a>
                                            <button type='button' class='btn btn-outline-warning btn-sm' title='Edit Purchase' onclick='openEditPurchaseModal({$row['id']})'>
                                                <i class='fas fa-edit'></i>
                                            </button>
                                            <button type='button' class='btn btn-outline-success btn-sm' title='Payment Info & Log' onclick='openPaymentModal({$row['id']}, \"{$row['grand_total']}\", \"{$row['amount_paid']}\")'>
                                                <i class='fas fa-wallet'></i>
                                            </button>
                                            <a href='store_dashboard.php?page=inventory_purchase&del_id={$row['id']}'
                                               class='btn btn-outline-danger btn-sm'
                                               onclick='return confirm(\"Are you sure you want to delete this bill?\")'>
                                                <i class='fas fa-trash'></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>";
                            }
                        } else {
                            echo "<tr><td colspan='7' class='text-center text-muted'>No history found.</td></tr>";
                        }
                        ?>
                    </tbody>
                    <tfoot class="table-light fw-bold">
                        <tr>
                            <td colspan="7" class="text-end">Grand Total:</td>
                            <td class="text-end text-primary">₹ <?= number_format($totBillSum, 2) ?></td>
                            <td class="text-end text-success">₹ <?= number_format($totPaidSum, 2) ?></td>
                            <td class="text-end text-danger">₹ <?= number_format($totBalSum, 2) ?></td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
        
        </div> <!-- End Purchase Bills Tab -->

        <!-- Purchase Returns Tab -->
        <div class="tab-pane fade" id="returns-pane" role="tabpanel" aria-labelledby="returns-tab">
            <div class="billing-card mt-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div class="section-title mb-0">
                        <i class="fas fa-history me-2"></i> Purchase Returns (Debit Notes)
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle border">
                        <thead class="table-light">
                            <tr>
                                <th>Return ID</th>
                                <th>Date</th>
                                <th>Original Bill</th>
                                <th>Supplier Name</th>
                                <th>Items Returned</th>
                                <th>Refund/Grand Total</th>
                                <th>Payment Method</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $returns = $conn->query("SELECT * FROM purchase_return WHERE created_for = '$user_name' ORDER BY date DESC, sales_return_id DESC");
                            if ($returns && $returns->num_rows > 0) {
                                while ($row = $returns->fetch_assoc()) {
                                    $retId = htmlspecialchars($row['sales_return_id']);
                                    $origId = htmlspecialchars($row['original_invoice_id'] ?? '');
                                    
                                    $names = !empty($row['item']) ? explode(',', $row['item']) : [];
                                    $units = !empty($row['unit']) ? explode(',', $row['unit']) : [];
                                    $qtys = !empty($row['quantity']) ? explode(',', $row['quantity']) : [];
                                    $prices = !empty($row['price']) ? explode(',', $row['price']) : [];

                                    $itemsDisplay = [];
                                    for ($i = 0; $i < count($names); $i++) {
                                        $nm = htmlspecialchars($names[$i]);
                                        $un = htmlspecialchars($units[$i] ?? '');
                                        $qt = htmlspecialchars($qtys[$i] ?? '0');
                                        $pr = htmlspecialchars($prices[$i] ?? '0');
                                        $itemsDisplay[] = "<div class='mb-1'><strong>{$nm}</strong> <span class='text-muted small' style='font-size: 0.8rem;'>({$qt} {$un} x ₹" . number_format((float)$pr, 2) . ")</span></div>";
                                    }
                                    $itemsHtml = !empty($itemsDisplay) ? implode('', $itemsDisplay) : '—';
                                    
                                    echo "<tr>";
                                    echo "<td><span class='fw-bold'>{$retId}</span></td>";
                                    echo "<td>" . date('d M Y', strtotime($row['date'])) . "</td>";
                                    echo "<td>" . ($origId ? "<span class='badge bg-secondary'>#{$origId}</span>" : "—") . "</td>";
                                    echo "<td>" . htmlspecialchars($row['customer_name']) . "</td>";
                                    echo "<td>{$itemsHtml}</td>";
                                    echo "<td>₹" . number_format($row['Grand_total'], 2) . "</td>";
                                    echo "<td><span class='badge bg-info-subtle text-info'>" . htmlspecialchars($row['payment_method']) . "</span></td>";
                                    echo "<td class='text-center'>
                                        <div class='btn-group'>
                                            <a href='view-purchase-return.php?id=" . urlencode($row['sales_return_id']) . "' target='_blank' class='btn btn-outline-primary btn-sm' title='Print Debit Note'><i class='fas fa-print'></i></a>
                                            <a href='store_dashboard.php?page=inventory_purchase&del_return_id=" . urlencode($row['sales_return_id']) . "' class='btn btn-outline-danger btn-sm' onclick='return confirm(\"Are you sure you want to delete this purchase return? This will restore stock!\")' title='Delete Return'><i class='fas fa-trash'></i></a>
                                        </div>
                                    </td>";
                                    echo "</tr>";
                                }
                            } else {
                                echo "<tr><td colspan='8' class='text-center py-4 text-muted'>No purchase returns found.</td></tr>";
                            }
                            ?>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td colspan="5" class="text-end">Grand Total:</td>
                                <td colspan="1">₹ <?= number_format($totReturnSum, 2) ?></td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div> <!-- End Purchase Returns Tab -->
    </div> <!-- End Tabs Content -->
    
    </div>
</div>

<!-- Edit Purchase Modal -->
<div class="modal fade" id="editPurchaseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form action="store_dashboard.php?page=inventory_purchase" method="POST" id="editPurchaseForm">
                <input type="hidden" name="whatAction" value="updatePurchase">
                <input type="hidden" name="edit_id" id="editPurchaseId">
                <div class="modal-header bg-warning bg-opacity-10">
                    <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Purchase Bill <span id="editPurchaseTitle"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <!-- Supplier Details -->
                    <div class="section-title">
                        <i class="fas fa-user-tie me-2"></i> Supplier Details
                    </div>
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Supplier Name</label>
                            <div class="input-group">
                                <select name="s_name" id="edit_s_name" class="form-select" required onchange="editAutoFillVendor(this.value)">
                                    <option value="">Select Supplier</option>
                                    <?php foreach($vendors_data as $v): ?>
                                        <option value="<?= htmlspecialchars($v['vendor_name']) ?>"><?= htmlspecialchars($v['vendor_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#quickAddVendorModal" title="Add New Vendor">
                                    <i class="fas fa-plus"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Supplier Phone</label>
                            <input type="text" name="s_phone" id="edit_s_phone" class="form-control" placeholder="Phone No.">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">GST Number</label>
                            <input type="text" name="s_gst" id="edit_s_gst" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Supplier Address</label>
                            <input type="text" name="s_address" id="edit_s_address" class="form-control" placeholder="Address">
                        </div>
                    </div>
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Bill No</label>
                            <input type="text" name="bill_no" id="edit_bill_no" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Bill Date</label>
                            <input type="date" name="bill_date" id="edit_bill_date" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">GST Type</label>
                            <select id="edit_gst_type" name="gst_type" class="form-select" onchange="editToggleGST()">
                                <option value="with">With GST</option>
                                <option value="without">Without GST</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Payment Method</label>
                            <select name="edit_payment_method" id="edit_payment_method" class="form-select" onchange="handleEditPayMethodChange()">
                                <option value="Cash">Cash</option>
                                <option value="UPI">UPI / Digital</option>
                                <option value="BNPL">BNPL (Buy Now Pay Later)</option>
                            </select>
                        </div>
                    </div>

                    <!-- Transport -->
                    <div class="section-title small">
                        <i class="fas fa-truck me-2"></i> Transport & Logistics
                    </div>
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Booking Location</label>
                            <input type="text" name="edit_booking_location" id="edit_booking_location" class="form-control" placeholder="Booking Location">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Delivery Location</label>
                            <input type="text" name="edit_delivery_location" id="edit_delivery_location" class="form-control" placeholder="Delivery Location">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Vehicle Number</label>
                            <input type="text" name="edit_v_no" id="edit_v_no" class="form-control" placeholder="Vehicle Number">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Bilty Number</label>
                            <input type="text" name="edit_bilty_no" id="edit_bilty_no" class="form-control" placeholder="Bilty Number">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Transport Name</label>
                            <input type="text" name="edit_transport_name" id="edit_transport_name" class="form-control" placeholder="Transport Name">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Transport Charges</label>
                            <input type="number" id="edit_transport_charge" name="t_charge" value="0"
                                   class="form-control" oninput="editCalculateTotal()" placeholder="Transport Charges">
                        </div>
                    </div>

                    <!-- Item Details -->
                    <div class="section-title">
                        <i class="fas fa-list me-2"></i> Item Details
                    </div>
                    <div class="table-responsive mb-3">
                        <table class="table table-bordered align-middle" id="editItemTable">
                            <thead>
                                <tr>
                                    <th style="width: 20%;">Item Name</th>
                                    <th>Description</th>
                                    <th>Unit</th>
                                    <th>Qty</th>
                                    <th>Price</th>
                                    <th class="edit-gst-col">GST %</th>
                                    <th>Amount</th>
                                    <th class="edit-gst-col">GST Amt</th>
                                    <th>Total</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                    <button type="button" class="btn btn-outline-primary btn-sm mb-3" onclick="editAddRow()">
                        <i class="fas fa-plus me-1"></i> Add Item
                    </button>

                    <!-- Other Charges -->
                    <div class="section-title small">
                        <i class="fas fa-coins me-2"></i> Other Charges
                    </div>
                    <div id="editOtherChargesContainer" class="mb-3"></div>
                    <button type="button" class="btn btn-outline-primary btn-sm mb-3" onclick="editAddOtherCharge()">
                        <i class="fas fa-plus me-1"></i> Add Charge
                    </button>

                    <!-- Summary -->
                    <div class="row justify-content-end">
                        <div class="col-md-4">
                            <div class="summary-box">
                                <div class="d-flex justify-content-between mb-2">
                                    <span>Items Subtotal:</span>
                                    <span class="fw-bold">₹ <span id="editSubtotal">0.00</span></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span>Transport:</span>
                                    <span class="fw-bold">₹ <span id="editTransportDisplay">0.00</span></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2 edit-gst-col">
                                    <span>Total GST:</span>
                                    <span class="fw-bold text-danger">₹ <span id="editGstTotal">0.00</span></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span>Other Charges:</span>
                                    <span class="fw-bold">₹ <span id="editOtherChargesTotal">0.00</span></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                     <span>Amount Paid:</span>
                                     <div class="d-flex gap-1" style="width: 220px;">
                                         <select name="edit_initial_pay_method" id="edit_initial_pay_method" class="form-select form-select-sm" style="width: 100px;">
                                             <option value="Cash">Cash</option>
                                             <option value="UPI">UPI</option>
                                             <option value="Card">Card</option>
                                             <option value="Transfer">Transfer</option>
                                         </select>
                                         <input type="number" step="0.01" name="edit_amount_paid" id="edit_amount_paid" class="form-control form-control-sm text-end fw-bold" oninput="editCalculateTotal()">
                                     </div>
                                 </div>
                                <div class="d-flex justify-content-between mb-2 text-danger">
                                    <span>Balance Due:</span>
                                    <span class="fw-bold">₹ <span id="editBalanceDisplay">0.00</span></span>
                                </div>
                                <hr>
                                <div class="d-flex justify-content-between">
                                    <span class="h5 fw-bold">Grand Total:</span>
                                    <span class="h5 fw-bold text-primary">₹ <span id="editGrand">0.00</span></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning">
                        <i class="fas fa-save me-1"></i> Update Purchase
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function toggleGST() {
    let type = document.getElementById("gst_type").value;
    document.querySelectorAll(".gst-col").forEach(col => {
        col.style.display = (type === "with") ? "" : "none";
    });
    calculateTotal();
}

function handlePayMethodChange() {
    const method = document.getElementById('main_payment_method').value;
    const paidInput = document.getElementById('amount_paid');
    if (method !== 'BNPL') {
        paidInput.value = document.getElementById('final_grand_total').value;
        paidInput.readOnly = true;
    } else {
        paidInput.readOnly = false;
    }
    calculateTotal();
}

function handleEditPayMethodChange() {
    const method = document.getElementById('edit_payment_method').value;
    const paidInput = document.getElementById('edit_amount_paid');
    if (method !== 'BNPL') {
        paidInput.value = document.getElementById('editGrand').innerText.replace(/,/g, '');
        paidInput.readOnly = true;
    } else {
        paidInput.readOnly = false;
    }
    editCalculateTotal();
}

function handleUnitChange(selectEl) {
    const wrapper     = selectEl.parentElement;
    const customInput = wrapper.querySelector('input[name="unit_custom[]"]');
    if (selectEl.value === '__other__') {
        customInput.classList.remove('d-none');
        customInput.required = true;
    } else {
        customInput.classList.add('d-none');
        customInput.required = false;
        customInput.value = '';
    }
}

function addRow() {
    let tbody = document.getElementById("itemTable").getElementsByTagName('tbody')[0];
    let row = tbody.insertRow(-1);
    row.innerHTML = `
        <td><input type="text" name="item_name[]" class="form-control" list="inventoryProducts" onchange="handleProductSelection(this)" required></td>
        <td><input type="text" name="description[]" class="form-control" placeholder="Optional"></td>
        <td>
            <select name="unit[]" class="form-select" onchange="handleUnitChange(this)">
                <option value="PCS">PCS</option>
                <option value="KG">KG</option>
                <option value="BOX">BOX</option>
                <option value="SET">SET</option>
                <option value="mm">mm</option>
                <option value="cm">cm</option>
                <option value="in">in</option>
                <option value="ft">ft</option>
                <option value="m">m</option>
                <option value="sq ft">sq ft</option>
                <option value="sq m">sq m</option>
                <option value="sq yd">sq yd</option>
                <option value="ac">ac</option>
                <option value="ha">ha</option>
                <option value="mg">mg</option>
                <option value="g">g</option>
                <option value="lb">lb</option>
                <option value="q">q</option>
                <option value="t">t</option>
                <option value="ml">ml</option>
                <option value="L">L</option>
                <option value="sec">sec</option>
                <option value="min">min</option>
                <option value="hr">hr</option>
                <option value="PKT">PKT</option>
                <option value="BDL">BDL</option>
                <option value="__other__">Other</option>
            </select>
            <input type="text" name="unit_custom[]" class="form-control mt-1 d-none"
                   placeholder="Enter custom unit">
        </td>
        <td><input type="number" name="qty[]" value="1" class="form-control text-center" oninput="calculateTotal()"></td>
        <td><input type="number" step="0.01" name="price[]" class="form-control text-end" placeholder="0.00" oninput="calculateTotal()"></td>
        <td class="gst-col">
            <select name="gst_rate[]" class="form-select" onchange="calculateTotal()">
                <option value="0">0%</option><option value="5">5%</option>
                <option value="12">12%</option><option value="18" selected>18%</option>
                <option value="28">28%</option>
            </select>
        </td>
        <td><input type="number" name="amt[]" class="form-control text-end" readonly></td>
        <td class="gst-col"><input type="number" name="gst_amt[]" class="form-control text-end" readonly></td>
        <td><input type="number" name="total[]" class="form-control text-end fw-bold" readonly></td>
        <td class="text-center no-print">
            <button type="button" class="btn btn-link text-danger" onclick="deleteRow(this)">
                <i class="fas fa-trash"></i>
            </button>
        </td>
    `;
    toggleGST();
}

function deleteRow(btn) {
    btn.closest('tr').remove();
    calculateTotal();
}

function addOtherChargeRow() {
    const container = document.getElementById('otherChargesContainer');
    const row = document.createElement('div');
    row.className = 'd-flex mb-2 gap-2 align-items-center';
    row.innerHTML = `
        <input type="text" name="other_charge_name[]" class="form-control form-control-sm"
               placeholder="Charge name (e.g. Loading)">
        <input type="number" step="0.01" name="other_charge_amount[]" class="form-control form-control-sm text-end"
               placeholder="0.00" oninput="calculateTotal()">
        <button type="button" class="btn btn-sm btn-outline-danger"
                onclick="this.parentElement.remove(); calculateTotal();">
            <i class="fas fa-times"></i>
        </button>
    `;
    container.appendChild(row);
}

function calculateTotal() {
    let tbodyEl = document.getElementById("itemTable");
    if (!tbodyEl) return;
    let rows = tbodyEl.getElementsByTagName('tbody')[0].rows;
    let subtotal = 0, totalGST = 0, finalTotal = 0;
    
    let gstTypeEl = document.getElementById("gst_type");
    if (!gstTypeEl) return;
    let type = gstTypeEl.value;

    for (let i = 0; i < rows.length; i++) {
        let cellQty   = rows[i].cells[3] ? rows[i].cells[3].querySelector('input') : null; 
        let cellPrice = rows[i].cells[4] ? rows[i].cells[4].querySelector('input') : null;
        let cellGst   = rows[i].cells[5] ? rows[i].cells[5].querySelector('select') : null;
        
        let qty     = cellQty ? (parseFloat(cellQty.value) || 0) : 0;
        let price   = cellPrice ? (parseFloat(cellPrice.value) || 0) : 0;
        let gstRate = cellGst ? (parseFloat(cellGst.value) || 0) : 0;

        let amount = qty * price;
        let amtInp = rows[i].cells[6] ? rows[i].cells[6].querySelector('input') : null;
        if (amtInp) amtInp.value = amount.toFixed(2);

        let gstAmount = 0;
        let gstInp = rows[i].cells[7] ? rows[i].cells[7].querySelector('input') : null;
        if (type === "with") {
            gstAmount = amount * gstRate / 100;
            if (gstInp) gstInp.value = gstAmount.toFixed(2);
        } else {
            if (gstInp) gstInp.value = "0.00";
        }

        let rowTotal = amount + gstAmount;
        let totInp = rows[i].cells[8] ? rows[i].cells[8].querySelector('input') : null;
        if (totInp) totInp.value = rowTotal.toFixed(2);

        subtotal   += amount;
        totalGST   += gstAmount;
        finalTotal += rowTotal;
    }

    let transportEl = document.getElementById("transport_charge");
    let transport = transportEl ? (parseFloat(transportEl.value) || 0) : 0;
    finalTotal += transport;

    let otherCharges = 0;
    document.querySelectorAll('input[name="other_charge_amount[]"]').forEach(inp => {
        otherCharges += parseFloat(inp.value) || 0;
    });
    finalTotal += otherCharges;

    const setText = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.innerText = val.toLocaleString('en-IN', {minimumFractionDigits: 2});
    }

    setText("subtotal", subtotal);
    setText("gstTotal", totalGST);
    setText("transportDisplay", transport);
    setText("otherChargesTotal", otherCharges);
    setText("grand", finalTotal);

    let finalGrandEl = document.getElementById("final_grand_total");
    if (finalGrandEl) finalGrandEl.value = finalTotal.toFixed(2);

    updateBalance();
}

function updateBalance() {
    const total = parseFloat(document.getElementById('final_grand_total').value) || 0;
    const paid = parseFloat(document.getElementById('amount_paid').value) || 0;
    const balance = total - paid;
    const balEl = document.getElementById('balanceDisplay');
    if (balEl) {
        balEl.innerText = balance.toLocaleString('en-IN', {minimumFractionDigits: 2});
        balEl.parentElement.className = (balance > 0) ? 'd-flex justify-content-between mb-2 text-danger' : 'd-flex justify-content-between mb-2 text-success';
    }
}

window.addEventListener('load', () => {
    addRow();
    calculateTotal();
});

/* ========== EDIT PURCHASE FUNCTIONS ========== */

function openEditPurchaseModal(purchaseId) {
    // Move modal to body if it's still nested inside a container
    const modal = document.getElementById('editPurchaseModal');
    if (modal && modal.parentElement !== document.body) {
        document.body.appendChild(modal);
    }

    fetch('inventory_purchase.php?get_purchase_json=' + purchaseId)
        .then(res => res.text())
        .then(text => {
            let resp;
            try {
                resp = JSON.parse(text);
            } catch (e) {
                console.error('Invalid JSON Response:', text);
                alert('Invalid JSON Response from server. Check console for details.');
                return;
            }
            if (!resp.success) {
                alert('Error: ' + resp.message);
                return;
            }
            const data = resp.data;
            const items = JSON.parse(data.items_json || '[]');
            const otherCharges = JSON.parse(data.other_charges_json || '[]');

            // Helper to set values only if element exists
            const setVal = (id, val) => {
                const el = document.getElementById(id);
                if (el) el.value = val || '';
            };

            setVal('editPurchaseId', data.id);
            const titleEl = document.getElementById('editPurchaseTitle');
            if (titleEl) titleEl.textContent = '#' + data.id;

            setVal('edit_s_name', data.s_name);
            setVal('edit_s_gst', data.s_gst);
            setVal('edit_s_address', data.s_address);
            setVal('edit_s_phone', data.s_phone);
            setVal('edit_bill_no', data.bill_no);
            setVal('edit_bill_date', data.bill_date);
            setVal('edit_booking_location', data.booking_location);
            setVal('edit_delivery_location', data.delivery_location);
            setVal('edit_transport_charge', data.transport_charge);
            setVal('edit_gst_type', data.gst_type || 'with');
            setVal('edit_payment_method', data.payment_method || 'Cash');
            setVal('edit_amount_paid', data.amount_paid || 0);

            editToggleGST();

            // Clear and fill items
            const tbody = document.querySelector('#editItemTable tbody');
            tbody.innerHTML = '';
            if (items.length > 0) {
                items.forEach(item => {
                    editAddRowWithData(item.name, item.description || '', item.unit, item.qty, item.price, item.total, item.gst_rate);
                });
            } else {
                editAddRow();
            }

            // Clear and fill other charges
            const ocContainer = document.getElementById('editOtherChargesContainer');
            ocContainer.innerHTML = '';
            if (otherCharges.length > 0) {
                otherCharges.forEach(oc => {
                    editAddOtherChargeWithData(oc.name, oc.amount);
                });
            }

            // Calculate totals
            editCalculateTotal();

            // Show modal
            const modal = new bootstrap.Modal(document.getElementById('editPurchaseModal'));
            modal.show();

            // Apply GST visibility (must be AFTER rows are added)
            setTimeout(editToggleGST, 100);
        })
        .catch(err => {
            console.error(err);
            alert('Failed to load purchase data');
        });
}

function editAddRow() {
    editAddRowWithData('', '', 'PCS', 1, 0, 0);
}

function editAddRowWithData(name, description, unit, qty, price, total, gstRate = 18) {
    const tbody = document.querySelector('#editItemTable tbody');
    const row = document.createElement('tr');
    const unitOptions = ['PCS','KG','BOX','SET','mm','cm','in','ft','m','sq ft','sq m','sq yd','ac','ha','mg','g','lb','q','t','ml','L','sec','min','hr','PKT','BDL'];
    let unitSelect = unitOptions.map(u =>
        `<option${u === unit ? ' selected' : ''}>${u}</option>`
    ).join('');
    // If unit is not in standard list, add it
    if (!unitOptions.includes(unit) && unit) {
        unitSelect += `<option selected>${unit}</option>`;
    }

    const gstRateSelect = `
        <select name="edit_gst_rate[]" class="form-select" onchange="editCalculateTotal()">
            <option value="0" ${parseInt(gstRate)===0?'selected':''}>0%</option>
            <option value="5" ${parseInt(gstRate)===5?'selected':''}>5%</option>
            <option value="12" ${parseInt(gstRate)===12?'selected':''}>12%</option>
            <option value="18" ${parseInt(gstRate)===18?'selected':''}>18%</option>
            <option value="28" ${parseInt(gstRate)===28?'selected':''}>28%</option>
        </select>`;

    row.innerHTML = `
        <td><input type="text" name="edit_item_name[]" class="form-control" list="inventoryProducts" value="${escapeHtml(name)}" onchange="handleProductSelection(this, true)" required></td>
        <td><input type="text" name="edit_description[]" class="form-control" value="${escapeHtml(description)}"></td>
        <td>
            <select name="edit_unit[]" class="form-select">
                ${unitSelect}
            </select>
        </td>
        <td><input type="number" name="edit_qty[]" value="${qty}" class="form-control text-center" oninput="editCalculateTotal()"></td>
        <td><input type="number" step="0.01" name="edit_price[]" value="${price}" class="form-control text-end" oninput="editCalculateTotal()"></td>
        <td class="edit-gst-col">${gstRateSelect}</td>
        <td><input type="number" name="edit_amt[]" class="form-control text-end" readonly></td>
        <td class="edit-gst-col"><input type="number" name="edit_gst_amt[]" class="form-control text-end" readonly></td>
        <td><input type="number" name="edit_total[]" class="form-control text-end fw-bold" value="${parseFloat(total).toFixed(2)}" readonly></td>
        <td class="text-center">
            <button type="button" class="btn btn-link text-danger" onclick="this.closest('tr').remove(); editCalculateTotal();">
                <i class="fas fa-trash"></i>
            </button>
        </td>
    `;
    tbody.appendChild(row);
    editCalculateTotal();
    editToggleGST();
}

function editAddOtherCharge() {
    editAddOtherChargeWithData('', 0);
}

function editAddOtherChargeWithData(name, amount) {
    const container = document.getElementById('editOtherChargesContainer');
    const row = document.createElement('div');
    row.className = 'd-flex mb-2 gap-2 align-items-center';
    row.innerHTML = `
        <input type="text" name="edit_other_charge_name[]" class="form-control form-control-sm"
               placeholder="Charge name" value="${escapeHtml(name)}">
        <input type="number" step="0.01" name="edit_other_charge_amount[]" class="form-control form-control-sm text-end"
               placeholder="0.00" value="${parseFloat(amount).toFixed(2)}" oninput="editCalculateTotal()">
        <button type="button" class="btn btn-sm btn-outline-danger"
                onclick="this.parentElement.remove(); editCalculateTotal();">
            <i class="fas fa-times"></i>
        </button>
    `;
    container.appendChild(row);
}

function editToggleGST() {
    const typeEl = document.getElementById('edit_gst_type');
    if (!typeEl) return;
    const isGST = typeEl.value === 'with';
    
    // Hide/Show GST columns in the edit table
    document.querySelectorAll('#editPurchaseModal .edit-gst-col').forEach(el => {
        el.style.display = isGST ? '' : 'none';
    });
    
    editCalculateTotal();
}

function editCalculateTotal() {
    let rows         = document.querySelector('#editItemTable tbody').rows;
    let subtotal     = 0;
    let totalGST     = 0;
    let finalTotal   = 0;
    let type         = document.getElementById("edit_gst_type").value;

    for (let i = 0; i < rows.length; i++) {
        let qty     = parseFloat(rows[i].querySelector('input[name="edit_qty[]"]').value) || 0;
        let price   = parseFloat(rows[i].querySelector('input[name="edit_price[]"]').value) || 0;
        let gstRate = parseFloat(rows[i].querySelector('select[name="edit_gst_rate[]"]').value) || 0;

        let amount  = qty * price;
        let gstAmt  = (type === 'with') ? (amount * gstRate / 100) : 0;
        let rowTotal= amount + gstAmt;

        const amtInp = rows[i].querySelector('input[name="edit_amt[]"]');
        const gstInp = rows[i].querySelector('input[name="edit_gst_amt[]"]');
        const totInp = rows[i].querySelector('input[name="edit_total[]"]');

        if (amtInp) amtInp.value = amount.toFixed(2);
        if (gstInp) gstInp.value = gstAmt.toFixed(2);
        if (totInp) totInp.value = rowTotal.toFixed(2);

        subtotal += amount;
        totalGST += gstAmt;
    }

    const transport = parseFloat(document.getElementById('edit_transport_charge').value) || 0;

    let otherCharges = 0;
    document.querySelectorAll('#editOtherChargesContainer input[name="edit_other_charge_amount[]"]').forEach(inp => {
        otherCharges += parseFloat(inp.value) || 0;
    });

    finalTotal = subtotal + totalGST + transport + otherCharges;
    
    const setText = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.innerText = val.toLocaleString('en-IN', {minimumFractionDigits: 2});
    }

    setText('editSubtotal', subtotal);
    setText('editGstTotal', totalGST);
    setText('editOtherChargesTotal', otherCharges);
    setText('editTransportDisplay', transport);
    setText('editGrand', finalTotal);

    // Update Balance in Edit Modal
    const paid = parseFloat(document.getElementById('edit_amount_paid').value) || 0;
    const balance = finalTotal - paid;
    const balEl = document.getElementById('editBalanceDisplay');
    if (balEl) {
        balEl.innerText = balance.toLocaleString('en-IN', {minimumFractionDigits: 2});
        balEl.parentElement.className = (balance > 0) ? 'd-flex justify-content-between mb-2 text-danger' : 'd-flex justify-content-between mb-2 text-success';
    }
}

function escapeHtml(str) {
    if (!str) return '';
    return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

// Purchase History Search
const purchaseSearch = document.getElementById('purchaseSearch');
if (purchaseSearch) {
    purchaseSearch.addEventListener('input', function() {
        const value = this.value.toLowerCase();
        const rows = document.querySelectorAll('#purchaseHistoryBody tr');
        rows.forEach(row => {
            const text = row.innerText.toLowerCase();
            row.style.display = text.indexOf(value) > -1 ? '' : 'none';
        });
    });
}
// Product Selection Logic
function handleProductSelection(input, isEdit = false) {
    const val = input.value;
    if (!inventoryLookup[val]) return;

    const row = input.closest('tr');
    const data = inventoryLookup[val];
    
    // Set Unit
    const unitName = isEdit ? 'edit_unit[]' : 'unit[]';
    const unitSel = row.querySelector(`select[name="${unitName}"]`);
    if (unitSel) {
        let found = false;
        for(let i=0; i<unitSel.options.length; i++) {
            if (unitSel.options[i].value === data.unit) {
                unitSel.selectedIndex = i;
                found = true;
                break;
            }
        }
        if (!found && data.unit) {
            const newOpt = document.createElement('option');
            newOpt.value = data.unit;
            newOpt.textContent = data.unit;
            unitSel.appendChild(newOpt);
            unitSel.value = data.unit;
        }
        // Handle "Other" display in new purchase
        if (!isEdit && typeof handleUnitChange === 'function') {
            handleUnitChange(unitSel);
        }
    }

    // Set Price
    const priceName = isEdit ? 'edit_price[]' : 'price[]';
    const priceInp = row.querySelector(`input[name="${priceName}"]`);
    if (priceInp) {
        priceInp.value = data.price;
    }
    
    // Set GST Rate
    const gstName = isEdit ? 'edit_gst_rate[]' : 'gst_rate[]';
    const gstSel = row.querySelector(`select[name="${gstName}"]`);
    if (gstSel && data.gst_rate) {
        gstSel.value = parseInt(data.gst_rate);
    }

    if (isEdit) editCalculateTotal(); else calculateTotal();
}

const vendorsData = <?= $vendors_json ?>;

function autoFillVendor(val) {
    const vendor = vendorsData.find(v => v.vendor_name === val);
    if (vendor) {
        document.getElementById('s_phone').value = vendor.phone || '';
        document.getElementById('s_gst').value = vendor.gstin || '';
        document.getElementById('s_address').value = vendor.address || '';
    }
}

function editAutoFillVendor(val) {
    const vendor = vendorsData.find(v => v.vendor_name === val);
    if (vendor) {
        document.getElementById('edit_s_phone').value = vendor.phone || '';
        document.getElementById('edit_s_gst').value = vendor.gstin || '';
        document.getElementById('edit_s_address').value = vendor.address || '';
    }
}

function submitQuickVendor() {
    const form = document.getElementById('quickAddVendorForm');
    if (!form.checkValidity()) {
        form.reportValidity();
        return;
    }

    const formData = new FormData(form);
    const btn = event.target;
    const originalText = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving...';
    btn.disabled = true;

    fetch('inventory_purchase.php?action=quick_add_vendor', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        if (res.success) {
            const v = res.vendor;
            // 1. Add to vendorsData array
            vendorsData.push(v);
            
            // 2. Add to both Select Dropdowns (Main & Edit)
            const selectors = ['s_name', 'edit_s_name'];
            selectors.forEach(id => {
                const el = document.getElementById(id);
                if (el) {
                    const opt = document.createElement('option');
                    opt.value = v.vendor_name;
                    opt.textContent = v.vendor_name;
                    el.appendChild(opt);
                }
            });

            // 3. Select and Auto-fill in the appropriate context
            // If the Edit Modal is open, we assume they are adding for the edit modal
            const editModal = document.getElementById('editPurchaseModal');
            const isEditOpen = editModal && editModal.classList.contains('show');

            if (isEditOpen) {
                const sel = document.getElementById('edit_s_name');
                if (sel) {
                    sel.value = v.vendor_name;
                    editAutoFillVendor(v.vendor_name);
                }
            } else {
                const sel = document.getElementById('s_name');
                if (sel) {
                    sel.value = v.vendor_name;
                    autoFillVendor(v.vendor_name);
                }
            }

            // 4. Close and reset
            const modalEl = document.getElementById('quickAddVendorModal');
            bootstrap.Modal.getInstance(modalEl).hide();
            form.reset();
            alert('Vendor added and selected successfully!');
        } else {
            alert('Error: ' + res.message);
        }
    })
    .catch(err => {
        console.error(err);
        alert('Failed to save vendor. Check console for details.');
    })
    .finally(() => {
        btn.innerHTML = originalText;
        btn.disabled = false;
    });
}

/* ========== PAYMENT FLOW FUNCTIONS ========== */

function openPaymentModal(purchaseId, grandTotal, amountPaid) {
    document.getElementById('paymentPurchaseId').innerText = purchaseId;
    document.getElementById('record_pay_purchase_id').value = purchaseId;
    
    const gTotal = parseFloat(grandTotal);
    const aPaid = parseFloat(amountPaid);
    const balance = gTotal - aPaid;

    document.getElementById('payModalGrand').innerText = gTotal.toLocaleString('en-IN', {minimumFractionDigits: 2});
    document.getElementById('payModalPaid').innerText = aPaid.toLocaleString('en-IN', {minimumFractionDigits: 2});
    const balEl = document.getElementById('payModalBalance');
    if (balEl) balEl.innerText = balance.toLocaleString('en-IN', {minimumFractionDigits: 2});

    // Hide payment form if already fully paid
    const formContainer = document.getElementById('newPaymentFormContainer');
    if (formContainer) formContainer.style.display = (balance <= 0) ? 'none' : 'block';
    
    if (balance > 0) {
        const payAmtInp = document.getElementById('new_pay_amount');
        if (payAmtInp) {
            payAmtInp.value = balance.toFixed(2);
            payAmtInp.max = balance;
        }
    }

    // Fetch History
    const list = document.getElementById('paymentHistoryList');
    if (list) {
        list.innerHTML = '<tr><td colspan="4" class="text-center"><i class="fas fa-spinner fa-spin"></i> Loading...</td></tr>';
        
        fetch(`inventory_purchase.php?action=get_payment_history&purchase_id=${purchaseId}`)
            .then(res => res.json())
            .then(res => {
                if (res.success) {
                    if (res.data.length === 0) {
                        list.innerHTML = '<tr><td colspan="4" class="text-center text-muted">No installments recorded yet.</td></tr>';
                    } else {
                        list.innerHTML = res.data.map(p => `
                            <tr>
                                <td>${new Date(p.payment_date).toLocaleDateString('en-GB', {day:'2-digit', month:'short', year:'numeric'})}</td>
                                <td><span class="badge bg-light text-dark border">${p.payment_method}</span></td>
                                <td class="text-end fw-bold">₹ ${parseFloat(p.amount).toLocaleString('en-IN', {minimumFractionDigits: 2})}</td>
                                <td class="small text-muted">${p.note || '—'}</td>
                            </tr>
                        `).join('');
                    }
                } else {
                    list.innerHTML = `<tr><td colspan="4" class="text-center text-danger">Error: ${res.message}</td></tr>`;
                }
            });
    }

    const payModalElement = document.getElementById('paymentHistoryModal');
    if (payModalElement) {
        const payModal = new bootstrap.Modal(payModalElement);
        payModal.show();
    }
}

function submitPayment() {
    const form = document.getElementById('recordPaymentForm');
    if (!form || !form.checkValidity()) {
        if (form) form.reportValidity();
        return;
    }

    const formData = new FormData(form);
    const btn = event.target;
    const originalText = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Recording...';
    btn.disabled = true;

    fetch('inventory_purchase.php?action=record_payment', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(res => {
        if (res.success) {
            alert('Payment recorded successfully!');
            location.reload(); 
        } else {
            alert('Error: ' + res.message);
        }
    })
    .catch(err => {
        console.error(err);
        alert('Failed to record payment.');
    })
    .finally(() => {
        btn.innerHTML = originalText;
        btn.disabled = false;
    });
}

/* ========== PURCHASE RETURN FLOW ========== */
function openPurchaseReturnModal() {
    // Reset modal fields
    document.getElementById('prNotes').value = '';
    document.getElementById('prPaymentMethod').value = 'Cash';
    document.getElementById('prItemsTable').querySelector('tbody').innerHTML = '<tr><td colspan="6" class="text-center text-muted">Please select a vendor and bill to see items</td></tr>';
    document.getElementById('prSubtotal').textContent = '0.00';
    document.getElementById('prGstAmount').textContent = '0.00';
    document.getElementById('prGrandTotal').textContent = '0.00';
    
    // Load vendors
    fetch('inventory_purchase.php?action=get_pr_vendors')
    .then(r => r.json())
    .then(res => {
        const sel = document.getElementById('prVendor');
        sel.innerHTML = '<option value="">-- Choose Vendor --</option>';
        if (res.success && res.data) {
            res.data.forEach(v => {
                sel.innerHTML += `<option value="${v.s_name}">${v.s_name}</option>`;
            });
        }
        
        // Show modal
        new bootstrap.Modal(document.getElementById('purchaseReturnModal')).show();
    });
}

function onPRVendorChange(vendorName) {
    const billSel = document.getElementById('prOriginalBill');
    billSel.innerHTML = '<option value="">-- Choose Bill --</option>';
    document.getElementById('prItemsTable').querySelector('tbody').innerHTML = '<tr><td colspan="6" class="text-center text-muted">Please select a vendor and bill to see items</td></tr>';
    document.getElementById('prSubtotal').textContent = '0.00';
    document.getElementById('prGstAmount').textContent = '0.00';
    document.getElementById('prGrandTotal').textContent = '0.00';

    if (!vendorName) return;

    fetch('inventory_purchase.php?action=get_pr_bills&vendor_name=' + encodeURIComponent(vendorName))
    .then(r => r.json())
    .then(res => {
        if (res.success && res.data) {
            res.data.forEach(b => {
                const billNoDisplay = b.bill_no ? b.bill_no : 'ID ' + b.id;
                billSel.innerHTML += `<option value="${b.id}">${billNoDisplay} (${new Date(b.bill_date).toLocaleDateString('en-GB', {day:'2-digit', month:'short', year:'numeric'})}) - ₹${parseFloat(b.grand_total).toFixed(2)}</option>`;
            });
        }
    });
}

let originalBillData = null;

function onPRBillChange(billId) {
    const tbody = document.getElementById('prItemsTable').querySelector('tbody');
    tbody.innerHTML = '<tr><td colspan="6" class="text-center py-3"><div class="spinner-border text-danger spinner-border-sm"></div> Loading items...</td></tr>';
    document.getElementById('prSubtotal').textContent = '0.00';
    document.getElementById('prGstAmount').textContent = '0.00';
    document.getElementById('prGrandTotal').textContent = '0.00';

    if (!billId) {
        tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted">Please select a vendor and bill to see items</td></tr>';
        return;
    }

    fetch('inventory_purchase.php?action=get_pr_bill_data&bill_id=' + billId)
    .then(r => r.json())
    .then(res => {
        tbody.innerHTML = '';
        if (res.success && res.data) {
            originalBillData = res.data;
            
            const items = JSON.parse(res.data.items_json || '[]');
            if (items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted">No items in this bill</td></tr>';
                return;
            }
            
            items.forEach(item => {
                const name = item.name.trim();
                const qty = parseFloat(item.qty || 0);
                const price = parseFloat(item.price || 0);
                const unit = (item.unit || 'PCS').trim();
                const desc = (item.description || '').trim();
                const gstRate = parseFloat(item.gst_rate || 0);

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td><strong class="item-name">${name}</strong></td>
                    <td><span class="item-desc">${desc}</span></td>
                    <td><span class="item-unit">${unit}</span></td>
                    <td>
                        <input type="number" class="form-control form-control-sm pr-qty-input" value="0" min="0" max="${qty}" step="any" oninput="calculatePRTotals()" data-gst-rate="${gstRate}">
                        <small class="text-muted">Max: ${qty} ${unit}</small>
                    </td>
                    <td>
                        <input type="number" class="form-control form-control-sm pr-price-input" value="${price}" readonly>
                    </td>
                    <td class="text-end fw-bold">₹ <span class="pr-row-total">0.00</span></td>
                `;
                tbody.appendChild(tr);
            });
            calculatePRTotals();
        } else {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-danger">Failed to load bill items</td></tr>';
        }
    });
}

function calculatePRTotals() {
    let subtotal = 0;
    let totalGST = 0;
    const rows = document.getElementById('prItemsTable').querySelectorAll('tbody tr');
    const isWithGST = originalBillData && originalBillData.gst_type === 'with';
    
    rows.forEach(row => {
        const qtyInput = row.querySelector('.pr-qty-input');
        if (!qtyInput) return;
        const qty = parseFloat(qtyInput.value || 0);
        const price = parseFloat(row.querySelector('.pr-price-input').value || 0);
        const gstRate = parseFloat(qtyInput.getAttribute('data-gst-rate') || 0);
        
        const rowSubtotal = qty * price;
        row.querySelector('.pr-row-total').textContent = rowSubtotal.toFixed(2);
        
        subtotal += rowSubtotal;
        if (isWithGST) {
            totalGST += (rowSubtotal * gstRate / 100);
        }
    });

    const grandTotal = subtotal + totalGST;

    document.getElementById('prSubtotal').textContent = subtotal.toFixed(2);
    document.getElementById('prGstAmount').textContent = totalGST.toFixed(2);
    document.getElementById('prGrandTotal').textContent = grandTotal.toFixed(2);
    
    let reprTaxRate = 18;
    let activeGstRates = [];
    rows.forEach(row => {
        const qtyInput = row.querySelector('.pr-qty-input');
        if (qtyInput && parseFloat(qtyInput.value) > 0) {
            activeGstRates.push(parseFloat(qtyInput.getAttribute('data-gst-rate') || 0));
        }
    });
    if (activeGstRates.length > 0) {
        reprTaxRate = activeGstRates[0];
    }
    document.getElementById('prTaxRateVal').textContent = reprTaxRate;
}

function submitPurchaseReturn() {
    const vendor = document.getElementById('prVendor').value;
    const billId = document.getElementById('prOriginalBill').value;
    const prDate = document.getElementById('prDate').value;
    const notes = document.getElementById('prNotes').value.trim();
    const payMethod = document.getElementById('prPaymentMethod').value;
    
    if (!vendor) return alert("Please select a vendor!");
    if (!billId) return alert("Please select the original purchase bill!");
    if (!notes) return alert("Please specify return notes/reason!");

    let item_names = [], quantities = [], units = [], prices = [], totals = [], descriptions = [];
    const rows = document.getElementById('prItemsTable').querySelectorAll('tbody tr');
    let hasReturnedItems = false;
    let qtyError = false;

    rows.forEach(row => {
        const qtyInput = row.querySelector('.pr-qty-input');
        if (!qtyInput) return;
        const qty = parseFloat(qtyInput.value || 0);
        const maxQty = parseFloat(qtyInput.max || 0);
        const price = parseFloat(row.querySelector('.pr-price-input').value || 0);
        
        if (qty > maxQty) {
            qtyError = true;
            return;
        }

        if (qty > 0) {
            hasReturnedItems = true;
            item_names.push(row.querySelector('.item-name').textContent.trim());
            quantities.push(qty);
            units.push(row.querySelector('.item-unit').textContent.trim());
            prices.push(price);
            totals.push((qty * price).toFixed(2));
            descriptions.push(row.querySelector('.item-desc').textContent.trim());
        }
    });

    if (qtyError) return alert("Return quantity cannot exceed original bill quantity!");
    if (!hasReturnedItems) return alert("Please return at least one item with a quantity greater than 0!");

    const sub = document.getElementById('prSubtotal').textContent;
    const gst = document.getElementById('prGstAmount').textContent;
    const grand = document.getElementById('prGrandTotal').textContent;
    const taxRate = document.getElementById('prTaxRateVal').textContent;

    const formData = new URLSearchParams();
    formData.append('vendor_name', vendor);
    formData.append('original_invoice_id', billId);
    formData.append('date', prDate);
    formData.append('tax_rate', taxRate);
    formData.append('notes', notes);
    formData.append('payment_method', payMethod);
    formData.append('subtotal', sub);
    formData.append('GST_amount', gst);
    formData.append('grand_total', grand);
    formData.append('item_names', item_names.join(','));
    formData.append('quantities', quantities.join(','));
    formData.append('units', units.join(','));
    formData.append('prices', prices.join(','));
    formData.append('totals', totals.join(','));
    formData.append('descriptions', descriptions.join(','));

    const btn = event.target;
    const originalText = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Processing...';
    btn.disabled = true;

    fetch('inventory_purchase.php?action=create_purchase_return', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: formData.toString()
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            alert("Purchase Return recorded successfully!");
            window.location.reload();
        } else {
            alert("Error: " + res.message);
        }
    })
    .catch(err => {
        console.error(err);
        alert("Failed to record return: " + err.message);
    })
    .finally(() => {
        btn.innerHTML = originalText;
        btn.disabled = false;
    });
}
</script>

<!-- Quick Add Vendor Modal -->
<div class="modal fade" id="quickAddVendorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-truck-field me-2"></i>Quick Add New Vendor</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="quickAddVendorForm">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">Vendor Name <span class="text-danger">*</span></label>
                        <input type="text" name="vendor_name" class="form-control" required placeholder="e.g. Havells India Ltd.">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">GSTIN</label>
                        <input type="text" name="gstin" class="form-control" placeholder="15-digit GST Number">
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold small">Phone</label>
                            <input type="text" name="phone" class="form-control">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold small">Email</label>
                            <input type="email" name="email" class="form-control">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">Address</label>
                        <textarea name="address" class="form-control" rows="2"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" onclick="submitQuickVendor()">Save & Select</button>
            </div>
        </div>
    </div>
</div>
<!-- Payment History Modal -->
<div class="modal fade" id="paymentHistoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title"><i class="fas fa-wallet me-2"></i>Payment History - Purchase #<span id="paymentPurchaseId"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row mb-4">
                    <div class="col-md-4">
                        <div class="p-2 border rounded bg-light text-center">
                            <small class="text-muted d-block">Grand Total</small>
                            <span class="h5 fw-bold text-dark">₹ <span id="payModalGrand">0.00</span></span>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="p-2 border rounded bg-light text-center">
                            <small class="text-muted d-block">Total Paid</small>
                            <span class="h5 fw-bold text-success">₹ <span id="payModalPaid">0.00</span></span>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="p-2 border rounded bg-light text-center">
                            <small class="text-muted d-block">Remaining Balance</small>
                            <span class="h5 fw-bold text-danger">₹ <span id="payModalBalance">0.00</span></span>
                        </div>
                    </div>
                </div>

                <div class="section-title small"><i class="fas fa-list me-2"></i>Recent Installments</div>
                <div class="table-responsive mb-4">
                    <table class="table table-sm table-bordered">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th>Method</th>
                                <th class="text-end">Amount Paid</th>
                                <th>Note</th>
                            </tr>
                        </thead>
                        <tbody id="paymentHistoryList">
                            <!-- JS populated -->
                        </tbody>
                    </table>
                </div>

                <div id="newPaymentFormContainer">
                    <div class="section-title small"><i class="fas fa-plus-circle me-2"></i>Record New Payment</div>
                    <form id="recordPaymentForm">
                        <input type="hidden" name="purchase_id" id="record_pay_purchase_id">
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label class="small fw-bold">Date</label>
                                <input type="date" name="payment_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="small fw-bold">Amount</label>
                                <input type="number" step="0.01" name="payment_amount" id="new_pay_amount" class="form-control form-control-sm" required>
                            </div>
                            <div class="col-md-4">
                                <label class="small fw-bold">Method</label>
                                <select name="payment_method" class="form-select form-select-sm">
                                    <option value="Cash">Cash</option>
                                    <option value="UPI">UPI / Digital</option>
                                    <option value="Card">Card</option>
                                    <option value="Bank Transfer">Bank Transfer</option>
                                </select>
                            </div>
                            <div class="col-12 mt-2">
                                <label class="small fw-bold">Note</label>
                                <input type="text" name="payment_note" class="form-control form-control-sm" placeholder="Ref no, cheque no, etc.">
                            </div>
                        </div>
                        <button type="button" class="btn btn-success btn-sm w-100 mt-3" onclick="submitPayment()">
                            <i class="fas fa-check-circle me-1"></i> Confirm Payment
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================
     MODAL: Record Purchase Return (Debit Note)
========================== -->
<div class="modal fade" id="purchaseReturnModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title" id="prModalTitle"><i class="fas fa-undo"></i> Record Purchase Return (Debit Note)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light">
                <!-- Info Section -->
                <div class="card p-3 mb-4 shadow-sm border-0">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Select Vendor *</label>
                            <select id="prVendor" class="form-select" required onchange="onPRVendorChange(this.value)">
                                <option value="">-- Choose Vendor --</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Select Original Bill *</label>
                            <select id="prOriginalBill" class="form-select" required onchange="onPRBillChange(this.value)">
                                <option value="">-- Choose Bill --</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Return Date *</label>
                            <input type="date" id="prDate" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                    </div>
                </div>

                <!-- Items Section -->
                <div class="card p-3 mb-4 shadow-sm border-0">
                    <h6 class="fw-bold mb-3">Returned Items</h6>
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle" id="prItemsTable">
                            <thead class="table-light">
                                <tr>
                                    <th width="30%">Item Name</th>
                                    <th width="20%">Description</th>
                                    <th width="10%">Unit</th>
                                    <th width="15%">Return Qty</th>
                                    <th width="15%">Price (₹)</th>
                                    <th width="10%">Total (₹)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td colspan="6" class="text-center text-muted">Please select a vendor and bill to see items</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Totals Section -->
                <div class="card p-4 shadow-sm border-0 bg-white">
                    <div class="row">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Return Notes / Reason *</label>
                            <textarea id="prNotes" class="form-control" rows="4" placeholder="Enter reason for return (e.g. damaged goods, incorrect specification)"></textarea>
                            
                            <label class="form-label fw-bold mt-3">Refund Payment Method</label>
                            <select id="prPaymentMethod" class="form-select">
                                <option value="Cash">Cash</option>
                                <option value="Digital payment">Digital payment</option>
                                <option value="Payment gateway">Payment gateway</option>
                                <option value="BNPL">BNPL (Reduce outstanding balance / credit)</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex flex-column justify-content-between text-end">
                            <div class="pe-3">
                                <div class="d-flex justify-content-between mb-2">
                                    <span class="text-muted fw-bold">Subtotal:</span>
                                    <span class="fw-bold">₹ <span id="prSubtotal">0.00</span></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2 text-secondary">
                                    <span>GST (<span id="prTaxRateVal">0</span>%):</span>
                                    <span>₹ <span id="prGstAmount">0.00</span></span>
                                </div>
                                <hr>
                                <div class="d-flex justify-content-between mb-3 align-items-center">
                                    <span class="h4 text-danger mb-0 fw-bold">Refund/Grand Total:</span>
                                    <span class="h3 text-danger mb-0 fw-bold">₹ <span id="prGrandTotal">0.00</span></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger px-4" onclick="submitPurchaseReturn()"><i class="fas fa-check"></i> Process Return</button>
            </div>
        </div>
    </div>
</div>

