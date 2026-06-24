<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('log_errors', 1);
ini_set('error_log', 'd:/public_html/Dashboard/Factory/billing_system_debug.log');
error_log("--- Billing System Load Started ---");
include_once '../../_conn.php';
include_once 'database.php';

$user_name = $_SESSION['user_name'];
// $factory_identity is expected to be provided by the dashboard shell
if (!isset($factory_identity)) {
    $factory_identity = $user_name;
    $identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
    $identity_stmt->bind_param("s", $user_name);
    $identity_stmt->execute();
    $res = $identity_stmt->get_result();
    if ($iRow = $res->fetch_assoc()) $factory_identity = $iRow['factory_name'];
    $identity_stmt->close();
}

// --- PREPARE DATA ---
$user_esc = $conn->real_escape_string($user_name);
$fact_esc = $conn->real_escape_string($factory_identity);
$productOptionsHtml = '<option value="">Select Item</option>';
$qOpt = "SELECT p.productName as item_name, p.selling_price as sale_price, p.default_unit as pack_unit, 
             p.default_pack_size as units_per_pack, p.raw_material_total_cost as raw_cost, p.product_total_cost as total_cost,
     (SELECT SUM(s.quantity * s.units_per_pack) FROM factory_stock s WHERE s.item_name = p.productName AND (s.created_for='$user_esc' OR s.created_for='$fact_esc') AND s.status IN ('In Stock', 'Low Stock')) as avail_stock
     FROM factory_product p
     WHERE (p.created_for='$user_esc' OR p.created_for='$fact_esc')
     ORDER BY p.productName ASC";
$resOpt = $conn->query($qOpt);
if ($resOpt) {
    while($s = $resOpt->fetch_assoc()) {
        $stock = (float)($s['avail_stock'] ?? 0);
        $productOptionsHtml .= "<option data-price='{$s['sale_price']}' data-stock='{$stock}' data-unit='".($s['pack_unit']?:'PCS')."' data-units-per-pack='{$s['units_per_pack']}' value='".htmlspecialchars($s['item_name'])."'>".htmlspecialchars($s['item_name'])." [Raw: ₹".number_format((float)$s['raw_cost'],1)." | Total: ₹".number_format((float)$s['total_cost'],1)."]</option>";
    }
}

// --- AJAX POST HANDLERS ---
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $contentType = $_SERVER["CONTENT_TYPE"] ?? '';
    if (strpos($contentType, 'application/json') !== false) {
        $data = json_decode(file_get_contents("php://input"), true);
        $whatAction = $data['whatAction'] ?? '';

        if ($whatAction === 'createInvoice' || $whatAction === 'createQuotation' || $whatAction === 'createCreditNote') {
            $type = ($whatAction === 'createInvoice') ? 'Invoice' : (($whatAction === 'createQuotation') ? 'Quotation' : 'CreditNote');
            $res = handleFactoryBillingAction($conn, $data, $user_name, $factory_identity, $type);
            echo json_encode($res);
            exit;
        }

        if ($whatAction === 'updateInvoice' || $whatAction === 'updateQuotation' || $whatAction === 'updateCreditNote') {
            $type = (strpos($whatAction, 'Invoice') !== false) ? 'Invoice' : ((strpos($whatAction, 'Quotation') !== false) ? 'Quotation' : 'CreditNote');
            $res = handleFactoryBillingAction($conn, $data, $user_name, $factory_identity, $type, true);
            echo json_encode($res);
            exit;
        }

        if ($whatAction === 'getBillingData') {
            $type = $data['type'];
            $id = $data['id'];
            $table = ($type === 'Invoice') ? 'factory_invoice' : (($type === 'Quotation') ? 'factory_quotation' : 'factory_credit_note');
            $id_col = ($type === 'Invoice' || $type === 'Quotation') ? 'invoice_id' : 'sales_return_id';
            $stmt = $conn->prepare("SELECT * FROM $table WHERE $id_col = ? AND created_for = ? LIMIT 1");
            $stmt->bind_param("ss", $id, $user_name);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            echo json_encode(['success' => !!$row, 'data' => $row]);
            exit;
        }

        if ($whatAction === 'createSales') {
            $res = handleFactorySalesReturn($conn, $data, $user_name, $factory_identity);
            echo json_encode($res);
            exit;
        }

        if ($whatAction === 'getSRCustomers') {
            $stmt = $conn->prepare("SELECT DISTINCT customer_name FROM factory_invoice WHERE created_for = ? ORDER BY customer_name ASC");
            $stmt->bind_param("s", $user_name);
            $stmt->execute();
            $res = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode(['success' => true, 'data' => $res]);
            exit;
        }

        if ($whatAction === 'getSRInvoices') {
            $cust = $data['customer_name'] ?? '';
            $stmt = $conn->prepare("SELECT invoice_id, date, grand_total FROM factory_invoice WHERE customer_name = ? AND created_for = ? ORDER BY date DESC");
            $stmt->bind_param("ss", $cust, $user_name);
            $stmt->execute();
            $res = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode(['success' => true, 'data' => $res]);
            exit;
        }

        if ($whatAction === 'getSRInvoiceData') {
            $invId = $data['invoice_id'] ?? '';
            $stmt = $conn->prepare("SELECT i.*, c.address, c.contact FROM factory_invoice i LEFT JOIN factory_customer c ON i.customer_Id = c.customer_Id WHERE i.invoice_id = ? AND (i.created_for = ? OR i.created_for = ?) LIMIT 1");
            $stmt->bind_param("sss", $invId, $user_name, $factory_identity);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            echo json_encode(['success' => !!$row, 'data' => $row]);
            exit;
        }

        if ($whatAction === 'delete_record') {
            $table = $data['table'] ?? '';
            $id_val = $data['id'] ?? '';
            $id_col = ($table === 'factory_invoice' || $table === 'factory_quotation') ? 'invoice_id' : 'sales_return_id';
            
            // Return stock if it was an invoice
            if ($table === 'factory_invoice') {
                $oldS = $conn->prepare("SELECT item_name, quantity FROM $table WHERE $id_col = ? AND (created_for = ? OR created_for = ?)");
                $oldS->bind_param("sss", $id_val, $user_name, $factory_identity); $oldS->execute();
                $oldR = $oldS->get_result()->fetch_assoc();
                if ($oldR) {
                    $oItems = explode(',', $oldR['item_name']); $oQtys = explode(',', $oldR['quantity']);
                    for ($i=0; $i<count($oItems); $i++) {
                        $item = trim($oItems[$i]); $qtyUnits = floatval($oQtys[$i]);
                        $updOld = $conn->prepare("UPDATE factory_stock SET quantity = quantity + (? / units_per_pack), status = 'In Stock' WHERE item_name = ? AND (created_for = ? OR created_for = ?) ORDER BY stock_id DESC LIMIT 1");
                        $updOld->bind_param("dsss", $qtyUnits, $item, $user_name, $factory_identity);
                        $updOld->execute(); $updOld->close();
                    }
                }
                $oldS->close();
            }

            $stmt = $conn->prepare("DELETE FROM $table WHERE $id_col = ? AND (created_for = ? OR created_for = ?)");
            $stmt->bind_param("sss", $id_val, $user_name, $factory_identity);
            if ($stmt->execute()) {
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'message' => $conn->error]);
            }
            exit;
        }
    }
}

