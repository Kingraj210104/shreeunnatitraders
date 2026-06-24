<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

if (isset($_GET['del_cash_transfer_id']) && is_numeric($_GET['del_cash_transfer_id'])) {
    $del_id = (int)$_GET['del_cash_transfer_id'];
    $user_id = $_SESSION['uid'];
    $conn->query("DELETE FROM retail_store_cash WHERE Id = $del_id AND user_id = '$user_id'");
    echo "<script>window.location.href='store_dashboard.php?page=billing#reports';</script>";
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    // ─── JSON API handling ───────────────────────────────────────────────
    if (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
        ob_start();
        $data = json_decode(file_get_contents("php://input"), true);
        $whatAction = $data['whatAction'] ?? '';

        // Shared settings for JSON actions
        $allowNegativeStock = 0;
        $set = $conn->query("SELECT allow_negative_stock FROM store_inventory_settings WHERE created_by='$user_name' LIMIT 1");
        if ($set && $row = $set->fetch_assoc()) {
            $allowNegativeStock = (int)$row['allow_negative_stock'];
        }

        /* =========================================
           QUICK ADVANCE DEPOSIT
        ========================================= */
        if ($whatAction === 'takeQuickAdvance') {
            $c_id = $data['customer_Id'] ?? '';
            $amount = (float)($data['amount'] ?? 0);
            $method = $data['payment_method'] ?? 'Cash';
            $notes = $data['notes'] ?? '';

            if (empty($c_id) || $amount <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid parameters']);
                exit;
            }

            // Get customer name for history (though we use ID for tracking)
            $c_res = $conn->query("SELECT name FROM customer WHERE customer_Id = '$c_id' LIMIT 1")->fetch_assoc();
            $c_name = $c_res['name'] ?? 'Unknown';

            $stmt = $conn->prepare("INSERT INTO customer_advances (customer_Id, customer_name, amount, date, type, payment_method, notes, created_for) VALUES (?, ?, ?, CURDATE(), 'Taken', ?, ?, ?)");
            $stmt->bind_param("ssdsss", $c_id, $c_name, $amount, $method, $notes, $user_name);
            
            if ($stmt->execute()) {
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Database error']);
            }
            exit;
        }

        /* =========================================
           GET CUSTOMER LEDGER (MODAL ACTION)
        ========================================= */
        if ($whatAction === 'getCustomerLedger') {
            $customerId = $data['customer_id'] ?? '';
            if (empty($customerId)) {
                echo json_encode(['success' => false, 'message' => 'Customer ID is required.']);
                exit;
            }
            
            // Fetch customer details with advance balance calculated dynamically
            $stmt = $conn->prepare("
                SELECT *, 
                       IFNULL((SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) 
                               FROM customer_advances ca 
                               WHERE ca.customer_Id COLLATE utf8mb4_general_ci = customer.customer_Id COLLATE utf8mb4_general_ci
                                 AND ca.created_for COLLATE utf8mb4_general_ci = customer.created_for COLLATE utf8mb4_general_ci), 0) as advance_balance
                FROM customer 
                WHERE customer_Id = ? AND created_for = ?
            ");
            $stmt->bind_param("ss", $customerId, $user_name);
            $stmt->execute();
            $customer = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            if (!$customer) {
                echo json_encode(['success' => false, 'message' => 'Customer not found.']);
                exit;
            }
            
            $c_name = $customer['name'];
            
            // Fetch Invoices
            $invoices = [];
            $inv_stmt = $conn->prepare("SELECT invoice_id, date, due_date, grand_total, paid_amount, balance_amount, status, document_type, created_by FROM invoice WHERE (customer_name = ? OR (customer_Id = ? AND customer_Id <> '')) AND created_for = ? ORDER BY date DESC, invoice_id DESC");
            $inv_stmt->bind_param("sss", $c_name, $customerId, $user_name);
            $inv_stmt->execute();
            $res = $inv_stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $invoices[] = $row;
            }
            $inv_stmt->close();

            // Fetch Payments / Receipts
            $payments = [];
            $pay_stmt = $conn->prepare("
                (SELECT ip.id, ip.invoice_id, ip.payment_date as date, ip.amount, ip.payment_method, 'Partial' as type, ip.notes 
                 FROM invoice_payments ip 
                 JOIN invoice i ON ip.invoice_id = i.invoice_id 
                 WHERE (i.customer_name = ? OR (i.customer_Id = ? AND i.customer_Id <> '')) AND i.created_for = ?)
                UNION ALL
                (SELECT 0 as id, i.invoice_id, i.date as date, i.paid_amount as amount, i.payment_method, 'Initial' as type, i.notes 
                 FROM invoice i 
                 WHERE (i.customer_name = ? OR (i.customer_Id = ? AND i.customer_Id <> '')) AND i.created_for = ? 
                   AND i.paid_amount > 0 
                   AND i.invoice_id NOT IN (SELECT DISTINCT invoice_id FROM invoice_payments))
                ORDER BY date DESC, id DESC
            ");
            $pay_stmt->bind_param("ssssss", $c_name, $customerId, $user_name, $c_name, $customerId, $user_name);
            $pay_stmt->execute();
            $res = $pay_stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $payments[] = $row;
            }
            $pay_stmt->close();
            
            // Calculate totals
            $total_invoiced = 0;
            $total_paid = 0;
            $net_due = 0;
            foreach ($invoices as $inv) {
                $total_invoiced += (float)$inv['grand_total'];
                $total_paid += (float)$inv['paid_amount'];
                $net_due += (float)$inv['balance_amount'];
            }
            
            // Render HTML string
            ob_start();
            ?>
            <div class="row mb-3 align-items-center bg-light p-3 rounded mx-0 border">
                <div class="col-md-7">
                    <h5 class="mb-1 text-dark fw-bold"><?= htmlspecialchars($c_name) ?></h5>
                    <p class="mb-1 text-muted small"><i class="fas fa-phone me-1"></i> <?= htmlspecialchars($customer['contact'] ?: 'N/A') ?> | <i class="fas fa-map-marker-alt me-1"></i> <?= htmlspecialchars($customer['village'] ?: 'N/A') ?>, <?= htmlspecialchars($customer['address'] ?: 'N/A') ?></p>
                </div>
                <div class="col-md-5 text-md-end mt-2 mt-md-0 d-flex flex-wrap gap-2 justify-content-md-end">
                    <div class="p-2 border rounded bg-white shadow-sm">
                        <span class="text-xs text-muted d-block uppercase fw-bold small">TOTAL INVOICED</span>
                        <span class="fw-bold text-primary">₹<?= number_format($total_invoiced, 2) ?></span>
                    </div>
                    <div class="p-2 border rounded bg-white shadow-sm">
                        <span class="text-xs text-muted d-block uppercase fw-bold small">TOTAL PAID</span>
                        <span class="fw-bold text-success">₹<?= number_format($total_paid, 2) ?></span>
                    </div>
                    <?php if ((float)($customer['advance_balance'] ?? 0) > 0): ?>
                    <div class="p-2 border rounded bg-white shadow-sm">
                        <span class="text-xs text-muted d-block uppercase fw-bold small">ADVANCE BAL</span>
                        <span class="fw-bold text-info">₹<?= number_format($customer['advance_balance'] ?? 0, 2) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="p-2 border rounded bg-white shadow-sm">
                        <span class="text-xs text-muted d-block uppercase fw-bold small">NET DUE</span>
                        <span class="fw-bold text-danger">₹<?= number_format($net_due, 2) ?></span>
                    </div>
                </div>
            </div>
            
            <!-- Tabs Navigation -->
            <ul class="nav nav-tabs mb-3" id="modalTab" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active px-4 py-2 fw-bold" id="modal-invoices-tab" data-bs-toggle="tab" data-bs-target="#modal-invoices" type="button" role="tab" aria-controls="modal-invoices" aria-selected="true">
                        <i class="fas fa-file-invoice me-2"></i> Bills & Invoices (<?= count($invoices) ?>)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link px-4 py-2 fw-bold" id="modal-payments-tab" data-bs-toggle="tab" data-bs-target="#modal-payments" type="button" role="tab" aria-controls="modal-payments" aria-selected="false">
                        <i class="fas fa-receipt me-2"></i> Payment Receipts (<?= count($payments) ?>)
                    </button>
                </li>
            </ul>
            
            <div class="tab-content" id="modalTabContent">
                <!-- Invoices Tab -->
                <div class="tab-pane fade show active" id="modal-invoices" role="tabpanel" aria-labelledby="modal-invoices-tab">
                    <div class="row g-2 mb-3 align-items-center">
                        <div class="col-sm-6">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-light"><i class="fas fa-search text-muted"></i></span>
                                <input type="text" class="form-control modal-invoice-search" placeholder="Search bills/invoices...">
                            </div>
                        </div>
                        <div class="col-sm-3">
                            <select class="form-select form-select-sm modal-invoice-status-filter">
                                <option value="All">All Statuses</option>
                                <option value="Paid">Paid</option>
                                <option value="Pending">Pending</option>
                                <option value="Overdue">Overdue</option>
                            </select>
                        </div>
                        <div class="col-sm-3">
                            <select class="form-select form-select-sm modal-invoice-type-filter">
                                <option value="All">All Types</option>
                                <option value="with GST">With GST</option>
                                <option value="without GST">Without GST</option>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive border rounded" style="max-height: 350px; overflow-y: auto;">
                        <table class="table table-hover table-striped table-bordered mb-0 align-middle small">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>Invoice ID</th>
                                    <th>Date</th>
                                    <th>Due Date</th>
                                    <th>Type</th>
                                    <th class="text-end">Grand Total</th>
                                    <th class="text-end">Paid</th>
                                    <th class="text-end">Balance</th>
                                    <th>Status</th>
                                    <th class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($invoices)): ?>
                                    <tr>
                                        <td colspan="9" class="text-center py-4 text-muted">No invoices found for this customer.</td>
                                    </tr>
                                <?php else:
                                    foreach ($invoices as $inv):
                                        $status_badge = 'bg-secondary';
                                        if ($inv['status'] === 'Paid') $status_badge = 'bg-success';
                                        elseif ($inv['status'] === 'Pending') $status_badge = 'bg-warning text-dark';
                                        elseif ($inv['status'] === 'Overdue') $status_badge = 'bg-danger';
                                ?>
                                    <tr>
                                        <td class="fw-bold"><?= htmlspecialchars($inv['invoice_id']) ?></td>
                                        <td><?= date('d-M-Y', strtotime($inv['date'])) ?></td>
                                        <td><?= date('d-M-Y', strtotime($inv['due_date'])) ?></td>
                                        <td><?= htmlspecialchars($inv['document_type']) ?></td>
                                        <td class="text-end fw-bold">₹<?= number_format($inv['grand_total'], 2) ?></td>
                                        <td class="text-end text-success fw-bold">₹<?= number_format($inv['paid_amount'], 2) ?></td>
                                        <td class="text-end text-danger fw-bold">₹<?= number_format($inv['balance_amount'], 2) ?></td>
                                        <td><span class="badge <?= $status_badge ?>"><?= htmlspecialchars($inv['status']) ?></span></td>
                                        <td>
                                            <div class="d-flex gap-1 justify-content-center">
                                                <a href="view-invoice.php?invoice_id=<?= urlencode($inv['invoice_id']) ?>" class="btn btn-outline-primary btn-sm py-1 px-2" target="_blank" title="View"><i class="fa-regular fa-eye"></i></a>
                                                <a href="view-invoice.php?invoice_id=<?= urlencode($inv['invoice_id']) ?>&download=1" class="btn btn-outline-success btn-sm py-1 px-2" target="_blank" title="Download"><i class="fa-solid fa-download"></i></a>
                                                <button type="button" class="btn btn-outline-info btn-sm py-1 px-2" onclick="printInvoice('<?= htmlspecialchars($inv['invoice_id'], ENT_QUOTES) ?>')" title="Print"><i class="fa-solid fa-print"></i></button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            
                <!-- Payments Tab -->
                <div class="tab-pane fade" id="modal-payments" role="tabpanel" aria-labelledby="modal-payments-tab">
                    <div class="row g-2 mb-3 align-items-center">
                        <div class="col-sm-8">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-light"><i class="fas fa-search text-muted"></i></span>
                                <input type="text" class="form-control modal-payment-search" placeholder="Search payment receipts...">
                            </div>
                        </div>
                        <div class="col-sm-4">
                            <select class="form-select form-select-sm modal-payment-method-filter">
                                <option value="All">All Methods</option>
                                <option value="Cash">Cash</option>
                                <option value="Digital payment">Digital payment</option>
                                <option value="Advance">Advance Deduction</option>
                                <option value="Payment gateway">Payment gateway</option>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive border rounded" style="max-height: 350px; overflow-y: auto;">
                        <table class="table table-hover table-striped table-bordered mb-0 align-middle small">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>Receipt ID</th>
                                    <th>Invoice Ref</th>
                                    <th>Payment Date</th>
                                    <th>Type</th>
                                    <th class="text-end">Amount</th>
                                    <th>Payment Method</th>
                                    <th>Notes</th>
                                    <th class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($payments)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center py-4 text-muted">No payments or receipts found for this customer.</td>
                                    </tr>
                                <?php else:
                                    foreach ($payments as $pay):
                                        $id_str = ($pay['id'] > 0) ? "TRN-" . str_pad($pay['id'], 4, '0', STR_PAD_LEFT) : "INIT-" . htmlspecialchars($pay['invoice_id']);
                                        $view_url = ($pay['type'] === 'Initial') ? "view-payment.php?invoice_id=" . urlencode($pay['invoice_id']) : "view-payment.php?id=" . urlencode($pay['id']);
                                ?>
                                    <tr>
                                        <td class="fw-bold"><?= $id_str ?></td>
                                        <td><?= htmlspecialchars($pay['invoice_id']) ?></td>
                                        <td><?= date('d-M-Y', strtotime($pay['date'])) ?></td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($pay['type']) ?></span></td>
                                        <td class="text-end fw-bold text-success">₹<?= number_format($pay['amount'], 2) ?></td>
                                        <td><?= htmlspecialchars($pay['payment_method']) ?></td>
                                        <td><small class="text-muted"><?= htmlspecialchars($pay['notes'] ?: '—') ?></small></td>
                                        <td>
                                            <div class="d-flex gap-1 justify-content-center">
                                                <a href="<?= $view_url ?>" class="btn btn-outline-primary btn-sm py-1 px-2" target="_blank" title="View Receipt"><i class="fa-regular fa-eye"></i></a>
                                                <a href="<?= $view_url ?>&download=1" class="btn btn-outline-success btn-sm py-1 px-2" target="_blank" title="Download Receipt"><i class="fa-solid fa-download"></i></a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php
            $html = ob_get_clean();
            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'html' => $html]);
            exit;
        }

        /* =========================================
           CREATE INVOICE / QUOTATION
        ========================================= */
        if ($whatAction === 'createInvoice') {
            $table   = $data['table'] ?? '';
            $docType = $data['document_type'] ?? '';

            if ($table === 'invoice') {
                $prefix = ($docType === 'with GST') ? 'INV' : 'INVWO';
            } else if ($table === 'quotation') {
                $prefix = ($docType === 'with GST') ? 'QT' : 'QTWO';
            } else {
                ob_end_clean();
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Invalid table']);
                exit;
            }

            $currentYear = date("Y");

            $conn->begin_transaction();
            try {
                // Lock & get next invoice number
                $query = "SELECT invoice_id FROM $table
                          WHERE invoice_id LIKE '$prefix-%'
                          AND created_for = ?
                          ORDER BY invoice_id DESC
                          LIMIT 1 FOR UPDATE";
                $stmt = $conn->prepare($query);
                $stmt->bind_param("s", $user_name);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($row = $result->fetch_assoc()) {
                    $parts      = explode('-', $row['invoice_id']);
                    $lastNumber = ($parts[1] === $currentYear) ? intval($parts[2]) + 1 : 1;
                } else {
                    $lastNumber = 1;
                }
                $newInvoiceId = $prefix . '-' . $currentYear . '-' . str_pad($lastNumber, 3, '0', STR_PAD_LEFT);

                // Sales ID (global counter)
                $result = $conn->query("
                    SELECT Sales_Id
                    FROM invoice
                    ORDER BY CAST(SUBSTRING(Sales_Id,5) AS UNSIGNED) DESC
                    LIMIT 1 FOR UPDATE
                ");
                $newNum = ($result && $row = $result->fetch_assoc()) ? (int)substr($row['Sales_Id'], 4) + 1 : 1;
                $newSalesId = 'SL-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

                // Payment ID (per user)
                $result = $conn->query("
                    SELECT payment_id
                    FROM invoice
                    WHERE created_for = '$user_name'
                    ORDER BY CAST(SUBSTRING(payment_id,5) AS UNSIGNED) DESC
                    LIMIT 1 FOR UPDATE
                ");
                $newNum = ($result && $row = $result->fetch_assoc()) ? (int)substr($row['payment_id'], 4) + 1 : 1;
                $newPaymentId = 'PAY-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

                // Parse items
                $itemNames   = explode(',', $data['item_names']   ?? '');
                $quantities  = explode(',', $data['quantities']  ?? '');
                $units       = explode(',', $data['units']       ?? '');
                $gstRates    = explode(',', $data['gst_rates']    ?? '');
                if (count($itemNames) !== count($quantities)) {
                    throw new Exception("Item and quantity counts do not match.");
                }

                // (No longer need to fetch allowNegativeStock here as it's moved up)

                foreach ($itemNames as $i => $itemRaw) {
                    $item = trim($itemRaw);
                    $qty  = (int)trim($quantities[$i]);
                    $unit = trim($units[$i] ?? '');
                    $item_gst = (float)($gstRates[$i] ?? 0);

                    $s = $conn->prepare("SELECT stock, gst_rate FROM retail_invetory WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ? LIMIT 1");
                    $s->bind_param("ssds", $item, $unit, $item_gst, $user_name);
                    $s->execute();
                    $res = $s->get_result();

                    if ($row = $res->fetch_assoc()) {
                        // GST Enforcement
                        $purchase_gst = (float)($row['gst_rate'] ?? 0);
                        if ($purchase_gst > 0 && ($data['document_type'] ?? '') === 'without GST') {
                            throw new Exception("Item \"$item\" was purchased with $purchase_gst% GST and cannot be sold without GST.");
                        }

                        $currentStock = (int)$row['stock'];
                        if (!$allowNegativeStock && ($currentStock - $qty < 0)) {
                            throw new Exception("Not enough stock for \"$item\". Available: $currentStock, Requested: $qty");
                        }
                    } else {
                        throw new Exception("Item \"$item\" with GST $item_gst% not found in inventory.");
                    }
                }

                // NEW: Advance Balance Verification
                if ($data['payment_method'] === 'Advance') {
                    $req_paid = isset($data['paid_amount']) ? (float)$data['paid_amount'] : 0;
                    $adv_stmt = $conn->prepare("SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) as balance FROM customer_advances WHERE customer_Id = ? AND created_for = ?");
                    $adv_stmt->bind_param("ss", $data['customer_id'], $user_name);
                    $adv_stmt->execute();
                    $avail_adv = (float)($adv_stmt->get_result()->fetch_assoc()['balance'] ?? 0);
                    
                    if ($req_paid > $avail_adv + 0.01) {
                        throw new Exception("Insufficient advance balance. Available: ₹" . number_format($avail_adv, 2));
                    }
                }

                // BNPL / partial payment logic
                $grand_total = (float)$data['grand_total'];
                $req_paid = isset($data['paid_amount']) ? (float)$data['paid_amount'] : 0;
                
                if ($data['payment_method'] === 'BNPL') {
                    $paid_amount    = $req_paid;
                    $balance_amount = $grand_total - $req_paid;
                } else {
                    $paid_amount    = ($req_paid > 0) ? $req_paid : $grand_total;
                    $balance_amount = $grand_total - $paid_amount;
                }
                
                // Auto-set status if not Refund
                $final_status = ($data['status'] ?? '') === 'Refund' ? 'Refund' : (($balance_amount <= 0.01) ? 'Completed' : 'Pending');
                
                // NEW: Determine final payment method to store
                // If paid via Advance but there's a remainder, mark as BNPL.
                $stored_payment_method = $data['payment_method'];
                if ($data['payment_method'] === 'Advance' && $balance_amount > 0.01) {
                    $stored_payment_method = 'BNPL';
                }

                $stmt = $conn->prepare("
                    INSERT INTO $table (
                        invoice_id, customer_Id, customer_name, gstin, document_type, date, due_date, tax_rate,
                        item_name, description, unit, quantity, price, total,
                        notes, subtotal, GST_amount, grand_total,
                        paid_amount, balance_amount,
                        Sales_Id, payment_id,
                        payment_method, created_by, created_for, status
                    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ");

                $gstin = strtoupper(trim($data['gstin'] ?? ''));

                $stmt->bind_param(
                    "ssssssssssssssssssssssssss",
                    $newInvoiceId,
                    $data['customer_id'],
                    $data['customer_name'],
                    $gstin,
                    $data['document_type'],
                    $data['date'],
                    $data['due_date'],
                    $data['tax_rate'],
                    $data['item_names'],
                    $data['descriptions'],
                    $data['units'],
                    $data['quantities'],
                    $data['prices'],
                    $data['totals'],
                    $data['notes'],
                    $data['subtotal'],
                    $data['GST_amount'],
                    $grand_total,
                    $paid_amount,
                    $balance_amount,
                    $newSalesId,
                    $newPaymentId,
                    $stored_payment_method,
                    $user_name,
                    $user_name,
                    $final_status
                );

                if (!$stmt->execute()) {
                    throw new Exception("Insert failed: " . $stmt->error);
                }

                // Record initial payment in history if any
                if ($paid_amount > 0) {
                    $pay_stmt = $conn->prepare("INSERT INTO invoice_payments (invoice_id, payment_date, amount, payment_method, notes) VALUES (?, ?, ?, ?, ?)");
                    $pay_notes = "Initial payment at creation" . ($data['payment_method'] === 'Advance' ? " (via Advance Balance)" : "");
                    $pay_stmt->bind_param("ssdss", $newInvoiceId, $data['date'], $paid_amount, $data['payment_method'], $pay_notes);
                    $pay_stmt->execute();
                    
                    // NEW: Debit Customer Advance if used
                    if ($data['payment_method'] === 'Advance') {
                        $adv_debit = $conn->prepare("INSERT INTO customer_advances (customer_Id, customer_name, amount, date, type, payment_method, notes, created_for) VALUES (?, ?, ?, CURDATE(), 'Refunded', 'Advance Deduction', ?, ?)");
                        $adv_notes = "Applied to Invoice: #$newInvoiceId";
                        $adv_debit->bind_param("ssdss", $data['customer_id'], $data['customer_name'], $paid_amount, $adv_notes, $user_name);
                        $adv_debit->execute();
                    }
                }

                // Update inventory (only for invoices — subtract stock)
                if ($table === 'invoice') {
                    $gstRates = explode(',', $data['gst_rates'] ?? '');
                    foreach ($itemNames as $i => $itemRaw) {
                        $item = trim($itemRaw);
                        $qty  = (int)trim($quantities[$i]);
                        $unit = trim($units[$i] ?? '');
                        $item_gst = (float)($gstRates[$i] ?? 0);

                        $upd = $conn->prepare("
                            UPDATE retail_invetory
                            SET stock = stock - ?
                            WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ?
                        ");
                        $upd->bind_param("issds", $qty, $item, $unit, $item_gst, $user_name);
                        $upd->execute();
                    }
                }

                $conn->commit();

                ob_end_clean();
                header('Content-Type: application/json');
                echo json_encode([
                    "success"    => true,
                    "invoice_id" => $newInvoiceId,
                    "message"    => "Document created successfully"
                ]);
            } catch (Exception $e) {
                $conn->rollback();
                ob_end_clean();
                header('Content-Type: application/json');
                echo json_encode([
                    "success" => false,
                    "message" => $e->getMessage()
                ]);
            }
            exit;
        }

        /* =========================================
           SALES RETURN / CREDIT NOTE
        ========================================= */
        if ($whatAction === 'createSales') {
            $table = $data['table'] ?? '';
            if ($table === 'credit_note') {
                $prefix = 'CN';
            } else if ($table === 'sales_return') {
                $prefix = 'SR';
            } else {
                echo json_encode(["success" => false, "message" => "Invalid return type"]);
                exit;
            }

            $currentYear = date("Y");

            $query = "SELECT sales_return_id FROM $table
                      WHERE sales_return_id LIKE '$prefix-%'
                      ORDER BY sales_return_id DESC
                      LIMIT 1";
            $res = $conn->query($query);
            $lastNumber = 1;
            if ($row = $res->fetch_assoc()) {
                $parts      = explode('-', $row['sales_return_id']);
                $lastNumber = ($parts[1] === $currentYear) ? intval($parts[2]) + 1 : 1;
            }
            $newId = $prefix . '-' . $currentYear . '-' . str_pad($lastNumber, 3, '0', STR_PAD_LEFT);

            $stmt = $conn->prepare("
                INSERT INTO $table (
                    sales_return_id, customer_name, original_invoice_id, date, tax_rate, notes,
                    subtotal, GST_amount, Grand_total,
                    item, description, unit, quantity, price, total, payment_method,
                    created_by, created_for
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ");

            $stmt->bind_param(
                "ssssssdddsssssssss",
                $newId,
                $data['customer_name'],
                $data['original_invoice_id'],
                $data['date'],
                $data['tax_rate'],
                $data['notes'],
                $data['subtotal'],
                $data['GST_amount'],
                $data['grand_total'],
                $data['item_names'],
                $data['descriptions'],
                $data['units'],
                $data['quantities'],
                $data['prices'],
                $data['totals'],
                $data['payment_method'],
                $user_name,
                $user_name
            );

            if ($stmt->execute()) {
                // Restore inventory for sales returns
                if ($table === 'sales_return') {
                    $items = explode(',', $data['item_names']);
                    $qtys  = explode(',', $data['quantities']);
                    $prices = explode(',', $data['prices']);
                    $units = explode(',', $data['units'] ?? '');
                    $gstRates = explode(',', $data['gst_rates'] ?? '');
                    $returned_subtotal = 0;
                    
                    foreach ($items as $i => $itemRaw) {
                        $item = trim($itemRaw);
                        $qty  = (int)trim($qtys[$i]);
                        $price = (float)trim($prices[$i]);
                        $returned_subtotal += ($qty * $price);
                        $unit = trim($units[$i] ?? 'PCS');
                        $item_gst = (float)($gstRates[$i] ?? 0);

                        $upd = $conn->prepare("
                            UPDATE retail_invetory
                            SET stock = stock + ?
                            WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ?
                        ");
                        $upd->bind_param("issds", $qty, $item, $unit, $item_gst, $user_name);
                        $upd->execute();
                    }

                    // Update Original Invoice if linked
                    $original_id = $data['original_invoice_id'] ?? '';
                    if (!empty($original_id)) {
                        $invQuery = $conn->prepare("SELECT * FROM invoice WHERE invoice_id = ? AND created_for = ?");
                        $invQuery->bind_param("ss", $original_id, $user_name);
                        $invQuery->execute();
                        $invRes = $invQuery->get_result();
                        if ($invInfo = $invRes->fetch_assoc()) {
                            $inv_items = explode(',', $invInfo['item_name']);
                            $inv_qtys = explode(',', $invInfo['quantity']);
                            $inv_prices = explode(',', $invInfo['price']);
                            $inv_totals = explode(',', $invInfo['total']);
                            
                            $new_subtotal = 0;
                            foreach ($items as $i => $ret_item) {
                                $ret_item = trim($ret_item);
                                $ret_qty = (int)trim($qtys[$i]);
                                
                                // Find this item in the invoice
                                foreach ($inv_items as $j => $inv_item) {
                                    if (trim($inv_item) === $ret_item) {
                                        $inv_qtys[$j] = (int)$inv_qtys[$j] - $ret_qty;
                                        if ($inv_qtys[$j] < 0) $inv_qtys[$j] = 0;
                                        $inv_totals[$j] = (int)$inv_qtys[$j] * (float)$inv_prices[$j];
                                        break;
                                    }
                                }
                            }
                            
                            // Re-string and recalculate
                            $final_items = implode(',', $inv_items);
                            $final_qtys = implode(',', $inv_qtys);
                            $final_totals = implode(',', $inv_totals);
                            foreach($inv_totals as $t) $new_subtotal += (float)$t;
                            
                            $tax_rate = (float)$invInfo['tax_rate'];
                            $new_gst = $new_subtotal * ($tax_rate / 100);
                            $new_grand = $new_subtotal + $new_gst;
                            $new_balance = $new_grand - (float)$invInfo['paid_amount'];
                            
                            $updInv = $conn->prepare("UPDATE invoice SET quantity = ?, total = ?, subtotal = ?, GST_amount = ?, grand_total = ?, balance_amount = ? WHERE invoice_id = ?");
                            $updInv->bind_param("ssdddds", $final_qtys, $final_totals, $new_subtotal, $new_gst, $new_grand, $new_balance, $original_id);
                            $updInv->execute();
                        }
                    }
                }

                echo json_encode(["success" => true, "message" => ucfirst(str_replace('_', ' ', $table)) . " created"]);
            } else {
                echo json_encode(["success" => false, "message" => $stmt->error]);
            }
            exit;
        }

        /* =========================================
           GET CUSTOMER INVOICES (for Sales Return)
        ========================================= */
        if ($whatAction === 'getCustomerInvoices') {
            $customerName = $data['customer_name'] ?? '';
            if (empty($customerName)) {
                ob_end_clean();
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Customer name is required']);
                exit;
            }

            // Fetch all invoices for this customer
            $stmt = $conn->prepare("
                SELECT invoice_id, customer_name, date, due_date, document_type, tax_rate,
                       item_name, description, unit, quantity, price, total,
                       notes, subtotal, GST_amount, grand_total,
                       paid_amount, balance_amount, payment_method, status
                FROM invoice
                WHERE customer_name = ? AND created_for = ?
                ORDER BY date DESC
            ");
            $stmt->bind_param("ss", $customerName, $user_name);
            $stmt->execute();
            $result = $stmt->get_result();
            $invoices = [];
            while ($row = $result->fetch_assoc()) {
                $invoices[] = $row;
            }
            $stmt->close();

            // Fetch customer details
            $custStmt = $conn->prepare("SELECT customer_Id, name, father_name, address, type, contact FROM customer WHERE name = ? AND created_for = ? LIMIT 1");
            $custStmt->bind_param("ss", $customerName, $user_name);
            $custStmt->execute();
            $custResult = $custStmt->get_result();
            $customerInfo = $custResult->fetch_assoc();
            $custStmt->close();

            ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'customer' => $customerInfo,
                'invoices' => $invoices
            ]);
            exit;
        }

        /* =========================================
           EXPORT RECORDS
        ========================================= */
        if ($whatAction === 'exportRecords') {
            $start = $data['start_date'] ?? '';
            $end   = $data['end_date']   ?? '';

            if (!$start || !$end) {
                echo json_encode(['success' => false, 'message' => 'Missing date range']);
                exit;
            }

            $q = $conn->prepare("
                SELECT invoice_id, customer_name, gstin,
                       document_type, date, due_date, tax_rate,
                       notes, subtotal, GST_amount, grand_total,
                       item_name, description, quantity, price, total
                FROM invoice
                WHERE date BETWEEN ? AND ?
                ORDER BY invoice_id
            ");
            $q->bind_param("ss", $start, $end);
            $q->execute();
            $res  = $q->get_result();
            $rows = [];
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }

            echo json_encode([
                "success" => true,
                "rows"    => $rows,
                "start"   => $start,
                "end"     => $end
            ]);
            exit;
        }

        /* =========================================
           GET CUSTOMER DETAILS
        ========================================= */
        if ($whatAction === 'getCustomerDetails') {
            $cid = $data['customer_Id'] ?? '';
            $stmt = $conn->prepare("SELECT * FROM customer WHERE customer_Id = ? AND created_for = ?");
            $stmt->bind_param("ss", $cid, $user_name);
            $stmt->execute();
            $res = $stmt->get_result();
            $cust = $res->fetch_assoc();
            $stmt->close();
            if ($cust) {
                echo json_encode(['success' => true, 'customer' => $cust]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Customer not found']);
            }
            exit;
        }

    if ($whatAction === 'getInvoiceDetails') {
            $invoice_id = $data['invoice_id'] ?? '';
            $table = $data['table'] ?? 'invoice';
            $stmt = $conn->prepare("SELECT * FROM $table WHERE invoice_id = ? AND created_for = ?");
            $stmt->bind_param("ss", $invoice_id, $user_name);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                echo json_encode(['success' => true, 'invoice' => $row]);
            } else {
                echo json_encode(['success' => false, 'message' => ucfirst($table) . ' not found']);
            }
            exit;
        }

        if ($whatAction === 'getSalesReturnDetails') {
            $id = $data['id'] ?? '';
            $table = $data['table'] ?? 'sales_return';
            $stmt = $conn->prepare("SELECT * FROM $table WHERE sales_return_id = ?");
            $stmt->bind_param("s", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                echo json_encode(['success' => true, 'details' => $row]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Record not found']);
            }
            exit;
        }

        /* =========================================
           UPDATE INVOICE
        ========================================= */
        if ($whatAction === 'updateInvoice') {
            $invoice_id = $data['invoice_id'] ?? '';
            $table = $data['table'] ?? 'invoice';
            $conn->begin_transaction();
            try {
                // 1. Fetch old invoice details to revert stock
                $stmt = $conn->prepare("SELECT item_name, quantity, document_type, paid_amount, payment_method FROM $table WHERE invoice_id = ? AND created_for = ? FOR UPDATE");
                $stmt->bind_param("ss", $invoice_id, $user_name);
                $stmt->execute();
                $old_data = $stmt->get_result()->fetch_assoc();
                if (!$old_data) throw new Exception("Invoice not found.");

                // 2. Revert stock (Only for Invoices)
                if ($table === 'invoice') {
                    $old_items = explode(',', $old_data['item_name']);
                    $old_qtys = explode(',', $old_data['quantity']);
                    foreach ($old_items as $i => $item_raw) {
                        $item = trim($item_raw);
                        $qty = (int)trim($old_qtys[$i] ?? 0);
                        $unit = trim($old_units[$i] ?? '');
                        if ($item && $qty > 0) {
                            $old_doc_type = $old_data['document_type'] ?? 'without GST';
                            $old_item_gst = 0.0;
                            if ($old_doc_type === 'with GST') {
                                $find_stmt = $conn->prepare("SELECT gst_rate FROM retail_invetory WHERE item_name = ? AND unit = ? AND inventory_of = ? AND gst_rate > 0 LIMIT 1");
                                $find_stmt->bind_param("sss", $item, $unit, $user_name);
                                $find_stmt->execute();
                                $f_res = $find_stmt->get_result()->fetch_assoc();
                                $old_item_gst = $f_res ? (float)$f_res['gst_rate'] : 18.0;
                                $find_stmt->close();
                            }
                            
                            $upd = $conn->prepare("UPDATE retail_invetory SET stock = stock + ? WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ?");
                            $upd->bind_param("issds", $qty, $item, $unit, $old_item_gst, $user_name);
                            $upd->execute();
                        }
                    }
                }

                $itemNames = explode(',', $data['item_names'] ?? '');
                $quantities = explode(',', $data['quantities'] ?? '');
                $units      = explode(',', $data['units'] ?? '');
                $gstRates   = explode(',', $data['gst_rates'] ?? '');
                foreach ($itemNames as $i => $item_raw) {
                    $item = trim($item_raw);
                    $qty = (int)trim($quantities[$i] ?? 0);
                    $unit = trim($units[$i] ?? '');
                    $item_gst = (float)($gstRates[$i] ?? 0);
                    if ($item && $qty > 0) {
                        $s = $conn->prepare("SELECT stock, gst_rate FROM retail_invetory WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ? LIMIT 1");
                        $s->bind_param("ssds", $item, $unit, $item_gst, $user_name);
                        $s->execute();
                        $res = $s->get_result();
                        if ($row = $res->fetch_assoc()) {
                            // GST Enforcement
                            $purchase_gst = (float)($row['gst_rate'] ?? 0);
                            if ($purchase_gst > 0 && ($data['document_type'] ?? '') === 'without GST') {
                                throw new Exception("Item \"$item\" was purchased with $purchase_gst% GST and cannot be sold without GST.");
                            }

                            if (!$allowNegativeStock && ($row['stock'] - $qty < 0)) {
                                throw new Exception("Not enough stock for \"$item\". Available: {$row['stock']}, Requested: $qty");
                            }
                        } else {
                            throw new Exception("Item \"$item\" with GST $item_gst% not found in inventory.");
                        }
                    }
                }

                // 3. Update the invoice record
                $grand_total = (float)($data['grand_total'] ?? 0);
                if ($data['payment_method'] === 'BNPL') {
                    $paid_amount = (float)($old_data['paid_amount'] ?? 0);
                    $balance_amount = $grand_total - $paid_amount;
                } else {
                    $paid_amount = $grand_total;
                    $balance_amount = 0;
                }

                $stmt = $conn->prepare("
                    UPDATE $table SET 
                        customer_Id = ?, customer_name = ?, gstin = ?, document_type = ?, date = ?, due_date = ?, tax_rate = ?,
                        item_name = ?, description = ?, unit = ?, quantity = ?, price = ?, total = ?,
                        notes = ?, subtotal = ?, GST_amount = ?, grand_total = ?,
                        paid_amount = ?, balance_amount = ?, payment_method = ?, status = ?
                    WHERE invoice_id = ? AND created_for = ?
                ");

                $gstin = strtoupper(trim($data['gstin'] ?? ''));
                $stmt->bind_param(
                    "sssssssssssssssssssssss",
                    $data['customer_id'], $data['customer_name'], $gstin, $data['document_type'], $data['date'], $data['due_date'], $data['tax_rate'],
                    $data['item_names'], $data['descriptions'], $data['units'], $data['quantities'], $data['prices'], $data['totals'],
                    $data['notes'], $data['subtotal'], $data['GST_amount'], $grand_total,
                    $paid_amount, $balance_amount, $data['payment_method'], $data['status'],
                    $invoice_id, $user_name
                );

                if (!$stmt->execute()) throw new Exception("Update failed: " . $stmt->error);

                // Re-evaluate status automatically if not manually set to Refund
                $final_status = $data['status'];
                if (($data['status'] ?? '') !== 'Refund') {
                    $final_status = ($balance_amount <= 0.01) ? 'Completed' : 'Pending';
                    $upd_s = $conn->prepare("UPDATE $table SET status = ? WHERE invoice_id = ?");
                    $upd_s->bind_param("ss", $final_status, $invoice_id);
                    $upd_s->execute();
                }

                // 4. Synchronize with Financial Tables
                // 4.1 Update invoice_payments (Initial payment record)
                $pay_upd = $conn->prepare("UPDATE invoice_payments SET amount = ?, payment_method = ?, payment_date = ? WHERE invoice_id = ? AND notes LIKE 'Initial payment%'");
                $pay_upd->bind_param("dsss", $paid_amount, $data['payment_method'], $data['date'], $invoice_id);
                $pay_upd->execute();

                // 4.2 Update customer_advances (Advance Deduction)
                $old_method = $old_data['payment_method'] ?? '';
                if ($old_method === 'Advance' && $data['payment_method'] !== 'Advance') {
                    // Method changed AWAY from Advance: Delete deduction record
                    $adv_del = $conn->prepare("DELETE FROM customer_advances WHERE notes LIKE ? AND type = 'Refunded' AND created_for = ?");
                    $adv_note_like = "%#$invoice_id%";
                    $adv_del->bind_param("ss", $adv_note_like, $user_name);
                    $adv_del->execute();
                } else if ($data['payment_method'] === 'Advance') {
                    // Method IS Advance: Update or Insert deduction record
                    $adv_chk = $conn->prepare("SELECT id FROM customer_advances WHERE notes LIKE ? AND type = 'Refunded' AND created_for = ? LIMIT 1");
                    $adv_note_like = "%#$invoice_id%";
                    $adv_chk->bind_param("ss", $adv_note_like, $user_name);
                    $adv_chk->execute();
                    $adv_res = $adv_chk->get_result()->fetch_assoc();
                    
                    if ($adv_res) {
                        $adv_id = $adv_res['id'];
                        $adv_upd = $conn->prepare("UPDATE customer_advances SET amount = ?, customer_Id = ?, customer_name = ? WHERE id = ?");
                        $adv_upd->bind_param("dssi", $paid_amount, $data['customer_id'], $data['customer_name'], $adv_id);
                        $adv_upd->execute();
                    } else {
                        // Create new deduction if it didn't exist before
                        $adv_ins = $conn->prepare("INSERT INTO customer_advances (customer_Id, customer_name, amount, date, type, payment_method, notes, created_for) VALUES (?, ?, ?, CURDATE(), 'Refunded', 'Advance Deduction', ?, ?)");
                        $adv_notes = "Applied to Invoice: #$invoice_id";
                        $adv_ins->bind_param("ssdss", $data['customer_id'], $data['customer_name'], $paid_amount, $adv_notes, $user_name);
                        $adv_ins->execute();
                    }
                }

                // 4.3 Update transactions (Global Ledger)
                // Map Retail payment method to Transaction enum ('Bank Transfer','Cash','UPI','Cheque','Card')
                $mapped_method = 'Cash';
                $pm = $data['payment_method'];
                if ($pm === 'Digital payment') $mapped_method = 'UPI';
                else if ($pm === 'Payment gateway') $mapped_method = 'Card';
                else if ($pm === 'Advance') $mapped_method = 'Bank Transfer';
                else if ($pm === 'Cash') $mapped_method = 'Cash';

                $trans_upd = $conn->prepare("UPDATE transactions SET Amount = ?, payment_method = ?, Status = ?, Date = ? WHERE Description LIKE ?");
                $trans_desc_like = "%$invoice_id%";
                $trans_status = ($final_status === 'Completed' || $final_status === 'Paid') ? 'Completed' : 'Pending';
                $trans_upd->bind_param("dssss", $paid_amount, $mapped_method, $trans_status, $data['date'], $trans_desc_like);
                $trans_upd->execute();

                // 5. Update Inventory with new quantities (Only for Invoices)
                if ($table === 'invoice') {
                    $itemNames = explode(',', $data['item_names'] ?? '');
                    $quantities = explode(',', $data['quantities'] ?? '');
                    $units = explode(',', $data['units'] ?? '');
                    $gstRates = explode(',', $data['gst_rates'] ?? '');
                    foreach ($itemNames as $i => $item_raw) {
                        $item = trim($item_raw);
                        $qty = (int)trim($quantities[$i] ?? 0);
                        $unit = trim($units[$i] ?? '');
                        $item_gst = (float)($gstRates[$i] ?? 0);
                        if ($item && $qty > 0) {
                            $upd = $conn->prepare("UPDATE retail_invetory SET stock = stock - ? WHERE item_name = ? AND unit = ? AND gst_rate = ? AND inventory_of = ?");
                            $upd->bind_param("issds", $qty, $item, $unit, $item_gst, $user_name);
                            $upd->execute();
                        }
                    }
                }

                $conn->commit();
                echo json_encode(["success" => true, "message" => "Invoice updated successfully"]);
            } catch (Exception $e) {
                $conn->rollback();
                echo json_encode(["success" => false, "message" => $e->getMessage()]);
            }
            exit;
        }

        if ($whatAction === 'updateSalesReturn') {
            $id = $data['sales_return_id'] ?? '';
            $table = $data['table'] ?? 'sales_return';
            
            // Re-fetch unit if it exists (for sales_return) or ignore for credit_note
            // We use a flexible query or individual queries
            if ($table === 'sales_return') {
                $stmt = $conn->prepare("UPDATE sales_return SET customer_name=?, date=?, tax_rate=?, item=?, description=?, unit=?, quantity=?, price=?, total=?, notes=?, subtotal=?, GST_amount=?, Grand_total=?, payment_method=? WHERE sales_return_id=?");
                $stmt->bind_param("ssssssssssdddds", $data['customer_name'], $data['date'], $data['tax_rate'], $data['item_names'], $data['descriptions'], $data['units'], $data['quantities'], $data['prices'], $data['totals'], $data['notes'], $data['subtotal'], $data['GST_amount'], $data['grand_total'], $data['payment_method'], $id);
            } else {
                // credit_note might not have unit, let's handle it
                $stmt = $conn->prepare("UPDATE credit_note SET customer_name=?, date=?, tax_rate=?, item=?, description=?, quantity=?, price=?, total=?, notes=?, subtotal=?, GST_amount=?, Grand_total=?, payment_method=? WHERE sales_return_id=?");
                $stmt->bind_param("sssssssssdddds", $data['customer_name'], $data['date'], $data['tax_rate'], $data['item_names'], $data['descriptions'], $data['quantities'], $data['prices'], $data['totals'], $data['notes'], $data['subtotal'], $data['GST_amount'], $data['grand_total'], $data['payment_method'], $id);
            }
            
            if ($stmt->execute()) {
                echo json_encode(["success" => true, "message" => "Record updated successfully"]);
            } else {
                echo json_encode(["success" => false, "message" => $stmt->error]);
            }
            exit;
        }

        // If we reach here → unknown action
        ob_end_clean();
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unknown action']);
        exit;
    }

    // ─── Non-JSON POST handling (bank deposit, receiving, BNPL, etc.) ─────
    if (isset($_POST['whatAction'])) {
        if ($_POST['whatAction'] === 'bankDepositEntry') {
            $date = clean($_POST['date']);
            $transferTo = clean($_POST['transferTO']);
            $amount = clean($_POST['amount']);
            $entry_type = clean($_POST['entry_type'] ?? 'Deposit');
            $notes = clean($_POST['notes'] ?? '');
            $user_id = $_SESSION['uid'];
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("INSERT INTO retail_store_cash (date, cash_deposit, cash_deposit_amount, user_id, entry_type, notes) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("ssdsss", $date, $transferTo, $amount, $user_id, $entry_type, $notes);
                $stmt->execute();
                
                $conn->commit();
                $stmt->close();
                echo "<script>window.location.href='store_dashboard.php?page=billing#reports';</script>";
                exit;
            } catch (Exception $e) {
                $conn->rollback();
                echo "<script>alert('Error: " . addslashes($e->getMessage()) . "');</script>";
                exit;
            }
        } else if ($_POST['whatAction'] === 'generateReceiving') {
            $deliveryId = clean($_POST['deliveryId']);
            $trackingId = clean($_POST['trackingId']);
            $requestId = clean($_POST['requestId']);
            $receivedDate = clean($_POST['receivedDate']);
            $receivedBy = clean($_POST['Received_by']);
            $received = "Received";
            $stmt = $conn->prepare("SELECT * FROM retail_store_stock_request WHERE request_id = ? AND delivery_id = ? AND tracking_id = ?");
            $stmt->bind_param("sss", $requestId, $deliveryId, $trackingId);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->num_rows === 0) {
                echo "<script>alert('Delivery ID or Tracking ID does not match the given Request ID.'); window.location.href='store_dashboard.php?page=billing';</script>";
                $stmt->close();
                exit;
            }
            while ($row = $result->fetch_assoc()) {
                $item_name = $row['item_name'];
                $quantity = (int) $row['quantity'];
                $updateStockStmt = $conn->prepare("UPDATE retail_invetory SET stock = stock + ? WHERE item_name = ?");
                $updateStockStmt->bind_param("is", $quantity, $item_name);
                $updateStockStmt->execute();
                $updateStockStmt->close();
            }
            $updateStmt = $conn->prepare("UPDATE retail_store_stock_request SET received_date = ?, received_by = ?, status = ? WHERE tracking_id = ?");
            $updateStmt->bind_param("ssss", $receivedDate, $receivedBy, $received, $trackingId);
            if ($updateStmt->execute()) {
                echo "<script>alert('Receiving info successfully updated.'); window.location.href='store_dashboard.php?page=billing';</script>";
            } else {
                echo "<script>alert('Error updating receiving info.'); window.location.href='store_dashboard.php?page=billing';</script>";
            }
            $stmt->close();
            $updateStmt->close();
        }
    }
}

$created_for = $_SESSION['user_name'];
$query = "SELECT i.*, c.village 
          FROM invoice i 
          LEFT JOIN customer c ON i.customer_Id = c.customer_Id 
          WHERE i.created_for = '$created_for' 
          ORDER BY i.invoice_id DESC LIMIT 10";
$loadDataValue = "All";
$loadDataText = "Show All";
if ($_SERVER["REQUEST_METHOD"] === "GET" && isset($_GET['loadData'])) {
    $loadData = $_GET['loadData'];
    if ($loadData === 'All') {
        $query = "SELECT i.*, c.village 
                  FROM invoice i 
                  LEFT JOIN customer c ON i.customer_Id = c.customer_Id 
                  WHERE i.created_for = '$created_for' 
                  ORDER BY i.invoice_id DESC";
        $loadDataValue = "Less";
        $loadDataText = "Show Less";
    }
}
?>
<?php
require_once 'database.php';
$invoices = get_billing_invoices();
$quotations = get_quotations();
$credit_notes = get_credit_notes();
$sales_returns = get_sales_returns();
$transactions = get_transactions();
$customers = get_customers();
$payment_methods = get_payment_methods();
$success_message = '';
$error_message = '';
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';
$status_filter = isset($_GET['status']) && in_array($_GET['status'], ['All', 'Paid', 'Pending', 'Overdue']) ? $_GET['status'] : 'All';
$type_filter = isset($_GET['type']) && in_array($_GET['type'], ['All', 'Retail', 'Wholesale']) ? $_GET['type'] : 'All';
$filtered_invoices = array_filter($invoices, function ($invoice) use ($search_query, $status_filter, $type_filter) {
    $matches_search = empty($search_query) ||
        stripos($invoice['id'], $search_query) !== false ||
        stripos($invoice['customer'], $search_query) !== false;
    $matches_status = $status_filter === 'All' || $invoice['status'] === $status_filter;
    $matches_type = $type_filter === 'All' || $invoice['type'] === $type_filter;
    return $matches_search && $matches_status && $matches_type;
});
$statuses = ['All', 'Paid', 'Pending', 'Overdue'];
$types = ['All', 'Retail', 'Wholesale'];
?>
<div class="main-content">
    <h1><i class="fas fa-file-invoice-dollar text-primary"></i> Store Billing System</h1>
    <p>Manage all store-related invoices, receipts, and payments</p>
    <?php if ($success_message): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($success_message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if ($error_message): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($error_message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <!-- Export Records Modal -->
    <div class="modal" id="exportRecords">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Export Records</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Click the button below to export all invoice records as a CSV file.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-success" onclick="exportTableToCSV()">Export Records</button>
                </div>
            </div>
        </div>
    </div>
    <!-- Create Invoice / Quotation Modal -->
    <div id="invoiceModal" class="modal">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content p-3">
                <div class="modal-header">
                    <button type="button" class="btn-close" onclick="closeInvoiceModal()"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <!-- Customer -->
                        <div class="col-md-4">
                            <label class="form-label">Customer:</label>
                            <select class="form-select" id="customer" required onchange="updateCustomerDetails(this.value, 'invoiceCustomerInfoCard')">
                                <option value="">Select customer</option>
                                <?php
                                $result = $conn->query("SELECT customer_Id, name FROM customer WHERE created_for = '$user_name' ORDER BY customer_Id DESC");
                                while ($row = $result->fetch_assoc()) {
                                    $cid = htmlspecialchars($row['customer_Id']);
                                    $name = htmlspecialchars($row['name']);
                                    echo "<option value='$cid'>$name ($cid)</option>";
                                }
                                ?>
                            </select>
                            <button class="btn bg-primary text-white mt-2" id="ADD">+ Add Customer</button>
                        </div>
                        <!-- Customer Info Card for Invoice Modal -->
                        <div class="col-md-8">
                            <div id="invoiceCustomerInfoCard" class="card h-100 shadow-sm border-0 bg-light" style="display:none;">
                                <div class="card-body p-3">
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <small class="text-muted d-block">Father's Name</small>
                                            <span id="invCustFather" class="fw-bold">-</span>
                                        </div>
                                        <div class="col-6">
                                            <small class="text-muted d-block">Phone</small>
                                            <span id="invCustPhone" class="fw-bold">-</span>
                                        </div>
                                        <div class="col-12">
                                            <small class="text-muted d-block">Address</small>
                                            <span id="invCustAddress" class="small">-</span>
                                        </div>
                                        <div class="col-12 mt-2" id="invCustAdvanceSection" style="display:none;">
                                            <div class="p-2 bg-success bg-opacity-10 border border-success rounded d-flex justify-content-between align-items-center">
                                                <div>
                                                    <span class="text-success small fw-bold">Available Advance:</span>
                                                    <span class="text-success fw-bold d-block">₹<span id="invCustAdvanceBalance">0.00</span></span>
                                                </div>
                                                <button type="button" class="btn btn-sm btn-success text-white fw-bold" onclick="openQuickAdvanceModal()">
                                                    <i class="fas fa-plus"></i> Take More
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- Hidden add-customer form -->
                        <div id="HiddenForm" class="card p-3 mb-4" style="display:none;">
                            <form method="POST" action="save_customer.php">
                                <div class="mb-3">
                                    <label class="form-label">Customer Name</label>
                                    <input type="text" name="customer_name" class="form-control" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Father's Name</label>
                                    <input type="text" name="father_name" class="form-control">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Village</label>
                                    <input type="text" name="village" class="form-control">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Address</label>
                                    <textarea name="address" class="form-control" rows="2"></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Type</label>
                                    <select class="form-select" name="type" required>
                                        <option value="Retail">Retail</option>
                                        <option value="Wholesale">Wholesale</option>
                                        <option value="Contractor">Contractor</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" name="customer_phone" class="form-control" maxlength="10">
                                </div>
                                <input type="submit" value="Save Customer" class="btn btn-success text-white"
                                    name="whatAction">
                            </form>
                        </div>
                        <script>
                            document.getElementById("ADD").addEventListener("click", function () {
                                const form = document.getElementById("HiddenForm");
                                form.style.display = (form.style.display === "none") ? "block" : "none";
                            });
                        </script>
                        <!-- GSTIN -->
                        <div class="col-md-4">
                            <label class="form-label">
                                Customer GSTIN:
                                <small class="text-muted">(optional)</small>
                            </label>
                            <input type="text" class="form-control text-uppercase" id="invoiceGstin" maxlength="15"
                                placeholder="e.g. 22AAAAA0000A1Z5" oninput="this.value = this.value.toUpperCase()">
                            <div id="gstinFeedback" class="invalid-feedback">
                                Invalid GSTIN format (15 alphanumeric characters)
                            </div>
                        </div>
                        <!-- Payment Method -->
                        <div class="col-md-4" id="payment_method_section">
                            <label class="form-label">Payment Method:</label>
                            <select class="form-select" id="invoicePaymentMethod" onchange="window.handleInvoiceAdvanceMethod(this.value)">
                                <option value="">Select payment method</option>
                                <option>None</option>
                                <option>Digital payment</option>
                                <option>Cash</option>
                                <option>Advance</option>
                                <option>BNPL</option>
                                <option>Payment gateway</option>
                            </select>
                        </div>
                        <!-- Status (invoices only) -->
                        <div class="col-md-4" id="status_section">
                            <label class="form-label">Status:</label>
                            <select class="form-select" id="invoiceStatus" required>
                                <option value="">Select status</option>
                                <option>Completed</option>
                                <option>Pending</option>
                                <option>Refund</option>
                            </select>
                        </div>
                    </div>
                    <!-- Document Type -->
                    <div class="mb-3">
                        <label class="form-label d-block">Document Type:</label>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="docType" value="withGST" checked
                                onchange="toggleGST()">
                            <label class="form-check-label">With GST</label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="docType" value="withoutGST"
                                onchange="toggleGST()">
                            <label class="form-check-label">Without GST</label>
                        </div>
                        <div id="gstWarning" class="alert alert-warning py-1 px-2 mt-1 small" style="display:none; font-weight:600;"></div>
                    </div>
                    <!-- Dates & Tax Rate -->
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Date:</label>
                            <input type="date" id="invoiceDate" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Due Date:</label>
                            <input type="date" id="dueDate" class="form-control">
                        </div>
                        <div class="col-md-4 gst-section">
                            <label class="form-label">Tax Rate:</label>
                            <select id="taxRate" class="form-select" onchange="updateTotals()">
                                <option value="5">GST 5%</option>
                                <option value="12">GST 12%</option>
                                <option value="18">GST 18%</option>
                                <option value="28">GST 28%</option>
                            </select>
                        </div>
                    </div>
                    <!-- Items Table -->
                    <div class="table-responsive mb-3">
                        <table class="table table-bordered" id="itemTable">
                            <thead class="table-light">
                                <tr>
                                    <th>Item</th>
                                    <th>Description</th>
                                    <th class="no-print">Purchase Rate (Internal)</th>
                                    <th>Unit</th>
                                    <th>Qty</th>
                                    <th>Price (Sale)</th>
                                    <th>Total (₹)</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                        <button class="btn btn-sm btn-outline-primary" onclick="addItem()">+ Add Item</button>
                        <button class="btn btn-sm btn-outline-primary" onclick="redirect()">+ Add Product</button>
                    </div>
                    <!-- Notes -->
                    <div class="mb-3">
                        <label class="form-label">Notes:</label>
                        <textarea class="form-control" id="textarea" placeholder="Additional notes, payment terms..."
                            rows="3"></textarea>
                    </div>
                    <!-- Totals -->
                    <div class="text-end">
                        <p>Subtotal: ₹<span id="subtotal">0.00</span></p>
                        <p class="gst-section">GST (<span id="gstPercent">18</span>%): ₹<span id="gstAmount">0.00</span></p>
                        <h5>Total: ₹<span id="totalAmount">0.00</span></h5>
                        
                        <div class="row justify-content-end mt-3">
                            <div class="col-md-4">
                                <label class="form-label fw-bold">Amount Paid Now:</label>
                                <div class="input-group">
                                    <span class="input-group-text">₹</span>
                                    <input type="number" step="0.01" id="invoicePaidAmount" class="form-control text-end border-success fw-bold" placeholder="0.00">
                                </div>
                                <small class="text-muted">Enter amount if partial payment</small>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" onclick="closeInvoiceModal()">Cancel</button>
                    <button class="btn btn-primary" onclick="collectInvoiceData()">Create Invoice</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Quick Advance Modal -->
    <div class="modal fade" id="quickAdvanceModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content shadow-lg border-0">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title fw-bold">Quick Deposit / Take Advance</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <div id="quickAdvAlert" class="alert alert-danger" style="display:none;"></div>
                    <div class="mb-3">
                        <label class="form-label text-muted small uppercase fw-bold">Amount to Take (₹)</label>
                        <input type="number" id="quickAdvAmount" class="form-control form-control-lg border-success fw-bold" placeholder="0.00" step="0.01">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small uppercase fw-bold">Payment Method</label>
                        <select id="quickAdvMethod" class="form-select">
                            <option value="Cash">Cash</option>
                            <option value="Digital payment">Digital payment</option>
                            <option value="Payment gateway">Payment gateway</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small uppercase fw-bold">Notes</label>
                        <textarea id="quickAdvNotes" class="form-control" rows="2" placeholder="e.g., Immediate deposit for invoice..."></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success text-white fw-bold px-4" onclick="submitQuickAdvance()">
                        Record Deposit
                    </button>
                </div>
            </div>
        </div>
    </div>
    <!-- Customer Ledger Modal -->
    <div class="modal fade" id="customerLedgerModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content shadow-lg border-0">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title fw-bold" id="customerLedgerModalTitle">Customer Settlement Ledger</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4" id="customerLedgerModalBody">
                    <div class="text-center py-5">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="mt-2 text-muted">Loading customer transaction history...</p>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Sales / Credit Note / Sales Return Modal -->
    <div class="modal" id="salesModal" style="display: none;">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content p-3">
                <div class="modal-header">
                    <h5 class="modal-title" id="salesModalTitle">Sales Return</h5>
                    <button type="button" class="btn-close"
                        onclick="document.getElementById('salesModal').style.display='none'"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Customer:</label>
                            <select class="form-select" id="salesCustomer" required onchange="onSalesCustomerChange()">
                                <option value="">Select customer</option>
                                <?php
                                $result = $conn->query("SELECT name FROM customer WHERE created_for = '$user_name' ORDER BY customer_Id DESC");
                                while ($row = $result->fetch_assoc()) {
                                    echo "<option>" . htmlspecialchars($row['name']) . "</option>";
                                }
                                ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Payment Method:</label>
                            <select class="form-select" id="salesPaymentMethod" required>
                                <option value="">Select payment method</option>
                                <option>Digital payment</option>
                                <option>Cash</option>
                                <option>BNPL</option>
                                <option>Payment gateway</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold">Return Date:</label>
                            <input type="date" id="salesDate" class="form-control" required>
                        </div>
                    </div>

                    <!-- Customer Info Card (shown after selection) -->
                    <div id="customerInfoCard" class="card border-info mb-3" style="display:none;">
                        <div class="card-header bg-info bg-opacity-10 d-flex justify-content-between align-items-center">
                            <strong><i class="fas fa-user me-2"></i>Customer Details</strong>
                            <span id="customerPaymentBadge" class="badge bg-primary fs-6"></span>
                        </div>
                        <div class="card-body py-2">
                            <div class="row">
                                <div class="col-md-3"><small class="text-muted">ID:</small><br><strong id="custInfoId">-</strong></div>
                                <div class="col-md-3"><small class="text-muted">Type:</small><br><strong id="custInfoType">-</strong></div>
                                <div class="col-md-3"><small class="text-muted">Contact:</small><br><strong id="custInfoContact">-</strong></div>
                                <div class="col-md-3"><small class="text-muted">Address:</small><br><strong id="custInfoAddress">-</strong></div>
                            </div>
                        </div>
                    </div>

                    <!-- Original Invoice Selector (shown after customer selection) -->
                    <div id="invoiceSelectorSection" class="mb-3" style="display:none;">
                        <label class="form-label fw-bold">Select Original Invoice:</label>
                        <select class="form-select" id="originalInvoiceSelect" onchange="onOriginalInvoiceChange()">
                            <option value="">-- Select an invoice --</option>
                        </select>
                        <div id="invoiceInfoBox" class="mt-2 p-2 bg-light rounded border" style="display:none;">
                            <div class="row">
                                <div class="col-md-3"><small class="text-muted">Invoice ID:</small><br><strong id="invInfoId">-</strong></div>
                                <div class="col-md-3"><small class="text-muted">Date:</small><br><strong id="invInfoDate">-</strong></div>
                                <div class="col-md-3"><small class="text-muted">Grand Total:</small><br><strong id="invInfoTotal" class="text-success">-</strong></div>
                                <div class="col-md-3"><small class="text-muted">Payment Method:</small><br><span id="invInfoMethod" class="badge bg-secondary">-</span></div>
                            </div>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4 gst-section">
                            <label class="form-label">Tax Rate:</label>
                            <select id="gsttaxRate" class="form-select" onchange="calculateSalesTotals()">
                                <option value="5">GST 5%</option>
                                <option value="12">GST 12%</option>
                                <option value="18">GST 18%</option>
                                <option value="28">GST 28%</option>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive mb-3">
                        <table class="table table-bordered" id="salesItemTable">
                            <thead class="table-light">
                                <tr>
                                    <th>Item</th>
                                    <th>Description</th>
                                    <th class="no-print">Purchase Rate (Internal)</th>
                                    <th>Unit</th>
                                    <th>Sold Qty</th>
                                    <th>Return Qty</th>
                                    <th>Price (Sale)</th>
                                    <th>Return Total (₹)</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                        <button class="btn btn-sm btn-outline-primary" onclick="addSalesItem()">+ Add Item</button>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes:</label>
                        <textarea class="form-control" id="salestextarea" placeholder="Return reason, condition of items..."
                            rows="3"></textarea>
                    </div>
                    <div class="text-end">
                        <p>Subtotal: ₹<span id="subTotal">0.00</span></p>
                        <p class="gst-section">GST (<span id="taxLabel">18%</span>): ₹<span id="gstTax">0.00</span></p>
                        <h5>Return Total: ₹<span id="grandTotal">0.00</span></h5>
                    </div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" onclick="closeSalesModal()">Cancel</button>
                    <button class="btn btn-primary" onclick="collectSaleseData()">Create Return</button>
                </div>
            </div>
        </div>
    </div>
    <!-- Generate Receiving Modal -->
    <div class="modal fade" id="generateReceiving" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="store_dashboard.php?page=billing" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title">Generate Receiving</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Delivery ID</label>
                            <input type="text" class="form-control" name="deliveryId" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Tracking ID</label>
                            <input type="text" class="form-control" name="trackingId" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Request ID</label>
                            <input type="text" class="form-control" name="requestId" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Date Received</label>
                            <input type="date" class="form-control" name="receivedDate" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Received By</label>
                            <input type="text" class="form-control" name="Received_by" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" name="whatAction"
                            value="generateReceiving">Generate</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- Bank Deposit Entry Modal -->
    <div class="modal fade" id="bankDepositEntry" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="store_dashboard.php?page=billing" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-exchange-alt me-2 text-primary"></i>Cash Transfer Entry (Contra)</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Transfer Type</label>
                            <select name="entry_type" class="form-select" required>
                                <option value="Deposit">Deposit to Bank (Cash Out)</option>
                                <option value="Withdrawal">Withdraw from Bank (Cash In)</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Date</label>
                            <input type="date" class="form-control" name="date" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Source / Destination (e.g. Bank/Drawer)</label>
                            <input type="text" class="form-control" name="transferTO" placeholder="e.g. Bank Account / SBI Account" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Amount (₹)</label>
                            <input type="number" step="0.01" class="form-control" name="amount" placeholder="0.00" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Remarks / Notes</label>
                            <textarea class="form-control" name="notes" placeholder="Transaction details..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" name="whatAction"
                            value="bankDepositEntry">Submit</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- BNPL Payment Modal -->
    <div class="modal fade" id="bnplPaymentModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="api_process_payment.php">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Record BNPL Payment</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body text-start">
                        <div class="mb-3 d-flex justify-content-between align-items-end">
                            <div>
                                <label class="form-label text-muted small mb-1">Due Amount</label>
                                <h4 class="text-primary mb-0">₹<span id="bnplDueAmount">0.00</span></h4>
                            </div>
                            <div id="bnplAdvanceContainer" style="display: none;">
                                <label class="form-label text-muted small mb-1">Available Advance</label>
                                <h5 class="text-success mb-0">₹<span id="bnplAdvanceBalance">0.00</span></h5>
                            </div>
                            <input type="hidden" name="invoice_id" id="bnplInvoiceId">
                        </div>
                        <input type="hidden" name="redirect" value="store_dashboard.php?page=billing">
                        
                        <div class="mb-3">
                            <label class="form-label">Action</label>
                            <select name="status" class="form-select" required onchange="const fields = document.getElementById('bnplPayFields'); fields.style.display = (this.value === 'Refund' ? 'none' : 'block');">
                                <option value="Pay">Record Payment</option>
                                <option value="Refund">Process Return/Refund</option>
                            </select>
                        </div>
                        <div id="bnplPayFields">
                            <div class="mb-3">
                                <label class="form-label">Amount Paying Now</label>
                                <input type="number" step="0.01" min="0.1" class="form-control" name="payment_amount" id="bnplPaymentInput" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Payment Method</label>
                                <select name="payment_method" id="bnplMethodSelect" class="form-select" onchange="window.updateBnplAdvanceLimit()">
                                    <option value="Cash">Cash</option>
                                    <option value="Digital payment">Digital / UPI</option>
                                    <option value="Advance">Use Advance Balance</option>
                                    <option value="Payment gateway">Card / Gateway</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Notes</label>
                                <input type="text" name="payment_notes" class="form-control" placeholder="E.g. BNPL payout from Invoices tab">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-primary">Save Payment</button>
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    <?php
    $user_id = $_SESSION['uid'];
    $today = date("Y-m-d");
    $yesterday = date("Y-m-d", strtotime("-1 day"));
    $stmt1 = $conn->prepare("SELECT opening_balance FROM retail_store_cash WHERE user_id = ? AND date = ?");
    $stmt1->bind_param("is", $user_id, $yesterday);
    $stmt1->execute();
    $opening = $stmt1->get_result()->fetch_assoc()['opening_balance'] ?? 0;
    $stmt1->close();
    $stmt2 = $conn->prepare("SELECT SUM(grand_total) AS cash_sales FROM invoice WHERE created_for = ? AND date = ? AND payment_method = 'Cash'");
    $stmt2->bind_param("ss", $created_for, $today);
    $stmt2->execute();
    $cash_sales = $stmt2->get_result()->fetch_assoc()['cash_sales'] ?? 0;
    $stmt2->close();
    $stmt3 = $conn->prepare("SELECT SUM(grand_total) AS cash_refund FROM invoice WHERE created_for = ? AND date = ? AND status = 'Refund'");
    $stmt3->bind_param("ss", $created_for, $today);
    $stmt3->execute();
    $cash_refund = $stmt3->get_result()->fetch_assoc()['cash_refund'] ?? 0;
    $stmt3->close();
    
    // Total deposits to bank
    $stmt4 = $conn->prepare("SELECT SUM(cash_deposit_amount) AS cash_deposit FROM retail_store_cash WHERE user_id = ? AND date = ? AND entry_type = 'Deposit'");
    $stmt4->bind_param("is", $user_id, $today);
    $stmt4->execute();
    $cash_deposit = $stmt4->get_result()->fetch_assoc()['cash_deposit'] ?? 0;
    $stmt4->close();

    // Total withdrawals from bank
    $stmt5 = $conn->prepare("SELECT SUM(cash_deposit_amount) AS cash_withdrawal FROM retail_store_cash WHERE user_id = ? AND date = ? AND entry_type = 'Withdrawal'");
    $stmt5->bind_param("is", $user_id, $today);
    $stmt5->execute();
    $cash_withdrawal = $stmt5->get_result()->fetch_assoc()['cash_withdrawal'] ?? 0;
    $stmt5->close();

    $current_cash_in_hand = $opening + $cash_sales - $cash_refund - $cash_deposit + $cash_withdrawal;
    ?>
    <!-- Tabs -->
    <ul class="nav nav-tabs mb-4" id="billingTabs" role="tablist">
        <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#invoices"
                type="button">Invoices</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#quotations"
                type="button">Quotations</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#credit-notes"
                type="button">Credit Notes</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#sales-returns"
                type="button">Sales Returns</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#payments"
                type="button">Payments</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#reports"
                type="button">Reports</button></li>
    </ul>
    <div class="tab-content" id="billingTabContent">
        <!-- =================== INVOICES TAB =================== -->
        <div class="tab-pane fade show active" id="invoices" role="tabpanel">
            <!-- Quick Actions -->
            <div class="row row-cols-1 row-cols-md-3 g-3 mb-4">
                <div class="col">
                    <button type="button"
                        class="btn btn-outline-primary w-100 h-100 py-4 d-flex flex-column align-items-center gap-2"
                        onclick="openInvoiceModal(event)" id="invoice2">
                        <i class="fas fa-file-invoice fa-2x"></i><span>Create Store Invoice</span>
                    </button>
                </div>
                <div class="col">
                    <button type="button"
                        class="btn btn-outline-primary w-100 h-100 py-4 d-flex flex-column align-items-center gap-2"
                        data-bs-toggle="modal" data-bs-target="#generateReceiving">
                        <i class="fas fa-receipt fa-2x"></i><span>Generate Receiving</span>
                    </button>
                </div>
                <div class="col">
                    <button type="button" data-bs-toggle="modal" data-bs-target="#exportRecords"
                        class="btn btn-outline-primary w-100 h-100 py-4 d-flex flex-column align-items-center gap-2">
                        <i class="fas fa-download fa-2x"></i><span>Export Records</span>
                    </button>
                </div>
            </div>
            <!-- Search, GSTIN search, and filters -->
            <?php
            $village_dues = [];
            $v_due_res = $conn->query("
                SELECT COALESCE(NULLIF(TRIM(c.village), ''), 'No Village Specified') as village, SUM(i.balance_amount) as total_due
                FROM invoice i
                JOIN customer c ON i.customer_Id = c.customer_Id
                WHERE i.created_for = '$user_name' AND i.balance_amount > 0 AND i.status = 'Pending'
                GROUP BY c.village
            ");
            if ($v_due_res) {
                while ($v_row = $v_due_res->fetch_assoc()) {
                    $village_dues[$v_row['village']] = (float)$v_row['total_due'];
                }
            }
            ?>
            <div class="d-flex flex-column flex-md-row gap-3 align-items-md-center mb-4 flex-wrap">
                <!-- Text search -->
                <div class="flex-grow-1">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0"><i class="fas fa-search"></i></span>
                        <input type="text" class="form-control border-start-0 table-search" data-table="invoice_table"
                            placeholder="Search customer, invoice ID..." />
                    </div>
                </div>
                <!-- GSTIN search -->
                <div style="min-width: 220px;">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0">
                            <i class="fas fa-id-card"></i>
                        </span>
                        <input type="text" id="gstinSearchInput" class="form-control border-start-0 text-uppercase"
                            maxlength="15" placeholder="Search by GSTIN..."
                            oninput="this.value = this.value.toUpperCase(); searchByGstin(this.value)">
                    </div>
                </div>
                <!-- Village Filter -->
                <div style="min-width: 220px;">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0">
                            <i class="fas fa-house-chimney text-muted"></i>
                        </span>
                        <select id="villageFilterInput" class="form-select border-start-0" onchange="filterByVillage(this.value)">
                            <option value="">All Villages...</option>
                            <?php
                            $villages_res = $conn->query("SELECT DISTINCT village FROM customer WHERE created_for = '$user_name' AND TRIM(village) != '' ORDER BY village ASC");
                            if ($villages_res) {
                                while ($v_row = $villages_res->fetch_assoc()) {
                                    $v_esc = htmlspecialchars($v_row['village']);
                                    echo "<option value='$v_esc'>$v_esc</option>";
                                }
                            }
                            ?>
                        </select>
                    </div>
                </div>
                <!-- Status Filter -->
                <div style="min-width: 180px;">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0">
                            <i class="fas fa-circle-check text-muted"></i>
                        </span>
                        <select id="statusFilterInput" class="form-select border-start-0" onchange="applyMainFilters()">
                            <option value="All">All Statuses</option>
                            <option value="Completed">Completed / Paid</option>
                            <option value="Pending">Pending</option>
                            <option value="Refund">Refund</option>
                        </select>
                    </div>
                </div>
                <!-- Village Dues Badge -->
                <div id="villageDueBadgeContainer" style="display:none;">
                    <span id="villageDueBadge" class="badge bg-danger bg-opacity-10 text-danger border border-danger px-3 py-2 fs-6 fw-bold"></span>
                </div>
                <!-- Filter buttons -->
                <div class="d-flex gap-2 flex-wrap">
                    <button class="btn btn-outline-primary gst-filter" data-type="with GST"
                        data-table="invoice_table">With GST</button>
                    <button class="btn btn-outline-primary gst-filter" data-type="without GST"
                        data-table="invoice_table">Without GST</button>
                    <button class="btn btn-outline-danger reset-filters" data-table="invoice_table">Remove
                        Filters</button>
                </div>
                <button type="button" class="btn btn-primary btn-sm" onclick="openInvoiceModal(event)" id="invoice">
                    <i class="fas fa-file-invoice me-1"></i> Create Invoice
                </button>
            </div>
            <script>
                let activeGstFilter = 'all';

                function applyMainFilters() {
                    const table = document.getElementById('invoice_table');
                    if (!table) return;

                    const searchText = (document.querySelector(".table-search[data-table='invoice_table']").value || '').toLowerCase().trim();
                    const gstinText = (document.getElementById('gstinSearchInput').value || '').toLowerCase().trim();
                    const villageVal = (document.getElementById('villageFilterInput').value || '').toLowerCase().trim();
                    const statusVal = (document.getElementById('statusFilterInput').value || '').toLowerCase().trim();
                    const paymentMethodVal = (document.getElementById('paymentMethodFilter').value || '').toLowerCase().trim();

                    const rows = table.querySelectorAll('tbody tr');

                    rows.forEach(row => {
                        // 1. Text Search (matches customer name, invoice ID, sales ID, payment ID, or items)
                        const invoiceId = (row.children[0]?.innerText || '').toLowerCase();
                        const salesId = (row.children[1]?.innerText || '').toLowerCase();
                        const customerName = (row.children[3]?.innerText || '').toLowerCase();
                        const itemName = (row.children[9]?.innerText || '').toLowerCase();
                        
                        const matchesSearch = !searchText || 
                            invoiceId.includes(searchText) || 
                            salesId.includes(searchText) || 
                            customerName.includes(searchText) || 
                            itemName.includes(searchText);

                        // 2. GSTIN Search
                        const gstinCell = (row.children[5]?.innerText || '').toLowerCase();
                        const matchesGstin = !gstinText || gstinCell.includes(gstinText);

                        // 3. Village Filter
                        const rowVillage = (row.getAttribute("data-village") || '').toLowerCase();
                        const matchesVillage = !villageVal || rowVillage === villageVal;

                        // 4. Status Filter
                        const statusCell = (row.children[21]?.innerText || '').toLowerCase();
                        let matchesStatus = false;
                        if (statusVal === 'all') {
                            matchesStatus = true;
                        } else if (statusVal === 'completed') {
                            matchesStatus = (statusCell === 'completed' || statusCell === 'paid');
                        } else {
                            matchesStatus = statusCell === statusVal;
                        }

                        // 5. Payment Method Filter
                        const paymentMethodCell = (row.children[19]?.innerText || '').toLowerCase();
                        const matchesPaymentMethod = paymentMethodVal === 'all' || paymentMethodCell === paymentMethodVal;

                        // 6. GST Filter
                        const docTypeCell = (row.children[7]?.innerText || '').toLowerCase();
                        const matchesGst = activeGstFilter === 'all' || docTypeCell === activeGstFilter;

                        if (matchesSearch && matchesGstin && matchesVillage && matchesStatus && matchesPaymentMethod && matchesGst) {
                            row.style.display = "";
                        } else {
                            row.style.display = "none";
                        }
                    });

                    recalcFilteredGrandTotal();
                }

                document.addEventListener("DOMContentLoaded", () => {
                    // Live text search
                    document.querySelectorAll(".table-search").forEach(input => {
                        input.addEventListener("input", () => {
                            const tableId = input.dataset.table;
                            if (tableId === 'invoice_table') {
                                applyMainFilters();
                            } else {
                                const value = input.value.toLowerCase();
                                document.querySelectorAll(`#${tableId} tbody tr`).forEach(row => {
                                    row.style.display = row.textContent.toLowerCase().includes(value) ? "" : "none";
                                });
                            }
                        });
                    });
                    
                    // GST type filter
                    document.querySelectorAll(".gst-filter").forEach(button => {
                        button.addEventListener("click", () => {
                            const type = button.dataset.type.toLowerCase();
                            
                            if (activeGstFilter === type) {
                                activeGstFilter = 'all';
                                button.classList.replace('btn-primary', 'btn-outline-primary');
                            } else {
                                activeGstFilter = type;
                                document.querySelectorAll(".gst-filter").forEach(b => {
                                    if (b === button) {
                                        b.classList.replace('btn-outline-primary', 'btn-primary');
                                    } else {
                                        b.classList.replace('btn-primary', 'btn-outline-primary');
                                    }
                                });
                            }
                            applyMainFilters();
                        });
                    });
                    
                    // Remove all filters
                    document.querySelectorAll(".reset-filters").forEach(button => {
                        button.addEventListener("click", () => {
                            const tableId = button.dataset.table;
                            if (tableId === 'invoice_table') {
                                document.querySelector(".table-search[data-table='invoice_table']").value = "";
                                document.getElementById('gstinSearchInput').value = "";
                                document.getElementById('villageFilterInput').value = "";
                                document.getElementById('statusFilterInput').value = "All";
                                document.getElementById('paymentMethodFilter').value = "All";
                                activeGstFilter = 'all';
                                document.querySelectorAll(".gst-filter").forEach(b => {
                                    b.classList.replace('btn-primary', 'btn-outline-primary');
                                });
                                const vBadge = document.getElementById('villageDueBadgeContainer');
                                if (vBadge) vBadge.style.display = "none";
                                applyMainFilters();
                            } else {
                                document.querySelectorAll(`#${tableId} tbody tr`).forEach(row => row.style.display = "");
                                document.querySelectorAll(`.table-search[data-table='${tableId}']`).forEach(i => i.value = "");
                            }
                        });
                    });

                    // Dynamic modal filtering via event delegation
                    const modalBody = document.getElementById('customerLedgerModalBody');
                    if (modalBody) {
                        modalBody.addEventListener('input', function(e) {
                            if (e.target.classList.contains('modal-invoice-search')) {
                                applyModalInvoiceFilters(e.target);
                            }
                            if (e.target.classList.contains('modal-payment-search')) {
                                applyModalPaymentFilters(e.target);
                            }
                        });
                        modalBody.addEventListener('change', function(e) {
                            if (e.target.classList.contains('modal-invoice-status-filter') || e.target.classList.contains('modal-invoice-type-filter')) {
                                const searchEl = modalBody.querySelector('.modal-invoice-search');
                                applyModalInvoiceFilters(searchEl);
                            }
                            if (e.target.classList.contains('modal-payment-method-filter')) {
                                const searchEl = modalBody.querySelector('.modal-payment-search');
                                applyModalPaymentFilters(searchEl);
                            }
                        });
                    }

                    // Auto-apply filters from URL
                    const urlParams = new URLSearchParams(window.location.search);
                    const status = urlParams.get('status');
                    const period = urlParams.get('period');
                    const searchInput = document.querySelector(".table-search[data-table='invoice_table']");
                    
                    if (status && searchInput) {
                        searchInput.value = status;
                        applyMainFilters();
                    } else if (period === 'this_month' && searchInput) {
                        const d = new Date();
                        const monthShort = d.toLocaleString('en-us', { month: 'short' });
                        const year = d.getFullYear();
                        searchInput.value = monthShort + '-' + year;
                        applyMainFilters();
                    }
                });

                function applyModalInvoiceFilters(searchEl) {
                    if (!searchEl) return;
                    const query = searchEl.value.toLowerCase().trim();
                    const modalBody = document.getElementById('customerLedgerModalBody');
                    const statusVal = modalBody.querySelector('.modal-invoice-status-filter').value.toLowerCase();
                    const typeVal = modalBody.querySelector('.modal-invoice-type-filter').value.toLowerCase();
                    
                    const rows = modalBody.querySelectorAll('#modal-invoices tbody tr');
                    if (rows.length === 1 && rows[0].querySelector('td[colspan]')) return; // No records row

                    rows.forEach(row => {
                        const textMatch = !query || row.textContent.toLowerCase().includes(query);
                        const statusCell = row.children[7]?.innerText.trim().toLowerCase() || '';
                        const statusMatch = statusVal === 'all' || statusCell === statusVal;
                        const typeCell = row.children[3]?.innerText.trim().toLowerCase() || '';
                        const typeMatch = typeVal === 'all' || typeCell === typeVal;

                        if (textMatch && statusMatch && typeMatch) {
                            row.style.setProperty('display', '', 'important');
                        } else {
                            row.style.setProperty('display', 'none', 'important');
                        }
                    });
                }

                function applyModalPaymentFilters(searchEl) {
                    if (!searchEl) return;
                    const query = searchEl.value.toLowerCase().trim();
                    const modalBody = document.getElementById('customerLedgerModalBody');
                    const methodVal = modalBody.querySelector('.modal-payment-method-filter').value.toLowerCase();
                    
                    const rows = modalBody.querySelectorAll('#modal-payments tbody tr');
                    if (rows.length === 1 && rows[0].querySelector('td[colspan]')) return; // No records row

                    rows.forEach(row => {
                        const textMatch = !query || row.textContent.toLowerCase().includes(query);
                        const methodCell = row.children[5]?.innerText.trim().toLowerCase() || '';
                        let methodMatch = false;
                        if (methodVal === 'all') {
                            methodMatch = true;
                        } else if (methodVal === 'advance') {
                            methodMatch = methodCell.includes('advance');
                        } else {
                            methodMatch = methodCell === methodVal;
                        }

                        if (textMatch && methodMatch) {
                            row.style.setProperty('display', '', 'important');
                        } else {
                            row.style.setProperty('display', 'none', 'important');
                        }
                    });
                }

                function searchByGstin(value) {
                    applyMainFilters();
                }

                const villageDues = <?php echo json_encode($village_dues); ?>;
                function filterByVillage(village) {
                    const badgeContainer = document.getElementById('villageDueBadgeContainer');
                    const badge = document.getElementById('villageDueBadge');
                    if (village && villageDues[village]) {
                        badge.innerText = `Total Due in ${village}: ₹` + parseFloat(villageDues[village]).toLocaleString('en-IN', {minimumFractionDigits: 2});
                        badgeContainer.style.display = 'block';
                    } else if (village) {
                        badge.innerText = `Total Due in ${village}: ₹0.00`;
                        badgeContainer.style.display = 'block';
                    } else {
                        badgeContainer.style.display = 'none';
                    }
                    applyMainFilters();
                }
            </script>
           
            <?php
            $hasDeletePermission = false;
            $permStmt = $conn->prepare("SELECT Permission FROM user_management WHERE User_Name = ?");
            $permStmt->bind_param("s", $user_name);
            $permStmt->execute();
            $permRow = $permStmt->get_result()->fetch_assoc();
            $permStmt->close();
            if ($permRow) {
                $perms = json_decode($permRow['Permission'], true);
                $hasDeletePermission = is_array($perms) && in_array('Delete', $perms);
            }
            ?>
            <!-- Invoices Table -->
            <div class="card shadow-sm mb-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0">Store Invoices</h5>
                        <form action="billing.php" method="get">
                            <button type="submit" name="loadData" value="<?= $loadDataValue ?>"
                                class="btn btn-outline-primary btn-sm"><?= $loadDataText ?></button>
                        </form>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover" id="invoice_table">
                            <thead>
                                <tr>
                                    <th>Invoice ID</th>
                                    <th>Sales ID</th>
                                    <th>Payment ID</th>
                                    <th>Customer</th>
                                    <th>Date</th>
                                    <th>GSTIN</th>
                                    <th>Due Date</th>
                                    <th>Document Type</th>
                                    <th>Tax Rate</th>
                                    <th>Items</th>
                                    <th>Description</th>
                                    <th>Quantity</th>
                                    <th>Unit</th>
                                    <th>Price per Unit</th>
                                    <th>Notes</th>
                                    <th>GST Amount</th>
                                    <th>Grand Total</th>
                                    <th>Paid</th>
                                    <th>Balance</th>
                                    <th>Payment Method</th>
                                    <th>Created By</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $result = $conn->query($query);
                                if ($result && $result->num_rows > 0) {
                                    while ($row = $result->fetch_assoc()) {
                                        $village = htmlspecialchars($row['village'] ?? '');
                                        $gstin = htmlspecialchars($row['gstin'] ?? '');
                                        echo "<tr data-village=\"$village\">";
                                        echo "<td>" . htmlspecialchars($row['invoice_id']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['Sales_Id']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['payment_id']) . "</td>";
                                        $c_id = htmlspecialchars($row['customer_Id'] ?? '');
                                        if ($c_id) {
                                            $c_name_escaped = htmlspecialchars($row['customer_name'], ENT_QUOTES);
                                            echo "<td><a href='#' onclick=\"openCustomerLedgerModal('$c_id', '$c_name_escaped', event)\" class='text-decoration-none fw-bold text-primary hover-underline' title='View Settlement Ledger'><i class='fas fa-user-circle me-1'></i>" . htmlspecialchars($row['customer_name']) . "</a></td>";
                                        } else {
                                            echo "<td>" . htmlspecialchars($row['customer_name']) . "</td>";
                                        }
                                        echo "<td>" . date('d-M-Y', strtotime($row['date'])) . "</td>";
                                        echo "<td>" . ($gstin
                                            ? "<span class='badge bg-secondary font-monospace'>$gstin</span>"
                                            : "<span class='text-muted'>—</span>") . "</td>";
                                        echo "<td>" . date('d-M-Y', strtotime($row['due_date'])) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['document_type']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['tax_rate']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['item_name']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['description']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['quantity']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['unit'] ?? '-') . "</td>";
                                        $priceVal = $row['price'] ?? '';
                                        $priceClean = str_replace(',', ', ₹', $priceVal);
                                        echo "<td>₹" . htmlspecialchars($priceClean) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['notes']) . "</td>";
                                        echo "<td>₹" . number_format($row['GST_amount'], 2) . "</td>";
                                        echo "<td>₹" . number_format($row['grand_total'], 2) . "</td>";
                                        echo "<td>₹" . number_format($row['paid_amount'], 2) . "</td>";
                                        echo "<td>₹" . number_format($row['balance_amount'], 2) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['payment_method']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['created_by']) . "</td>";
                                        echo "<td>" . htmlspecialchars($row['status']) . "</td>";
                                        echo "<td><div class='d-flex gap-2'>";
                                        echo "<button type='button' class='btn btn-outline-warning btn-sm' onclick=\"editInvoice('" . htmlspecialchars($row['invoice_id'], ENT_QUOTES) . "')\"><i class='fa-regular fa-pen-to-square'></i></button>";
                                        echo "<a href='view-invoice.php?invoice_id=" . urlencode($row['invoice_id']) . "' class='btn btn-outline-primary btn-sm' target='_blank'><i class='fa-regular fa-eye'></i></a>";
                                        echo "<a href='view-invoice.php?invoice_id=" . urlencode($row['invoice_id']) . "&download=1' class='btn btn-outline-success btn-sm' target='_blank'><i class='fa-solid fa-download'></i></a>";
                                        echo "<button type='button' class='btn btn-outline-primary btn-sm' onclick=\"printInvoice('" . htmlspecialchars($row['invoice_id'], ENT_QUOTES) . "')\"><i class='fa-solid fa-print'></i></button>";
                                        if ($row['payment_method'] === 'BNPL' && (float)$row['balance_amount'] > 0 && $row['status'] !== 'Refund') {
                                            echo "<button type='button'
                                                 class='btn btn-outline-success btn-sm'
                                                 onclick=\"openBnplPaymentModal('" . htmlspecialchars($row['invoice_id'], ENT_QUOTES) . "', " . (float)$row['balance_amount'] . ")\">
                                                 <i class='fa-solid fa-hand-holding-dollar'></i> Pay
                                               </button>";
                                        }
                                        if ((float)$row['balance_amount'] < 0 && $row['status'] !== 'Refund') {
                                            echo "<button type='button'
                                                 class='btn btn-outline-danger btn-sm'
                                                 onclick=\"openRefundModal('" . htmlspecialchars($row['invoice_id'], ENT_QUOTES) . "', " . abs((float)$row['balance_amount']) . ")\">
                                                 <i class='fa-solid fa-undo'></i> Refund
                                               </button>";
                                        }
                                        if ($hasDeletePermission && $row['status'] !== 'Refund'): ?>
                                            <form method="post" action=""
                                                onsubmit="return confirm('Are you sure you want to cancel this invoice?');">
                                                <input type="hidden" name="invoice_id"
                                                    value="<?= htmlspecialchars($row['invoice_id']) ?>">
                                                <button type="submit" name="cancelInvoice" class="btn btn-danger btn-sm">
                                                    <i class="fa-solid fa-xmark"></i> Cancel
                                                </button>
                                            </form>
                                        <?php endif;
                                        echo '</div></td></tr>';
                                    }
                                } else {
                                    echo "<tr><td colspan='22' class='text-center'>No transactions found</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <!-- END INVOICES TABLE -->
        <!-- Filtered Total and Other Invoice Controls -->
        <div class="d-flex justify-content-end align-items-center mt-2 gap-3">
            <select class="form-select" id="paymentMethodFilter" style="max-width:220px;">
                <option value="All">All Methods</option>
                <option value="Cash">Cash</option>
                <option value="Digital payment">Digital payment</option>
                <option value="BNPL">BNPL</option>
                <option value="Payment gateway">Payment gateway</option>
            </select>
            <div>
                <strong>Filtered Grand Total: </strong>
                <span id="filteredGrandTotal">0.00</span>
            </div>
        </div>
        <?php
        if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['cancelInvoice']) && $hasDeletePermission) {
            $invoice_id = $conn->real_escape_string($_POST['invoice_id']);
            $fetchStmt = $conn->prepare("SELECT item_name, quantity FROM invoice WHERE invoice_id = ? AND created_for = ?");
            $fetchStmt->bind_param("ss", $invoice_id, $user_name);
            $fetchStmt->execute();
            $invoiceRow = $fetchStmt->get_result()->fetch_assoc();
            $fetchStmt->close();
            if ($invoiceRow) {
                $itemNames = explode(",", $invoiceRow['item_name']);
                $quantities = explode(",", $invoiceRow['quantity']);
                $stmt = $conn->prepare("UPDATE invoice SET grand_total = -grand_total, status = 'Refund' WHERE invoice_id = ? AND created_for = ?");
                $stmt->bind_param("ss", $invoice_id, $user_name);
                if ($stmt->execute()) {
                    for ($i = 0; $i < count($itemNames); $i++) {
                        $item = trim($itemNames[$i]);
                        $qty = intval($quantities[$i]);
                        if ($item && $qty > 0) {
                            $latestStmt = $conn->prepare("SELECT Id FROM retail_invetory WHERE item_name = ? AND inventory_of = ? ORDER BY last_updated DESC, Id DESC LIMIT 1");
                            $latestStmt->bind_param("ss", $item, $user_name);
                            $latestStmt->execute();
                            $latestRow = $latestStmt->get_result()->fetch_assoc();
                            $latestStmt->close();
                            if ($latestRow) {
                                $updStmt = $conn->prepare("UPDATE retail_invetory SET stock = stock + ? WHERE Id = ?");
                                $updStmt->bind_param("is", $qty, $latestRow['Id']);
                                $updStmt->execute();
                                $updStmt->close();
                            }
                        }
                    }
                    echo "<script>alert('Invoice cancelled successfully!'); window.location.href = window.location.href;</script>";
                } else {
                    echo "<script>alert('Error cancelling invoice: " . addslashes($conn->error) . "');</script>";
                }
                $stmt->close();
            }
        }
        ?>
        </div><!-- END INVOICES TAB -->
        <!-- Quotations Tab -->
        <div class="tab-pane fade" id="quotations" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h5>Manage Quotations</h5>
                <button type="button" class="btn btn-primary btn-sm" onclick="openInvoiceModal(event)" id="quotation">
                    <i class="fas fa-plus me-1"></i> Create Quotation
                </button>
            </div>
            <div class="card shadow-sm">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Customer</th>
                                    <th>Date</th>
                                    <th>Due Date</th>
                                    <th>Document Type</th>
                                    <th>Tax Rate</th>
                                    <th>Items</th>
                                    <th>Description</th>
                                    <th>Quantity</th>
                                    <th>Unit</th>
                                    <th>Notes</th>
                                    <th>GST Amount</th>
                                    <th>Grand Total</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $result = $conn->query("SELECT * FROM quotation WHERE created_for = '$user_name' ORDER BY invoice_id DESC");
                                if ($result && $result->num_rows > 0) {
                                    while ($row = $result->fetch_assoc()) {
                                        echo "<tr>
                                        <td>" . htmlspecialchars($row['invoice_id']) . "</td>
                                        <td>" . htmlspecialchars($row['customer_name']) . "</td>
                                        <td>" . date('d-M-Y', strtotime($row['date'])) . "</td>
                                        <td>" . date('d-M-Y', strtotime($row['due_date'])) . "</td>
                                        <td>" . htmlspecialchars($row['document_type']) . "</td>
                                        <td>" . htmlspecialchars($row['tax_rate']) . "</td>
                                        <td>" . htmlspecialchars($row['item_name']) . "</td>
                                        <td>" . htmlspecialchars($row['description']) . "</td>
                                        <td>" . htmlspecialchars($row['quantity']) . "</td>
                                        <td>" . htmlspecialchars($row['unit'] ?? '-') . "</td>
                                        <td>" . htmlspecialchars($row['notes']) . "</td>
                                        <td>₹" . number_format($row['GST_amount'], 2) . "</td>
                                        <td>₹" . number_format($row['grand_total'], 2) . "</td>
                                        <td><div class='d-flex gap-2'>
                                            <button type='button' class='btn btn-outline-warning btn-sm' onclick=\"editInvoice('" . htmlspecialchars($row['invoice_id'], ENT_QUOTES) . "', 'quotation')\"><i class='fa-regular fa-pen-to-square'></i></button>
                                            <a href='view-invoice.php?type=quotation&invoice_id=" . urlencode($row['invoice_id']) . "' class='btn btn-outline-primary btn-sm' target='_blank'><i class='fa-regular fa-eye'></i></a>
                                            <a href='view-invoice.php?type=quotation&invoice_id=" . urlencode($row['invoice_id']) . "&download=1' class='btn btn-outline-success btn-sm' target='_blank'><i class='fa-solid fa-download'></i></a>
                                            <button class='btn btn-outline-primary btn-sm' onclick=\"printInvoice('" . htmlspecialchars($row['invoice_id'], ENT_QUOTES) . "', 'quotation')\"><i class='fa-solid fa-print'></i></button>
                                        </div></td>
                                    </tr>";
                                    }
                                } else {
                                    echo "<tr><td colspan='14' class='text-center'>No quotations found</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <!-- Credit Notes Tab -->
        <div class="tab-pane fade" id="credit-notes" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h5>Manage Credit Notes</h5>
                <button type="button" class="btn btn-primary btn-sm" onclick="openSalesModal(event)" id="credit_note">
                    <i class="fas fa-plus me-1"></i> Issue Credit Note
                </button>
            </div>
            <div class="card shadow-sm">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Customer</th>
                                    <th>Date</th>
                                    <th>Tax Rate</th>
                                    <th>Items</th>
                                    <th>Description</th>
                                    <th>Quantity</th>
                                    <th>Unit</th>
                                    <th>Notes</th>
                                    <th>GST Amount</th>
                                    <th>Grand Total</th>
                                    <th>Payment Method</th>
                                    <th>Created By</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $result = $conn->query("SELECT * FROM credit_note WHERE created_for = '$created_for' ORDER BY sales_return_id DESC");
                                if ($result && $result->num_rows > 0) {
                                    while ($row = $result->fetch_assoc()) {
                                        echo "<tr>
                                        <td>" . htmlspecialchars($row['sales_return_id']) . "</td>
                                        <td>" . htmlspecialchars($row['customer_name']) . "</td>
                                        <td>" . date('d-M-Y', strtotime($row['date'])) . "</td>
                                        <td>" . htmlspecialchars($row['tax_rate']) . "</td>
                                        <td>" . htmlspecialchars($row['item']) . "</td>
                                        <td>" . htmlspecialchars($row['description']) . "</td>
                                        <td>" . htmlspecialchars($row['quantity']) . "</td>
                                        <td>" . htmlspecialchars($row['unit'] ?? '-') . "</td>
                                        <td>" . htmlspecialchars($row['notes']) . "</td>
                                        <td>₹" . number_format($row['GST_amount'], 2) . "</td>
                                        <td>₹" . number_format($row['Grand_total'], 2) . "</td>
                                        <td>" . htmlspecialchars($row['payment_method']) . "</td>
                                        <td>" . htmlspecialchars($row['created_by']) . "</td>
                                        <td>
                                            <div class='d-flex gap-2'>
                                                <button type='button' class='btn btn-outline-warning btn-sm' onclick=\"editSalesReturn('" . htmlspecialchars($row['sales_return_id'], ENT_QUOTES) . "', 'credit_note')\"><i class='fa-regular fa-pen-to-square'></i></button>
                                                <a href='view-sales-return.php?type=credit_note&id=" . urlencode($row['sales_return_id']) . "' class='btn btn-outline-primary btn-sm' target='_blank'><i class='fa-regular fa-eye'></i></a>
                                                <a href='view-sales-return.php?type=credit_note&id=" . urlencode($row['sales_return_id']) . "&download=1' class='btn btn-outline-success btn-sm' target='_blank'><i class='fa-solid fa-download'></i></a>
                                                <button class='btn btn-outline-primary btn-sm' onclick=\"printReturn('credit_note', '" . htmlspecialchars($row['sales_return_id'], ENT_QUOTES) . "')\"><i class='fa-solid fa-print'></i></button>
                                            </div>
                                        </td>
                                    </tr>";
                                    }
                                } else {
                                    echo "<tr><td colspan='14' class='text-center'>No credit notes found</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <!-- Sales Returns Tab -->
        <div class="tab-pane fade" id="sales-returns" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h5>Manage Sales Returns</h5>
                <button type="button" class="btn btn-primary btn-sm" onclick="openSalesModal(event)" id="sales_return">
                    <i class="fas fa-plus me-1"></i> Sales Return
                </button>
            </div>
            <div class="card shadow-sm">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover" id="supplyTable">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Customer</th>
                                    <th>Date</th>
                                    <th>Tax Rate</th>
                                    <th>Items</th>
                                    <th>Description</th>
                                    <th>Quantity</th>
                                    <th>Unit</th>
                                    <th>Notes</th>
                                    <th>GST Amount</th>
                                    <th>Grand Total</th>
                                    <th>Payment Method</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $result = $conn->query("SELECT * FROM sales_return ORDER BY sales_return_id DESC");
                                if ($result && $result->num_rows > 0) {
                                    while ($row = $result->fetch_assoc()) {
                                        echo "<tr>
                                        <td>" . htmlspecialchars($row['sales_return_id']) . "</td>
                                        <td>" . htmlspecialchars($row['customer_name']) . "</td>
                                        <td>" . date('d-M-Y', strtotime($row['date'])) . "</td>
                                        <td>" . htmlspecialchars($row['tax_rate']) . "</td>
                                        <td>" . htmlspecialchars($row['item']) . "</td>
                                        <td>" . htmlspecialchars($row['description']) . "</td>
                                        <td>" . htmlspecialchars($row['quantity']) . "</td>
                                        <td>" . htmlspecialchars($row['unit'] ?? '-') . "</td>
                                        <td>" . htmlspecialchars($row['notes']) . "</td>
                                        <td>₹" . number_format($row['GST_amount'], 2) . "</td>
                                        <td>₹" . number_format($row['Grand_total'], 2) . "</td>
                                        <td>" . htmlspecialchars($row['payment_method']) . "</td>
                                        <td>
                                            <div class='d-flex gap-2'>
                                                <button type='button' class='btn btn-outline-warning btn-sm' onclick=\"editSalesReturn('" . htmlspecialchars($row['sales_return_id'], ENT_QUOTES) . "', 'sales_return')\"><i class='fa-regular fa-pen-to-square'></i></button>
                                                <a href='view-sales-return.php?type=sales_return&id=" . urlencode($row['sales_return_id']) . "' class='btn btn-outline-primary btn-sm' target='_blank'><i class='fa-regular fa-eye'></i></a>
                                                <a href='view-sales-return.php?type=sales_return&id=" . urlencode($row['sales_return_id']) . "&download=1' class='btn btn-outline-success btn-sm' target='_blank'><i class='fa-solid fa-download'></i></a>
                                                <button class='btn btn-outline-primary btn-sm' onclick=\"printReturn('sales_return', '" . htmlspecialchars($row['sales_return_id'], ENT_QUOTES) . "')\"><i class='fa-solid fa-print'></i></button>
                                            </div>
                                        </td>
                                    </tr>";
                                    }
                                } else {
                                    echo "<tr><td colspan='13' class='text-center'>No sales returns found</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <!-- Payments Tab -->
        <div class="tab-pane fade" id="payments" role="tabpanel">
            <div class="mb-4">
                <h5>Payment Methods</h5>
                <div class="row row-cols-1 row-cols-md-4 g-3">
                    <div class="col">
                        <div class="card shadow-sm">
                            <div class="card-body">
                                <h6><i class="fas fa-credit-card text-primary me-2"></i> Payment Gateway</h6>
                                <p class="text-muted small">Accept credit/debit cards via payment gateway</p>
                                <button class="btn btn-outline-primary btn-sm">Configure</button>
                            </div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="card shadow-sm">
                            <div class="card-body">
                                <h6><i class="fas fa-mobile text-primary me-2"></i> Digital Payment</h6>
                                <p class="text-muted small">UPI, mobile wallets and other digital options</p>
                                <button class="btn btn-outline-primary btn-sm">Configure</button>
                            </div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="card shadow-sm">
                            <div class="card-body">
                                <h6><i class="fas fa-money-bill text-primary me-2"></i> Cash in Hand</h6>
                                <p class="text-muted small">Track cash payments and manage cash drawer</p>
                                <button class="btn btn-outline-primary btn-sm" onclick="exportTableToCSV()">Generate
                                    Report</button>
                            </div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="card shadow-sm">
                            <div class="card-body">
                                <h6><i class="fas fa-receipt text-primary me-2"></i> Payment Reports</h6>
                                <p class="text-muted small">Generate reports on all payment methods</p>
                                <button class="btn btn-outline-primary btn-sm">View Reports</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card shadow-sm">
                <div class="card-body">
                    <h5 class="mb-3">Recent Transactions</h5>
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover" id="table">
                            <thead>
                                <tr>
                                    <th>Payment ID</th>
                                    <th>Invoice ID</th>
                                    <th>Customer</th>
                                    <th>Date</th>
                                    <th>Amount</th>
                                    <th>Method</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $queryHistory = "
                                    (SELECT ip.id, ip.invoice_id, i.customer_name, i.customer_Id, ip.payment_date, ip.amount, ip.payment_method, i.status, 'partial' as type 
                                     FROM invoice_payments ip 
                                     JOIN invoice i ON ip.invoice_id = i.invoice_id 
                                     WHERE i.created_for = '$created_for')
                                    UNION 
                                    (SELECT 0 as id, i.invoice_id, i.customer_name, i.customer_Id, i.date as payment_date, i.paid_amount as amount, i.payment_method, i.status, 'initial' as type 
                                     FROM invoice i 
                                     WHERE i.created_for = '$created_for' 
                                       AND i.paid_amount > 0 
                                       AND i.invoice_id NOT IN (SELECT DISTINCT invoice_id FROM invoice_payments))
                                    ORDER BY payment_date DESC, id DESC
                                ";
                                $resultHistory = $conn->query($queryHistory);
                                
                                if ($resultHistory && $resultHistory->num_rows > 0) {
                                    while ($row = $resultHistory->fetch_assoc()) {
                                        $label = ($row['type'] === 'initial') ? '<span class="badge bg-info">Initial</span>' : '<span class="badge bg-primary">Partial</span>';
                                        $id_str = ($row['id'] > 0) ? "TRN-" . str_pad($row['id'], 4, '0', STR_PAD_LEFT) : "INIT-" . htmlspecialchars($row['invoice_id']);
                                        $viewLink = ($row['type'] === 'initial') ? "view-payment.php?invoice_id=" . urlencode($row['invoice_id']) : "view-payment.php?id=" . urlencode($row['id']);

                                        echo "<tr>
                                        <td>" . $id_str . "</td>
                                        <td>" . htmlspecialchars($row['invoice_id']) . " " . $label . "</td>";
                                        $c_id = htmlspecialchars($row['customer_Id'] ?? '');
                                        if ($c_id) {
                                            $c_name_escaped = htmlspecialchars($row['customer_name'], ENT_QUOTES);
                                            echo "<td><a href='#' onclick=\"openCustomerLedgerModal('$c_id', '$c_name_escaped', event)\" class='text-decoration-none fw-bold text-primary hover-underline' title='View Settlement Ledger'><i class='fas fa-user-circle me-1'></i>" . htmlspecialchars($row['customer_name']) . "</a></td>";
                                        } else {
                                            echo "<td>" . htmlspecialchars($row['customer_name']) . "</td>";
                                        }
                                        echo "<td>" . date('d-M-Y', strtotime($row['payment_date'])) . "</td>
                                        <td>₹" . number_format($row['amount'], 2) . "</td>
                                        <td>" . htmlspecialchars($row['payment_method']) . "</td>
                                        <td>" . htmlspecialchars($row['status']) . "</td>
                                        <td><div class='d-flex gap-2'>";
                                            if ($row['status'] === 'Pending'): ?>
                                                <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#payModal<?= preg_replace('/[^a-zA-Z0-9]/', '', $row['invoice_id']) ?>">
                                                    <i class="fa-solid fa-hand-holding-dollar"></i> Pay
                                                </button>
                                            <?php endif; ?>
                                            <a href='<?= $viewLink ?>' class='btn btn-outline-primary btn-sm' target='_blank' title='View Receipt'><i class='fa-regular fa-eye'></i></a>
                                            <a href='<?= $viewLink ?>&download=1' class='btn btn-outline-success btn-sm' target='_blank' title='Download PDF'><i class='fa-solid fa-download'></i></a>
                                            <?php if ($row['type'] === 'initial'): ?>
                                                <a href='store_dashboard.php?page=billing&edit_id=<?= urlencode($row['invoice_id']) ?>' class='btn btn-outline-warning btn-sm' title='Edit Invoice'><i class='fa-solid fa-edit'></i></a>
                                            <?php else: ?>
                                                <button class='btn btn-outline-warning btn-sm' onclick='editTransaction(<?= json_encode($row) ?>)' title='Edit Partial Payment'><i class='fa-solid fa-edit'></i></button>
                                            <?php endif; ?>
                                        </div></td>
                                    </tr>
                                    <?php if ($row['status'] === 'Pending'): 
                                        // Fetch latest balance for modal
                                        $balStmt = $conn->prepare("SELECT balance_amount FROM invoice WHERE invoice_id = ?");
                                        $balStmt->bind_param("s", $row['invoice_id']);
                                        $balStmt->execute();
                                        $balRes = $balStmt->get_result()->fetch_assoc();
                                        $currentBal = $balRes['balance_amount'] ?? 0;
                                        $js_id = preg_replace('/[^a-zA-Z0-9]/', '', $row['invoice_id']);
                                    ?>
                                    <div class="modal fade" id="payModal<?= $js_id ?>" tabindex="-1" aria-hidden="true">
                                        <div class="modal-dialog">
                                            <form method="POST" action="api_process_payment.php">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Record Payment - <?= htmlspecialchars($row['invoice_id']) ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <div class="modal-body text-start">
                                                        <input type="hidden" name="invoice_id" value="<?= htmlspecialchars($row['invoice_id']) ?>">
                                                        <input type="hidden" name="redirect" value="store_dashboard.php?page=billing&tab=payments">
                                                        
                                                        <div class="mb-3">
                                                            <label class="form-label text-muted">Current Balance Due</label>
                                                            <h4 class="text-primary">₹<?= number_format($currentBal, 2) ?></h4>
                                                        </div>
                                                        <div class="mb-3">
                                                            <label class="form-label">Action</label>
                                                            <select name="status" class="form-select" required onchange="const fields = document.getElementById('payFields_bill_<?= $js_id ?>'); fields.style.display = (this.value === 'Refund' ? 'none' : 'block');">
                                                                <option value="Pay">Record Payment</option>
                                                                <option value="Refund">Process Return/Refund</option>
                                                            </select>
                                                        </div>
                                                        <div id="payFields_bill_<?= $js_id ?>">
                                                            <div class="mb-3">
                                                                <label class="form-label">Payment Amount</label>
                                                                <input type="number" step="0.01" min="0.1" max="<?= $currentBal ?>" name="payment_amount" class="form-control" value="<?= $currentBal ?>" required>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label">Payment Method</label>
                                                                <select name="payment_method" class="form-select">
                                                                    <option value="Cash">Cash</option>
                                                                    <option value="Digital payment">Digital / UPI</option>
                                                                    <option value="Payment gateway">Card / Gateway</option>
                                                                </select>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label">Notes</label>
                                                                <input type="text" name="payment_notes" class="form-control" placeholder="E.g. Partial payment from Billing tab">
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="submit" class="btn btn-primary">Process</button>
                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                    </div>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                <?php
                                    }
                                } else {
                                    echo "<tr><td colspan='8' class='text-center'>No transactions found</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <!-- Reports Tab -->
        <div class="tab-pane fade" id="reports" role="tabpanel">
            <div class="mb-4">
                <h5>Billing Reports</h5>
                <div class="row row-cols-1 row-cols-md-3 g-3">
                    <div class="col">
                        <div class="card shadow-sm">
                            <div class="card-body">
                                <h6>Sales Summary</h6>
                                <p class="text-muted small">Overview of all sales transactions</p>
                                <button class="btn btn-outline-primary btn-sm" onclick="exportTableToCSV()">Generate
                                    Report</button>
                            </div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="card shadow-sm">
                            <div class="card-body">
                                <h6>Payment Analysis</h6>
                                <p class="text-muted small">Analysis of payment methods used</p>
                                <button class="btn btn-outline-primary btn-sm"
                                    onclick="exportTableToCSV('export.csv')">Generate Report</button>
                            </div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="card shadow-sm">
                            <div class="card-body">
                                <h6>Cash Flow Report</h6>
                                <p class="text-muted small">Track cash in hand and cash flow</p>
                                <button class="btn btn-outline-primary btn-sm" onclick="exportTableToCSV()">Generate
                                    Report</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card shadow-sm mb-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h5>Cash in Hand Report</h5>
                        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal"
                            data-bs-target="#bankDepositEntry">
                            Add Contra Entry
                        </button>
                    </div>
                    <div class="mt-3">
                        <div class="d-flex justify-content-between p-3 bg-light rounded mb-2">
                            <span class="fw-bold">Opening Balance (Today)</span>
                            <span class="fw-bold">₹<?= number_format($opening, 2) ?></span>
                        </div>
                        <div class="d-flex justify-content-between p-3 bg-light rounded mb-2">
                            <span class="fw-bold">Cash Sales</span>
                            <span class="text-success">+₹<?= number_format($cash_sales, 2) ?></span>
                        </div>
                        <div class="d-flex justify-content-between p-3 bg-light rounded mb-2">
                            <span class="fw-bold">Cash Refunds</span>
                            <span class="text-danger">-₹<?= number_format($cash_refund, 2) ?></span>
                        </div>
                        <div class="d-flex justify-content-between p-3 bg-light rounded mb-2">
                            <span class="fw-bold">Cash Deposits to Bank</span>
                            <span class="text-danger">-₹<?= number_format($cash_deposit, 2) ?></span>
                        </div>
                        <div class="d-flex justify-content-between p-3 bg-light rounded mb-2">
                            <span class="fw-bold">Cash Withdrawals from Bank</span>
                            <span class="text-success">+₹<?= number_format($cash_withdrawal, 2) ?></span>
                        </div>
                        <div class="d-flex justify-content-between p-3 bg-light rounded border border-primary">
                            <span class="fw-bold">Current Cash in Hand</span>
                            <span class="fw-bold text-primary">₹<?= number_format($current_cash_in_hand, 2) ?></span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Cash Transfer Log -->
            <div class="card shadow-sm mb-4 mt-3">
                <div class="card-body">
                    <h5 class="card-title fw-bold text-primary mb-3">
                        <i class="fas fa-list me-2"></i>Contra / Cash Transfer History (Today)
                    </h5>
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle">
                            <thead class="table-dark">
                                <tr>
                                    <th>Type</th>
                                    <th>Destination/Source</th>
                                    <th class="text-end">Amount</th>
                                    <th>Remarks</th>
                                    <th class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $logRes = $conn->query("SELECT * FROM retail_store_cash WHERE user_id = '$user_id' AND date = '$today' ORDER BY Id DESC");
                                if ($logRes && $logRes->num_rows > 0) {
                                    while ($lRow = $logRes->fetch_assoc()) {
                                        $typeBadge = ($lRow['entry_type'] === 'Withdrawal') 
                                            ? '<span class="badge bg-success">Withdrawal</span>' 
                                            : '<span class="badge bg-danger">Deposit</span>';
                                        
                                        echo "<tr>
                                                <td>{$typeBadge}</td>
                                                <td>" . htmlspecialchars($lRow['cash_deposit']) . "</td>
                                                <td class='text-end fw-bold'>₹ " . number_format($lRow['cash_deposit_amount'], 2) . "</td>
                                                <td>" . htmlspecialchars($lRow['notes'] ?? '—') . "</td>
                                                <td class='text-center'>
                                                    <a href='store_dashboard.php?page=billing&del_cash_transfer_id={$lRow['Id']}' 
                                                       class='btn btn-sm btn-outline-danger' 
                                                       onclick='return confirm(\"Delete this entry?\")'>
                                                        <i class='fas fa-trash'></i>
                                                    </a>
                                                </td>
                                              </tr>";
                                    }
                                } else {
                                    echo "<tr><td colspan='5' class='text-center text-muted py-3'>No transfers recorded today.</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div><!-- /tab-content -->
    <?php
    $stmtOD = $conn->prepare("SELECT COUNT(*) AS overdue_count FROM invoice WHERE created_for = ? AND due_date IS NOT NULL AND STR_TO_DATE(due_date, '%Y-%m-%d') < CURDATE()");
    $stmtOD->bind_param("s", $user_name);
    $stmtOD->execute();
    $overdueCount = $stmtOD->get_result()->fetch_assoc()['overdue_count'] ?? 0;
    $stmtOD->close();
    ?>
    <div class="row mt-4">
        <div class="col-md-6 mb-3">
            <div class="card shadow-sm bg-amber-50 border-amber-200">
                <div class="card-body">
                    <h5 class="card-title text-amber-800"><i class="fas fa-exclamation-circle me-2"></i> Payment
                        Reminders</h5>
                    <p class="text-amber-700 mb-3">
                        <?= $overdueCount > 0
                            ? "$overdueCount store invoices are overdue and require immediate attention."
                            : "No overdue invoices at the moment." ?>
                    </p>
                </div>
            </div>
        </div>
    </div>
</div><!-- /main-content -->
<style>
    .bg-amber-50 {
        background-color: #fefae8;
    }
    .border-amber-200 {
        border-color: #fde68a;
    }
    .text-amber-700 {
        color: #b45309;
    }
    .text-amber-800 {
        color: #92400e;
    }
    .gst-section {
        display: block;
    }
    #itemTable input {
        width: 100px;
    }
    textarea {
        width: 100%;
        height: 60px;
        margin-top: 10px;
    }
    .bill-modal {
        position: fixed;
        z-index: 1050;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        overflow: auto;
        background-color: rgba(0, 0, 0, 0.5);
    }
    .bill-modal-dialog {
        margin: 5% auto;
        max-width: 800px;
    }
    .font-monospace {
        font-family: monospace;
        letter-spacing: 0.05em;
    }
</style>
<script>
    /* ─── Invoice modal open/close ─── */
    let activeInvoiceButtonId = null;
    let activeSalesButtonId = null;
    let editingInvoiceId = null;
    let editingSalesId = null;
    let editingSalesTable = null;
    function openInvoiceModal(event) {
        const rawId = event.target.closest('button').id;
        activeInvoiceButtonId = (rawId === 'invoice2') ? 'invoice' : rawId;
        const modal = document.getElementById('invoiceModal');
        const status = document.getElementById('status_section');
        const paymentSection = document.getElementById('payment_method_section');
        modal.style.display = 'block';
        modal.classList.add('show');
        const isInvoice = (activeInvoiceButtonId === 'invoice' || activeInvoiceButtonId === 'invoice2');
        status.style.display = isInvoice ? 'block' : 'none';
        const paymentMethod = document.getElementById('invoicePaymentMethod');
        paymentMethod.value = '';
        window.handleInvoiceAdvanceMethod(''); // Initialize field lock state
        
        if (document.querySelectorAll("#itemTable tbody tr").length === 0) addItem();
    }
    
    function openQuickAdvanceModal() {
        const modal = new bootstrap.Modal(document.getElementById('quickAdvanceModal'));
        document.getElementById('quickAdvAmount').value = '';
        document.getElementById('quickAdvNotes').value = '';
        document.getElementById('quickAdvAlert').style.display = 'none';
        modal.show();
    }

    // New: Automate Advance Balance Fetching & Auto-fill
    window.handleInvoiceAdvanceMethod = function(method) {
        const paidInput = document.getElementById('invoicePaidAmount');
        const grandTotal = parseFloat(document.getElementById('totalAmount').innerText || 0);

        // Robust check: Case-insensitive and clean
        const cleanMethod = (method || '').trim().toUpperCase();
        const isEditable = (cleanMethod === 'BNPL' || cleanMethod === 'ADVANCE' || cleanMethod === 'NONE');
        
        if (isEditable) {
            paidInput.disabled = false;
            paidInput.readOnly = false;
            paidInput.removeAttribute('disabled');
            paidInput.removeAttribute('readonly');
            paidInput.style.setProperty('background-color', '', 'important');
            paidInput.style.setProperty('opacity', '1', 'important');
            paidInput.style.setProperty('pointer-events', 'auto', 'important');
            paidInput.style.setProperty('cursor', 'text', 'important');
        } else {
            paidInput.disabled = true;
            paidInput.readOnly = true;
            paidInput.setAttribute('disabled', 'disabled');
            paidInput.setAttribute('readonly', 'readonly');
            paidInput.style.setProperty('background-color', '#e9ecef', 'important');
            paidInput.style.setProperty('opacity', '0.8', 'important');
            paidInput.style.setProperty('pointer-events', 'none', 'important');
            paidInput.style.setProperty('cursor', 'not-allowed', 'important');
            paidInput.onfocus = function() { this.blur(); }; // Forced blur protection
        }
        paidInput.setAttribute('autocomplete', 'off');

        if (cleanMethod === 'ADVANCE') {
            const available = window.newInvoiceAdvanceBalance || 0;
            const useAmt = Math.min(available, grandTotal);
            paidInput.value = useAmt.toFixed(2);
        } else if (cleanMethod === 'BNPL' || cleanMethod === 'NONE' || cleanMethod === 'CASH' || cleanMethod === 'DIGITAL PAYMENT' || cleanMethod === 'PAYMENT GATEWAY') {
            paidInput.value = grandTotal.toFixed(2);
        } else {
            paidInput.value = '0.00';
        }
    };

    function openCustomerLedgerModal(customerId, customerName, event) {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }
        if (!customerId) return;

        document.getElementById('customerLedgerModalTitle').innerText = 'Ledger Statement: ' + customerName;
        document.getElementById('customerLedgerModalBody').innerHTML = `
            <div class="text-center py-5">
                <div class="spinner-border text-primary" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <p class="mt-2 text-muted">Loading customer transaction history...</p>
            </div>
        `;

        const ledgerModal = new bootstrap.Modal(document.getElementById('customerLedgerModal'));
        ledgerModal.show();

        fetch('billing.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                whatAction: 'getCustomerLedger',
                customer_id: customerId
            })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                document.getElementById('customerLedgerModalBody').innerHTML = data.html;
            } else {
                document.getElementById('customerLedgerModalBody').innerHTML = `
                    <div class="alert alert-danger py-3">
                        <i class="fas fa-exclamation-triangle me-2"></i> ${data.message || 'Error retrieving customer ledger.'}
                    </div>
                `;
            }
        })
        .catch(err => {
            console.error(err);
            document.getElementById('customerLedgerModalBody').innerHTML = `
                <div class="alert alert-danger py-3">
                    <i class="fas fa-exclamation-triangle me-2"></i> An unexpected network error occurred while loading the ledger.
                </div>
            `;
        });
    }

    function submitQuickAdvance() {
        const amount = parseFloat(document.getElementById('quickAdvAmount').value);
        const method = document.getElementById('quickAdvMethod').value;
        const notes = document.getElementById('quickAdvNotes').value;
        const customerId = document.getElementById('customer').value;

        if (!customerId) { alert("Please select a customer first."); return; }
        if (!amount || amount <= 0) { alert("Please enter a valid amount."); return; }

        fetch('billing.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                whatAction: 'takeQuickAdvance',
                customer_Id: customerId,
                amount: amount,
                payment_method: method,
                notes: notes
            })
        })
        .then(res => res.json())
        .then(res => {
            if (res.success) {
                // Refresh balance display
                window.newInvoiceAdvanceBalance = (window.newInvoiceAdvanceBalance || 0) + amount;
                document.getElementById('invCustAdvanceBalance').textContent = window.newInvoiceAdvanceBalance.toLocaleString('en-IN', {minimumFractionDigits: 2});
                document.getElementById('invCustAdvanceSection').style.display = 'block';
                
                // Auto-update paid amount if "Advance" is selected
                if (document.getElementById('invoicePaymentMethod').value === 'Advance') {
                    window.handleInvoiceAdvanceMethod('Advance');
                }
                
                bootstrap.Modal.getInstance(document.getElementById('quickAdvanceModal')).hide();
                swal("Success", "Quick deposit recorded successfully.", "success");
            } else {
                document.getElementById('quickAdvAlert').textContent = res.message;
                document.getElementById('quickAdvAlert').style.display = 'block';
            }
        })
        .catch(err => console.error(err));
    }
    
    function updateCustomerDetails(customerId, cardId) {
        const card = document.getElementById(cardId);
        if (!customerId) {
            if(card) card.style.display = 'none';
            return;
        }

        fetch('billing.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ whatAction: 'getCustomerDetails', customer_Id: customerId })
        })
        .then(res => res.json())
        .then(resp => {
            if (resp.success && resp.customer) {
                const c = resp.customer;
                if (cardId === 'invoiceCustomerInfoCard') {
                    document.getElementById('invCustFather').textContent = c.father_name || '-';
                    document.getElementById('invCustPhone').textContent = c.contact || '-';
                    document.getElementById('invCustAddress').textContent = c.address || '-';
                }
                if(card) card.style.display = 'block';

                // NEW: Fetch and Show Advance Balance for New Invoice
                if (cardId === 'invoiceCustomerInfoCard') {
                    const advSection = document.getElementById('invCustAdvanceSection');
                    const advBalEl = document.getElementById('invCustAdvanceBalance');
                    window.newInvoiceAdvanceBalance = 0;
                    
                    fetch(`store_dashboard.php?action=get_dashboard_list&type=get_customer_advance_by_id&customer_Id=${encodeURIComponent(customerId)}`)
                        .then(r => r.json())
                        .then(r => {
                                // Always show the section if a customer is selected, even if balance is 0
                                window.newInvoiceAdvanceBalance = r.success ? parseFloat(r.data.balance) : 0;
                                advBalEl.textContent = window.newInvoiceAdvanceBalance.toLocaleString('en-IN', {minimumFractionDigits: 2});
                                advSection.style.display = 'block';
                                
                                // Trigger auto-fill if advance is already selected
                                if (document.getElementById('invoicePaymentMethod').value === 'Advance') {
                                    window.handleInvoiceAdvanceMethod('Advance');
                                }
                        });
                }

            } else {
                if(card) card.style.display = 'none';
            }
        })
        .catch(() => {
            if(card) card.style.display = 'none';
        });
    }

    function closeInvoiceModal() {
        const modal = document.getElementById('invoiceModal');
        modal.style.display = 'none';
        modal.classList.remove('show');
        document.querySelector('#itemTable tbody').innerHTML = '';
        document.getElementById('invoiceGstin').value = '';
        document.getElementById('invoiceCustomerInfoCard').style.display = 'none';
        document.getElementById('gstinFeedback').style.display = 'none';
        document.getElementById('invoiceGstin').classList.remove('is-invalid', 'is-valid');
        activeInvoiceButtonId = null;
        editingInvoiceId = null; 

        // NEW: Reset Advance State
        const advSection = document.getElementById('invCustAdvanceSection');
        if(advSection) advSection.style.display = 'none';
        window.newInvoiceAdvanceBalance = 0;

        const modalLabel = document.getElementById('invoiceModalLabel');
        if(modalLabel) modalLabel.textContent = 'Create Invoice';
        const submitBtn = document.querySelector('#invoiceModal .btn-primary');
        if(submitBtn) submitBtn.textContent = 'Create Invoice';
        updateTotals();
    }
    window.onclick = function (event) {
        if (event.target === document.getElementById('invoiceModal')) closeInvoiceModal();
    };

    window.handleInvoiceAdvanceMethod = function(method) {
        if (method === 'Advance') {
            const available = window.newInvoiceAdvanceBalance || 0;
            if (available <= 0) {
                alert("This customer has no advance balance.");
                document.getElementById('invoicePaymentMethod').value = 'None';
                return;
            }
            const totalStr = document.getElementById('totalAmount').textContent;
            const total = parseFloat(totalStr.replace(/,/g, '')) || 0;
            const paidInput = document.getElementById('invoicePaidAmount');
            
            // Auto-fill with smaller of (Total) or (Available)
            const maxUsable = Math.min(total, available);
            paidInput.value = maxUsable.toFixed(2);
            paidInput.max = maxUsable;
        } else {
            document.getElementById('invoicePaidAmount').max = '';
        }
    }
    /* ─── GSTIN validation ─── */
    const GSTIN_REGEX = /^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/;
    document.getElementById('invoiceGstin').addEventListener('blur', function () {
        const val = this.value.trim();
        if (val === '') {
            this.classList.remove('is-invalid', 'is-valid');
            return;
        }
        if (GSTIN_REGEX.test(val)) {
            this.classList.remove('is-invalid');
            this.classList.add('is-valid');
        } else {
            this.classList.remove('is-valid');
            this.classList.add('is-invalid');
            document.getElementById('gstinFeedback').style.display = 'block';
        }
    });
    /* ─── Item row helpers ─── */
    function addItem() {
        const tbody = document.querySelector("#itemTable tbody");
        const tr = document.createElement("tr");
        tr.innerHTML = `
        <td>
            <select class="form-select form-select-sm" onchange="handleProductSelect(this); updateTotals()">
                <option value="">Select Product</option>
                <?php
                $result = $conn->query("SELECT item_name, unit, price, sale_price, gst_rate FROM retail_invetory WHERE inventory_of = '$user_name' ORDER BY item_name ASC");
                if ($result) {
                    while ($row = $result->fetch_assoc()) {
                        $u = htmlspecialchars($row['unit'] ?? '');
                        $p = htmlspecialchars($row['price'] ?? '0'); // Purchase/Cost price
                        $sp = htmlspecialchars($row['sale_price'] ?? '0'); // Sales price
                        $g = htmlspecialchars($row['gst_rate'] ?? '0');
                        $name = htmlspecialchars($row['item_name']);
                        echo "<option data-unit='$u' data-price='$p' data-sale-price='$sp' data-gst='$g' data-name='$name' value='$name|$g'>$name ($u) - GST: $g%</option>";
                    }
                }
                ?>
            </select>
            <div class="purchase-gst-info text-primary mt-1" style="font-size: 0.75rem; font-weight: bold;"></div>
        </td>
        <td><input placeholder="Description"></td>
        <td class="purchase-rate-cell no-print text-muted bg-light" style="font-weight:600;">₹0.00</td>
        <td>
            <select class="form-select form-select-sm unit-select">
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
            </select>
        </td>
        <td><input type="number" value="1" min="1" oninput="updateTotals()" class="form-control form-control-sm"></td>
        <td><input type="number" value="0" step="0.01" oninput="updateTotals()" class="form-control form-control-sm price-input"></td>
        <td class="itemTotal">₹0.00</td>
        <td><button class="btn btn-sm btn-outline-danger" onclick="removeItem(this)">Delete</button></td>`;
        tbody.appendChild(tr);
        updateTotals();
    }

    function handleProductSelect(select) {
        const row = select.closest('tr');
        const opt = select.options[select.selectedIndex];
        if (!opt || !opt.value) {
            const info = row.querySelector('.purchase-gst-info');
            if(info) info.textContent = '';
            row.dataset.purchaseGst = '0';
            return;
        }

        const unit = opt.dataset.unit || '';
        const gst  = opt.dataset.gst || '0';
        const price = opt.dataset.price || '0'; // Purchase
        const sale_price = opt.dataset.salePrice || '0'; // Sale
        
        // Show Purchase GST Info
        const info = row.querySelector('.purchase-gst-info');
        if (parseFloat(gst) > 0) {
            if(info) info.textContent = `Purchased at ${gst}% GST`;
            row.dataset.purchaseGst = gst;
        } else {
            if(info) info.textContent = '';
            row.dataset.purchaseGst = '0';
        }

        // Auto-set Document Type to Without GST if this item has no GST and no other item has GST
        const withGstRadio = document.querySelector('input[name="docType"][value="withGST"]');
        const withoutGstRadio = document.querySelector('input[name="docType"][value="withoutGST"]');
        if (parseFloat(gst) === 0 && withoutGstRadio && withGstRadio) {
            let otherGst = false;
            document.querySelectorAll("#itemTable tbody tr").forEach(r => {
                if (r !== row && parseFloat(r.dataset.purchaseGst || 0) > 0) {
                    otherGst = true;
                }
            });
            if (!otherGst && !withoutGstRadio.checked) {
                withoutGstRadio.checked = true;
                toggleGST();
            }
        }

        // Auto-set Global Tax Rate
        const taxRateSelect = document.getElementById('taxRate');
        if (taxRateSelect && parseFloat(gst) !== 0) {
            taxRateSelect.value = parseInt(gst);
        }

        // Auto-set Sales Return Tax Rate
        const salesTaxSelect = document.getElementById('gsttaxRate');
        if (salesTaxSelect && parseFloat(gst) !== 0) {
            salesTaxSelect.value = parseInt(gst);
        }
        
        // Populate Price input with SALE PRICE
        const priceInput = row.querySelector('.price-input') || row.querySelector('input.price'); 
        if (priceInput) {
            priceInput.value = sale_price;
        }
        
        // Populate Purchase Rate (Internal / Reference)
        const cpCell = row.querySelector('.purchase-rate-cell');
        if (cpCell) cpCell.textContent = '₹' + parseFloat(price).toFixed(2);
        
        // Auto-select unit
        const unitSel = row.querySelector('.unit-select');
        if (unitSel && unit) {
            let found = false;
            for(let i=0; i<unitSel.options.length; i++) {
                if(unitSel.options[i].value === unit) {
                    unitSel.selectedIndex = i;
                    found = true;
                    break;
                }
            }
            if(!found) {
                const newOpt = document.createElement('option');
                newOpt.value = unit;
                newOpt.textContent = unit;
                newOpt.selected = true;
                unitSel.appendChild(newOpt);
            }
        }
    }
    function removeItem(btn) { btn.closest("tr").remove(); updateTotals(); }
    function toggleGST() {
        const withGST = document.querySelector('input[name="docType"]:checked').value === 'withGST';
        document.querySelectorAll(".gst-section").forEach(el => el.style.display = withGST ? 'block' : 'none');
        updateTotals();
    }
    function updateTotals() {
        let subtotal = 0;
        let hasGstItem = false;
        document.querySelectorAll("#itemTable tbody tr").forEach(row => {
            const qty = parseFloat(row.children[4].querySelector('input').value || 0);
            const price = parseFloat(row.children[5].querySelector('input').value || 0);
            const total = qty * price;
            subtotal += total;
            row.children[6].innerText = "₹" + total.toFixed(2);
            
            const gst_r = parseFloat(row.dataset.purchaseGst || 0);
            if (gst_r > 0) hasGstItem = true;
        });

        const withGstRadio = document.querySelector('input[name="docType"][value="withGST"]');
        const withoutGstRadio = document.querySelector('input[name="docType"][value="withoutGST"]');
        const gstWarn = document.getElementById('gstWarning');

        if (hasGstItem) {
            if (withoutGstRadio.checked) {
                withGstRadio.checked = true;
                toggleGST(); 
            }
            withoutGstRadio.disabled = true;
            if (gstWarn) {
                gstWarn.textContent = "⚠️ Taxable items detected. Bill must be 'With GST'.";
                gstWarn.style.display = 'block';
            }
        } else {
            withoutGstRadio.disabled = false;
            if (gstWarn) gstWarn.style.display = 'none';
        }

        const taxRate = parseFloat(document.getElementById('taxRate')?.value || 0);
        const gstEnabled = document.querySelector('input[name="docType"]:checked').value === 'withGST';
        const gstAmount = gstEnabled ? (subtotal * taxRate / 100) : 0;
        document.getElementById('subtotal').innerText = subtotal.toFixed(2);
        document.getElementById('gstPercent').innerText = taxRate;
        document.getElementById('gstAmount').innerText = gstAmount.toFixed(2);
        const finalTotal = subtotal + gstAmount;
        document.getElementById('totalAmount').innerText = finalTotal.toFixed(2);

        // Auto-update advance deduction if selected
        const method = document.getElementById('invoicePaymentMethod').value;
        window.handleInvoiceAdvanceMethod(method);
    }
    /* ─── Collect & submit invoice data ─── */
    function collectInvoiceData() {
        const gstin = document.getElementById('invoiceGstin').value.trim();
        if (gstin && !GSTIN_REGEX.test(gstin)) {
            if (!confirm('The GSTIN format looks incorrect. Submit anyway?')) return;
        }
        let item_names = [], descriptions = [], units = [], quantities = [], prices = [], totals = [], gst_rates = [];
        document.querySelectorAll("#itemTable tbody tr").forEach(row => {
            const selectEl = row.children[0].querySelector("select");
            const selectValue = selectEl.value;
            if (selectValue) {
                const parts = selectValue.split('|');
                item_names.push(parts[0]);
                gst_rates.push(parts[1] || '0');
            } else {
                item_names.push('');
                gst_rates.push('0');
            }
            descriptions.push(row.children[1].querySelector("input").value);
            units.push(row.children[3].querySelector("select").value); // Updated index for unit
            const qty = row.children[4].querySelector("input").value; // Updated index for qty
            const price = row.children[5].querySelector("input").value; // Updated index for price
            quantities.push(qty);
            prices.push(price);
            totals.push((qty * price).toFixed(2));
        });
        const selectedRadio = document.querySelector('input[name="docType"]:checked');
        if (!selectedRadio) { alert("Please select document type"); return; }
        const gstEnabled = selectedRadio.value === 'withGST';
        const document_type = gstEnabled ? "with GST" : "without GST";
        const isQuotation = activeInvoiceButtonId === 'quotation';
        const paymentMethod = document.getElementById("invoicePaymentMethod").value;
        const paid_amount = parseFloat(document.getElementById('invoicePaidAmount').value || 0);
        
        // Payment method not required for quotations
        if (!isQuotation && (paymentMethod === '' || paymentMethod === 'Select payment method')) {
            alert('Please select a payment method');
            return;
        }
        
        const customerSelect = document.getElementById("customer");
        const data = {
            whatAction: editingInvoiceId ? 'updateInvoice' : 'createInvoice',
            table: activeInvoiceButtonId,
            invoice_id: editingInvoiceId,
            customer_id: customerSelect.value,
            customer_name: customerSelect.options[customerSelect.selectedIndex].text.split(' (')[0],
            gstin: gstin,
            payment_method: isQuotation && (!paymentMethod || paymentMethod === '') ? 'None' : paymentMethod,
            status: document.getElementById("invoiceStatus").value,
            document_type: document_type,
            date: document.getElementById("invoiceDate").value,
            due_date: document.getElementById("dueDate").value,
            tax_rate: gstEnabled ? document.getElementById("taxRate").value : 0,
            notes: document.getElementById("textarea").value,
            units: units.join(","),
            subtotal: document.getElementById("subtotal").innerText,
            GST_amount: gstEnabled ? document.getElementById("gstAmount").innerText : 0,
            grand_total: document.getElementById("totalAmount").innerText,
            paid_amount: paid_amount,
            item_names: item_names.join(","),
            descriptions: descriptions.join(","),
            quantities: quantities.join(","),
            prices: prices.join(","),
            totals: totals.join(","),
            gst_rates: gst_rates.join(",")
        };
        fetch("billing.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(data)
        })
            .then(res => res.text())
            .then(raw => {
                let resp;
                try {
                    resp = JSON.parse(raw);
                } catch (e) {
                    if (raw.includes('success')) {
                        location.reload();
                    } else {
                        alert('Unexpected response:\n' + raw.substring(0, 200));
                    }
                    return;
                }
                if (!resp.success) {
                    alert('Error: ' + resp.message);
                    return;
                }
                location.reload();
            })
            .catch(() => alert("Network error"));
    }
    function printInvoice(invoiceId, type = 'invoice') {
        let url = 'view-invoice.php?invoice_id=' + encodeURIComponent(invoiceId);
        if (type === 'quotation') url += '&type=quotation';
        
        const win = window.open(url, '_blank');
        if (win) {
            win.focus();
            win.onload = () => win.print();
        }
    }

    function editInvoice(invoiceId, table = 'invoice') {
        editingInvoiceId = invoiceId;
        fetch('billing.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ whatAction: 'getInvoiceDetails', invoice_id: invoiceId, table: table })
        })
        .then(res => res.json())
        .then(resp => {
            if (!resp.success) {
                alert('Error: ' + resp.message);
                return;
            }
            const inv = resp.invoice;
            
            // Open Modal
            activeInvoiceButtonId = 'invoice';
            const modal = document.getElementById('invoiceModal');
            modal.style.display = 'block';
            modal.classList.add('show');
            
            // Populate Fields
            document.getElementById('customer').value = inv.customer_Id;
            document.getElementById('invoiceGstin').value = inv.gstin || '';
            document.getElementById('invoiceDate').value = inv.date;
            document.getElementById('dueDate').value = inv.due_date;
            
            // Fetch and show customer details
            updateCustomerDetails(inv.customer_Id, 'invoiceCustomerInfoCard');
            document.getElementById('invoicePaymentMethod').value = inv.payment_method;
            window.handleInvoiceAdvanceMethod(inv.payment_method);
            document.getElementById('invoiceStatus').value = inv.status;
            document.getElementById('textarea').value = inv.notes;
            
            if (inv.document_type === 'with GST') {
                document.querySelector('input[name="docType"][value="withGST"]').checked = true;
                document.getElementById('taxRate').value = parseInt(inv.tax_rate);
            } else {
                document.querySelector('input[name="docType"][value="withoutGST"]').checked = true;
            }
            toggleGST();
            
            // Populate Items
            const tbody = document.querySelector('#itemTable tbody');
            tbody.innerHTML = '';
            
            const names = (inv.item_name || '').split(',');
            const descs = (inv.description || '').split(',');
            const units = (inv.unit || '').split(',');
            const qtys = (inv.quantity || '').split(',');
            const prices = (inv.price || '').split(',');
            
            const document_type = inv.document_type || 'without GST';
            names.forEach((name, i) => {
                addItem();
                const tr = tbody.lastElementChild;
                const sel = tr.querySelector('select');
                let matchedIndex = 0;
                for (let j = 0; j < sel.options.length; j++) {
                    const valParts = sel.options[j].value.split('|');
                    if (valParts[0] === name.trim()) {
                        const optGst = parseFloat(sel.options[j].dataset.gst || 0);
                        if (document_type === 'with GST' && optGst > 0) {
                            matchedIndex = j;
                            break;
                        } else if (document_type === 'without GST' && optGst === 0) {
                            matchedIndex = j;
                            break;
                        }
                        matchedIndex = j;
                    }
                }
                sel.selectedIndex = matchedIndex;
                tr.children[1].querySelector('input').value = descs[i] ? descs[i].trim() : '';
                tr.querySelector('.unit-select').value = units[i] ? units[i].trim() : 'PCS';
                tr.children[4].querySelector('input').value = qtys[i] ? qtys[i].trim() : '0';
                handleProductSelect(sel);
                tr.children[5].querySelector('input').value = prices[i] ? prices[i].trim() : '0';
            });
            
            // Change Modal Header & Button Text
            const modalLabel = document.getElementById('invoiceModalLabel');
            if(modalLabel) modalLabel.textContent = table === 'quotation' ? 'Edit Quotation' : 'Edit Invoice';
            const submitBtn = document.querySelector('#invoiceModal .btn-primary');
            if(submitBtn) submitBtn.textContent = table === 'quotation' ? 'Update Quotation' : 'Update Invoice';
            
            updateTotals();
        })
        .catch(err => {
            console.error(err);
            alert('Failed to fetch invoice details');
        });
    }

    /* ─── Sales modal ─── */
    let customerInvoicesCache = [];  // store fetched invoices for selected customer

    function openSalesModal(event) {
        activeSalesButtonId = event.target.closest('button').id;
        const modal = document.getElementById('salesModal');
        modal.style.display = 'block';

        // Set today's date as default
        document.getElementById('salesDate').value = new Date().toISOString().split('T')[0];

        // Update modal title
        const titleEl = document.getElementById('salesModalTitle');
        if (activeSalesButtonId === 'sales_return') {
            titleEl.textContent = 'Sales Return';
        } else {
            titleEl.textContent = 'Credit Note';
        }

        // Reset customer info section
        document.getElementById('customerInfoCard').style.display = 'none';
        document.getElementById('invoiceSelectorSection').style.display = 'none';
        document.getElementById('invoiceInfoBox').style.display = 'none';
        document.getElementById('salesCustomer').value = '';
        document.getElementById('salesPaymentMethod').value = '';
        customerInvoicesCache = [];

        if (document.querySelector('#salesItemTable tbody').children.length === 0) addSalesItem();
    }

    function closeSalesModal() {
        document.getElementById('salesModal').style.display = 'none';
        document.querySelector('#salesItemTable tbody').innerHTML = '';
        document.getElementById('customerInfoCard').style.display = 'none';
        document.getElementById('invoiceSelectorSection').style.display = 'none';
        document.getElementById('invoiceInfoBox').style.display = 'none';
        document.getElementById('salestextarea').value = '';
        activeSalesButtonId = null;
        editingSalesId = null;
        editingSalesTable = null;
        
        const titleEl = document.getElementById('salesModalTitle');
        if(titleEl) titleEl.textContent = 'Sales Return / Credit Note';
        const submitBtn = document.querySelector('#salesModal .btn-primary');
        if(submitBtn) submitBtn.textContent = 'Create Return';
        
        customerInvoicesCache = [];
        calculateSalesTotals();
    }

    function editSalesReturn(id, table) {
        editingSalesId = id;
        editingSalesTable = table;
        fetch('billing.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ whatAction: 'getSalesReturnDetails', id: id, table: table })
        })
        .then(res => res.json())
        .then(resp => {
            if (!resp.success) { alert(resp.message); return; }
            const det = resp.details;
            
            // Set context for openSalesModal simulation
            activeSalesButtonId = table;
            const modal = document.getElementById('salesModal');
            modal.style.display = 'block';
            
            // Set today's date or record date
            document.getElementById('salesDate').value = det.date;
            
            // Update modal title
            const titleEl = document.getElementById('salesModalTitle');
            titleEl.textContent = (table === 'sales_return') ? 'Edit Sales Return' : 'Edit Credit Note';

            // Populate Fields
            document.getElementById('salesCustomer').value = det.customer_name;
            onSalesCustomerChange(); // Load invoices and data
            
            setTimeout(() => { // Wait for cache to load
                document.getElementById('salesPaymentMethod').value = det.payment_method;
                document.getElementById('gsttaxRate').value = det.tax_rate;
                document.getElementById('salestextarea').value = det.notes;
                if (det.original_invoice_id) {
                    const sel = document.getElementById('originalInvoiceSelect');
                    sel.value = det.original_invoice_id;
                    onOriginalInvoiceChange();
                }
                
                // Populate Items
                const tbody = document.querySelector('#salesItemTable tbody');
                tbody.innerHTML = '';
                const items = (det.item || '').split(',');
                const descs = (det.description || '').split(',');
                const qtys = (det.quantity || '').split(',');
                const prices = (det.price || '').split(',');
                const units = (det.unit || '').split(',');
                
                const isGstReturn = parseFloat(det.GST_amount) > 0;
                items.forEach((item, i) => {
                    addSalesItem();
                    const tr = tbody.lastElementChild;
                    const sel = tr.querySelector('select');
                    let matchedIndex = 0;
                    for (let j = 0; j < sel.options.length; j++) {
                        const valParts = sel.options[j].value.split('|');
                        if (valParts[0] === item.trim()) {
                            const optGst = parseFloat(sel.options[j].dataset.gst || 0);
                            if (isGstReturn && optGst > 0) {
                                matchedIndex = j;
                                break;
                            } else if (!isGstReturn && optGst === 0) {
                                matchedIndex = j;
                                break;
                            }
                            matchedIndex = j;
                        }
                    }
                    sel.selectedIndex = matchedIndex;
                    tr.querySelector('input[placeholder="Description"]').value = descs[i] ? descs[i].trim() : '';
                    tr.querySelector('.qty').value = qtys[i] ? qtys[i].trim() : '0';
                    tr.querySelector('.price').value = prices[i] ? prices[i].trim() : '0';
                    const uSel = tr.querySelector('.unit-select');
                    if(uSel && units[i]) uSel.value = units[i].trim();
                    
                    handleProductSelect(sel);
                });
                
                const submitBtn = document.querySelector('#salesModal .btn-primary');
                if(submitBtn) submitBtn.textContent = 'Update';
                
                calculateSalesTotals();
            }, 500);
        })
        .catch(err => {
            console.error(err);
            alert('Failed to fetch details');
        });
    }

    /* ─── When customer is selected, fetch their invoice data ─── */
    function onSalesCustomerChange() {
        const customerName = document.getElementById('salesCustomer').value;
        if (!customerName) {
            document.getElementById('customerInfoCard').style.display = 'none';
            document.getElementById('invoiceSelectorSection').style.display = 'none';
            document.getElementById('invoiceInfoBox').style.display = 'none';
            document.getElementById('salesPaymentMethod').value = '';
            document.querySelector('#salesItemTable tbody').innerHTML = '';
            customerInvoicesCache = [];
            calculateSalesTotals();
            return;
        }

        // Show loading
        document.getElementById('customerInfoCard').style.display = 'block';
        document.getElementById('custInfoId').textContent = 'Loading...';

        fetch('billing.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ whatAction: 'getCustomerInvoices', customer_name: customerName })
        })
        .then(res => res.json())
        .then(resp => {
            if (!resp.success) {
                alert('Error: ' + resp.message);
                return;
            }

            // Fill customer info card
            const cust = resp.customer;
            if (cust) {
                document.getElementById('custInfoId').textContent = cust.customer_Id || '-';
                document.getElementById('custInfoType').textContent = cust.type || '-';
                document.getElementById('custInfoContact').textContent = cust.contact || '-';
                document.getElementById('custInfoAddress').textContent = cust.address || '-';
            } else {
                document.getElementById('custInfoId').textContent = '-';
                document.getElementById('custInfoType').textContent = '-';
                document.getElementById('custInfoContact').textContent = '-';
                document.getElementById('custInfoAddress').textContent = '-';
            }

            // Cache invoices and populate invoice selector
            customerInvoicesCache = resp.invoices || [];
            const invoiceSelect = document.getElementById('originalInvoiceSelect');
            invoiceSelect.innerHTML = '<option value="">-- Select an invoice --</option>';

            if (customerInvoicesCache.length > 0) {
                // Find the most common payment method
                const methodCounts = {};
                customerInvoicesCache.forEach(inv => {
                    const m = inv.payment_method;
                    methodCounts[m] = (methodCounts[m] || 0) + 1;
                });
                const primaryMethod = Object.keys(methodCounts).sort((a, b) => methodCounts[b] - methodCounts[a])[0];
                const badge = document.getElementById('customerPaymentBadge');
                badge.textContent = primaryMethod === 'BNPL' ? '⚠️ BNPL Customer' : '💳 ' + primaryMethod;
                badge.className = 'badge fs-6 ' + (primaryMethod === 'BNPL' ? 'bg-warning text-dark' : 'bg-success');

                // Populate invoices dropdown
                customerInvoicesCache.forEach((inv, idx) => {
                    const opt = document.createElement('option');
                    opt.value = inv.invoice_id; // Use actual ID as value
                    opt.dataset.index = idx;    // Store index for quick access
                    const dateFormatted = new Date(inv.date).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
                    opt.textContent = `${inv.invoice_id} (${dateFormatted}) - ₹${parseFloat(inv.grand_total).toFixed(2)}`;
                    invoiceSelect.appendChild(opt);
                });

                document.getElementById('invoiceSelectorSection').style.display = 'block';
            } else {
                document.getElementById('customerPaymentBadge').textContent = 'No invoices found';
                document.getElementById('customerPaymentBadge').className = 'badge fs-6 bg-secondary';
                document.getElementById('invoiceSelectorSection').style.display = 'none';
            }

            document.getElementById('customerInfoCard').style.display = 'block';
        })
        .catch(err => {
            console.error(err);
            alert('Failed to fetch customer data');
        });
    }

    /* ─── When an original invoice is selected, pre-fill the items ─── */
    function onOriginalInvoiceChange() {
        const select = document.getElementById('originalInvoiceSelect');
        if (select.value === '') {
            document.getElementById('invoiceInfoBox').style.display = 'none';
            return;
        }
        const opt = select.options[select.selectedIndex];
        const idx = opt.dataset.index;
        const inv = customerInvoicesCache[idx];

        // Show invoice info box
        document.getElementById('invInfoId').textContent = inv.invoice_id;
        document.getElementById('invInfoDate').textContent = new Date(inv.date).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
        document.getElementById('invInfoTotal').textContent = '₹' + parseFloat(inv.grand_total).toFixed(2);
        const methodBadge = document.getElementById('invInfoMethod');
        methodBadge.textContent = inv.payment_method;
        methodBadge.className = 'badge ' + (inv.payment_method === 'BNPL' ? 'bg-warning text-dark' : 'bg-success');
        document.getElementById('invoiceInfoBox').style.display = 'block';

        // Auto-set payment method to match original invoice
        const pmSelect = document.getElementById('salesPaymentMethod');
        for (let i = 0; i < pmSelect.options.length; i++) {
            if (pmSelect.options[i].value === inv.payment_method || pmSelect.options[i].textContent === inv.payment_method) {
                pmSelect.selectedIndex = i;
                break;
            }
        }

        // Auto-set tax rate
        if (inv.tax_rate) {
            const taxSelect = document.getElementById('gsttaxRate');
            for (let i = 0; i < taxSelect.options.length; i++) {
                if (taxSelect.options[i].value == inv.tax_rate) {
                    taxSelect.selectedIndex = i;
                    break;
                }
            }
        }

        // Parse items from the original invoice and pre-fill item table
        const items = (inv.item_name || '').split(',').map(s => s.trim());
        const descs = (inv.description || '').split(',').map(s => s.trim());
        const unitsList = (inv.unit || '').split(',').map(s => s.trim());
        const qtys = (inv.quantity || '').split(',').map(s => parseInt(s.trim()) || 0);
        const pricesList = (inv.price || '').split(',').map(s => parseFloat(s.trim()) || 0);

        // Clear existing items
        const tbody = document.querySelector('#salesItemTable tbody');
        tbody.innerHTML = '';

        // Fill with original invoice items (return qty defaults to 0 so user can set it)
        items.forEach((item, i) => {
            if (!item) return;
            const row = document.createElement('tr');
            row.innerHTML = `
                <td><select onchange="handleProductSelect(this); calculateSalesTotals()">
                    <option value="">Select Product</option>
                    <?php
                    $result = $conn->query("SELECT item_name, unit, price, sale_price, gst_rate FROM retail_invetory WHERE inventory_of = '$user_name' ORDER BY item_name ASC");
                    if ($result) {
                        while ($row2 = $result->fetch_assoc()) {
                            $u = htmlspecialchars($row2['unit'] ?? '');
                            $p = htmlspecialchars($row2['price'] ?? '0');
                            $sp = htmlspecialchars($row2['sale_price'] ?? '0');
                            $g = htmlspecialchars($row2['gst_rate'] ?? '0');
                            $name = htmlspecialchars($row2['item_name']);
                            echo "<option data-unit='$u' data-price='$p' data-sale-price='$sp' data-gst='$g' data-name='$name' value='$name|$g'>$name ($u) - GST: $g%</option>";
                        }
                    }
                    ?>
                </select></td>
                <td><input type="text" placeholder="Description" value="${descs[i] || ''}"></td>
                <td class="purchase-rate-cell no-print text-muted bg-light" style="font-weight:600;">₹0.00</td>
                <td>
                    <select class="form-select form-select-sm unit-select">
                        <option>PCS</option>
                        <option>KG</option>
                        <option>BOX</option>
                        <option>LTR</option>
                        <option>SET</option>
                    </select>
                </td>
                <td><input type="number" class="sold-qty" value="${qtys[i] || 0}" readonly style="background:#f0f0f0; cursor:not-allowed;"></td>
                <td><input type="number" class="qty" value="0" min="0" max="${qtys[i] || 0}" oninput="validateReturnQty(this, ${qtys[i] || 0}); calculateSalesTotals()"></td>
                <td><input type="number" class="price" value="${pricesList[i] || 0}" min="0" oninput="calculateSalesTotals()"></td>
                <td class="itemTotal">₹0.00</td>
                <td><button class="btn btn-sm btn-outline-danger" onclick="deleteSalesRow(this)">Remove</button></td>`;
            tbody.appendChild(row);

            // Set the select to the correct item and trigger handleProductSelect to get CP
            const sel = row.querySelector('select');
            const isGstReturn = parseFloat(inv.GST_amount || 0) > 0;
            let matchedIndex = 0;
            for (let j = 0; j < sel.options.length; j++) {
                const valParts = sel.options[j].value.split('|');
                if (valParts[0] === item.trim()) {
                    const optGst = parseFloat(sel.options[j].dataset.gst || 0);
                    if (isGstReturn && optGst > 0) {
                        matchedIndex = j;
                        break;
                    } else if (!isGstReturn && optGst === 0) {
                        matchedIndex = j;
                        break;
                    }
                    matchedIndex = j;
                }
            }
            sel.selectedIndex = matchedIndex;
            handleProductSelect(sel); // Trigger to set CP
            // Restore original price after handleProductSelect overwrites it
            row.querySelector('.price').value = pricesList[i] || 0;

            // Overwrite unit if original exists
            const unitSel = row.querySelector('.unit-select');
            if (unitsList[i]) {
                for (let k = 0; k < unitSel.options.length; k++) {
                    if (unitSel.options[k].value === unitsList[i]) {
                        unitSel.selectedIndex = k;
                        break;
                    }
                }
            }
        });

        calculateSalesTotals();
    }

    /* ─── Validate that return qty doesn't exceed sold qty ─── */
    function validateReturnQty(input, maxQty) {
        const val = parseInt(input.value) || 0;
        if (val > maxQty) {
            input.value = maxQty;
            alert('Return quantity cannot exceed sold quantity (' + maxQty + ')');
        }
        if (val < 0) input.value = 0;
    }

    function addSalesItem() {
        const tbody = document.querySelector('#salesItemTable tbody');
        const row = document.createElement('tr');
        row.innerHTML = `
        <td><select class="form-select form-select-sm" onchange="handleProductSelect(this); calculateSalesTotals()">
            <option value="">Select Product</option>
            <?php
            $result = $conn->query("SELECT item_name, unit, price, sale_price, gst_rate FROM retail_invetory WHERE inventory_of = '$user_name' ORDER BY item_name ASC");
            if ($result) {
                while ($row2 = $result->fetch_assoc()) {
                    $u = htmlspecialchars($row2['unit'] ?? '');
                    $p = htmlspecialchars($row2['price'] ?? '0');
                    $sp = htmlspecialchars($row2['sale_price'] ?? '0');
                    $g = htmlspecialchars($row2['gst_rate'] ?? '0');
                    $name = htmlspecialchars($row2['item_name']);
                    echo "<option data-unit='$u' data-price='$p' data-sale-price='$sp' data-gst='$g' data-name='$name' value='$name|$g'>$name ($u) - GST: $g%</option>";
                }
            }
            ?>
        </select></td>
        <td><input type="text" placeholder="Description"></td>
        <td class="purchase-rate-cell no-print text-muted bg-light" style="font-weight:600;">₹0.00</td>
        <td>
            <select class="form-select form-select-sm unit-select">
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
            </select>
        </td>
        <td><input type="number" class="sold-qty" value="-" readonly style="background:#f0f0f0; cursor:not-allowed;"></td>
        <td><input type="number" class="qty" value="1" min="1" oninput="calculateSalesTotals()"></td>
        <td><input type="number" class="price price-input" value="0" min="0" oninput="calculateSalesTotals()"></td>
        <td class="itemTotal">₹0.00</td>
        <td><button class="btn btn-sm btn-outline-danger" onclick="deleteSalesRow(this)">Remove</button></td>`;
        tbody.appendChild(row);
        calculateSalesTotals();
    }
    function deleteSalesRow(btn) { btn.closest('tr').remove(); calculateSalesTotals(); }
    function calculateSalesTotals() {
        let subTotal = 0;
        document.querySelectorAll('#salesItemTable tbody tr').forEach(row => {
            const qty = parseFloat(row.querySelector('.qty')?.value || 0);
            const price = parseFloat(row.querySelector('.price')?.value || 0);
            const total = qty * price;
            const itemTotalEl = row.querySelector('.itemTotal');
            if (itemTotalEl) itemTotalEl.textContent = `₹${total.toFixed(2)}`;
            subTotal += total;
        });
        const rate = parseFloat(document.getElementById('gsttaxRate').value || 0);
        const gst = subTotal * (rate / 100);
        const total = subTotal + gst;
        document.getElementById('subTotal').textContent = subTotal.toFixed(2);
        document.getElementById('gstTax').textContent = gst.toFixed(2);
        document.getElementById('grandTotal').textContent = total.toFixed(2);
        document.getElementById('taxLabel').textContent = `${rate}%`;
    }
    function collectSaleseData() {
        let item_names = [], descriptions = [], units = [], quantities = [], prices = [], totals = [], gst_rates = [];
        document.querySelectorAll("#salesItemTable tbody tr").forEach(row => {
            const selectEl = row.children[0].querySelector("select");
            const selectValue = selectEl.value;
            if (selectValue) {
                const parts = selectValue.split('|');
                item_names.push(parts[0]);
                gst_rates.push(parts[1] || '0');
            } else {
                item_names.push('');
                gst_rates.push('0');
            }
            descriptions.push(row.children[1].querySelector("input").value);
            units.push(row.querySelector('.unit-select').value);
            const qty = row.querySelector('.qty').value;
            const price = row.querySelector('.price').value;
            quantities.push(qty);
            prices.push(price);
            totals.push((qty * price).toFixed(2));
        });

        // Validate
        const customer = document.getElementById("salesCustomer").value;
        const paymentMethod = document.getElementById("salesPaymentMethod").value;
        const returnDate = document.getElementById("salesDate").value;
        if (!customer) { alert('Please select a customer'); return; }
        if (!paymentMethod) { alert('Please select a payment method'); return; }
        if (!returnDate) { alert('Please select a return date'); return; }

        const data = {
            table: editingSalesId ? editingSalesTable : activeSalesButtonId,
            sales_return_id: editingSalesId,
            customer_name: customer,
            payment_method: paymentMethod,
            date: returnDate,
            tax_rate: document.getElementById("gsttaxRate").value,
            notes: document.getElementById("salestextarea").value,
            subtotal: document.getElementById("subTotal").innerText,
            GST_amount: document.getElementById("gstTax").innerText,
            grand_total: document.getElementById("grandTotal").innerText,
            item_names: item_names.join(","),
            descriptions: descriptions.join(","),
            units: units.join(","),
            quantities: quantities.join(","),
            prices: prices.join(","),
            totals: totals.join(","),
            gst_rates: gst_rates.join(","),
            original_invoice_id: document.getElementById("originalInvoiceSelect").value,
            whatAction: editingSalesId ? "updateSalesReturn" : "createSales",
        };
        fetch("billing.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(data)
        })
            .then(res => res.json())
            .then(resp => {
                if (!resp.success) { alert("Error: " + resp.message); return; }
                location.reload();
            })
            .catch(() => alert("Error submitting"));
    }
    function printReturn(type, id) {
        const url = `view-sales-return.php?print=1&type=${type}&id=${encodeURIComponent(id)}`;
        const win = window.open(url, '_blank');
        win.focus();
    }
    function openBnplPaymentModal(invoiceId, balance) {
        document.getElementById('bnplInvoiceId').value = invoiceId;
        const dueAmt = parseFloat(balance);
        document.getElementById('bnplDueAmount').textContent = dueAmt.toLocaleString('en-IN', {minimumFractionDigits: 2});
        
        // Reset advance display
        document.getElementById('bnplAdvanceContainer').style.display = 'none';
        window.currentAdvanceBalance = 0;

        // Fetch advance balance
        fetch(`store_dashboard.php?action=get_dashboard_list&type=get_customer_advance&invoice_id=${invoiceId}`)
            .then(res => res.json())
            .then(res => {
                if(res.success && res.data.balance > 0) {
                    window.currentAdvanceBalance = res.data.balance;
                    document.getElementById('bnplAdvanceBalance').textContent = res.data.balance.toLocaleString('en-IN', {minimumFractionDigits: 2});
                    document.getElementById('bnplAdvanceContainer').style.display = 'block';
                }
            })
            .catch(err => console.error("Error fetching advance:", err));

        // Auto-fill amount field
        const amtInput = document.getElementById('bnplPaymentInput');
        if(amtInput) {
            amtInput.value = balance;
            amtInput.max = balance;
        }

        const modal = new bootstrap.Modal(document.getElementById('bnplPaymentModal'));
        modal.show();
    }

    window.updateBnplAdvanceLimit = function() {
        const method = document.getElementById('bnplMethodSelect').value;
        const amtInput = document.getElementById('bnplPaymentInput');
        const dueAmt = parseFloat(document.getElementById('bnplDueAmount').textContent.replace(/,/g, ''));
        
        if (method === 'Advance') {
            const available = window.currentAdvanceBalance || 0;
            if (available <= 0) {
                alert("No advance balance found for this customer.");
                document.getElementById('bnplMethodSelect').value = 'Cash';
                return;
            }
            // Use the smaller of (Due Amount) or (Available Advance)
            const maxUsable = Math.min(dueAmt, available);
            amtInput.value = maxUsable.toFixed(2);
            amtInput.max = maxUsable;
            
            if (available < dueAmt) {
                // Show a small hint if it's a partial payment
                console.log("Partial advance payment applied.");
            }
        } else {
            amtInput.value = dueAmt.toFixed(2);
            amtInput.max = dueAmt;
        }
    }
    function recalcFilteredGrandTotal() {
        const table = document.getElementById('invoice_table');
        if (!table) return;
        let sum = 0;
        const grandTotalIndex = 16;
        const rows = table.querySelectorAll('tbody tr');
        rows.forEach(row => {
            if (row.style.display === 'none') return;
            const cell = row.children[grandTotalIndex];
            if (!cell) return;
            const val = parseFloat(cell.innerText.replace(/[₹,]/g, '')) || 0;
            sum += val;
        });
        document.getElementById('filteredGrandTotal').innerText = '₹' + sum.toLocaleString('en-IN', {minimumFractionDigits: 2});
    }
    document.getElementById('paymentMethodFilter').addEventListener('change', applyMainFilters);
    /* ─── Export CSV ─── */
    function exportTableToCSV(filename = 'invoices.csv') {
        const table = document.getElementById("invoice_table") || document.getElementById("table") || document.getElementById("supplyTable");
        if (!table) return;
        const csv = Array.from(table.querySelectorAll('tr'))
            .map(row => Array.from(row.querySelectorAll('th, td'))
                .map(c => `"${c.innerText.trim().replace(/"/g, '""')}"`)
                .join(','))
            .join('\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8;' }));
        a.download = filename;
        a.click();
        URL.revokeObjectURL(a.href);
    }
    function redirect() { window.location.href = "store_dashboard.php?page=inventory"; }
