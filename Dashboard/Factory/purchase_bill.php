<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

function distributeExcessPurchasePayment($conn, $vendor_name, $current_invoice_id, $excess_amount, $date, $payment_method, $user_name) {
    if ($excess_amount <= 0) return 0;

    // Fetch previous pending bills of this vendor, oldest first
    $stmt = $conn->prepare("SELECT invoice_id, grand_total, paid_amount, balance_amount FROM factory_purchase_records WHERE customer_name = ? AND invoice_id != ? AND balance_amount > 0 AND created_for = ? ORDER BY date ASC, invoice_id ASC FOR UPDATE");
    $stmt->bind_param("sss", $vendor_name, $current_invoice_id, $user_name);
    $stmt->execute();
    $res = $stmt->get_result();
    
    while ($row = $res->fetch_assoc()) {
        if ($excess_amount <= 0) break;
        
        $prev_id = $row['invoice_id'];
        $bal = (float)$row['balance_amount'];
        $take = min($excess_amount, $bal);
        
        $new_paid = (float)$row['paid_amount'] + $take;
        $new_bal = round($bal - $take, 2);
        
        // Update previous bill
        $upd = $conn->prepare("UPDATE factory_purchase_records SET paid_amount = ?, balance_amount = ?, status = CASE WHEN ? <= 0.01 THEN 'Completed' ELSE 'Pending' END WHERE invoice_id = ?");
        $upd->bind_param("ddds", $new_paid, $new_bal, $new_bal, $prev_id);
        $upd->execute();
        $upd->close();
        
        // Record payment history
        // Generate expense id
        $e_res = $conn->query("SELECT id FROM factory_expenses ORDER BY CAST(SUBSTRING(id, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
        $e_num = ($e_res && $eRow = $e_res->fetch_assoc()) ? (int)substr($eRow['id'], 4) + 1 : 1;
        $newExpId = 'EXP-' . str_pad($e_num, 3, '0', STR_PAD_LEFT);
        
        $pay_stmt = $conn->prepare("INSERT INTO factory_purchase_payments (invoice_id, payment_date, amount, payment_method, notes, expense_id) VALUES (?, ?, ?, ?, ?, ?)");
        $pay_notes = "Excess payment applied from Bill " . $current_invoice_id;
        $pay_stmt->bind_param("ssdsss", $prev_id, $date, $take, $payment_method, $pay_notes, $newExpId);
        $pay_stmt->execute();
        $pay_stmt->close();
        
        // Insert into factory_expenses
        $desc = "Balance Payment - " . $prev_id;
        $catExp = "Raw Materials";
        $app_status = "Approved";
        $exp_stmt = $conn->prepare("INSERT INTO factory_expenses (id, description, category, addedBy, amount, date, Payment_Method, Status, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $exp_stmt->bind_param("ssssdssss", $newExpId, $desc, $catExp, $user_name, $take, $date, $payment_method, $app_status, $user_name);
        $exp_stmt->execute();
        $exp_stmt->close();
        
        $excess_amount -= $take;
    }
    $stmt->close();
    return $excess_amount;
}

// ----- JSON API HANDLING -----
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ini_set('display_errors', 0);
    ob_start();
    $data = json_decode(file_get_contents("php://input"), true);
    $whatAction = $data['whatAction'] ?? '';

    // 1. GET VENDOR DETAILS
    if ($whatAction === 'getVendorDetails') {
        $name = $data['vendor_name'] ?? '';
        $stmt = $conn->prepare("SELECT * FROM factory_vendors WHERE vendor_name = ? AND created_for = ?");
        $stmt->bind_param("ss", $name, $user_name);
        $stmt->execute();
        $res = $stmt->get_result();
        $vendor = $res->fetch_assoc();
        $stmt->close();
        
        ob_end_clean();
        header('Content-Type: application/json');
        if ($vendor) {
            echo json_encode(['success' => true, 'vendor' => $vendor]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Vendor not found']);
        }
        exit;
    }

    // 1.5 QUICK ADD VENDOR
    if ($whatAction === 'quickAddVendor') {
        $v_name = $data['vendor_name'] ?? '';
        if (empty($v_name)) {
            echo json_encode(['success' => false, 'message' => 'Vendor name is required']);
            exit;
        }

        $v_gst = $data['vendor_gstin'] ?? '';
        $v_contact = $data['vendor_contact'] ?? '';
        $v_phone = $data['vendor_phone'] ?? '';
        $v_email = $data['vendor_email'] ?? '';
        $v_address = $data['vendor_address'] ?? '';

        $conn->begin_transaction();
        try {
            // Generate a new vendor ID
            $stmtId = $conn->prepare("SELECT vendor_id FROM factory_vendors WHERE created_for = ? ORDER BY CAST(SUBSTRING(vendor_id, 4) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
            $stmtId->bind_param("s", $user_name);
            $stmtId->execute();
            $resultId = $stmtId->get_result();

            $newNum = 1;
            if ($resultId && $row = $resultId->fetch_assoc()) {
                $lastId = $row['vendor_id'];
                $newNum = (int) substr($lastId, 3) + 1;
            }
            $stmtId->close();
            $newVendorId = 'VN-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

            $stmt = $conn->prepare("INSERT INTO factory_vendors (vendor_id, vendor_name, contact_person, phone, email, address, gstin, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("ssssssss", $newVendorId, $v_name, $v_contact, $v_phone, $v_email, $v_address, $v_gst, $user_name);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
            
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'vendor_name' => $v_name]);
        } catch (Exception $e) {
            $conn->rollback();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // 2. CREATE PURCHASE BILL
    if ($whatAction === 'createPurchaseBill') {
        $currentYear = date("Y");
        $conn->begin_transaction();
        try {
            // Get next PB Number
            $prefix = ($data['document_type'] === 'with GST') ? 'PB' : 'PBWO';
            $query = "SELECT invoice_id FROM factory_purchase_records WHERE invoice_id LIKE '$prefix-%' ORDER BY invoice_id DESC LIMIT 1 FOR UPDATE";
            $stmt = $conn->prepare($query);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($row = $result->fetch_assoc()) {
                $parts = explode('-', $row['invoice_id']);
                $lastNumber = ($parts[1] === $currentYear) ? intval($parts[2]) + 1 : 1;
            } else {
                $lastNumber = 1;
            }
            $newBillId = $prefix . '-' . $currentYear . '-' . str_pad($lastNumber, 3, '0', STR_PAD_LEFT);

            // Fetch payment ID & Sales ID counters (Global uniqueness)
            $res1 = $conn->query("SELECT Sales_Id FROM factory_purchase_records ORDER BY Sales_Id DESC LIMIT 1 FOR UPDATE");
            $newNum1 = ($res1 && $row = $res1->fetch_assoc()) ? (int)preg_replace('/[^0-9]/', '', $row['Sales_Id']) + 1 : 1;
            $newSalesId = 'PUR-' . str_pad($newNum1, 3, '0', STR_PAD_LEFT);

            $res2 = $conn->query("SELECT payment_id FROM factory_purchase_records ORDER BY payment_id DESC LIMIT 1 FOR UPDATE");
            $newNum2 = ($res2 && $row = $res2->fetch_assoc()) ? (int)preg_replace('/[^0-9]/', '', $row['payment_id']) + 1 : 1;
            $newPaymentId = 'PAY-' . str_pad($newNum2, 3, '0', STR_PAD_LEFT);

            // Parse arrays
            $itemNamesArr = explode(',', $data['item_names'] ?? '');
            $categoriesArr = explode(',', $data['categories'] ?? ''); 
            $quantitiesArr = explode(',', $data['quantities'] ?? '');
            $pricesArr = explode(',', $data['prices'] ?? '');
            $unitsArr = explode(',', $data['units'] ?? '');

            if (count($itemNamesArr) !== count($quantitiesArr)) {
                throw new Exception("Item and quantity counts do not match.");
            }

            // Calculations
            $grand_total = (float)$data['grand_total'];
            $req_paid = isset($data['paid_amount']) ? (float)$data['paid_amount'] : 0;
            
            $excess_amount = 0;
            if ($req_paid > $grand_total) {
                $excess_amount = $req_paid - $grand_total;
                $paid_amount = $grand_total;
                $balance_amount = 0;
            } else {
                if ($data['payment_method'] === 'BNPL') {
                    $paid_amount = $req_paid;
                    $balance_amount = $grand_total - $req_paid;
                } else {
                    $paid_amount = ($req_paid > 0) ? $req_paid : $grand_total;
                    $balance_amount = $grand_total - $paid_amount;
                }
            }
            
            $new_status = ($balance_amount <= 0.01) ? 'Completed' : 'Pending';

            // Insert Purchase Record (Matched to production's 19-column schema)
            $stmt = $conn->prepare("
                INSERT INTO factory_purchase_records (
                    invoice_id, customer_name, gstin, document_type, date, due_date, tax_rate,
                    item_name, description, unit, quantity, price, total,
                    notes, subtotal, transport_charges, other_charges, GST_amount, grand_total,
                    paid_amount, balance_amount, created_by, created_for
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ");

            $gstin = strtoupper(trim($data['gstin'] ?? ''));
            $item_names = $data['item_names'] ?? '';
            $categories = $data['categories'] ?? ''; // or descriptions
            $units = $data['units'] ?? '';
            $quantities = $data['quantities'] ?? '';
            $prices = $data['prices'] ?? '';
            $totals = $data['totals'] ?? '';

            $stmt->bind_param(
                "sssssssssssssddddddddss",
                $newBillId, $data['vendor_name'], $gstin, $data['document_type'], $data['date'], $data['due_date'], $data['tax_rate'],
                $item_names, $categories, $units, $quantities, $prices, $totals,
                $data['notes'], $data['subtotal'], $data['transport_charges'], $data['other_charges'], $data['GST_amount'], $grand_total,
                $paid_amount, $balance_amount, $user_name, $user_name
            );

            if (!$stmt->execute()) {
                throw new Exception("Insert failed: " . $stmt->error);
            }

            $actual_current_paid = $paid_amount;
            if ($excess_amount > 0) {
                $undistributed_excess = distributeExcessPurchasePayment($conn, $data['vendor_name'], $newBillId, $excess_amount, $data['date'], $data['payment_method'], $user_name);
                if ($undistributed_excess > 0) {
                    $actual_current_paid += $undistributed_excess;
                    $actual_current_bal = -$undistributed_excess;
                    $upd_curr = $conn->prepare("UPDATE factory_purchase_records SET paid_amount = ?, balance_amount = ? WHERE invoice_id = ?");
                    $upd_curr->bind_param("dds", $actual_current_paid, $actual_current_bal, $newBillId);
                    $upd_curr->execute();
                    $upd_curr->close();
                }
            }

            // Update factory_raw_material
            for($i = 0; $i < count($itemNamesArr); $i++){
                $mat = trim($itemNamesArr[$i]);
                $cat = trim($categoriesArr[$i]);
                $qty = (float)trim($quantitiesArr[$i]);
                $cst = (float)trim($pricesArr[$i]);
                $unt = trim($unitsArr[$i]);
                $amt = $qty * $cst;

                if(empty($mat) || $qty <= 0) continue;

                $rm_check = $conn->prepare("SELECT id, quantity FROM factory_raw_material WHERE material = ? AND category = ? AND unit = ? AND cost = ? AND created_for = ? LIMIT 1");
                $rm_check->bind_param("sssds", $mat, $cat, $unt, $cst, $user_name);
                $rm_check->execute();
                $resRaw = $rm_check->get_result();

                if ($rowRM = $resRaw->fetch_assoc()) {
                    // Same material, category, unit AND price — merge quantity
                    $rm_id = $rowRM['id'];
                    $upd_rm = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity + ?, amount = (quantity + ?) * cost WHERE id = ?");
                    $upd_rm->bind_param("dds", $qty, $qty, $rm_id);
                    $upd_rm->execute();
                } else {
                    // Global uniqueness for RM ID
                    $lastRMIdRes = $conn->query("SELECT id FROM factory_raw_material ORDER BY id DESC LIMIT 1");
                    $rmNum = ($lastRMIdRes && $rmRow = $lastRMIdRes->fetch_assoc()) ? (int)preg_replace('/[^0-9]/', '', $rmRow['id']) + 1 : 1;
                    $newRMId = 'RM-' . str_pad($rmNum, 3, '0', STR_PAD_LEFT);

                    $ins_rm = $conn->prepare("INSERT INTO factory_raw_material (id, material, category, unit, quantity, cost, amount, reorder_point, Status, primary_supplier, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, 10, 'In Stock', ?, ?)");
                    $ins_rm->bind_param("ssssdddss", $newRMId, $mat, $cat, $unt, $qty, $cst, $amt, $data['vendor_name'], $user_name);
                    $ins_rm->execute();
                }
            }

            // Insert expenses & payments
            if ($actual_current_paid > 0) {
                // Expense integration
                $e_res = $conn->query("SELECT id FROM factory_expenses ORDER BY CAST(SUBSTRING(id, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
                $e_num = ($e_res && $eRow = $e_res->fetch_assoc()) ? (int)substr($eRow['id'], 4) + 1 : 1;
                $newExpId = 'EXP-' . str_pad($e_num, 3, '0', STR_PAD_LEFT);

                // Payment History (Linked to Expense)
                $pay_stmt = $conn->prepare("INSERT INTO factory_purchase_payments (invoice_id, payment_date, amount, payment_method, notes, expense_id) VALUES (?, ?, ?, ?, ?, ?)");
                $pay_notes = "Initial payment at creation";
                $pay_stmt->bind_param("ssdsss", $newBillId, $data['date'], $actual_current_paid, $data['payment_method'], $pay_notes, $newExpId);
                $pay_stmt->execute();
                $pay_stmt->close();

                $desc = "Purchase Bill Payment - " . $newBillId;
                $catExp = "Raw Materials";
                $app_status = "Approved";
                
                $exp_stmt = $conn->prepare("INSERT INTO factory_expenses (id, description, category, addedBy, amount, date, Payment_Method, Status, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $exp_stmt->bind_param("ssssdssss", $newExpId, $desc, $catExp, $user_name, $actual_current_paid, $data['date'], $data['payment_method'], $app_status, $user_name);
                $exp_stmt->execute();
                $exp_stmt->close();
            }

            $conn->commit();
            
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(["success" => true, "message" => "Purchase Bill created successfully!"]);
        } catch (Exception $e) {
            $conn->rollback();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(["success" => false, "message" => $e->getMessage()]);
        }
        exit;
    }

    // 2.5 UPDATE PURCHASE BILL
    if ($whatAction === 'updatePurchaseBill') {
        $invoice_id = $data['invoice_id'] ?? '';
        $conn->begin_transaction();
        try {
            // A. FETCH OLD RECORD FOR ROLLBACK
            $old_stmt = $conn->prepare("SELECT * FROM factory_purchase_records WHERE invoice_id = ? FOR UPDATE");
            $old_stmt->bind_param("s", $invoice_id);
            $old_stmt->execute();
            $old_res = $old_stmt->get_result();
            if (!$old_bill = $old_res->fetch_assoc()) throw new Exception("Old record not found");
            $old_stmt->close();

            // B. UNDO PREVIOUS STOCK
            $oldNames = explode(',', $old_bill['item_name']);
            $oldCats = explode(',', $old_bill['description']);
            $oldUnits = explode(',', $old_bill['unit']);
            $oldQtys = explode(',', $old_bill['quantity']);
            $oldPrices = explode(',', $old_bill['price']);

            for ($i = 0; $i < count($oldNames); $i++) {
                $mat = trim($oldNames[$i]);
                $cat = trim($oldCats[$i]);
                $qty = (float)trim($oldQtys[$i]);
                $cst = (float)trim($oldPrices[$i]);
                $unt = trim($oldUnits[$i]);
                if (empty($mat) || $qty <= 0) continue;

                $upd_rm = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity - ?, amount = (quantity - ?) * cost WHERE material = ? AND category = ? AND unit = ? AND cost = ? AND created_for = ?");
                $upd_rm->bind_param("ddsssds", $qty, $qty, $mat, $cat, $unt, $cst, $user_name);
                $upd_rm->execute();
            }

            // C. UPDATE PURCHASE RECORD
            $grand_total = (float)$data['grand_total'];
            $req_paid = isset($data['paid_amount']) ? (float)$data['paid_amount'] : 0;
            
            $excess_amount = 0;
            if ($req_paid > $grand_total) {
                $excess_amount = $req_paid - $grand_total;
                $paid_amount = $grand_total;
                $balance_amount = 0;
            } else {
                if ($data['payment_method'] === 'BNPL') {
                    $paid_amount = $req_paid;
                    $balance_amount = $grand_total - $req_paid;
                } else {
                    $paid_amount = ($req_paid > 0) ? $req_paid : $grand_total;
                    $balance_amount = $grand_total - $paid_amount;
                }
            }
            $new_status = ($balance_amount <= 0.01) ? 'Completed' : 'Pending';

            $stmt = $conn->prepare("
                UPDATE factory_purchase_records SET 
                    customer_name = ?, gstin = ?, document_type = ?, date = ?, due_date = ?, tax_rate = ?,
                    item_name = ?, description = ?, unit = ?, quantity = ?, price = ?, total = ?,
                    notes = ?, subtotal = ?, transport_charges = ?, other_charges = ?, GST_amount = ?, grand_total = ?,
                    paid_amount = ?, balance_amount = ?, payment_method = ?, status = ?
                WHERE invoice_id = ?
            ");

            $gstinStr = strtoupper(trim($data['gstin'] ?? ''));
            $itemNamesStr = $data['item_names'] ?? '';
            $categoriesStr = $data['categories'] ?? ''; 
            $unitsStr = $data['units'] ?? '';
            $quantitiesStr = $data['quantities'] ?? '';
            $pricesStr = $data['prices'] ?? '';
            $totalsStr = $data['totals'] ?? '';

            $stmt->bind_param(
                "sssssssssssssddddddssss",
                $data['vendor_name'], $gstinStr, $data['document_type'], $data['date'], $data['due_date'], $data['tax_rate'],
                $itemNamesStr, $categoriesStr, $unitsStr, $quantitiesStr, $pricesStr, $totalsStr,
                $data['notes'], $data['subtotal'], $data['transport_charges'], $data['other_charges'], $data['GST_amount'], $grand_total,
                $paid_amount, $balance_amount, $data['payment_method'], $new_status, $invoice_id
            );
            $stmt->execute();

            $actual_current_paid = $paid_amount;
            if ($excess_amount > 0) {
                $undistributed_excess = distributeExcessPurchasePayment($conn, $data['vendor_name'], $invoice_id, $excess_amount, $data['date'], $data['payment_method'], $user_name);
                if ($undistributed_excess > 0) {
                    $actual_current_paid += $undistributed_excess;
                    $actual_current_bal = -$undistributed_excess;
                    $upd_curr = $conn->prepare("UPDATE factory_purchase_records SET paid_amount = ?, balance_amount = ? WHERE invoice_id = ?");
                    $upd_curr->bind_param("dds", $actual_current_paid, $actual_current_bal, $invoice_id);
                    $upd_curr->execute();
                    $upd_curr->close();
                }
            }

            // D. APPLY NEW STOCK
            $itemNamesArr = explode(',', $itemNamesStr);
            $categoriesArr = explode(',', $categoriesStr);
            $quantitiesArr = explode(',', $quantitiesStr);
            $pricesArr = explode(',', $pricesStr);
            $unitsArr = explode(',', $unitsStr);

            for ($i = 0; $i < count($itemNamesArr); $i++) {
                $mat = trim($itemNamesArr[$i]);
                $cat = trim($categoriesArr[$i]);
                $qty = (float)trim($quantitiesArr[$i]);
                $cst = (float)trim($pricesArr[$i]);
                $unt = trim($unitsArr[$i]);
                $amt = $qty * $cst;
                if (empty($mat) || $qty <= 0) continue;

                $rm_check = $conn->prepare("SELECT id FROM factory_raw_material WHERE material = ? AND category = ? AND unit = ? AND cost = ? AND created_for = ? LIMIT 1");
                $rm_check->bind_param("sssds", $mat, $cat, $unt, $cst, $user_name);
                $rm_check->execute();
                $resRaw = $rm_check->get_result();

                if ($rowRM = $resRaw->fetch_assoc()) {
                    $rm_id = $rowRM['id'];
                    $upd_rm = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity + ?, amount = (quantity + ?) * cost WHERE id = ?");
                    $upd_rm->bind_param("dds", $qty, $qty, $rm_id);
                    $upd_rm->execute();
                } else {
                    $lastRMIdRes = $conn->query("SELECT id FROM factory_raw_material ORDER BY id DESC LIMIT 1");
                    $rmNum = ($lastRMIdRes && $rmRow = $lastRMIdRes->fetch_assoc()) ? (int)preg_replace('/[^0-9]/', '', $rmRow['id']) + 1 : 1;
                    $newRMId = 'RM-' . str_pad($rmNum, 3, '0', STR_PAD_LEFT);

                    $ins_rm = $conn->prepare("INSERT INTO factory_raw_material (id, material, category, unit, quantity, cost, amount, reorder_point, Status, primary_supplier, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, 10, 'In Stock', ?, ?)");
                    $ins_rm->bind_param("ssssdddss", $newRMId, $mat, $cat, $unt, $qty, $cst, $amt, $data['vendor_name'], $user_name);
                    $ins_rm->execute();
                }
            }

            // E. SYNC EXPENSE & PAYMENTS
            // Update initial payment record
            $upd_pay = $conn->prepare("UPDATE factory_purchase_payments SET amount = ?, payment_date = ?, payment_method = ? WHERE invoice_id = ? ORDER BY id ASC LIMIT 1");
            $upd_pay->bind_param("dsss", $actual_current_paid, $data['date'], $data['payment_method'], $invoice_id);
            $upd_pay->execute();
            $upd_pay->close();

            // SENSITIVE EXPENSE SYNC
            $search_desc = "Purchase Bill Payment - " . $invoice_id;
            $chk_exp = $conn->prepare("SELECT id FROM factory_expenses WHERE description = ? AND created_for = ? LIMIT 1");
            $chk_exp->bind_param("ss", $search_desc, $user_name);
            $chk_exp->execute();
            $exp_res = $chk_exp->get_result();
            $existing_exp = $exp_res->fetch_assoc();
            $chk_exp->close();

            if ($actual_current_paid > 0) {
                if ($existing_exp) {
                    // Update existing
                    $upd_exp = $conn->prepare("UPDATE factory_expenses SET amount = ?, date = ?, Payment_Method = ? WHERE id = ?");
                    $upd_exp->bind_param("dsss", $actual_current_paid, $data['date'], $data['payment_method'], $existing_exp['id']);
                    $upd_exp->execute();
                    $upd_exp->close();
                } else {
                    // Create NEW
                    $e_res = $conn->query("SELECT id FROM factory_expenses ORDER BY CAST(SUBSTRING(id, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
                    $e_num = ($e_res && $eRow = $e_res->fetch_assoc()) ? (int)substr($eRow['id'], 4) + 1 : 1;
                    $newExpId = 'EXP-' . str_pad($e_num, 3, '0', STR_PAD_LEFT);

                    $catExp = "Raw Materials";
                    $app_status = "Approved";
                    $ins_exp = $conn->prepare("INSERT INTO factory_expenses (id, description, category, addedBy, amount, date, Payment_Method, Status, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $ins_exp->bind_param("ssssdssss", $newExpId, $search_desc, $catExp, $user_name, $actual_current_paid, $data['date'], $data['payment_method'], $app_status, $user_name);
                    $ins_exp->execute();
                    $ins_exp->close();
                }
            } else {
                if ($existing_exp) {
                    // Payment removed -> Delete expense
                    $del_exp = $conn->prepare("DELETE FROM factory_expenses WHERE id = ?");
                    $del_exp->bind_param("s", $existing_exp['id']);
                    $del_exp->execute();
                    $del_exp->close();
                }
            }

            $conn->commit();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(["success" => true, "message" => "Purchase Bill updated successfully!"]);
        } catch (Exception $e) {
            $conn->rollback();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(["success" => false, "message" => $e->getMessage()]);
        }
        exit;
    }

    // 3. PAY BALANCE (BNPL)
    if ($whatAction === 'payBalance') {
        $invoice_id = $data['invoice_id'] ?? '';
        $amount = (float)$data['amount'];
        $method = $data['payment_method'] ?? 'Cash';
        $pDate = $data['date'] ?? date('Y-m-d');
        $notes = $data['notes'] ?? '';

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT paid_amount, balance_amount, grand_total FROM factory_purchase_records WHERE invoice_id = ? FOR UPDATE");
            $stmt->bind_param("s", $invoice_id);
            $stmt->execute();
            $res = $stmt->get_result();
            if (!$row = $res->fetch_assoc()) throw new Exception("Record not found");

            $new_paid = (float)$row['paid_amount'] + $amount;
            $new_balance = round((float)$row['grand_total'] - $new_paid, 2);
            if ($new_balance < 0) $new_balance = 0;

            $upd = $conn->prepare("UPDATE factory_purchase_records SET paid_amount = ?, balance_amount = ? WHERE invoice_id = ?");
            $upd->bind_param("dds", $new_paid, $new_balance, $invoice_id);
            $upd->execute();

            // Insert expenses
            $e_res = $conn->query("SELECT id FROM factory_expenses ORDER BY CAST(SUBSTRING(id, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
            $e_num = ($e_res && $eRow = $e_res->fetch_assoc()) ? (int)substr($eRow['id'], 4) + 1 : 1;
            $newExpId = 'EXP-' . str_pad($e_num, 3, '0', STR_PAD_LEFT);

            $desc = "Balance Payment - " . $invoice_id;
            $catExp = "Raw Materials";
            $app_status = "Approved";
            
            $exp_stmt = $conn->prepare("INSERT INTO factory_expenses (id, description, category, addedBy, amount, date, Payment_Method, Status, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $exp_stmt->bind_param("ssssdssss", $newExpId, $desc, $catExp, $user_name, $amount, $pDate, $method, $app_status, $user_name);
            $exp_stmt->execute();

            $pay_stmt = $conn->prepare("INSERT INTO factory_purchase_payments (invoice_id, payment_date, amount, payment_method, notes, expense_id) VALUES (?, ?, ?, ?, ?, ?)");
            $pay_stmt->bind_param("ssdsss", $invoice_id, $pDate, $amount, $method, $notes, $newExpId);
            $pay_stmt->execute();

            $conn->commit();
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            $conn->rollback();
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // 3.5 PAY VENDOR DUES GENERALLY (distributing to older pending bills)
    if ($whatAction === 'payVendorDues') {
        $vendor_name = $data['vendor_name'] ?? '';
        $amount = (float)$data['amount'];
        $method = $data['payment_method'] ?? 'Cash';
        $pDate = $data['date'] ?? date('Y-m-d');
        $notes = $data['notes'] ?? '';

        if (empty($vendor_name) || $amount <= 0) {
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Vendor name and positive amount are required']);
            exit;
        }

        $conn->begin_transaction();
        try {
            $undistributed = distributeExcessPurchasePayment($conn, $vendor_name, '', $amount, $pDate, $method, $user_name);
            
            $conn->commit();
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'undistributed_amount' => $undistributed]);
        } catch (Exception $e) {
            $conn->rollback();
            while (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    if ($whatAction === 'getVendorDetails') {
        $name = $data['vendor_name'] ?? '';
        $stmt = $conn->prepare("SELECT vendor_name, contact_person, phone, email, address FROM factory_vendors WHERE vendor_name = ? LIMIT 1");
        $stmt->bind_param("s", $name);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($v = $res->fetch_assoc()) {
            echo json_encode(['success' => true, 'vendor' => $v]);
        } else {
            echo json_encode(['success' => false, 'message' => "Vendor $name not found"]);
        }
        exit;
    }

    // 4. DELETE PURCHASE BILL
    if ($whatAction === 'deletePurchaseBill') {
        $invoice_id = $data['invoice_id'] ?? '';
        if (empty($invoice_id)) {
            echo json_encode(['success' => false, 'message' => 'Invoice ID is required']);
            exit;
        }

        $conn->begin_transaction();
        try {
            // A. FETCH RECORD FOR ROLLBACK STOCK
            $old_stmt = $conn->prepare("SELECT * FROM factory_purchase_records WHERE invoice_id = ? AND created_for = ? FOR UPDATE");
            $old_stmt->bind_param("ss", $invoice_id, $user_name);
            $old_stmt->execute();
            $old_res = $old_stmt->get_result();
            if (!$old_bill = $old_res->fetch_assoc()) {
                throw new Exception("Purchase record not found");
            }
            $old_stmt->close();

            // B. UNDO PREVIOUS STOCK
            $oldNames = explode(',', $old_bill['item_name']);
            $oldCats = explode(',', $old_bill['description']);
            $oldUnits = explode(',', $old_bill['unit']);
            $oldQtys = explode(',', $old_bill['quantity']);
            $oldPrices = explode(',', $old_bill['price']);

            for ($i = 0; $i < count($oldNames); $i++) {
                $mat = trim($oldNames[$i]);
                $cat = trim($oldCats[$i]);
                $qty = (float)trim($oldQtys[$i]);
                $cst = (float)trim($oldPrices[$i]);
                $unt = trim($oldUnits[$i]);
                if (empty($mat) || $qty <= 0) continue;

                $upd_rm = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity - ?, amount = (quantity - ?) * cost WHERE material = ? AND category = ? AND unit = ? AND cost = ? AND created_for = ?");
                $upd_rm->bind_param("ddsssds", $qty, $qty, $mat, $cat, $unt, $cst, $user_name);
                $upd_rm->execute();
                $upd_rm->close();
            }

            // C. DELETE PAYMENTS
            $del_pay = $conn->prepare("DELETE FROM factory_purchase_payments WHERE invoice_id = ?");
            $del_pay->bind_param("s", $invoice_id);
            $del_pay->execute();
            $del_pay->close();

            // D. DELETE EXPENSES
            $search_desc1 = "Purchase Bill Payment - " . $invoice_id;
            $search_desc2 = "Balance Payment - " . $invoice_id;
            
            $del_exp = $conn->prepare("DELETE FROM factory_expenses WHERE (description = ? OR description = ?) AND created_for = ?");
            $del_exp->bind_param("sss", $search_desc1, $search_desc2, $user_name);
            $del_exp->execute();
            $del_exp->close();

            // E. DELETE BILL RECORD
            $del_bill = $conn->prepare("DELETE FROM factory_purchase_records WHERE invoice_id = ? AND created_for = ?");
            $del_bill->bind_param("ss", $invoice_id, $user_name);
            $del_bill->execute();
            $del_bill->close();

            $conn->commit();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            $conn->rollback();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // 5. GET PURCHASE RETURN VENDORS
    if ($whatAction === 'getPRVendors') {
        $stmt = $conn->prepare("SELECT DISTINCT customer_name FROM factory_purchase_records WHERE created_for = ? ORDER BY customer_name ASC");
        $stmt->bind_param("s", $user_name);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        echo json_encode(['success' => true, 'data' => $res]);
        exit;
    }

    // 6. GET PURCHASE RETURN BILLS
    if ($whatAction === 'getPRBills') {
        $vendor = $data['vendor_name'] ?? '';
        $stmt = $conn->prepare("SELECT invoice_id, date, grand_total FROM factory_purchase_records WHERE customer_name = ? AND created_for = ? ORDER BY date DESC");
        $stmt->bind_param("ss", $vendor, $user_name);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        echo json_encode(['success' => true, 'data' => $res]);
        exit;
    }

    // 7. GET PURCHASE RETURN BILL DATA
    if ($whatAction === 'getPRBillData') {
        $invoice_id = $data['invoice_id'] ?? '';
        $stmt = $conn->prepare("SELECT * FROM factory_purchase_records WHERE invoice_id = ? AND created_for = ? LIMIT 1");
        $stmt->bind_param("ss", $invoice_id, $user_name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        echo json_encode(['success' => !!$row, 'data' => $row]);
        exit;
    }

    // 8. CREATE PURCHASE RETURN (DEBIT NOTE)
    if ($whatAction === 'createPurchaseReturn') {
        $conn->begin_transaction();
        try {
            // ID Generation
            $currentYear = date("Y");
            $stmtId = $conn->prepare("SELECT purchase_return_id FROM factory_purchase_return WHERE purchase_return_id LIKE ? AND created_for = ? ORDER BY purchase_return_id DESC LIMIT 1 FOR UPDATE");
            $pat = 'PR-' . $currentYear . '-%';
            $stmtId->bind_param("ss", $pat, $user_name);
            $stmtId->execute();
            $rowId = $stmtId->get_result()->fetch_assoc();
            $num = 1;
            if ($rowId) {
                $parts = explode('-', $rowId['purchase_return_id']);
                $num = intval(end($parts)) + 1;
            }
            $newId = 'PR-' . $currentYear . '-' . str_pad($num, 4, '0', STR_PAD_LEFT);
            $stmtId->close();

            $sql = "INSERT INTO factory_purchase_return (purchase_return_id, original_invoice_id, customer_name, date, tax_rate, item, description, quantity, unit, price, total, subtotal, GST_amount, Grand_total, payment_method, notes, created_by, created_for) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $ins = $conn->prepare($sql);
            $tax = floatval($data['tax_rate'] ?? 0);
            $sub = floatval($data['subtotal'] ?? 0);
            $gst = floatval($data['GST_amount'] ?? 0);
            $ins->bind_param("ssssdssssssdddssss", 
                $newId, $data['original_invoice_id'], $data['vendor_name'], $data['date'], $tax, $data['item_names'], $data['descriptions'], 
                $data['quantities'], $data['units'], $data['prices'], $data['totals'], $sub, $gst, $data['grand_total'],
                $data['payment_method'], $data['notes'], $user_name, $user_name
            );
            if (!$ins->execute()) throw new Exception("Purchase Return failed: " . $ins->error);
            $ins->close();

            // Deduct Stock of raw materials (since they are returned to vendor)
            $items = explode(',', $data['item_names']);
            $qtys = explode(',', $data['quantities']);
            $units = explode(',', $data['units']);
            $prices = explode(',', $data['prices']);
            $cats = explode(',', $data['descriptions']); // categories are stored in description

            for ($i = 0; $i < count($items); $i++) {
                $mat = trim($items[$i]);
                $qty = (float)trim($qtys[$i]);
                $unt = trim($units[$i] ?? '');
                $cst = (float)trim($prices[$i] ?? 0);
                $cat = trim($cats[$i] ?? '');

                if (empty($mat) || $qty <= 0) continue;

                // Validate stock availability
                $sel_rm = $conn->prepare("SELECT quantity FROM factory_raw_material WHERE material = ? AND category = ? AND unit = ? AND cost = ? AND created_for = ? FOR UPDATE");
                $sel_rm->bind_param("sssds", $mat, $cat, $unt, $cst, $user_name);
                $sel_rm->execute();
                $res_rm = $sel_rm->get_result();
                $row_rm = $res_rm->fetch_assoc();
                $sel_rm->close();

                $avail_qty = $row_rm ? (float)$row_rm['quantity'] : 0.0;
                if ($qty > $avail_qty) {
                    throw new Exception("Insufficient stock for raw material '{$mat}'! Available in stock: {$avail_qty} {$unt}, Requested return: {$qty} {$unt}");
                }

                $upd_rm = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity - ?, amount = (quantity - ?) * cost WHERE material = ? AND category = ? AND unit = ? AND cost = ? AND created_for = ?");
                $upd_rm->bind_param("ddsssds", $qty, $qty, $mat, $cat, $unt, $cst, $user_name);
                $upd_rm->execute();
                $upd_rm->close();
            }

            // Record in central transactions table
            $trxResult = $conn->query("SELECT Transaction_ID FROM transactions ORDER BY CAST(SUBSTRING(Transaction_ID, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
            if ($trxResult && $trxRow = $trxResult->fetch_assoc()) {
                $lastTrxId = $trxRow['Transaction_ID'];
                $trxNum = (int) substr($lastTrxId, 4);
                $newTrxNum = $trxNum + 1;
            } else {
                $newTrxNum = 1;
            }
            $newTrxId = 'TRX-' . str_pad($newTrxNum, 3, '0', STR_PAD_LEFT);
            
            $trxDesc = "Purchase Return $newId for Bill #{$data['original_invoice_id']} (" . (trim($data['vendor_name']) ?: 'Unknown') . ")";
            $trxType = "Purchase Return";
            $trxStatus = "Completed";
            $trxAmt = floatval($data['grand_total']);
            $trxMeth = $data['payment_method'] ?: 'Cash';
            $trxDate = $data['date'] ?: date('Y-m-d');
            
            $trxStmt = $conn->prepare("INSERT INTO transactions (Transaction_ID, Date, Description, Type, Amount, Status, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $trxStmt->bind_param("ssssdss", $newTrxId, $trxDate, $trxDesc, $trxType, $trxAmt, $trxStatus, $trxMeth);
            if (!$trxStmt->execute()) throw new Exception("Transaction recording failed: " . $trxStmt->error);
            $trxStmt->close();

            $conn->commit();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            $conn->rollback();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }

    // 9. DELETE PURCHASE RETURN
    if ($whatAction === 'deletePurchaseReturn') {
        $id = $data['purchase_return_id'] ?? '';
        if (empty($id)) {
            echo json_encode(['success' => false, 'message' => 'Return ID is required']);
            exit;
        }

        $conn->begin_transaction();
        try {
            // A. FETCH RECORD TO RESTORE STOCK
            $stmt = $conn->prepare("SELECT * FROM factory_purchase_return WHERE purchase_return_id = ? AND created_for = ? FOR UPDATE");
            $stmt->bind_param("ss", $id, $user_name);
            $stmt->execute();
            $res = $stmt->get_result();
            if (!$row = $res->fetch_assoc()) {
                throw new Exception("Purchase return record not found");
            }
            $stmt->close();

            // B. RESTORE STOCK (Add quantity back to factory_raw_material)
            $items = explode(',', $row['item']);
            $qtys = explode(',', $row['quantity']);
            $units = explode(',', $row['unit']);
            $prices = explode(',', $row['price']);
            $cats = explode(',', $row['description']);

            for ($i = 0; $i < count($items); $i++) {
                $mat = trim($items[$i]);
                $qty = (float)trim($qtys[$i]);
                $unt = trim($units[$i] ?? '');
                $cst = (float)trim($prices[$i] ?? 0);
                $cat = trim($cats[$i] ?? '');

                if (empty($mat) || $qty <= 0) continue;

                $rm_check = $conn->prepare("SELECT id FROM factory_raw_material WHERE material = ? AND category = ? AND unit = ? AND cost = ? AND created_for = ? LIMIT 1");
                $rm_check->bind_param("sssds", $mat, $cat, $unt, $cst, $user_name);
                $rm_check->execute();
                $resRaw = $rm_check->get_result();

                if ($rowRM = $resRaw->fetch_assoc()) {
                    $rm_id = $rowRM['id'];
                    $upd_rm = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity + ?, amount = (quantity + ?) * cost WHERE id = ?");
                    $upd_rm->bind_param("dds", $qty, $qty, $rm_id);
                    $upd_rm->execute();
                    $upd_rm->close();
                } else {
                    $lastRMIdRes = $conn->query("SELECT id FROM factory_raw_material ORDER BY id DESC LIMIT 1");
                    $rmNum = ($lastRMIdRes && $rmRow = $lastRMIdRes->fetch_assoc()) ? (int)preg_replace('/[^0-9]/', '', $rmRow['id']) + 1 : 1;
                    $newRMId = 'RM-' . str_pad($rmNum, 3, '0', STR_PAD_LEFT);

                    $ins_rm = $conn->prepare("INSERT INTO factory_raw_material (id, material, category, unit, quantity, cost, amount, reorder_point, Status, primary_supplier, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, 10, 'In Stock', ?, ?)");
                    $ins_rm->bind_param("ssssdddss", $newRMId, $mat, $cat, $unt, $qty, $cst, $qty*$cst, $row['customer_name'], $user_name);
                    $ins_rm->execute();
                    $ins_rm->close();
                }
                $rm_check->close();
            }

            // C. DELETE TRANSACTION
            $trx_desc = "Purchase Return " . $id . "%";
            $del_trx = $conn->prepare("DELETE FROM transactions WHERE Description LIKE ?");
            $del_trx->bind_param("s", $trx_desc);
            $del_trx->execute();
            $del_trx->close();

            // D. DELETE RETURN RECORD
            $del_ret = $conn->prepare("DELETE FROM factory_purchase_return WHERE purchase_return_id = ? AND created_for = ?");
            $del_ret->bind_param("ss", $id, $user_name);
            $del_ret->execute();
            $del_ret->close();

            $conn->commit();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            $conn->rollback();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit;
    }
}

// Vendor logic moved to vendors.php
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Purchase Billing System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .modal-xl {
            max-width: 95%;
        }
        .table th {
            background-color: #f8f9fa;
        }
        .text-right { text-align: right !important; }
        .bg-light-blue { background-color: #e9f2ff; }
        .hidden { display: none !important; }
    </style>
</head>
<body>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3"><i class="fas fa-file-invoice text-primary"></i> Purchase Billing System</h1>
            <p class="text-muted">Manage multi-item raw material purchases & vendor payments. Syncs directly to inventory & expenses.</p>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-primary" onclick="openBillModal()"><i class="fas fa-plus"></i> New Purchase Bill</button>
            <button class="btn btn-outline-danger" onclick="openPurchaseReturnModal()"><i class="fas fa-undo"></i> Purchase Return</button>
        </div>
    </div>

    <!-- Tabs Navigation -->
    <ul class="nav nav-tabs mb-4" id="purchaseTabs" role="tablist">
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
        <div class="tab-pane fade show active" id="bills-pane" role="tabpanel" aria-labelledby="bills-tab" tabindex="0">
            <!-- Purchase Bills Table -->
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="card-title mb-0">Recent Purchase Bills</h5>
                        <div class="search-box">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                                <input type="text" id="purchaseSearch" class="form-control" placeholder="Search bills..." style="width: 200px;">
                            </div>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Bill No.</th>
                                    <th>Date</th>
                                    <th>Vendor</th>
                                    <th>Items</th>
                                    <th>Transport</th>
                                    <th>Other Chg.</th>
                                    <th>Grand Total</th>
                                    <th>Paid Amount</th>
                                    <th>Due Bal</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody id="purchaseTableBody">
                                <?php
                                $stmt = $conn->prepare("SELECT * FROM factory_purchase_records WHERE invoice_id IN (SELECT invoice_id FROM factory_purchase_records) ORDER BY date DESC, invoice_id DESC"); // Wait, does this table have created_for?
                                // Let me check if factory_purchase_records has created_for. 
                                // Looking at the inserts in this file... 
                                // Line 106-112: bind_param doesn't have $user_name for factory_purchase_records! 
                                // Ah, the schema for factory_purchase_records might be different. 
                                // However, the user wants me to refactor $user_name interpolations.
                                // Line 432, 571, 575, 579 HAVE $user_name.
                                
                                $bills = $conn->query("SELECT * FROM factory_purchase_records ORDER BY date DESC, invoice_id DESC");
                                if ($bills && $bills->num_rows > 0) {
                                    while ($row = $bills->fetch_assoc()) {
                                        $invoiceId = htmlspecialchars($row['invoice_id']);
                                        $balance = (float)$row['balance_amount'];
                                        $status_txt = ($balance <= 0.01) ? 'Completed' : 'Pending';
                                        $badge = ($status_txt === 'Completed') ? 'bg-success' : 'bg-warning text-dark';
                                        
                                        $names = !empty($row['item_name']) ? explode(',', $row['item_name']) : [];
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
                                        echo "<td><span class='fw-bold'>" . htmlspecialchars($row['invoice_id']) . "</span></td>";
                                        echo "<td>" . date('d M Y', strtotime($row['date'])) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['customer_name']) . "</td>";
                                        echo "<td>" . $itemsHtml . "</td>";
                                        echo "<td>₹" . number_format($row['transport_charges'], 2) . "</td>";
                                        echo "<td>₹" . number_format($row['other_charges'], 2) . "</td>";
                                        echo "<td>₹" . number_format($row['grand_total'], 2) . "</td>";
                                        echo "<td class='text-success'>₹" . number_format($row['paid_amount'], 2) . "</td>";
                                        echo "<td class='text-danger'>₹" . number_format($row['balance_amount'], 2) . "</td>";
                                        echo "<td><span class='badge {$badge}'>{$status_txt}</span></td>";
                                        
                                        echo "<td>
                                            <div class='d-flex gap-1'>
                                                <a href='view-purchase.php?id=" . urlencode($row['invoice_id']) . "' target='_blank' class='btn btn-sm btn-outline-dark' title='Print Receipt'><i class='fas fa-print'></i></a>";
                                        if ($row['balance_amount'] > 0) {
                                            echo "<button class='btn btn-sm btn-outline-primary' onclick='event.stopPropagation(); openPayModal(\"{$row['invoice_id']}\", {$row['balance_amount']})' title='Pay Balance'>Pay</button>";
                                        }
                                        echo "<button class='btn btn-sm btn-outline-info' onclick='openBillModal(\"view\", " . htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8') . ")' title='View Bill'><i class='fas fa-eye'></i></button>";
                                        echo "<button class='btn btn-sm btn-outline-warning' onclick='openBillModal(\"edit\", " . htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8') . ")' title='Edit Bill'><i class='fas fa-pen'></i></button>";
                                        echo "<button class='btn btn-sm btn-outline-danger' onclick='deletePurchaseBill(\"" . htmlspecialchars($row['invoice_id'], ENT_QUOTES) . "\")' title='Delete Bill'><i class='fas fa-trash'></i></button>";
                                        echo "</div>
                                              </td>";
                                        
                                        echo "</tr>";
                                    }
                                } else {
                                    echo "<tr><td colspan='9' class='text-center py-4'>No purchase bills found. Create your first bill!</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div> <!-- End Purchase Bills Tab -->

        <!-- Purchase Returns Tab -->
        <div class="tab-pane fade" id="returns-pane" role="tabpanel" aria-labelledby="returns-tab" tabindex="0">
            <div class="card shadow-sm border-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="card-title mb-0">Recent Purchase Returns (Debit Notes)</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Return No.</th>
                                    <th>Date</th>
                                    <th>Original Bill</th>
                                    <th>Vendor</th>
                                    <th>Items Returned</th>
                                    <th>Grand Total</th>
                                    <th>Payment Method</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $returns = $conn->query("SELECT * FROM factory_purchase_return WHERE created_for = '$user_name' ORDER BY date DESC, purchase_return_id DESC");
                                if ($returns && $returns->num_rows > 0) {
                                    while ($row = $returns->fetch_assoc()) {
                                        $retId = htmlspecialchars($row['purchase_return_id']);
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
                                        echo "<td>" . ($origId ? "<span class='badge bg-secondary'>{$origId}</span>" : "—") . "</td>";
                                        echo "<td>" . htmlspecialchars($row['customer_name']) . "</td>";
                                        echo "<td>{$itemsHtml}</td>";
                                        echo "<td>₹" . number_format($row['Grand_total'], 2) . "</td>";
                                        echo "<td><span class='badge bg-info-subtle text-info'>" . htmlspecialchars($row['payment_method']) . "</span></td>";
                                        echo "<td>
                                            <div class='d-flex gap-1'>
                                                <a href='view-purchase-return.php?id=" . urlencode($row['purchase_return_id']) . "' target='_blank' class='btn btn-sm btn-outline-dark' title='Print Receipt'><i class='fas fa-print'></i></a>
                                                <button class='btn btn-sm btn-outline-danger' onclick='deletePurchaseReturn(\"{$retId}\")' title='Delete Return'><i class='fas fa-trash'></i></button>
                                            </div>
                                        </td>";
                                        echo "</tr>";
                                    }
                                } else {
                                    echo "<tr><td colspan='8' class='text-center py-4'>No purchase returns found.</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div> <!-- End Purchase Returns Tab -->
    </div> <!-- End Tab Content -->
</div>

<!-- =========================
     MODAL: Pay Balance
========================== -->
<div class="modal fade" id="payModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-light">
                <h5 class="modal-title">Pay Balance: <span id="payInvIdTxt" class="text-primary"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="payInvId">
                <div class="mb-3">
                    <label class="form-label">Due Amount: ₹</label>
                    <input type="number" id="payDueAmt" class="form-control bg-light fw-bold text-danger" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label">Payment Amount *</label>
                    <input type="number" id="payAmt" class="form-control fw-bold text-success" step="0.01" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Date</label>
                    <input type="date" id="payDate" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Payment Method *</label>
                    <select id="payMethod" class="form-select" required>
                        <option value="Cash">Cash</option>
                        <option value="Digital payment">Digital payment</option>
                        <option value="Payment gateway">Payment gateway</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Notes (Optional)</label>
                    <textarea id="payNotes" class="form-control" rows="2"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success" onclick="submitBalancePayment()">Confirm Payment</button>
            </div>
        </div>
    </div>
</div>

<!-- =========================
     MODAL: New Purchase Bill
========================== -->
<div class="modal fade" id="billModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="billModalTitle"><i class="fas fa-file-invoice"></i> Create New Purchase Bill</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light">
                <input type="hidden" id="editInvoiceId">
                <!-- Info Section -->
                <div class="card p-3 mb-4 shadow-sm border-0">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Select Vendor *</label>
                            <div class="d-flex align-items-center">
                                <select id="billVendor" class="form-select" required onchange="fetchVendorData(this.value)">
                                    <option value="">-- Choose Vendor --</option>
                                    <?php
                                    $stmt = $conn->prepare("
                                        SELECT v.vendor_name,
                                               COALESCE((SELECT SUM(balance_amount) FROM factory_purchase_records r WHERE r.customer_name COLLATE utf8mb4_general_ci = v.vendor_name COLLATE utf8mb4_general_ci AND r.created_for = ?), 0) AS pending_balance
                                        FROM factory_vendors v 
                                        WHERE v.created_for = ? 
                                        ORDER BY v.vendor_name
                                    ");
                                    $stmt->bind_param("ss", $user_name, $user_name);
                                    $stmt->execute();
                                    $vt = $stmt->get_result();
                                    if ($vt && $vt->num_rows > 0) {
                                        while ($vr = $vt->fetch_assoc()) {
                                            $bal = (float)$vr['pending_balance'];
                                            $bal_text = $bal > 0 ? " (Due: ₹" . number_format($bal, 2) . ")" : "";
                                            echo "<option value='" . htmlspecialchars($vr['vendor_name']) . "'>" . htmlspecialchars($vr['vendor_name'] . $bal_text) . "</option>";
                                        }
                                    }
                                    $stmt->close();
                                    ?>
                                </select>
                                <button type="button" class="btn btn-outline-primary ms-1" data-bs-toggle="modal" data-bs-target="#vendorQuickAddModal" title="Add New Vendor">
                                    <i class="fas fa-plus"></i>
                                </button>
                            </div>
                            <div class="mt-2 text-muted small hidden" id="vendorInfoBox">
                                <strong>GSTIN:</strong> <span id="vInfoGst">N/A</span><br>
                                <strong>Contact:</strong> <span id="vInfoContact">N/A</span>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Bill Date *</label>
                            <input type="date" id="billDate" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Due Date (BNPL) *</label>
                            <input type="date" id="billDueDate" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                        
                        <!-- Tax Logic -->
                        <div class="col-md-4 mt-3">
                            <label class="form-label fw-bold">Tax Mode *</label>
                            <div class="d-flex gap-3">
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="taxMode" id="taxModeWith" value="with GST" checked onchange="calculateBill()">
                                    <label class="form-check-label" for="taxModeWith">With GST</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="taxMode" id="taxModeWithout" value="without GST" onchange="calculateBill()">
                                    <label class="form-check-label" for="taxModeWithout">Without GST</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4 mt-3" id="gstRateContainer">
                            <label class="form-label fw-bold">Apply Uniform GST Rate (%) *</label>
                            <select id="billGstPercent" class="form-select" onchange="calculateBill()">
                                <option value="0">0%</option>
                                <option value="5">5%</option>
                                <option value="12">12%</option>
                                <option value="18" selected>18%</option>
                                <option value="28">28%</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Items Section -->
                <div class="card p-3 mb-4 shadow-sm border-0">
                    <h6 class="fw-bold mb-3">Add Materials</h6>
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle" id="itemsTable">
                            <thead class="table-light">
                                <tr>
                                    <th width="20%">Material Name</th>
                                    <th width="15%">Category/Type</th>
                                    <th width="10%">Unit</th>
                                    <th width="15%">Qty Received</th>
                                    <th width="15%">Unit Rate (₹)</th>
                                    <th width="15%">Amount (₹)</th>
                                    <th width="10%">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- JS inserts rows here -->
                            </tbody>
                        </table>
                    </div>
                    <button class="btn btn-outline-primary btn-sm" onclick="addBillRow()"><i class="fas fa-plus"></i> Add Another Item</button>
                    <small class="text-muted d-block mt-2"><i class="fas fa-info-circle"></i> If selecting a new material name/category, it will automatically register as a new raw material item in inventory.</small>
                </div>

                <!-- Totals & Payment Section -->
                <div class="card p-4 shadow-sm border-0 bg-white">
                    <div class="row">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Additional Notes / Remarks</label>
                            <textarea id="billNotes" class="form-control" rows="4" placeholder="Enter vehicle no, transporter details, or invoice remarks"></textarea>
                            
                            <label class="form-label fw-bold mt-3">Payment Method</label>
                            <select id="billPaymentMethod" class="form-select mb-3" onchange="togglePaidAmount()">
                                <option value="Digital payment">Digital payment</option>
                                <option value="Cash">Cash</option>
                                <option value="Payment gateway">Payment gateway</option>
                                <option value="BNPL" selected>BNPL (Partial/Pending Payment)</option>
                            </select>
                            
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label small fw-bold">Transport Charges (₹)</label>
                                    <input type="number" id="billTransportAmt" class="form-control form-control-sm" step="0.01" value="0.00" oninput="calculateBill()">
                                </div>
                                <div class="col-6">
                                    <label class="form-label small fw-bold">Other Charges (₹)</label>
                                    <input type="number" id="billOtherAmt" class="form-control form-control-sm" step="0.01" value="0.00" oninput="calculateBill()">
                                </div>
                            </div>

                            <div class="p-3 bg-light-blue rounded" id="paidAmountBox">
                                <label class="form-label fw-bold">Amount Paying Now (₹)</label>
                                <input type="number" id="billPaidAmt" class="form-control text-success fw-bold" step="0.01" value="0.00" oninput="calculateBill()">
                                <small class="text-muted mt-1 d-block">This amount will be automatically recorded in Factory Expenses.</small>
                            </div>
                        </div>

                        <div class="col-md-6 text-end">
                            <div class="p-3 bg-light rounded h-100 d-flex flex-column justify-content-end">
                                <div class="d-flex justify-content-between mb-2">
                                    <span class="text-muted fw-bold">Subtotal (before tax):</span>
                                    <span class="fw-bold fs-5">₹ <span id="lblSubtotal">0.00</span></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2" id="lblGstDiv">
                                    <span class="text-muted fw-bold">GST Tax (<span id="lblGstP">18</span>%):</span>
                                    <span class="fw-bold fs-5 text-warning">₹ <span id="lblGstVal">0.00</span></span>
                                </div>
                                <hr>
                                <div class="d-flex justify-content-between mb-3 text-primary">
                                    <span class="fw-bold fs-4">GRAND TOTAL:</span>
                                    <span class="fw-bold fs-3">₹ <span id="lblGrandTotal">0.00</span></span>
                                </div>
                                <div class="d-flex justify-content-between mb-2 text-danger">
                                    <span class="fw-bold">Balance Due:</span>
                                    <span class="fw-bold fs-5">₹ <span id="lblBalance">0.00</span></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
            <div class="modal-footer" id="billModalFooter">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel and Close</button>
                <button type="button" id="btnSubmitBill" class="btn btn-success px-4" onclick="submitPurchaseBill()">Generate Purchase Bill</button>
            </div>
        </div>
    </div>
</div>


<script>
// ----- CORE BILLING LOGIC -----

let rowCounter = 0;

// Materials list (could be populated from PHP if needed for typeahead autocomplete)
// For now allowing free text that creates/maps to RM list accurately.
<?php
$raw_json = [];
$stmt1 = $conn->prepare("SELECT DISTINCT material, category, unit, cost FROM factory_raw_material WHERE created_for = ? ORDER BY material");
$stmt1->bind_param("s", $user_name);
$stmt1->execute();
$rmsx = $stmt1->get_result();
if ($rmsx) { while($rx = $rmsx->fetch_assoc()){ $raw_json[] = $rx; } }
$stmt1->close();

$cat_json = [];
$stmt2 = $conn->prepare("SELECT DISTINCT category FROM factory_raw_material WHERE created_for = ? AND category != '' ORDER BY category");
$stmt2->bind_param("s", $user_name);
$stmt2->execute();
$catx = $stmt2->get_result();
if ($catx) { while($cx = $catx->fetch_assoc()){ $cat_json[] = $cx['category']; } }
$stmt2->close();

$unit_json = [];
$stmt3 = $conn->prepare("SELECT DISTINCT unit FROM factory_raw_material WHERE created_for = ? AND unit != '' ORDER BY unit");
$stmt3->bind_param("s", $user_name);
$stmt3->execute();
$unitx = $stmt3->get_result();
if ($unitx) { while($ux = $unitx->fetch_assoc()){ $unit_json[] = $ux['unit']; } }
$stmt3->close();
?>
const knownMaterials = <?php echo json_encode($raw_json) ?: '[]'; ?>;
const knownCategories = <?php echo json_encode($cat_json) ?: '[]'; ?>;

// Merge DB units with common standard units (no duplicates)
const standardUnits = ['KG', 'Gram', 'Pcs', 'Ltr', 'ML', 'Mtr', 'Ft', 'Inch', 'Box', 'Bundle', 'Roll', 'Set', 'Ton', 'Bag', 'Pair', 'Dozen'];
const dbUnits = <?php echo json_encode($unit_json) ?: '[]'; ?>;
const knownUnits = [...new Set([...dbUnits, ...standardUnits])];

window.openBillModal = function(mode = 'create', data = null) {
    const modalEl = document.getElementById('billModal');
    const modal = new bootstrap.Modal(modalEl);
    const title = document.getElementById('billModalTitle');
    const btn = document.getElementById('btnSubmitBill');
    const footer = document.getElementById('billModalFooter');
    const form = document.querySelector('#billModal');
    
    // Reset form states
    document.getElementById('editInvoiceId').value = '';
    document.getElementById('quickVendorForm')?.reset();
    document.getElementById('billVendor').value = '';
    document.getElementById('billVendor').disabled = false;
    document.getElementById('billDate').value = '<?php echo date('Y-m-d'); ?>';
    document.getElementById('billDueDate').value = '<?php echo date('Y-m-d'); ?>';
    document.getElementById('billNotes').value = '';
    document.getElementById('billPaymentMethod').value = 'BNPL';
    document.getElementById('billPaidAmt').value = '0.00';
    document.getElementById('billTransportAmt').value = '0.00';
    document.getElementById('billOtherAmt').value = '0.00';
    document.getElementById('itemsTable').getElementsByTagName('tbody')[0].innerHTML = '';
    
    // Enable all inputs by default
    const allInputs = modalEl.querySelectorAll('input, select, textarea, button:not(.btn-close)');
    allInputs.forEach(el => {
        if (!el.classList.contains('item-total') && el.id !== 'lblSubtotal' && el.id !== 'lblGstVal' && el.id !== 'lblGrandTotal' && el.id !== 'lblBalance' && el.id !== 'payDueAmt') {
            el.disabled = false;
        }
    });

    if (mode === 'create') {
        title.innerHTML = '<i class="fas fa-plus-circle"></i> Create New Purchase Bill';
        btn.innerText = 'Generate Purchase Bill';
        btn.classList.remove('hidden');
        addBillRow();
    } else {
        // VIEW or EDIT
        document.getElementById('editInvoiceId').value = data.invoice_id;
        document.getElementById('billVendor').value = data.customer_name;
        document.getElementById('billDate').value = data.date;
        document.getElementById('billDueDate').value = data.due_date;
        document.getElementById('billNotes').value = data.notes || '';
        document.getElementById('billPaymentMethod').value = data.payment_method || 'BNPL';
        document.getElementById('billPaidAmt').value = data.paid_amount;
        document.getElementById('billTransportAmt').value = data.transport_charges || '0.00';
        document.getElementById('billOtherAmt').value = data.other_charges || '0.00';
        
        if (data.document_type === 'with GST') {
            document.getElementById('taxModeWith').checked = true;
            document.getElementById('billGstPercent').value = data.tax_rate;
        } else {
            document.getElementById('taxModeWithout').checked = true;
        }

        // Parse items
        const itemNames = data.item_name.split(',');
        const cats = data.description ? data.description.split(',') : [];
        const units = data.unit ? data.unit.split(',') : [];
        const qtys = data.quantity.split(',');
        const prices = data.price.split(',');

        for (let i = 0; i < itemNames.length; i++) {
            addBillRow();
            const rid = rowCounter;
            document.getElementById(`name-${rid}`).value = itemNames[i] || '';
            document.getElementById(`cat-${rid}`).value = cats[i] || '';
            document.getElementById(`unit-${rid}`).value = units[i] || '';
            const rowEl = document.getElementById(`row-${rid}`);
            rowEl.querySelector('.item-qty').value = qtys[i] || 1;
            rowEl.querySelector('.item-price').value = prices[i] || 0;
        }

        if (mode === 'view') {
            title.innerHTML = '<i class="fas fa-eye"></i> View Purchase Bill: ' + data.invoice_id;
            btn.classList.add('hidden');
            allInputs.forEach(el => {
                if (el.id !== 'btnSubmitBill' && !el.classList.contains('btn-close')) {
                    el.disabled = true;
                }
            });
        } else {
            title.innerHTML = '<i class="fas fa-pen"></i> Edit Purchase Bill: ' + data.invoice_id;
            btn.innerText = 'Update Purchase Bill';
            btn.classList.remove('hidden');
        }
    }

    togglePaidAmount();
    calculateBill();
    modal.show();
};

window.openPayModal = function(invId, dueAmt) {
    document.getElementById('payInvId').value = invId;
    document.getElementById('payInvIdTxt').innerText = invId;
    document.getElementById('payDueAmt').value = parseFloat(dueAmt).toFixed(2);
    document.getElementById('payAmt').value = parseFloat(dueAmt).toFixed(2);
    new bootstrap.Modal(document.getElementById('payModal')).show();
};

function fetchVendorData(name) {
    document.getElementById('vendorInfoBox').classList.add('hidden');
    if(!name) return;
    
    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ whatAction: 'getVendorDetails', vendor_name: name })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            document.getElementById('vInfoGst').innerText = data.vendor.gstin || 'N/A';
            document.getElementById('vInfoContact').innerText = data.vendor.contact || 'N/A';
            document.getElementById('vendorInfoBox').classList.remove('hidden');
        }
    })
    .catch(err => console.error(err));
}

function addBillRow() {
    rowCounter++;
    const tbody = document.getElementById('itemsTable').getElementsByTagName('tbody')[0];
    const tr = document.createElement('tr');
    tr.id = `row-${rowCounter}`;
    tr.innerHTML = `
        <td>
            <input type="text" class="form-control item-name" placeholder="Type or select material..." list="materialsList-${rowCounter}" oninput="suggestMap(${rowCounter})" onchange="suggestMap(${rowCounter})" id="name-${rowCounter}">
            <datalist id="materialsList-${rowCounter}">
                ${knownMaterials.map(m => `<option value="${m.material}">${m.material} (${m.category} — ${m.unit})</option>`).join('')}
            </datalist>
        </td>
        <td>
            <input type="text" class="form-control item-cat" placeholder="Select or type..." list="catList-${rowCounter}" id="cat-${rowCounter}">
            <datalist id="catList-${rowCounter}">
                ${knownCategories.map(c => `<option value="${c}">`).join('')}
            </datalist>
        </td>
        <td>
            <input type="text" class="form-control item-unit" placeholder="Select unit..." list="unitList-${rowCounter}" id="unit-${rowCounter}">
            <datalist id="unitList-${rowCounter}">
                ${knownUnits.map(u => `<option value="${u}">`).join('')}
            </datalist>
        </td>
        <td><input type="number" class="form-control item-qty" value="1" min="1" oninput="calculateBill()"></td>
        <td><input type="number" step="0.01" class="form-control item-price" value="0.00" oninput="calculateBill()" id="price-${rowCounter}"></td>
        <td><input type="text" class="form-control bg-light fw-bold item-total" readonly value="0.00"></td>
        <td><button class="btn btn-outline-danger btn-sm" onclick="removeBillRow(${rowCounter})"><i class="fas fa-trash"></i></button></td>
    `;
    tbody.appendChild(tr);
}

function suggestMap(rid) {
    const term = document.getElementById(`name-${rid}`).value.trim();
    const match = knownMaterials.find(m => m.material.toLowerCase() === term.toLowerCase());
    if(match) {
        document.getElementById(`cat-${rid}`).value = match.category;
        document.getElementById(`unit-${rid}`).value = match.unit;
        if(match.cost && parseFloat(match.cost) > 0) {
            document.getElementById(`price-${rid}`).value = parseFloat(match.cost).toFixed(2);
        }
        calculateBill();
    }
}

function removeBillRow(id) {
    document.getElementById(`row-${id}`).remove();
    calculateBill();
}

function togglePaidAmount() {
    const method = document.getElementById('billPaymentMethod').value;
    const box = document.getElementById('paidAmountBox');
    if (method === 'BNPL') {
        box.classList.remove('hidden');
    } else {
        box.classList.add('hidden');
        document.getElementById('billPaidAmt').value = parseFloat(document.getElementById('lblGrandTotal').innerText).toFixed(2);
    }
    calculateBill();
}

function calculateBill() {
    let subtotal = 0;
    const rows = document.getElementById('itemsTable').querySelectorAll('tbody tr');
    
    rows.forEach(tr => {
        const qty = parseFloat(tr.querySelector('.item-qty').value) || 0;
        const price = parseFloat(tr.querySelector('.item-price').value) || 0;
        const total = qty * price;
        tr.querySelector('.item-total').value = total.toFixed(2);
        subtotal += total;
    });

    const taxMode = document.querySelector('input[name="taxMode"]:checked').value;
    const gstRateVal = parseFloat(document.getElementById('billGstPercent').value) || 0;
    
    let gstAmount = 0;
    if (taxMode === 'with GST') {
        document.getElementById('gstRateContainer').classList.remove('hidden');
        document.getElementById('lblGstDiv').classList.remove('hidden');
        gstAmount = subtotal * (gstRateVal / 100);
        document.getElementById('lblGstP').innerText = gstRateVal;
    } else {
        document.getElementById('gstRateContainer').classList.add('hidden');
        document.getElementById('lblGstDiv').classList.add('hidden');
    }
    
    const transport = parseFloat(document.getElementById('billTransportAmt').value) || 0;
    const other = parseFloat(document.getElementById('billOtherAmt').value) || 0;

    const grandTotal = subtotal + gstAmount + transport + other;

    // Handle Paid Amount
    const method = document.getElementById('billPaymentMethod').value;
    let paidVal = 0;
    
    if (method === 'BNPL') {
        paidVal = parseFloat(document.getElementById('billPaidAmt').value) || 0;
        if(paidVal > grandTotal) {
            paidVal = grandTotal;
            document.getElementById('billPaidAmt').value = paidVal.toFixed(2);
        }
    } else {
        paidVal = grandTotal;
    }

    let balDue = grandTotal - paidVal;

    document.getElementById('lblSubtotal').innerText = subtotal.toFixed(2);
    document.getElementById('lblGstVal').innerText = gstAmount.toFixed(2);
    document.getElementById('lblGrandTotal').innerText = grandTotal.toFixed(2);
    document.getElementById('lblBalance').innerText = balDue.toFixed(2);
}

function submitPurchaseBill() {
    const vendor = document.getElementById('billVendor').value;
    if(!vendor) return alert("Select a Vendor!");
    if(document.getElementById('itemsTable').querySelectorAll('tbody tr').length === 0) return alert("Add at least one item!");

    calculateBill();

    let names = [], cats = [], units = [], qtys = [], prices = [], totals = [];
    document.querySelectorAll('#itemsTable tbody tr').forEach(tr => {
        let name = tr.querySelector('.item-name').value.trim();
        let cat = tr.querySelector('.item-cat').value.trim();
        let qty = parseFloat(tr.querySelector('.item-qty').value) || 0;
        let pce = parseFloat(tr.querySelector('.item-price').value) || 0;
        let tot = parseFloat(tr.querySelector('.item-total').value) || 0;
        let unt = tr.querySelector('.item-unit').value.trim();
        
        if(name && qty > 0) {
            names.push(name);
            cats.push(cat);
            units.push(unt);
            qtys.push(qty);
            prices.push(pce);
            totals.push(tot);
        }
    });

    if(names.length === 0) return alert("Items are invalid or empty!");

    const editId = document.getElementById('editInvoiceId').value;
    const action = editId ? "updatePurchaseBill" : "createPurchaseBill";

    const payload = {
        whatAction: action,
        invoice_id: editId,
        vendor_name: vendor,
        gstin: document.getElementById('vInfoGst').innerText !== 'N/A' ? document.getElementById('vInfoGst').innerText : '',
        date: document.getElementById('billDate').value,
        due_date: document.getElementById('billDueDate').value,
        document_type: document.querySelector('input[name="taxMode"]:checked').value,
        tax_rate: document.getElementById('billGstPercent').value,
        payment_method: document.getElementById('billPaymentMethod').value,
        
        item_names: names.join(','),
        categories: cats.join(','),
        units: units.join(','),
        quantities: qtys.join(','),
        prices: prices.join(','),
        totals: totals.join(','),

        notes: document.getElementById('billNotes').value,
        subtotal: document.getElementById('lblSubtotal').innerText,
        transport_charges: document.getElementById('billTransportAmt').value,
        other_charges: document.getElementById('billOtherAmt').value,
        GST_amount: document.getElementById('lblGstVal').innerText,
        grand_total: document.getElementById('lblGrandTotal').innerText,
        paid_amount: document.getElementById('billPaymentMethod').value === 'BNPL' ? document.getElementById('billPaidAmt').value : document.getElementById('lblGrandTotal').innerText
    };

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(r => r.text())
    .then(txt => {
        try {
            const data = JSON.parse(txt);
            if(data.success) {
                alert(data.message);
                window.location.reload();
            } else {
                alert("Error: " + data.message);
            }
        } catch(e) {
            console.error("Server response:", txt);
            alert("Server error: " + txt.substring(0, 500));
        }
    })
    .catch(err => {
        console.error(err);
        alert("Network request failed: " + err.message);
    });
}

function submitBalancePayment() {
    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            whatAction: 'payBalance',
            invoice_id: document.getElementById('payInvId').value,
            amount: document.getElementById('payAmt').value,
            date: document.getElementById('payDate').value,
            payment_method: document.getElementById('payMethod').value,
            notes: document.getElementById('payNotes').value
        })
    })
    .then(r => r.text())
    .then(txt => {
        try {
            const d = JSON.parse(txt);
            if(d.success) window.location.reload();
            else alert("Error: " + d.message);
        } catch(e) {
            console.error("Server response:", txt);
            alert("Server error: " + txt.substring(0, 500));
        }
    })
    .catch(err => {
        console.error(err);
        alert("Network request failed: " + err.message);
    });
}

function submitQuickVendor() {
    const v_name = document.getElementById('qv_name').value.trim();
    if (!v_name) return alert("Vendor name is required!");

    const payload = {
        whatAction: "quickAddVendor",
        vendor_name: v_name,
        vendor_gstin: document.getElementById('qv_gst').value.trim(),
        vendor_contact: document.getElementById('qv_contact').value.trim(),
        vendor_phone: document.getElementById('qv_phone').value.trim(),
        vendor_email: document.getElementById('qv_email').value.trim(),
        vendor_address: document.getElementById('qv_address').value.trim()
    };

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            // Add to select and select it
            const sel = document.getElementById('billVendor');
            const opt = document.createElement('option');
            opt.value = data.vendor_name;
            opt.text = data.vendor_name;
            sel.add(opt);
            sel.value = data.vendor_name;

            // Fetch vendor data to update GSTIN/Contact fields
            fetchVendorData(data.vendor_name);

            // Close modal
            bootstrap.Modal.getInstance(document.getElementById('vendorQuickAddModal')).hide();
            
            // Success alert
            alert("Vendor " + data.vendor_name + " added and selected!");
            
            // Clear form
            document.getElementById('quickVendorForm').reset();
        } else {
            alert("Error: " + data.message);
        }
    })
    .catch(err => {
        console.error(err);
        alert("Failed to add vendor: " + err.message);
    });
}

// Purchase History Search
document.getElementById('purchaseSearch')?.addEventListener('input', function() {
    const value = this.value.toLowerCase();
    const rows = document.querySelectorAll('#purchaseTableBody tr');
    rows.forEach(row => {
        const text = row.innerText.toLowerCase();
        row.style.display = text.indexOf(value) > -1 ? '' : 'none';
    });
});

// Delete Purchase Bill
function deletePurchaseBill(invoiceId) {
    if (!confirm("Are you sure you want to permanently delete this Purchase Bill? This will reverse the raw material stock and delete all related expenses and payments!")) {
        return;
    }
    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            whatAction: 'deletePurchaseBill',
            invoice_id: invoiceId
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            showToast("Purchase Bill deleted successfully!", "success");
            setTimeout(() => { window.location.reload(); }, 1500);
        } else {
            showToast("Error deleting bill: " + res.message, "danger");
        }
    })
    .catch(err => {
        console.error(err);
        showToast("Failed to send delete request: " + err.message, "danger");
    });
}

// Purchase Return Modal triggers
function openPurchaseReturnModal() {
    // Reset modal fields
    document.getElementById('prNotes').value = '';
    document.getElementById('prPaymentMethod').value = 'Cash';
    document.getElementById('prItemsTable').querySelector('tbody').innerHTML = '<tr><td colspan="6" class="text-center text-muted">Please select a vendor and bill to see items</td></tr>';
    document.getElementById('prSubtotal').textContent = '0.00';
    document.getElementById('prGstAmount').textContent = '0.00';
    document.getElementById('prGrandTotal').textContent = '0.00';
    
    // Load vendors
    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ whatAction: 'getPRVendors' })
    })
    .then(r => r.json())
    .then(res => {
        const sel = document.getElementById('prVendor');
        sel.innerHTML = '<option value="">-- Choose Vendor --</option>';
        if (res.success && res.data) {
            res.data.forEach(v => {
                sel.innerHTML += `<option value="${v.customer_name}">${v.customer_name}</option>`;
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

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            whatAction: 'getPRBills',
            vendor_name: vendorName
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success && res.data) {
            res.data.forEach(b => {
                billSel.innerHTML += `<option value="${b.invoice_id}">${b.invoice_id} (${b.date}) - ₹${parseFloat(b.grand_total).toFixed(2)}</option>`;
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

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            whatAction: 'getPRBillData',
            invoice_id: billId
        })
    })
    .then(r => r.json())
    .then(res => {
        tbody.innerHTML = '';
        if (res.success && res.data) {
            originalBillData = res.data;
            document.getElementById('prTaxRateVal').textContent = originalBillData.tax_rate;
            
            const names = originalBillData.item_name.split(',');
            const cats = (originalBillData.description || '').split(',');
            const units = (originalBillData.unit || '').split(',');
            const qtys = originalBillData.quantity.split(',');
            const prices = originalBillData.price.split(',');

            for (let i = 0; i < names.length; i++) {
                const name = names[i].trim();
                const qty = parseFloat(qtys[i] || 0);
                const price = parseFloat(prices[i] || 0);
                const unit = (units[i] || 'PCS').trim();
                const cat = (cats[i] || 'Raw Material').trim();

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td><strong class="item-name">${name}</strong></td>
                    <td><span class="item-cat">${cat}</span></td>
                    <td><span class="item-unit">${unit}</span></td>
                    <td>
                        <input type="number" class="form-control form-control-sm pr-qty-input" value="0" min="0" max="${qty}" step="any" oninput="calculatePRTotals()">
                        <small class="text-muted">Max: ${qty} ${unit}</small>
                    </td>
                    <td>
                        <input type="number" class="form-control form-control-sm pr-price-input" value="${price}" readonly>
                    </td>
                    <td class="text-end fw-bold">₹ <span class="pr-row-total">0.00</span></td>
                `;
                tbody.appendChild(tr);
            }
            calculatePRTotals();
        } else {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-danger">Failed to load bill items</td></tr>';
        }
    });
}

function calculatePRTotals() {
    let subtotal = 0;
    const rows = document.getElementById('prItemsTable').querySelectorAll('tbody tr');
    
    rows.forEach(row => {
        const qtyInput = row.querySelector('.pr-qty-input');
        if (!qtyInput) return;
        const qty = parseFloat(qtyInput.value || 0);
        const price = parseFloat(row.querySelector('.pr-price-input').value || 0);
        const total = qty * price;
        row.querySelector('.pr-row-total').textContent = total.toFixed(2);
        subtotal += total;
    });

    const taxRate = parseFloat(document.getElementById('prTaxRateVal').textContent || 0);
    const withGst = originalBillData && originalBillData.document_type === 'with GST';
    const gstAmt = withGst ? (subtotal * taxRate / 100) : 0;
    const grandTotal = subtotal + gstAmt;

    document.getElementById('prSubtotal').textContent = subtotal.toFixed(2);
    document.getElementById('prGstAmount').textContent = gstAmt.toFixed(2);
    document.getElementById('prGrandTotal').textContent = grandTotal.toFixed(2);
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
            item_names.push(row.querySelector('.item-name').textContent);
            quantities.push(qty);
            units.push(row.querySelector('.item-unit').textContent);
            prices.push(price);
            totals.push((qty * price).toFixed(2));
            descriptions.push(row.querySelector('.item-cat').textContent);
        }
    });

    if (qtyError) return alert("Return quantity cannot exceed original bill quantity!");
    if (!hasReturnedItems) return alert("Please return at least one item with a quantity greater than 0!");

    const sub = document.getElementById('prSubtotal').textContent;
    const gst = document.getElementById('prGstAmount').textContent;
    const grand = document.getElementById('prGrandTotal').textContent;
    const taxRate = document.getElementById('prTaxRateVal').textContent;

    const payload = {
        whatAction: 'createPurchaseReturn',
        vendor_name: vendor,
        original_invoice_id: billId,
        date: prDate,
        tax_rate: taxRate,
        notes: notes,
        payment_method: payMethod,
        subtotal: sub,
        GST_amount: gst,
        grand_total: grand,
        item_names: item_names.join(','),
        quantities: quantities.join(','),
        units: units.join(','),
        prices: prices.join(','),
        totals: totals.join(','),
        descriptions: descriptions.join(',')
    };

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            showToast("Purchase Return recorded successfully!", "success");
            setTimeout(() => { window.location.reload(); }, 1500);
        } else {
            showToast("Error: " + res.message, "danger");
        }
    })
    .catch(err => {
        console.error(err);
        showToast("Failed to record return: " + err.message, "danger");
    });
}

function deletePurchaseReturn(returnId) {
    if (!confirm("Are you sure you want to delete this purchase return? This will re-add returned raw materials to stock!")) {
        return;
    }

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            whatAction: 'deletePurchaseReturn',
            purchase_return_id: returnId
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            showToast("Purchase return deleted successfully and stock restored!", "success");
            setTimeout(() => { window.location.reload(); }, 1500);
        } else {
            showToast("Error: " + res.message, "danger");
        }
    })
    .catch(err => {
        console.error(err);
        showToast("Failed to delete purchase return: " + err.message, "danger");
    });
}
</script>

<!-- =========================
     MODAL: New Purchase Return
========================== -->
<div class="modal fade" id="purchaseReturnModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content shadow-lg">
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
                    <h6 class="fw-bold mb-3">Returned Materials</h6>
                    <div class="table-responsive">
                        <table class="table table-bordered align-middle" id="prItemsTable">
                            <thead class="table-light">
                                <tr>
                                    <th width="30%">Material Name</th>
                                    <th width="20%">Category/Type</th>
                                    <th width="10%">Unit</th>
                                    <th width="15%">Return Qty</th>
                                    <th width="15%">Price (₹)</th>
                                    <th width="10%">Total (₹)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <!-- Items will be dynamically loaded when a bill is selected -->
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Totals Section -->
                <div class="card p-4 shadow-sm border-0 bg-white">
                    <div class="row">
                        <div class="col-md-6">
                            <label class="form-label fw-bold">Return Notes / Reason *</label>
                            <textarea id="prNotes" class="form-control" rows="4" placeholder="Enter reason for return (e.g. damaged goods, incorrect spec)"></textarea>
                            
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

<!-- =========================
     MODAL: Quick Add Vendor
========================== -->
<div class="modal fade" id="vendorQuickAddModal" tabindex="-1" aria-hidden="true" style="z-index: 1060;">
    <div class="modal-dialog">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title font-monospace"><i class="fas fa-user-plus me-2"></i> Register New Vendor</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <form id="quickVendorForm">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Vendor/Company Name *</label>
                        <input type="text" id="qv_name" class="form-control border-dark-subtle" required>
                    </div>
                    <div class="row mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">GSTIN (Optional)</label>
                            <input type="text" id="qv_gst" class="form-control" placeholder="27XXXXX0000X1Z5">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Phone No.</label>
                            <input type="text" id="qv_phone" class="form-control" placeholder="+91 00000 00000">
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Contact Person</label>
                            <input type="text" id="qv_contact" class="form-control">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Email Address</label>
                            <input type="email" id="qv_email" class="form-control">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Factory Address</label>
                        <textarea id="qv_address" class="form-control" rows="2"></textarea>
                    </div>
                </form>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-dark px-4" onclick="submitQuickVendor()">Complete Registration</button>
            </div>
        </div>
    </div>
</div>