function handleFactoryBillingAction($conn, $data, $user_name, $factory_identity, $type, $isUpdate = false) {
    $table = ($type === 'Invoice') ? 'factory_invoice' : (($type === 'Quotation') ? 'factory_quotation' : 'factory_credit_note');
    $id_col = ($type === 'Invoice' || $type === 'Quotation') ? 'invoice_id' : 'sales_return_id';

    $conn->begin_transaction();
    try {
        if ($isUpdate) {
            $newId = $data['edit_id'];
            if ($type === 'Invoice') {
                $oldS = $conn->prepare("SELECT item_name, quantity FROM $table WHERE $id_col = ? AND (created_for = ? OR created_for = ?)");
                $oldS->bind_param("sss", $newId, $user_name, $factory_identity); $oldS->execute();
                $oldR = $oldS->get_result()->fetch_assoc();
                if ($oldR) {
                    $oItems = explode(',', $oldR['item_name']); $oQtys = explode(',', $oldR['quantity']);
                    for ($i=0; $i<count($oItems); $i++) {
                        $item = trim($oItems[$i]); $qtyUnits = floatval($oQtys[$i]);
                        // Return as packs: qtyUnits / units_per_pack
                        // FORCE status to 'In Stock' to reactivate the batch if it was empty
                        $updOld = $conn->prepare("UPDATE factory_stock SET quantity = quantity + (? / units_per_pack), status = 'In Stock' WHERE item_name = ? AND (created_for = ? OR created_for = ?) ORDER BY stock_id ASC LIMIT 1");
                        $updOld->bind_param("dsss", $qtyUnits, $item, $user_name, $factory_identity);
                        $updOld->execute(); $updOld->close();
                    }
                }
                $oldS->close();
            }
        } else {
            $prefix = ($type === 'Invoice') ? 'INV' : (($type === 'Quotation') ? 'QUO' : 'CN');
            $currentYear = date("Y");
            $stmt = $conn->prepare("SELECT $id_col FROM $table WHERE $id_col LIKE ? AND created_for = ? ORDER BY $id_col DESC LIMIT 1 FOR UPDATE");
            $pat = $prefix . '-' . $currentYear . '-%';
            $stmt->bind_param("ss", $pat, $user_name); $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $num = 1; if ($row) { $parts = explode('-', $row[$id_col]); $num = intval(end($parts)) + 1; }
            $newId = $prefix . '-' . $currentYear . '-' . str_pad($num, 4, '0', STR_PAD_LEFT);
            $stmt->close();
        }
        
        // Validation: Required fields
        if (empty($data['customer_name'])) throw new Exception("Customer Name is required.");
        if (empty($data['item_names'])) throw new Exception("At least one item is required.");
        if (!isset($data['grand_total']) || floatval($data['grand_total']) < 0) throw new Exception("Invalid Grand Total.");

        if ($type === 'Invoice') {
            $items = explode(',', $data['item_names']); $qtys = explode(',', $data['quantities']);
            for ($i=0; $i<count($items); $i++) {
                $item = trim($items[$i]); $reqUnits = floatval($qtys[$i]);
                
                // 1. Global Stock Check (Sum of units: quantity * upk)
                $sStmt = $conn->prepare("SELECT SUM(quantity * units_per_pack) as total FROM factory_stock WHERE item_name = ? AND (created_for = ? OR created_for = ?) AND status IN ('In Stock', 'Low Stock')");
                $sStmt->bind_param("sss", $item, $user_name, $factory_identity); $sStmt->execute();
                $sRes = $sStmt->get_result()->fetch_assoc();
                $totalUnitsAvail = (float)($sRes['total'] ?? 0);
                if ($totalUnitsAvail < $reqUnits) throw new Exception("Insufficient stock for $item. Total units available: " . $totalUnitsAvail);
                $sStmt->close();

                // 2. Multi-Record Deduction Loop (Subtracting packs)
                $unitsRem = $reqUnits;
                $batchS = $conn->prepare("SELECT stock_id, quantity, units_per_pack FROM factory_stock WHERE item_name = ? AND (created_for = ? OR created_for = ?) AND status IN ('In Stock', 'Low Stock') AND quantity > 0 ORDER BY stock_id ASC");
                $batchS->bind_param("sss", $item, $user_name, $factory_identity); $batchS->execute();
                $batches = $batchS->get_result();
                
                while ($unitsRem > 0.001 && $bRow = $batches->fetch_assoc()) {
                    $bId = $bRow['stock_id'];
                    $upk = (int)($bRow['units_per_pack'] ?: 1);
                    $bUnits = (float)$bRow['quantity'] * $upk;
                    
                    $takeUnits = min($unitsRem, $bUnits);
                    $takePacks = $takeUnits / $upk;
                    
                    $upd = $conn->prepare("UPDATE factory_stock SET status = CASE WHEN quantity - ? <= 0.01 THEN 'Out of Stock' ELSE 'In Stock' END, quantity = quantity - ? WHERE stock_id = ?");
                    $upd->bind_param("ddi", $takePacks, $takePacks, $bId); $upd->execute(); $upd->close();
                    
                    $unitsRem -= $takeUnits;
                }
                $batchS->close();

                if ($unitsRem > 0.001) {
                    throw new Exception("Insufficient stock in batches for $item. Could not deduct remaining " . $unitsRem . " units.");
                }
            }
        }

        $total = floatval($data['grand_total']);
        $meth = $data['payment_method'] ?? 'Cash';
        if ($isUpdate) {
            if ($type === 'Invoice') {
                $paid = floatval($data['paid_amount'] ?? 0);
                // Update or insert the initial payment record
                $pCheck = $conn->prepare("SELECT id FROM factory_invoice_payments WHERE invoice_id = ? ORDER BY id ASC LIMIT 1");
                $pCheck->bind_param("s", $newId); $pCheck->execute();
                $pRow = $pCheck->get_result()->fetch_assoc(); $pCheck->close();
                if ($pRow) {
                    $pUpd = $conn->prepare("UPDATE factory_invoice_payments SET amount = ?, payment_method = ? WHERE id = ?");
                    $pUpd->bind_param("dsi", $paid, $meth, $pRow['id']); $pUpd->execute(); $pUpd->close();
                } else if ($paid > 0) {
                    $payIns = $conn->prepare("INSERT INTO factory_invoice_payments (invoice_id, payment_date, amount, payment_method, notes) VALUES (?, ?, ?, ?, ?)");
                    $payIns->bind_param("ssdss", $newId, $data['date'], $paid, $meth, $data['notes']);
                    $payIns->execute(); $payIns->close();
                }
                // Recalculate total paid from all payment records
                $pSum = $conn->prepare("SELECT SUM(amount) as paid FROM factory_invoice_payments WHERE invoice_id = ?");
                $pSum->bind_param("s", $newId); $pSum->execute();
                $paid = floatval($pSum->get_result()->fetch_assoc()['paid'] ?? 0); $pSum->close();
            } else {
                $paid = 0;
            }
        } else {
            $paid = ($type === 'Invoice') ? floatval($data['paid_amount'] ?? 0) : 0;
            if ($paid > 0) {
                $payIns = $conn->prepare("INSERT INTO factory_invoice_payments (invoice_id, payment_date, amount, payment_method, notes) VALUES (?, ?, ?, ?, ?)");
                $payIns->bind_param("ssdss", $newId, $data['date'], $paid, $meth, $data['notes']);
                $payIns->execute(); $payIns->close();
            }
        }
        $bal = $total - $paid;
        $status = ($type === 'Quotation') ? 'Active' : (($bal <= 0.01) ? 'Completed' : 'Pending');

        if ($isUpdate) {
            $sql = "UPDATE $table SET customer_name=?, customer_contact=?, customer_address=?, customer_location=?, document_type=?, date=?, due_date=?, tax_rate=?, notes=?, subtotal=?, transport_charges=?, other_charges=?, GST_amount=?, grand_total=?, paid_amount=?, balance_amount=?, item_name=?, description=?, unit=?, quantity=?, price=?, total=?, status=?, payment_method=? WHERE $id_col = ? AND created_for = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("sssssssssdddddddssssssssss", $data['customer_name'], $data['customer_contact'], $data['customer_address'], $data['customer_location'], $type, $data['date'], $data['due_date'], $data['tax_rate'], $data['notes'], $data['subtotal'], $data['transport_charges'], $data['other_charges'], $data['GST_amount'], $data['grand_total'], $paid, $bal, $data['item_names'], $data['descriptions'], $data['units'], $data['quantities'], $data['prices'], $data['totals'], $status, $meth, $newId, $user_name);
        } else {
            $sql = "INSERT INTO $table ($id_col, customer_name, customer_contact, customer_address, customer_location, document_type, date, due_date, tax_rate, notes, subtotal, transport_charges, other_charges, GST_amount, grand_total, paid_amount, balance_amount, item_name, description, unit, quantity, price, total, status, payment_method, created_by, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("ssssssssssdddddddssssssssss", $newId, $data['customer_name'], $data['customer_contact'], $data['customer_address'], $data['customer_location'], $type, $data['date'], $data['due_date'], $data['tax_rate'], $data['notes'], $data['subtotal'], $data['transport_charges'], $data['other_charges'], $data['GST_amount'], $data['grand_total'], $paid, $bal, $data['item_names'], $data['descriptions'], $data['units'], $data['quantities'], $data['prices'], $data['totals'], $status, $meth, $user_name, $user_name);
        }
        if (!$stmt->execute()) throw new Exception("Action failed: " . $stmt->error); $stmt->close();
        $conn->commit();
        return ['success' => true, 'id' => $newId];
    } catch (Exception $e) { $conn->rollback(); return ['success' => false, 'message' => $e->getMessage()]; }
}