</script>

<!-- Edit Transaction Modal -->
<div class="modal fade" id="editTransactionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="api_process_payment.php">
            <input type="hidden" name="action" value="update_payment">
            <input type="hidden" name="payment_id" id="edit_pay_id">
            <input type="hidden" name="invoice_id" id="edit_pay_inv_id">
            <input type="hidden" name="redirect" value="store_dashboard.php?page=billing&tab=payments">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Partial Payment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Payment Date</label>
                        <input type="date" name="payment_date" id="edit_pay_date" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Amount (₹)</label>
                        <input type="number" step="0.01" name="amount" id="edit_pay_amount" class="form-control" required>
                        <small class="text-muted">Warning: Changing amount updates invoice balance.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Method</label>
                        <select name="payment_method" id="edit_pay_method" class="form-select">
                            <option value="Cash">Cash</option>
                            <option value="Digital payment">Digital / UPI</option>
                            <option value="Payment gateway">Card / Gateway</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <input type="text" name="notes" id="edit_pay_notes" class="form-control">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
function editTransaction(row) {
    document.getElementById('edit_pay_id').value = row.id;
    document.getElementById('edit_pay_inv_id').value = row.invoice_id;
    document.getElementById('edit_pay_date').value = row.payment_date;
    document.getElementById('edit_pay_amount').value = row.amount;
    document.getElementById('edit_pay_method').value = row.payment_method;
    document.getElementById('edit_pay_notes').value = row.notes;
    
    var modal = new bootstrap.Modal(document.getElementById('editTransactionModal'));
    modal.show();
}