function handleFactorySalesReturn($conn, $data, $user_name, $factory_identity) {
    $conn->begin_transaction();
    try {
        // ID Generation
        $currentYear = date("Y");
        $stmtId = $conn->prepare("SELECT sales_return_id FROM factory_sales_return WHERE sales_return_id LIKE ? AND created_for = ? ORDER BY sales_return_id DESC LIMIT 1 FOR UPDATE");
        $pat = 'SR-' . $currentYear . '-%';
        $stmtId->bind_param("ss", $pat, $user_name);
        $stmtId->execute();
        $rowId = $stmtId->get_result()->fetch_assoc();
        $num = 1;
        if ($rowId) {
            $parts = explode('-', $rowId['sales_return_id']);
            $num = intval(end($parts)) + 1;
        }
        $newId = 'SR-' . $currentYear . '-' . str_pad($num, 4, '0', STR_PAD_LEFT);

        $sql = "INSERT INTO factory_sales_return (sales_return_id, original_invoice_id, customer_name, date, tax_rate, item, description, quantity, unit, price, total, subtotal, GST_amount, Grand_total, payment_method, notes, created_by, created_for) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $ins = $conn->prepare($sql);
        $tax = floatval($data['tax_rate'] ?? 0);
        $sub = floatval($data['subtotal'] ?? 0);
        $gst = floatval($data['GST_amount'] ?? 0);
        $ins->bind_param("ssssdssssssdddssss", 
            $newId, $data['original_invoice_id'], $data['customer_name'], $data['date'], $tax, $data['item_names'], $data['descriptions'], 
            $data['quantities'], $data['units'], $data['prices'], $data['totals'], $sub, $gst, $data['grand_total'],
            $data['payment_method'], $data['notes'], $user_name, $user_name
        );
        if (!$ins->execute()) throw new Exception("Return failed: " . $ins->error);

        // Restore Stock
        $items = explode(',', $data['item_names']);
        $qtys = explode(',', $data['quantities']);
        for ($i=0; $i<count($items); $i++) {
            $item = trim($items[$i]); $qtyUnits = floatval($qtys[$i]);
            // Return as packs: qtyUnits / units_per_pack
            // FORCE status to 'In Stock' and use ASC (Oldest) order
            $updS = $conn->prepare("UPDATE factory_stock SET quantity = quantity + (? / units_per_pack), status = 'In Stock' WHERE item_name = ? AND (created_for = ? OR created_for = ?) ORDER BY stock_id ASC LIMIT 1");
            $updS->bind_param("dsss", $qtyUnits, $item, $user_name, $factory_identity);
            $updS->execute();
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
        
        $trxDesc = "Sales Return $newId for Invoice #{$data['original_invoice_id']} (" . (trim($data['customer_name']) ?: 'Unknown') . ")";
        $trxType = "Sales Return";
        $trxStatus = "Completed";
        $trxAmt = floatval($data['grand_total']);
        $trxMeth = $data['payment_method'] ?: 'Cash';
        $trxDate = $data['date'] ?: date('Y-m-d');
        
        $trxStmt = $conn->prepare("INSERT INTO transactions (Transaction_ID, Date, Description, Type, Amount, Status, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $trxStmt->bind_param("ssssdss", $newTrxId, $trxDate, $trxDesc, $trxType, $trxAmt, $trxStatus, $trxMeth);
        if (!$trxStmt->execute()) throw new Exception("Transaction recording failed: " . $trxStmt->error);
        $trxStmt->close();

        $conn->commit();
        return ['success' => true];
    } catch (Exception $e) {
        $conn->rollback();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

// Fetch Data for Tables
$invoices = get_factory_billing_records($conn, 'factory_invoice', $user_name);
$quotations = get_factory_billing_records($conn, 'factory_quotation', $user_name);
$creditNotes = get_factory_billing_records($conn, 'factory_credit_note', $user_name);
$salesReturns = get_factory_billing_records($conn, 'factory_sales_return', $user_name);
$payments = get_factory_payment_history($conn, $user_name);

function get_factory_billing_records($conn, $table, $user) {
    if ($table === 'factory_invoice' || $table === 'factory_quotation') {
        $id_col = 'invoice_id';
    } else if ($table === 'factory_sales_return' || $table === 'factory_credit_note') {
        $id_col = 'sales_return_id';
    } else {
        $id_col = 'id';
    }
    $stmt = $conn->prepare("SELECT * FROM $table WHERE created_for = ? ORDER BY $id_col DESC");
    $stmt->bind_param("s", $user);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Escape globals for string-interpolated queries below
$user_esc = $conn->real_escape_string($user_name);
$fact_esc = $conn->real_escape_string($factory_identity);

function get_factory_payment_history($conn, $user) {
    $stmt = $conn->prepare("SELECT p.*, i.customer_name FROM factory_invoice_payments p JOIN factory_invoice i ON p.invoice_id = i.invoice_id WHERE i.created_for = ? ORDER BY p.payment_date DESC, p.id DESC");
    $stmt->bind_param("s", $user);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}
?>

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<style>
    .nav-tabs .nav-link { color: #495057; font-weight: 500; border: none; padding: 12px 20px; }
    .nav-tabs .nav-link.active { color: #0d6efd; border-bottom: 3px solid #0d6efd; background: transparent; }
    .card { border-radius: 15px; border: none; overflow: visible !important; }
    .btn-action { width: 32px; height: 32px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; transition: all 0.2s; }
    .badge-paid { background: #e6fffa; color: #047481; }
    .badge-pending { background: #fffaf0; color: #975a16; }
    .dropdown-menu { border: none; box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08); border-radius: 10px; padding: 8px 0; }
    .dropdown-item { padding: 8px 20px; font-size: 0.9rem; transition: all 0.2s; }
    .dropdown-item:hover { background-color: #f8f9fa; color: #0d6efd; }
</style>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold mb-1">Billing & Accounts</h2>
            <p class="text-muted mb-0">Manage factory invoices, quotations and sales returns</p>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-primary" onclick="openBillingModal('Invoice')"><i class="fas fa-plus me-2"></i>New Invoice</button>
            <div class="dropdown">
                <button class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown">More Actions</button>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="#" onclick="openBillingModal('Quotation')">Create Quotation</a></li>
                    <li><a class="dropdown-item" href="#" onclick="openSalesModal(event)" id="sales_return">Sales Return</a></li>
                </ul>
            </div>
        </div>
    </div>

    <ul class="nav nav-tabs mb-4" id="billingTabs">
        <li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#invoicesTab">Invoices</a></li>
        <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#quotationsTab">Quotations</a></li>
        <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#returnsTab">Returns</a></li>
        <!-- <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#creditNotesTab">Credit Notes</a></li> -->
        <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#paymentsTab">Payments</a></li>
    </ul>

    <div class="tab-content">
        <!-- INVOICES TAB -->
        <div class="tab-pane fade show active" id="invoicesTab">
            <div class="card shadow-sm overflow-visible p-3">
                <table class="table table-hover datatable" id="tableInvoices">
                    <thead>
                        <tr>
                            <th>ID</th><th>Date</th><th>Customer</th><th>Total</th><th>Paid</th><th>Balance</th><th>Status</th><th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($invoices as $row): ?>
                        <tr>
                            <td class="fw-bold"><?= $row['invoice_id'] ?></td>
                            <td><?= date('d M Y', strtotime($row['date'])) ?></td>
                            <td><?= htmlspecialchars($row['customer_name']) ?></td>
                            <td>₹<?= number_format($row['grand_total'], 2) ?></td>
                            <td class="text-success">₹<?= number_format($row['paid_amount'], 2) ?></td>
                            <td class="text-danger">₹<?= number_format($row['balance_amount'], 2) ?></td>
                            <td><span class="badge rounded-pill <?= $row['status'] === 'Completed' ? 'badge-paid' : 'badge-pending' ?>"><?= $row['status'] ?></span></td>
                            <td>
                                <div class="dropdown">
                                    <button class="btn btn-light btn-sm dropdown-toggle" data-bs-toggle="dropdown" data-bs-boundary="viewport"><i class="fas fa-ellipsis-v"></i></button>
                                    <ul class="dropdown-menu dropdown-menu-end">
                                        <li><a class="dropdown-item" href="view-invoice.php?invoice_id=<?= $row['invoice_id'] ?>" target="_blank"><i class="fas fa-eye me-2"></i>View</a></li>
                                        <li><a class="dropdown-item" href="view-invoice.php?invoice_id=<?= $row['invoice_id'] ?>&print=true" target="_blank"><i class="fas fa-print me-2"></i>Print</a></li>
                                        <li><a class="dropdown-item" href="view-invoice.php?invoice_id=<?= $row['invoice_id'] ?>&download=true"><i class="fas fa-download me-2"></i>Download</a></li>
                                        <li><a class="dropdown-item text-warning" href="#" onclick="editBilling('Invoice', '<?= $row['invoice_id'] ?>')"><i class="fas fa-edit me-2"></i>Edit</a></li>
                                        <li><hr class="dropdown-divider"></li>
                                        <?php if($row['balance_amount'] > 0): ?>
                                        <li><a class="dropdown-item text-primary" href="#" onclick="openPayModal('<?= $row['invoice_id'] ?>', <?= $row['balance_amount'] ?>, '<?= htmlspecialchars($row['customer_name']) ?>')"><i class="fas fa-money-bill-wave me-2"></i>Record Payment</a></li>
                                        <?php endif; ?>
                                        <li><a class="dropdown-item" href="#" onclick="managePayments('<?= $row['invoice_id'] ?>')"><i class="fas fa-history me-2"></i>Manage Payments</a></li>
                                        <li><a class="dropdown-item text-danger" href="#" onclick="deleteRecord('factory_invoice', '<?= $row['invoice_id'] ?>')"><i class="fas fa-trash me-2"></i>Delete</a></li>
                                    </ul>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- QUOTATIONS TAB -->
        <div class="tab-pane fade" id="quotationsTab">
            <div class="card shadow-sm overflow-visible p-3">
                <table class="table table-hover datatable" id="tableQuotations">
                    <thead><tr><th>ID</th><th>Date</th><th>Customer</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php foreach($quotations as $row): ?>
                        <tr>
                            <td class="fw-bold"><?= $row['invoice_id'] ?></td>
                            <td><?= date('d M Y', strtotime($row['date'])) ?></td>
                            <td><?= htmlspecialchars($row['customer_name']) ?></td>
                            <td>₹<?= number_format($row['grand_total'], 2) ?></td>
                            <td><span class="badge bg-light text-dark"><?= $row['status'] ?></span></td>
                            <td>
                                <a href="view-invoice.php?invoice_id=<?= $row['invoice_id'] ?>&type=quotation" class="btn btn-light btn-sm" target="_blank"><i class="fas fa-eye"></i></a>
                                <button class="btn btn-light btn-sm text-danger" onclick="editBilling('Quotation', '<?= $row['invoice_id'] ?>')"><i class="fas fa-edit"></i></button>
                                 <button class="btn btn-light btn-sm text-danger" onclick="deleteRecord('factory_quotation', '<?= $row['invoice_id'] ?>')"><i class="fas fa-trash"></i></button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- RETURNS TAB -->
        <div class="tab-pane fade" id="returnsTab">
            <div class="card shadow-sm overflow-visible p-3">
                <table class="table table-hover datatable" id="tableReturns">
                    <thead><tr><th>ID</th><th>Date</th><th>Original INV</th><th>Customer</th><th>Total</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php foreach($salesReturns as $row): ?>
                        <tr>
                            <td class="fw-bold"><?= $row['sales_return_id'] ?></td>
                            <td><?= date('d M Y', strtotime($row['date'])) ?></td>
                            <td><?= $row['original_invoice_id'] ?></td>
                            <td><?= htmlspecialchars($row['customer_name']) ?></td>
                            <td>₹<?= number_format($row['Grand_total'], 2) ?></td>
                            <td>
                                <a href="view-sales-return.php?id=<?= $row['sales_return_id'] ?>" class="btn btn-light btn-sm" target="_blank"><i class="fas fa-eye"></i></a>
                                <button class="btn btn-light btn-sm text-danger" onclick="deleteRecord('factory_sales_return', '<?= $row['sales_return_id'] ?>')"><i class="fas fa-trash"></i></button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- CREDIT NOTES TAB -->
        <!-- <div class="tab-pane fade" id="creditNotesTab">
            <div class="card shadow-sm overflow-visible p-3">
                <table class="table table-hover datatable" id="tableCreditNotes">
                    <thead><tr><th>ID</th><th>Date</th><th>Customer</th><th>Total</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php foreach($creditNotes as $row): ?>
                        <tr>
                            <td class="fw-bold"><?= $row['sales_return_id'] ?></td>
                            <td><?= date('d M Y', strtotime($row['date'])) ?></td>
                            <td><?= htmlspecialchars($row['customer_name']) ?></td>
                            <td>₹<?= number_format($row['Grand_total'], 2) ?></td>
                            <td>
                                <a href="view-sales-return.php?id=<?= $row['sales_return_id'] ?>&type=credit_note" class="btn btn-light btn-sm" target="_blank"><i class="fas fa-eye"></i></a>
                                <button class="btn btn-light btn-sm text-danger" onclick="editBilling('CreditNote', '<?= $row['sales_return_id'] ?>')"><i class="fas fa-edit"></i></button>
                                 <button class="btn btn-light btn-sm text-danger" onclick="deleteRecord('factory_credit_note', '<?= $row['sales_return_id'] ?>')"><i class="fas fa-trash"></i></button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div> -->

        <!-- PAYMENTS TAB -->
        <div class="tab-pane fade" id="paymentsTab">
            <div class="card shadow-sm overflow-visible p-3">
                <table class="table table-hover datatable" id="tablePayments">
                    <thead><tr><th>Date</th><th>Invoice ID</th><th>Customer</th><th>Method</th><th>Amount</th><th>Notes</th></tr></thead>
                    <tbody>
                        <?php foreach($payments as $p): ?>
                        <tr>
                            <td><?= date('d M Y', strtotime($p['payment_date'])) ?></td>
                            <td class="fw-bold"><?= $p['invoice_id'] ?></td>
                            <td><?= htmlspecialchars($p['customer_name']) ?></td>
                            <td><span class="badge bg-info-subtle text-info"><?= $p['payment_method'] ?></span></td>
                            <td class="fw-bold text-success">₹<?= number_format($p['amount'], 2) ?></td>
                            <td class="small text-muted"><?= htmlspecialchars($p['notes']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- BILLING MODAL (Invoice/Quotation/Credit Note) -->
<div class="modal fade" id="billingModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="billingModalTitle">New Invoice</h5>
                <input type="hidden" id="edit_id">
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body bg-light">
                <div class="card p-3 mb-3">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label text-muted small fw-bold">CUSTOMER NAME</label>
                            <input type="text" id="customer_name" class="form-control" placeholder="Search or Enter Name">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-muted small fw-bold">CONTACT NO</label>
                            <input type="text" id="customer_contact" class="form-control" placeholder="Phone Number">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-muted small fw-bold">ADDRESS</label>
                            <input type="text" id="customer_address" class="form-control" placeholder="Full Address">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-muted small fw-bold">LOCATION</label>
                            <input type="text" id="customer_location" class="form-control" placeholder="City/Area">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label text-muted small fw-bold">DATE</label>
                            <input type="date" id="doc_date" class="form-control" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label text-muted small fw-bold">DUE DATE</label>
                            <input type="date" id="due_date" class="form-control" value="<?= date('Y-m-d', strtotime('+30 days')) ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label text-muted small fw-bold">DOCUMENT TYPE</label>
                            <select id="doc_type" class="form-select " onchange="toggleGST()">
                                <option value="with GST">With GST</option>
                                <option value="without GST">Without GST</option>
                            </select>
                        </div>
                        <div class="col-md-2" id="gst_rate_container">
                            <label class="form-label text-muted small fw-bold">GST RATE</label>
                            <select id="tax_rate" class="form-select" onchange="calculateTotals()">
                                <option value="5">GST 5%</option>
                                <option value="12">GST 12%</option>
                                <option value="18" selected>GST 18%</option>
                                <option value="28">GST 28%</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="card p-0 overflow-hidden shadow-sm">
                    <table class="table table-borderless mb-0" id="itemTable">
                        <thead class="bg-secondary bg-opacity-10 text-uppercase small fw-bold">
                            <tr>
                                <th style="width: 30%">Item / Product</th>
                                <th style="width: 20%">Description</th>
                                <th style="width: 10%">Packs</th>
                                <th style="width: 15%">Total Units</th>
                                <th style="width: 10%">Price (₹)</th>
                                <th style="width: 10%">Total (₹)</th>
                                <th style="width: 5%"></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                    <div class="p-3 border-top"><button class="btn btn-outline-primary btn-sm" onclick="addItemRow()"><i class="fas fa-plus me-1"></i>Add Row</button></div>
                </div>

                <div class="row mt-4">
                    <div class="col-md-6">
                        <div class="card p-3 h-100">
                            <label class="form-label text-muted small fw-bold">NOTES / TERMS</label>
                            <textarea id="billing_notes" class="form-control" rows="4" placeholder="Additional notes, bank details, delivery terms..."></textarea>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card p-3 shadow-sm bg-primary bg-opacity-10">
                            <div class="d-flex justify-content-between mb-2"><span>Subtotal</span><span id="subtotalVal">₹0.00</span></div>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Transport Charges</span>
                                <div style="width: 120px;"><input type="number" id="transport_charges" class="form-control form-control-sm text-end" value="0.00" oninput="calculateTotals()"></div>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Other Charges</span>
                                <div style="width: 120px;"><input type="number" id="other_charges" class="form-control form-control-sm text-end" value="0.00" oninput="calculateTotals()"></div>
                            </div>
                            <div class="d-flex justify-content-between mb-2 gst-row"><span>GST Amount</span><span id="gstVal">₹0.00</span></div>
                            <hr>
                            <div class="d-flex justify-content-between align-items-center"><h5 class="fw-bold mb-0">Grand Total</h5><h4 class="fw-bold text-primary mb-0" id="grandTotalVal">₹0.00</h4></div>
                            
                            <div id="payment_section" class="mt-3 p-3 bg-white rounded-3 shadow-sm">
                                <label class="text-muted small fw-bold d-block mb-2">PAYMENT RECEIVED NOW</label>
                                <div class="row g-2">
                                    <div class="col-6">
                                        <select id="payment_method" class="form-select" onchange="handlePaymentMethodChange()">
                                            <option>Cash</option><option>Digital payment</option><option>BNPL</option>
                                        </select>
                                    </div>
                                    <div class="col-6"><input type="number" id="paid_amount" class="form-control" placeholder="Amount Paid" readonly></div>
                                </div>
                                <small id="payment_hint" class="text-muted mt-1 d-block"><i class="fas fa-info-circle me-1"></i>Amount auto-set to Grand Total for Cash/Digital. Editable for BNPL.</small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary px-4 fw-bold" onclick="submitBilling()">Create <span id="btnLabel">Invoice</span></button>
            </div>
        </div>
    </div>
</div>

<!-- PAY MODAL -->
<div class="modal fade" id="payModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="api_process_payment.php" method="POST">
                <div class="modal-header"><h5 class="modal-title fw-bold">Record Payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="invoice_id" id="payInvoiceId">
                    <input type="hidden" name="status" value="Pay">
                    <div class="p-4 bg-light rounded-4 mb-4 text-center">
                        <p class="text-muted mb-1">Outstanding Balance for <span id="payCustomer" class="fw-bold"></span></p>
                        <h2 class="fw-bold text-danger">₹<span id="payBalance">0.00</span></h2>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Amount (₹)</label>
                        <input type="number" step="0.01" name="payment_amount" id="payInput" class="form-control form-control-lg fw-bold text-success" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Method</label>
                        <select name="payment_method" class="form-select">
                            <option>Cash</option><option>Digital payment</option><option>BNPL</option>
                        </select>
                    </div>
                    <div class="mb-0"><label class="form-label">Notes</label><textarea name="payment_notes" class="form-control" rows="2"></textarea></div>
                </div>
                <div class="modal-footer"><button type="submit" class="btn btn-success px-4">Record Payment</button></div>
            </form>
        </div>
    </div>
</div>

<!-- SALES RETURN MODAL -->
<div class="modal fade" id="salesModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
             <div class="modal-header"><h5 class="modal-title fw-bold" id="salesModalTitle">Sales Return</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
             <div class="modal-body bg-light">
                  <div class="row g-3 mb-3">
                      <div class="col-md-4">
                          <label class="form-label small fw-bold text-muted">CUSTOMER</label>
                          <select id="salesCustomer" class="form-select" onchange="onSRCustomerChange(this.value)">
                              <option value="">Select Customer</option>
                          </select>
                      </div>
                      <div class="col-md-4">
                          <label class="form-label small fw-bold text-muted">ORIGINAL INVOICE #</label>
                          <select id="originalInvoiceId" class="form-select" onchange="onSRInvoiceChange(this.value)">
                              <option value="">Select Invoice</option>
                          </select>
                      </div>
                      <div class="col-md-4">
                          <label class="form-label small fw-bold text-muted">RETURN DATE</label>
                          <input type="date" id="salesDate" class="form-control" value="<?= date('Y-m-d') ?>">
                      </div>
                      <div class="col-md-8">
                          <label class="form-label small fw-bold text-muted">CUSTOMER ADDRESS & CONTACT</label>
                          <input type="text" id="salesCustomerInfo" class="form-control" readonly placeholder="Auto-populated from Invoice">
                      </div>
                      <div class="col-md-4">
                          <label class="form-label small fw-bold text-muted">PAYMENT METHOD</label>
                          <select class="form-select" id="salesPaymentMethod">
                              <option>Cash</option><option>Digital payment</option><option>BNPL</option>
                          </select>
                      </div>
                      <div class="col-md-4">
                          <label>Tax Rate (%):</label>
                          <input type="number" id="salesTaxRate" class="form-control" value="0" oninput="updateSalesTotals()">
                      </div>
                  </div>
                  <table class="table table-sm table-bordered bg-white" id="salesItemTable">
                      <thead class="table-light"><tr><th>Item Name</th><th>Description</th><th style="width:100px">Packs</th><th style="width:150px">Total Units</th><th>Price</th><th>Total</th><th style="width:40px"></th></tr></thead>
                      <tbody></tbody>
                  </table>
                  <button class="btn btn-sm btn-outline-primary mt-2" onclick="addSalesRow()">+ Add Item</button>
                  <div class="row mt-3">
                      <div class="col-md-6">
                           <textarea id="salesNotes" class="form-control" placeholder="Return notes..."></textarea>
                      </div>
                      <div class="col-md-6 text-end">
                           <div class="d-flex justify-content-between"><span>Subtotal:</span><span id="salesSubtotal">0.00</span></div>
                           <div class="d-flex justify-content-between"><span>GST:</span><span id="salesGstAmt">0.00</span></div>
                           <hr>
                           <h5 class="fw-bold">Return Total: ₹<span id="salesGrandTotal">0.00</span></h5>
                      </div>
                  </div>
             </div>
             <div class="modal-footer"><button class="btn btn-primary px-4" onclick="submitSalesReturn()">Submit Return</button></div>
        </div>
    </div>
</div>

<!-- MANAGE PAYMENTS MODAL -->
<div class="modal fade" id="managePaymentsModal" tabindex="-1">
    <div class="modal-dialog modal-lg border-0 shadow-lg">
        <div class="modal-content overflow-hidden">
            <div class="modal-header bg-dark text-white py-3">
                <h5 class="modal-title fw-bold">Payment History: #<span id="manageInvId"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="manageTable">
                        <thead class="bg-light"><tr><th>Date</th><th>Amount</th><th>Method</th><th>Notes</th><th class="text-end">Actions</th></tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

<script>
window.onerror = function(msg, url, lineNo, columnNo, error) {
    console.error('JS Error: ' + msg + ' at ' + lineNo + ':' + columnNo);
    alert('JavaScript Error detected: ' + msg);
    return false;
};
window.onunhandledrejection = function(event) {
    console.error('Unhandled Promise Rejection:', event.reason);
    alert('Background process failed: ' + event.reason);
};

let currentBillingType = 'Invoice';

$(document).ready(function() {
    $('.datatable').DataTable({ order: [[0, 'desc']], pageLength: 10 });

    // Prevent double form submissions for standard forms
    $('form').on('submit', function() {
        const $form = $(this);
        const $buttons = $form.find('button[type="submit"], input[type="submit"]');
        const clickedBtn = document.activeElement;
        if (clickedBtn && clickedBtn.name) {
            $form.append($('<input>', {
                type: 'hidden',
                name: clickedBtn.name,
                value: clickedBtn.value
            }));
        }
        setTimeout(function() {
            $buttons.prop('disabled', true);
        }, 50);
    });
});

/** 
 * Aggressively finds a matching option in a select element.
 * Tries exact, then trimmed/case-insensitive, then alphanumeric-only.
 */
function findOptionAggressive(sel, target) {
    if (!sel || !target) return null;
    const cleanTarget = target.trim();
    if (!cleanTarget) return null;
    const norm = (s) => (s || "").toLowerCase().replace(/[^a-z0-9]/g, '');
    const targetNorm = norm(cleanTarget);
    
    const opts = Array.from(sel.options);
    
    // 1. Exact value match
    let match = opts.find(o => o.value === cleanTarget);
    if (match) return match;
    
    // 2. Trimmed, case-insensitive match
    match = opts.find(o => o.value.trim().toLowerCase() === cleanTarget.toLowerCase());
    if (match) return match;
    
    // 3. Normalized alphanumeric match
    match = opts.find(o => norm(o.value) === targetNorm);
    if (match && targetNorm) return match;
    
    return null;
}

function openBillingModal(type) {
    currentBillingType = type;
    document.getElementById('edit_id').value = '';
    document.getElementById('billingModalTitle').textContent = 'New ' + type;
    document.getElementById('btnLabel').textContent = type;
    document.getElementById('payment_section').style.display = (type === 'Invoice') ? 'block' : 'none';
    document.getElementById('customer_name').value = '';
    document.getElementById('customer_contact').value = '';
    document.getElementById('customer_address').value = '';
    document.getElementById('customer_location').value = '';
    document.getElementById('transport_charges').value = '0.00';
    document.getElementById('other_charges').value = '0.00';
    document.getElementById('billing_notes').value = '';
    document.getElementById('paid_amount').value = '';
    document.getElementById('payment_method').value = 'Cash';
    handlePaymentMethodChange();
    document.querySelector('#itemTable tbody').innerHTML = '';
    addItemRow();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('billingModal')).show();
}

function editBilling(type, id) {
    currentBillingType = type;
    document.getElementById('edit_id').value = id;
    document.getElementById('billingModalTitle').textContent = 'Edit ' + type;
    document.getElementById('btnLabel').textContent = 'Update ' + type;
    // Show payment section for Invoice edits too
    document.getElementById('payment_section').style.display = (type === 'Invoice') ? 'block' : 'none';

    fetch('billing_system.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ whatAction: 'getBillingData', type: type, id: id })
    })
    .then(r => r.json()).then(res => {
        if (res.success) {
            const d = res.data;
            document.getElementById('customer_name').value = d.customer_name;
            document.getElementById('customer_contact').value = d.customer_contact || '';
            document.getElementById('customer_address').value = d.customer_address || '';
            document.getElementById('customer_location').value = d.customer_location || '';
            document.getElementById('transport_charges').value = parseFloat(d.transport_charges || 0).toFixed(2);
            document.getElementById('other_charges').value = parseFloat(d.other_charges || 0).toFixed(2);
            document.getElementById('doc_date').value = d.date;
            document.getElementById('due_date').value = d.due_date;
            document.getElementById('doc_type').value = d.tax_rate ? 'with GST' : 'without GST';
            if (d.tax_rate) document.getElementById('tax_rate').value = d.tax_rate;
            document.getElementById('billing_notes').value = d.notes;

            // Populate payment fields
            if (type === 'Invoice') {
                document.getElementById('payment_method').value = d.payment_method || 'Cash';
                document.getElementById('paid_amount').value = parseFloat(d.paid_amount || 0).toFixed(2);
                handlePaymentMethodChange();
            }

            toggleGST();
            const tbody = document.querySelector('#itemTable tbody');
            tbody.innerHTML = '';

            if (!d.item_name) { calculateTotals(); return; }
            const names = d.item_name.split(',');
            const descs = (d.description || "").split(',');
            const units = (d.unit || "").split(',');
            const qtys = (d.quantity || "").split(',');
            const prices = (d.price || "").split(',');

            for (let i = 0; i < names.length; i++) {
                addItemRow();
                const tr = tbody.lastElementChild;
                const sel = tr.querySelector('.product-select');
                const cleanName = (names[i] || "").trim();
                if (!cleanName) continue;
                
                let matchedOpt = findOptionAggressive(sel, cleanName);
                
                if (matchedOpt) {
                    sel.value = matchedOpt.value;
                } else {
                    const opt = document.createElement('option');
                    opt.value = cleanName;
                    opt.textContent = cleanName + " (Saved)";
                    sel.appendChild(opt);
                    sel.value = cleanName;
                }
                
                handleProductSelect(sel); 
                tr.querySelector('.desc-input').value = descs[i] || '';
                tr.querySelector('.qty-input').value = qtys[i] || 0;
                tr.querySelector('.price-input').value = prices[i] || 0;
                
                const upk = parseInt(tr.dataset.unitsPerPack || 1);
                const qUnits = parseFloat(qtys[i] || 0);
                const packsNum = (qUnits / upk);
                tr.querySelector('.packs-input').value = isNaN(packsNum) ? 0 : packsNum.toFixed(2);
                tr.querySelector('.unit_label')?.textContent || (tr.querySelector('.unit-label').textContent = (units[i] || 'PCS'));
                
                // Store original quantity to allow valid edits without self-blocking
                tr.dataset.oldQty = qUnits;
            }
            calculateTotals();
            bootstrap.Modal.getOrCreateInstance(document.getElementById('billingModal')).show();
        } else {
            alert('Error: ' + res.message);
        }
    });
}

function addItemRow() {
    const tbody = document.querySelector("#itemTable tbody");
    const tr = document.createElement("tr");
    tr.className = "border-bottom";
    tr.innerHTML = `
        <td class="p-2">
            <select class="form-select border-0 bg-light product-select" onchange="handleProductSelect(this)">
                <?= $productOptionsHtml ?>
            </select>
        </td>
        <td class="p-2"><input type="text" class="form-control border-0 bg-transparent desc-input" placeholder="Optional desc..."></td>
        <td class="p-2">
            <input type="number" class="form-control bg-light packs-input" value="1" placeholder="Packs" oninput="calculateUnits(this)">
            <div class="avail-packs-hint text-primary small mt-1" style="font-size: 0.70rem; font-weight: 600;"></div>
        </td>
        <td class="p-2">
            <div class="input-group input-group-sm">
                <input type="number" class="form-control bg-light qty-input" value="1" oninput="calculateTotals()">
                <span class="input-group-text bg-transparent border-0 small unit-label">PCS</span>
            </div>
            <div class="qty-calc-hint text-muted small mt-1" style="font-size: 0.65rem;">Formula: 1 packs x 1 = 1 PCS</div>
            <div class="avail-stock-hint text-primary small mt-1" style="font-size: 0.70rem; font-weight: 600;"></div>
        </td>
        <td class="p-2"><input type="number" class="form-control border-0 bg-light price-input" oninput="calculateTotals()"></td>
        <td class="p-2 fw-bold text-end"><span class="row-total">0.00</span></td>
        <td class="p-2"><button class="btn btn-link btn-sm text-danger" onclick="this.closest('tr').remove(); calculateTotals();"><i class="fas fa-trash"></i></button></td>
    `;
    tbody.appendChild(tr);
}

function calculateUnits(el) {
    const row = el.closest('tr');
    const packs = parseFloat(el.value || 0);
    const upk = parseInt(row.dataset.unitsPerPack || 1);
    const unit = row.querySelector('.unit-label').textContent.split(' ')[0] || 'PCS';
    
    // Update inputs
    const qtyInput = row.querySelector('.qty-input');
    const totalQty = (packs * upk);
    qtyInput.value = totalQty;

    const qtyCalcHint = row.querySelector('.qty-calc-hint');
    if (qtyCalcHint) qtyCalcHint.textContent = `Formula: ${packs} packs x ${upk} = ${totalQty} ${unit}`;
    
    // Validation Hints
    const sel = row.querySelector('.product-select');
    if (sel && sel.selectedIndex !== -1) {
        const opt = sel.options[sel.selectedIndex];
        const stock = parseFloat(opt.dataset.stock || 0);
        const oldQty = parseFloat(row.dataset.oldQty || 0);
        const effectiveAvail = stock + oldQty;
        
        const pHint = row.querySelector('.avail-packs-hint');
        const uHint = row.querySelector('.avail-stock-hint');
        
        if (totalQty > effectiveAvail) {
            if (pHint) pHint.classList.add('text-danger', 'fw-bold');
            if (uHint) uHint.classList.add('text-danger', 'fw-bold');
        } else {
            if (pHint) pHint.classList.remove('text-danger', 'fw-bold');
            if (uHint) uHint.classList.remove('text-danger', 'fw-bold');
        }
    }
    
    calculateTotals();
}

function handleProductSelect(sel) {
    if (!sel || sel.selectedIndex === -1) {
        console.warn("handleProductSelect: No option selected or invalid element", sel);
        return;
    }
    const opt = sel.options[sel.selectedIndex];
    if (!opt) return;
    
    const row = sel.closest('tr');
    if (row && opt.dataset && opt.dataset.price) {
        row.querySelector('.price-input').value = opt.dataset.price;
        const unit = opt.dataset.unit || 'PCS';
        const pack_unit = opt.dataset.pack_unit || '';
        const stock = opt.dataset.stock || 0;
        const upk = opt.dataset.unitsPerPack || 1;
        row.dataset.unitsPerPack = upk;
        row.querySelector('.unit-label').textContent = unit;
        
        const packsAvail = upk > 0 ? (stock / upk).toFixed(2) : 0;

        // Hint 1: Packs Column
        const pHint = row.querySelector('.avail-packs-hint');
        if (pHint) pHint.innerHTML = `<i class="fas fa-warehouse me-1"></i>Stock: ${packsAvail} packs`;

        // Hint 2: Units Column
        const uHint = row.querySelector('.avail-stock-hint');
        if (uHint) uHint.innerHTML = `<i class="fas fa-warehouse me-1"></i>Stock: ${stock} ${unit}`;
        
        // Trigger calculation to update the formula (packs x upk = total)
        const packsInput = row.querySelector('.packs-input');
        if (packsInput) calculateUnits(packsInput);
    }
    calculateTotals();
}

function calculateTotals() {
    let sub = 0;
    document.querySelectorAll('#itemTable tbody tr').forEach(row => {
        const q = parseFloat(row.querySelector('.qty-input').value || 0);
        const p = parseFloat(row.querySelector('.price-input').value || 0);
        const tot = q * p;
        row.querySelector('.row-total').textContent = tot.toFixed(2);
        sub += tot;
    });
    const gstRate = parseFloat(document.getElementById('tax_rate').value || 0);
    const withGst = document.getElementById('doc_type').value === 'with GST';
    const transport = parseFloat(document.getElementById('transport_charges').value || 0);
    const other = parseFloat(document.getElementById('other_charges').value || 0);
    const gstAmt = withGst ? (sub * gstRate / 100) : 0;
    const grand = sub + gstAmt + transport + other;

    document.getElementById('subtotalVal').textContent = '₹' + sub.toFixed(2);
    document.getElementById('gstVal').textContent = '₹' + gstAmt.toFixed(2);
    document.getElementById('grandTotalVal').textContent = '₹' + grand.toFixed(2);

    // Auto-update paid amount for non-BNPL methods
    handlePaymentMethodChange();
}

function handlePaymentMethodChange() {
    const method = document.getElementById('payment_method').value;
    const paidInput = document.getElementById('paid_amount');
    const grandText = document.getElementById('grandTotalVal').textContent.replace('₹','');
    const grandTotal = parseFloat(grandText) || 0;
    
    if (method === 'BNPL') {
        paidInput.readOnly = false;
        paidInput.classList.remove('bg-light');
        // Don't auto-set for BNPL — let user enter manually
    } else {
        paidInput.readOnly = true;
        paidInput.classList.add('bg-light');
        paidInput.value = grandTotal.toFixed(2);
    }
}

function toggleGST() {
    const withGst = document.getElementById('doc_type').value === 'with GST';
    document.getElementById('gst_rate_container').style.display = withGst ? 'block' : 'none';
    document.querySelectorAll('.gst-row').forEach(el => el.style.display = withGst ? 'flex' : 'none');
    calculateTotals();
}

function submitBilling() {
    const custName = document.getElementById('customer_name').value;
    const docDate = document.getElementById('doc_date').value;
    
    if (!custName) return alert('Please select or enter a Customer Name');
    if (!docDate) return alert('Please select a Date');

    let items = [], qtys = [], prices = [], totals = [], units = [], descs = [];
    let validationError = null;

    document.querySelectorAll('#itemTable tbody tr').forEach((row, index) => {
        const productSelect = row.querySelector('.product-select');
        const p = productSelect.value;
        const q = parseFloat(row.querySelector('.qty-input').value || 0);
        const price = parseFloat(row.querySelector('.price-input').value || 0);

        if (!p) {
            validationError = `Row ${index + 1}: Please select a product.`;
        } else if (q <= 0) {
            validationError = `Row ${index + 1}: Quantity must be greater than 0.`;
        } else {
            // Inventory check
            const opt = productSelect.options[productSelect.selectedIndex];
            const stock = parseFloat(opt.dataset.stock || 0);
            const oldQty = parseFloat(row.dataset.oldQty || 0);
            const totalAvail = stock + oldQty;
            if (q > totalAvail) {
                validationError = `Row ${index + 1}: Quantity (${q}) exceeds available stock (${totalAvail.toFixed(2)}).`;
            }
        }

        if (p) {
            items.push(p);
            qtys.push(q);
            prices.push(price);
            totals.push(row.querySelector('.row-total').textContent);
            units.push(row.querySelector('.unit-label').textContent);
            descs.push(row.querySelector('.desc-input').value);
        }
    });

    if (validationError) return alert(validationError);
    if (!items.length) return alert('Add at least one item');

    const paidAmt = parseFloat(document.getElementById('paid_amount').value || 0);
    const grandTotalVal = parseFloat(document.getElementById('grandTotalVal').textContent.replace('₹','')) || 0;
    const paymentMethod = document.getElementById('payment_method').value;

    if (paidAmt < 0) return alert('Paid amount cannot be negative');
    if (paymentMethod === 'BNPL' && paidAmt > grandTotalVal) {
        return alert('For BNPL, paid amount cannot exceed the Grand Total');
    }

    const editId = document.getElementById('edit_id').value;
    const data = {
        whatAction: (editId ? 'update' : 'create') + currentBillingType,
        edit_id: editId,
        customer_name: custName,
        customer_contact: document.getElementById('customer_contact').value,
        customer_address: document.getElementById('customer_address').value,
        customer_location: document.getElementById('customer_location').value,
        date: docDate,
        due_date: document.getElementById('due_date').value,
        document_type: document.getElementById('doc_type').value,
        tax_rate: document.getElementById('tax_rate').value,
        notes: document.getElementById('billing_notes').value,
        subtotal: document.getElementById('subtotalVal').textContent.replace('₹',''),
        transport_charges: document.getElementById('transport_charges').value,
        other_charges: document.getElementById('other_charges').value,
        GST_amount: document.getElementById('gstVal').textContent.replace('₹',''),
        grand_total: grandTotalVal,
        paid_amount: paidAmt,
        payment_method: paymentMethod,
        item_names: items.join(","), descriptions: descs.join(","), units: units.join(","), quantities: qtys.join(","), prices: prices.join(","), totals: totals.join(",")
    };

    const submitBtn = document.querySelector('#billingModal .modal-footer button.btn-primary');
    if (submitBtn) submitBtn.disabled = true;

    fetch('billing_system.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data) })
    .then(r => r.json()).then(res => {
        if(res.success) {
            alert(currentBillingType + (editId ? ' Updated: ' : ' Created: ') + res.id);
            location.reload();
        } else {
            alert('Error: ' + res.message);
            if (submitBtn) submitBtn.disabled = false;
        }
    }).catch(err => {
        alert('Connection error. Please try again.');
        if (submitBtn) submitBtn.disabled = false;
    });
}

// Payment Modals
function openPayModal(invId, bal, cust) {
    document.getElementById('payInvoiceId').value = invId;
    document.getElementById('payBalance').textContent = bal.toFixed(2);
    document.getElementById('payCustomer').textContent = cust;
    document.getElementById('payInput').value = bal.toFixed(2);
    new bootstrap.Modal(document.getElementById('payModal')).show();
}

function managePayments(invId) {
    document.getElementById('manageInvId').textContent = invId;
    const tbody = document.querySelector('#manageTable tbody');
    tbody.innerHTML = '<tr><td colspan="5" class="text-center p-4"><div class="spinner-border text-primary spinner-border-sm"></div> Loading...</td></tr>';
    
    fetch('api_process_payment.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'fetch_payments', invoice_id:invId}) })
    .then(r => r.json()).then(res => {
        tbody.innerHTML = '';
        if(res.payments && res.payments.length) {
            res.payments.forEach(p => {
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td>${p.payment_date}</td>
                    <td class="fw-bold text-success">₹${parseFloat(p.amount).toFixed(2)}</td>
                    <td><span class="badge bg-light text-dark">${p.payment_method}</span></td>
                    <td class="small">${p.notes || ''}</td>
                    <td class="text-end"><button class="btn btn-sm btn-link text-danger" onclick="deletePayment(${p.id})"><i class="fas fa-trash"></i></button></td>
                `;
                tbody.appendChild(tr);
            });
        } else {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center p-4">No payments found</td></tr>';
        }
    });
    new bootstrap.Modal(document.getElementById('managePaymentsModal')).show();
}

function deletePayment(payId) {
    if(!confirm('Reverse this payment?')) return;
    fetch('api_process_payment.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({action:'delete_payment', payment_id:payId}) })
    .then(r => r.json()).then(res => { if(res.success) location.reload(); else alert(res.message); });
}

function deleteRecord(table, id) {
    if(!confirm('Permanently delete this record?')) return;
    fetch('billing_system.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({whatAction:'delete_record', table:table, id:id}) })
    .then(r => r.json()).then(res => { if(res.success) location.reload(); else alert(res.message); });
}

// Sales Returns
function openSalesModal(e) {
    document.querySelector('#salesItemTable tbody').innerHTML = '';
    document.getElementById('salesCustomer').innerHTML = '<option value="">Loading...</option>';
    document.getElementById('originalInvoiceId').innerHTML = '<option value="">Select Invoice</option>';
    document.getElementById('salesCustomerInfo').value = '';
    
    populateSRCustomers();
    new bootstrap.Modal(document.getElementById('salesModal')).show();
}

function populateSRCustomers() {
    fetch('billing_system.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({whatAction: 'getSRCustomers'}) })
    .then(r => r.json()).then(res => {
        const sel = document.getElementById('salesCustomer');
        sel.innerHTML = '<option value="">Select Customer</option>';
        if(res.success) {
            res.data.forEach(c => {
                sel.innerHTML += `<option value="${c.customer_name}">${c.customer_name}</option>`;
            });
        }
    });
}

function onSRCustomerChange(name) {
    const invSel = document.getElementById('originalInvoiceId');
    invSel.innerHTML = '<option value="">Loading...</option>';
    document.getElementById('salesCustomerInfo').value = '';
    if(!name) return;

    fetch('billing_system.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({whatAction: 'getSRInvoices', customer_name: name}) })
    .then(r => r.json()).then(res => {
        invSel.innerHTML = '<option value="">Select Invoice</option>';
        if(res.success) {
            res.data.forEach(inv => {
                invSel.innerHTML += `<option value="${inv.invoice_id}">${inv.invoice_id} (${inv.date}) - ₹${parseFloat(inv.grand_total).toFixed(2)}</option>`;
            });
        }
    });
}

function onSRInvoiceChange(id) {
    if(!id) return;
    const tbody = document.querySelector('#salesItemTable tbody');
    tbody.innerHTML = '<tr><td colspan="6" class="text-center p-3"><div class="spinner-border spinner-border-sm text-primary"></div> Loading items...</td></tr>';

    fetch('billing_system.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({whatAction: 'getSRInvoiceData', invoice_id: id}) })
    .then(r => r.json()).then(res => {
        tbody.innerHTML = '';
        if(res.success && res.data) {
            const d = res.data;
            document.getElementById('salesTaxRate').value = d.tax_rate;
            document.getElementById('salesNotes').value = "Return against INV: " + d.invoice_id;
            
            // New: Show address and contact
            const info = [d.address, d.contact].filter(Boolean).join(" | ") || "No extra info found";
            document.getElementById('salesCustomerInfo').value = info;

            const names = d.item_name.split(',');
            const qtys = d.quantity.split(',');
            const prices = d.price.split(',');
            const units = (d.unit || "").split(',');
            const descs = (d.description || "").split(',');

            for(let i=0; i<names.length; i++) {
                addSRRow(names[i].trim(), qtys[i], prices[i], units[i]||'PCS', descs[i]||'');
            }
        }
    });
}

function addSRRow(n='', q=1, p=0, u='PCS', d='') {
    const tbody = document.querySelector("#salesItemTable tbody");
    const tr = document.createElement("tr");
    tr.innerHTML = `
        <td>
            <select class="form-select form-select-sm product-select" onchange="handleSRProductSelect(this)">
                <?= $productOptionsHtml ?>
            </select>
        </td>
        <td><input type="text" class="form-control form-control-sm desc" value="${d}" placeholder="Desc..."></td>
        <td>
            <input type="number" class="form-control form-control-sm packs-input" value="1" oninput="calculateSRUnits(this)">
            <div class="avail-packs-hint text-primary small mt-1" style="font-size: 0.70rem; font-weight: 600;"></div>
        </td>
        <td>
            <div class="input-group input-group-sm">
                <input type="number" class="form-control qty" value="${q}" oninput="updateSalesTotals()">
                <span class="input-group-text p-1 small unit-label">${u}</span>
            </div>
            <div class="qty-calc-hint text-muted small mt-1" style="font-size: 0.65rem;"></div>
            <div class="sr-stock-hint text-primary small mt-1" style="font-size: 0.70rem; font-weight: 600;"></div>
        </td>
        <td><input type="number" class="form-control form-control-sm price" value="${p}" oninput="updateSalesTotals()"></td>
        <td class="text-end fw-bold"><span class="row-total">0.00</span></td>
        <td><button class="btn btn-link btn-sm text-danger p-0" onclick="this.closest('tr').remove(); updateSalesTotals();"><i class="fas fa-trash"></i></button></td>
    `;
    tbody.appendChild(tr);
    const sel = tr.querySelector('.product-select');
    if (n) {
        let matchedOpt = findOptionAggressive(sel, n);
        if (matchedOpt) {
            sel.value = matchedOpt.value;
        } else {
            const opt = document.createElement('option');
            opt.value = n;
            opt.textContent = n + " (Saved)";
            sel.appendChild(opt);
            sel.value = n;
        }
        // Force selection logic but tell it it's an initial load so it calculates PACKS from QTY
        handleSRProductSelect(sel, true, q);
    }
    updateSalesTotals();
}

function handleSRProductSelect(sel, isInit = false, initQty = 0) {
    if (!sel || sel.selectedIndex === -1) return;
    const opt = sel.options[sel.selectedIndex];
    if (!opt) return;
    const row = sel.closest('tr');
    if (row && opt.dataset) {
        row.querySelector('.price').value = opt.dataset.price || 0;
        const unit = opt.dataset.unit || 'PCS';
        const stock = parseFloat(opt.dataset.stock || 0);
        const upk = parseInt(opt.dataset.unitsPerPack || 1);
        row.dataset.unitsPerPack = upk;
        
        const packsAvail = upk > 0 ? (stock / upk).toFixed(2) : 0;
        
        row.querySelector('.unit-label').textContent = unit;
        
        // Packs Hint
        const pHint = row.querySelector('.avail-packs-hint');
        if (pHint) pHint.innerHTML = `<i class="fas fa-warehouse me-1"></i>Stock: ${packsAvail} packs`;

        // Units Hint
        const uHint = row.querySelector('.sr-stock-hint');
        if (uHint) uHint.innerHTML = `<i class="fas fa-warehouse me-1"></i>Stock: ${stock} ${unit}`;
        
        // Handle Packs Logic
        const packsInput = row.querySelector('.packs-input');
        if (packsInput) {
            if (isInit) {
                // If initializing from invoice, calculate packs from the units
                const packsFromUnits = (parseFloat(initQty) / upk).toFixed(2);
                packsInput.value = packsFromUnits;
                // Force formula hint update
                const qtyCalcHint = row.querySelector('.qty-calc-hint');
                if (qtyCalcHint) qtyCalcHint.textContent = `Formula: ${packsFromUnits} packs x ${upk} = ${initQty} ${unit}`;
            } else {
                calculateSRUnits(packsInput);
            }
        }
    }
    updateSalesTotals();
}

function calculateSRUnits(el) {
    const row = el.closest('tr');
    const packs = parseFloat(el.value || 0);
    const upk = parseInt(row.dataset.unitsPerPack || 1);
    const unit = row.querySelector('.unit-label').textContent.split(' ')[0] || 'PCS';
    
    const qtyInput = row.querySelector('.qty');
    const totalQty = (packs * upk);
    qtyInput.value = totalQty;

    const qtyCalcHint = row.querySelector('.qty-calc-hint');
    if (qtyCalcHint) qtyCalcHint.textContent = `Formula: ${packs} packs x ${upk} = ${totalQty} ${unit}`;
    
    updateSalesTotals();
}

function addSalesRow() { addSRRow(); } // Wrapper for the "Add Row" button

function updateSalesTotals() {
    let t = 0;
    document.querySelectorAll('#salesItemTable tbody tr').forEach(row => {
        const q = parseFloat(row.querySelector('.qty').value || 0);
        const p = parseFloat(row.querySelector('.price').value || 0);
        const tot = q * p;
        row.querySelector('.row-total').textContent = tot.toFixed(2);
        t += tot;
    });
    const taxRate = parseFloat(document.getElementById('salesTaxRate').value || 0);
    const gst = t * taxRate / 100;
    const grand = t + gst;
    document.getElementById('salesSubtotal').textContent = t.toFixed(2);
    document.getElementById('salesGstAmt').textContent = gst.toFixed(2);
    document.getElementById('salesGrandTotal').textContent = grand.toFixed(2);
}

function submitSalesReturn() {
    let items = [], qtys = [], prices = [], totals = [], units = [], descs = [];
    document.querySelectorAll('#salesItemTable tbody tr').forEach(row => {
        const p = row.querySelector('.product-select').value;
        if(p) {
            items.push(p);
            qtys.push(row.querySelector('.qty').value);
            prices.push(row.querySelector('.price').value);
            totals.push(row.querySelector('.row-total').textContent);
            units.push(row.querySelector('.unit-label').textContent);
            descs.push(row.querySelector('.desc').value);
        }
    });

    const data = {
        whatAction: 'createSales',
        customer_name: document.getElementById('salesCustomer').value,
        original_invoice_id: document.getElementById('originalInvoiceId').value,
        payment_method: document.getElementById('salesPaymentMethod').value,
        date: document.getElementById('salesDate').value,
        tax_rate: document.getElementById('salesTaxRate').value,
        subtotal: document.getElementById('salesSubtotal').textContent,
        GST_amount: document.getElementById('salesGstAmt').textContent,
        grand_total: document.getElementById('salesGrandTotal').textContent,
        notes: document.getElementById('salesNotes').value, 
        item_names: items.join(","), quantities: qtys.join(","), prices: prices.join(","), totals: totals.join(","),
        units: units.join(","), descriptions: descs.join(",")
    };

    if(!data.customer_name) return alert('Select a customer');

    const submitBtn = document.querySelector('#salesModal .modal-footer button.btn-primary');
    if (submitBtn) submitBtn.disabled = true;

    fetch('billing_system.php', { method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data) })
    .then(r => r.json()).then(res => { 
        if(res.success) {
            location.reload(); 
        } else {
            alert(res.message); 
            if (submitBtn) submitBtn.disabled = false;
        }
    }).catch(err => {
        alert('Connection error. Please try again.');
        if (submitBtn) submitBtn.disabled = false;
    });
}
</script>