function openRefundModal(invId, amount) {
    document.getElementById('refund_invoice_id').value = invId;
    document.getElementById('refund_amount').value = amount;
    document.getElementById('refund_display_inv').innerText = invId;
    document.getElementById('refund_display_amount').innerText = amount.toFixed(2);
    
    var modal = new bootstrap.Modal(document.getElementById('refundModal'));
    modal.show();
}
</script>

<!-- Refund Modal -->
<div class="modal fade" id="refundModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="api_process_payment.php">
            <input type="hidden" name="action" value="RefundOverpayment">
            <input type="hidden" name="invoice_id" id="refund_invoice_id">
            <input type="hidden" name="redirect" value="store_dashboard.php?page=billing">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Refund Overpayment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Refunding overpayment for Invoice #<strong id="refund_display_inv">--</strong></p>
                    <div class="alert alert-info">
                        Customer is owed: <strong>₹<span id="refund_display_amount">0.00</span></strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Refund Amount (₹)</label>
                        <input type="number" step="0.01" name="amount" id="refund_amount" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Refund Date</label>
                        <input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Method</label>
                        <select name="payment_method" class="form-select">
                            <option value="Cash">Cash</option>
                            <option value="Digital payment">Digital / UPI</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <input type="text" name="notes" class="form-control" placeholder="e.g. Overpayment refund">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-danger">Process Refund</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                </div>
            </div>
        </form>
    </div>
</div>
</body>
</html>