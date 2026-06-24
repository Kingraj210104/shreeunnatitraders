<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$username = $_SESSION['user_name'];
if (!$username) {
    die('Unauthorized');
}

if (!isset($_GET['invoice_id'])) {
    die('Invoice ID required');
}

$invoice_id = $conn->real_escape_string($_GET['invoice_id']);
$type = $_GET['type'] ?? 'invoice';
$table = ($type === 'quotation') ? 'quotation' : 'invoice';

$sql = "SELECT * FROM $table WHERE invoice_id = '$invoice_id' AND created_for = '$username' LIMIT 1";
$result = $conn->query($sql);
if ($result->num_rows === 0) {
    die(ucfirst($type) . ' not found');
}
$invoice = $result->fetch_assoc();

// Fetch store settings
$store = ['store_name'=>'','store_address'=>'','store_phone'=>'','store_email'=>'','store_code'=>'','store_manager'=>''];
$storeStmt = $conn->prepare("SELECT * FROM store_settings_general WHERE created_by = ? LIMIT 1");
$storeStmt->bind_param("s", $username);
$storeStmt->execute();
$storeResult = $storeStmt->get_result();
if ($storeRow = $storeResult->fetch_assoc()) {
    $store = [
        'store_name' => $storeRow['store_name'] ?? '',
        'store_address' => $storeRow['store_address'] ?? '',
        'store_phone' => $storeRow['store_phone'] ?? '',
        'store_email' => $storeRow['store_email'] ?? '',
        'store_code' => $storeRow['store_code'] ?? '',
        'store_manager' => $storeRow['store_manager'] ?? ''
    ];
}
$storeStmt->close();

// Fetch customer details
$customer = ['name'=>$invoice['customer_name'],'address'=>'','phone'=>'','type'=>'','father_name'=>''];
$custStmt = $conn->prepare("SELECT * FROM customer WHERE name = ? AND created_for = ? LIMIT 1");
$custStmt->bind_param("ss", $invoice['customer_name'], $username);
$custStmt->execute();
$custResult = $custStmt->get_result();
if ($custRow = $custResult->fetch_assoc()) {
    $customer = [
        'name' => $custRow['name'] ?? $invoice['customer_name'],
        'address' => $custRow['address'] ?? '',
        'phone' => $custRow['customer_phone'] ?? ($custRow['phone'] ?? ''),
        'type' => $custRow['type'] ?? '',
        'father_name' => $custRow['father_name'] ?? ''
    ];
}
$custStmt->close();

// Parse CSV items
$item_names = explode(',', $invoice['item_name']);
$descriptions = explode(',', $invoice['description']);
$quantities = explode(',', $invoice['quantity']);
$prices = explode(',', $invoice['price']);
$totals = explode(',', $invoice['total']);
$unitsList = explode(',', $invoice['unit'] ?? '');

$subtotal = (float) $invoice['subtotal'];
$gst_amount = (float) $invoice['GST_amount'];
$grand_total = (float) $invoice['grand_total'];
$tax_rate = $invoice['tax_rate'];
$gstin = $invoice['gstin'] ?? '';
$document_type = $invoice['document_type'] ?? '';
$payment_method = $invoice['payment_method'] ?? '';
$status = $invoice['status'] ?? '';
$date = date('d - M - Y', strtotime($invoice['date']));
$due_date = date('d - M - Y', strtotime($invoice['due_date']));

// Add paid_amount and balance_amount
$paid_amount = (float)($invoice['paid_amount'] ?? 0);
$balance_amount = (float)($invoice['balance_amount'] ?? $grand_total - $paid_amount);

// Fetch payment history
$payments_history = [];
$h_res = $conn->query("SELECT * FROM invoice_payments WHERE invoice_id = '" . $invoice['invoice_id'] . "' ORDER BY payment_date DESC, id DESC");
if ($h_res && $h_res->num_rows > 0) {
    while($h_row = $h_res->fetch_assoc()) {
        $payments_history[] = $h_row;
    }
}

// Number to words for Indian Rupees
function numberToWords($number) {
    if ($number == 0) return 'Zero';
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine',
             'Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen',
             'Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $number = number_format($number, 2, '.', '');
    $parts = explode('.', $number);
    $intPart = (int) $parts[0];
    $decPart = (int) ($parts[1] ?? 0);
    $words = '';
    if ($intPart >= 10000000) { $words .= numberToWords(floor($intPart / 10000000)) . ' Crore '; $intPart %= 10000000; }
    if ($intPart >= 100000) { $words .= numberToWords(floor($intPart / 100000)) . ' Lakh '; $intPart %= 100000; }
    if ($intPart >= 1000) { $words .= numberToWords(floor($intPart / 1000)) . ' Thousand '; $intPart %= 1000; }
    if ($intPart >= 100) { $words .= $ones[floor($intPart / 100)] . ' Hundred '; $intPart %= 100; }
    if ($intPart >= 20) { $words .= $tens[floor($intPart / 10)] . ' '; $intPart %= 10; }
    if ($intPart > 0) { $words .= $ones[$intPart] . ' '; }
    $result = trim($words);
    if ($decPart > 0) { $result .= ' and ' . numberToWords($decPart) . ' Paise'; }
    return $result;
}
$amountInWords = '₹ ' . numberToWords($grand_total) . ' Only';

// Indian number format
function indFormat($n) {
    $n = number_format($n, 2, '.', '');
    $parts = explode('.', $n);
    $int = $parts[0];
    $dec = $parts[1];
    $len = strlen($int);
    if ($len <= 3) return $int . '.' . $dec;
    $last3 = substr($int, -3);
    $rest = substr($int, 0, $len - 3);
    $rest = preg_replace('/(\d)(?=(\d{2})+$)/', '$1,', $rest);
    return $rest . ',' . $last3 . '.' . $dec;
}

// Fetch Custom Logo
$logo_stmt = $conn->prepare("SELECT user_logo FROM users WHERE user_name = ? LIMIT 1");
$logo_stmt->bind_param("s", $username);
$logo_stmt->execute();
$user_logo_data = $logo_stmt->get_result()->fetch_assoc();
$brandLogo = !empty($user_logo_data['user_logo']) ? '../../' . $user_logo_data['user_logo'] : '../../public/unnati_logo.png';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= ($type === 'quotation') ? 'Quotation' : 'Tax Invoice' ?> <?= htmlspecialchars($invoice['invoice_id']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'Inter', Arial, sans-serif;
            background: #e8e8e8;
            color: #222;
            font-size: 11px;
            line-height: 1.4;
        }

        /* Action Bar */
        .action-bar {
            max-width: 750px;
            margin: 15px auto 10px;
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }
        .action-bar .btn {
            padding: 8px 20px;
            border: none;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .btn-back { background: #6c757d; color: #fff; }
        .btn-back:hover { background: #5a6268; }
        .btn-print-inv { background: #fff; color: #1a6fb5; border: 1px solid #1a6fb5; }
        .btn-print-inv:hover { background: #1a6fb5; color: #fff; }
        .btn-download { background: #1a6fb5; color: #fff; }
        .btn-download:hover { background: #0d4f82; }

        /* A4 Page */
        .a4-page {
            width: 750px;
            min-height: 1123px;
            margin: 0 auto 20px;
            background: #fff;
            box-shadow: 0 2px 20px rgba(0,0,0,0.15);
            padding: 0;
            position: relative;
        }

        .invoice-content {
            padding: 28px 32px 20px;
        }

        /* ===== TOP HEADER ===== */
        .top-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 0;
        }

        /* Logo and Company Block */
        .header-logo-container {
            display: flex;
            align-items: center;
            gap: 15px;
            margin-bottom: 8px;
        }
        .invoice-logo {
            max-width: 80px;
            max-height: 80px;
            object-fit: contain;
        }
        .company-block h2 {
            font-size: 15px;
            font-weight: 800;
            color: #1a1a2e;
            margin-bottom: 2px;
        }
        .company-block p {
            font-size: 10px;
            color: #555;
            line-height: 1.4;
            margin: 0;
        }

        .invoice-title-block {
            text-align: right;
        }
        .original-label {
            font-size: 9px;
            color: #888;
            font-style: italic;
            margin-bottom: 2px;
        }
        .tax-invoice-title {
            font-size: 22px;
            font-weight: 800;
            color: #1a6fb5;
            letter-spacing: 1px;
            margin-bottom: 2px;
        }
        .invoice-id-big {
            font-size: 26px;
            font-weight: 800;
            color: #1a6fb5;
        }

        /* ===== AMOUNT DUE + META ===== */
        .amount-meta-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin: 14px 0 14px;
        }

        .amount-due-box {
            background: #1a6fb5;
            color: #fff;
            border-radius: 6px;
            padding: 8px 18px;
            display: flex;
            align-items: center;
            gap: 20px;
        }
        .amount-due-box .lbl {
            font-size: 10px;
            font-weight: 600;
        }
        .amount-due-box .amt {
            font-size: 18px;
            font-weight: 800;
        }

        .meta-table {
            text-align: right;
        }
        .meta-table table {
            margin-left: auto;
        }
        .meta-table td {
            padding: 1px 0;
            font-size: 10px;
        }
        .meta-table .mlabel {
            color: #777;
            padding-right: 14px;
            text-align: right;
        }
        .meta-table .mvalue {
            font-weight: 600;
            color: #222;
            text-align: right;
            min-width: 90px;
        }

        /* ===== CLIENT SECTION ===== */
        .client-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid #ddd;
        }
        .client-col h4 {
            font-size: 11px;
            font-weight: 700;
            color: #1a6fb5;
            margin-bottom: 3px;
        }
        .client-col .cname {
            font-size: 12px;
            font-weight: 700;
            color: #222;
            margin-bottom: 2px;
        }
        .client-col p {
            font-size: 10px;
            color: #555;
            margin: 1px 0;
        }
        .gstin-text {
            font-size: 10px;
            font-weight: 600;
            color: #1a6fb5;
            font-family: 'Courier New', monospace;
        }

        /* ===== ITEMS TABLE ===== */
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 0;
            font-size: 10px;
        }
        .items-table thead {
            background: #1a6fb5;
            color: #fff;
        }
        .items-table thead th {
            padding: 7px 8px;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            border: 1px solid #1580c4;
            white-space: nowrap;
        }
        .items-table tbody td {
            padding: 8px;
            border: 1px solid #ddd;
            vertical-align: top;
            font-size: 10px;
        }
        .items-table .sno { width: 35px; text-align: center; }
        .items-table .text-right { text-align: right; }
        .items-table .text-center { text-align: center; }
        .item-name-cell {
            font-weight: 600;
            color: #1a6fb5;
        }
        .item-desc-cell {
            font-size: 9px;
            color: #777;
            margin-top: 2px;
        }

        /* Total row in table */
        .items-table .total-row-table td {
            font-weight: 700;
            background: #f8f9fa;
            border: 1px solid #ddd;
            padding: 7px 8px;
            font-size: 10px;
        }

        /* ===== BOTTOM SECTION: Bank + Totals ===== */
        .bottom-section {
            display: grid;
            grid-template-columns: 42% 58%;
            gap: 0;
            margin-top: 0;
            border: 1px solid #ddd;
            border-top: none;
        }

        .bank-col {
            padding: 12px;
            border-right: 1px solid #ddd;
            font-size: 10px;
        }
        .bank-col p {
            margin: 2px 0;
            color: #444;
        }
        .bank-col strong {
            color: #222;
        }

        .summary-col {
            padding: 0;
        }
        .summary-row {
            display: flex;
            justify-content: space-between;
            padding: 6px 12px;
            border-bottom: 1px solid #eee;
            font-size: 10px;
        }
        .summary-row:last-child {
            border-bottom: none;
        }
        .summary-row .s-label {
            color: #555;
            font-weight: 500;
        }
        .summary-row .s-value {
            font-weight: 700;
            color: #222;
        }
        .summary-row.words-row {
            background: #f8f9fa;
        }
        .summary-row.words-row .s-value {
            font-style: italic;
            color: #1a6fb5;
            font-size: 9.5px;
        }

        /* ===== TERMS + SIGNATURE ===== */
        .footer-section {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-top: 22px;
            padding-top: 12px;
            border-top: 1px solid #ddd;
        }

        .terms-col h5 {
            font-size: 10px;
            font-weight: 700;
            color: #1a6fb5;
            margin-bottom: 6px;
        }
        .terms-col p.note-title {
            font-size: 10px;
            font-style: italic;
            color: #555;
            margin-bottom: 4px;
        }
        .terms-col ol {
            padding-left: 16px;
            margin: 0;
        }
        .terms-col li {
            font-size: 9.5px;
            color: #666;
            margin-bottom: 2px;
            line-height: 1.4;
        }

        .signature-col {
            text-align: right;
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
            align-items: flex-end;
        }
        .sig-box {
            text-align: center;
            margin-top: auto;
        }
        .sig-cursive {
            font-family: 'Brush Script MT', 'Segoe Script', cursive;
            font-size: 28px;
            color: #333;
            margin-bottom: 2px;
        }
        .sig-company {
            font-size: 9px;
            font-weight: 700;
            color: #555;
            margin-bottom: 2px;
        }
        .sig-label {
            font-size: 9px;
            color: #888;
            font-weight: 600;
            padding-top: 6px;
            border-top: 1.5px solid #999;
            display: inline-block;
            min-width: 140px;
        }

        /* ===== PAYMENT SECTION ===== */
        .payment-section {
            display: flex;
            align-items: flex-start;
            gap: 20px;
            margin-top: 14px;
            padding: 10px 0;
            border-top: 1px solid #eee;
            border-bottom: 1px solid #eee;
        }
        .payment-info-box p {
            font-size: 10px;
            color: #444;
            margin: 1px 0;
        }
        .payment-info-box strong {
            font-size: 10px;
        }
        .payment-icons {
            display: flex;
            gap: 8px;
            align-items: center;
            margin-top: 6px;
        }
        .payment-icons span {
            font-size: 9px;
            font-weight: 700;
            color: #555;
            padding: 2px 6px;
            border: 1px solid #ddd;
            border-radius: 3px;
        }

        /* ===== STATUS BADGE ===== */
        .status-indicator {
            position: absolute;
            top: 12px;
            left: 12px;
            padding: 3px 10px;
            border-radius: 3px;
            font-size: 8px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .status-completed { background: #d4edda; color: #155724; }
        .status-pending { background: #fff3cd; color: #856404; }
        .status-refund { background: #f8d7da; color: #721c24; }

        /* Print */
        @media print {
            body { background: #fff !important; }
            .action-bar { display: none !important; }
            .a4-page { box-shadow: none !important; margin: 0 !important; }
            .items-table thead { background: #1a6fb5 !important; color: #fff !important; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
            .amount-due-box { background: #1a6fb5 !important; color: #fff !important; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
            .status-indicator { print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        }
    </style>
</head>
<body>

<!-- Action Buttons -->
<div class="action-bar" id="actionBar">
    <!-- <button class="btn btn-back" onclick="history.back()"><i class="fas fa-arrow-left"></i> Back</button> -->
    <button class="btn btn-print-inv" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
    <button class="btn btn-download" onclick="downloadPDF()" id="downloadPdfBtn"><i class="fas fa-download"></i> Download PDF</button>
</div>

<!-- A4 Invoice Page -->
<div class="a4-page" id="invoicePage">

    <!-- Status Badge -->
    <!-- <div class="status-indicator status-<?= strtolower($status) ?>"><?= htmlspecialchars($status) ?></div> -->

    <div class="invoice-content">

        <!-- TOP HEADER: Logo/Company + Title -->
        <div class="top-header">
            <div class="header-logo-container">
                <img src="<?= $brandLogo ?>" alt="Company Logo" class="invoice-logo">
                <div class="company-block">
                    <h2><?= htmlspecialchars($store['store_name'] ?: 'Your Store Name') ?></h2>
                    <p>
                        <?php if ($store['store_address']): ?>
                            <?= htmlspecialchars($store['store_address']) ?><br>
                        <?php endif; ?>
                        <?php if ($store['store_email']): ?>
                            <?= htmlspecialchars($store['store_email']) ?><br>
                        <?php endif; ?>
                        <?php if ($store['store_phone']): ?>
                            Phone: <?= htmlspecialchars($store['store_phone']) ?><br>
                        <?php endif; ?>
                        <?php if ($store['store_code']): ?>
                            Store Code: <?= htmlspecialchars($store['store_code']) ?>
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <div class="invoice-title-block">
                <div class="original-label">Original for Recipient</div>
                <div class="tax-invoice-title">
                    <?php 
                    if ($type === 'quotation') {
                        echo 'QUOTATION';
                    } else {
                        echo (stripos($document_type, 'gst') !== false && stripos($document_type, 'without') === false) ? 'TAX INVOICE' : 'INVOICE';
                    }
                    ?>
                </div>
                <div class="invoice-id-big"><?= htmlspecialchars($invoice['invoice_id']) ?></div>
            </div>
        </div>

        <!-- AMOUNT DUE + META -->
        <div class="amount-meta-row">
            <?php if ($balance_amount > 0 && strtolower($status) !== 'completed'): ?>
                <div class="amount-due-box">
                    <span class="lbl">Amount Due:</span>
                    <span class="amt">₹<?= indFormat($balance_amount) ?></span>
                </div>
            <?php else: ?>
                <div class="amount-due-box" style="background: #28a745;">
                    <span class="lbl">Payment Status:</span>
                    <span class="amt"><?= $status === 'Refund' ? 'Refunded' : 'Paid' ?></span>
                </div>
            <?php endif; ?>
            <div class="meta-table">
                <table>
                    <tr><td class="mlabel">Issue Date:</td><td class="mvalue"><?= $date ?></td></tr>
                    <tr><td class="mlabel">Due Date:</td><td class="mvalue"><?= $due_date ?></td></tr>
                    <?php if ($invoice['Sales_Id']): ?>
                    <tr><td class="mlabel">Sales ID:</td><td class="mvalue"><?= htmlspecialchars($invoice['Sales_Id']) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($invoice['payment_id']): ?>
                    <tr><td class="mlabel">Payment ID:</td><td class="mvalue"><?= htmlspecialchars($invoice['payment_id']) ?></td></tr>
                    <?php endif; ?>
                    <tr><td class="mlabel">Payment Method:</td><td class="mvalue"><?= htmlspecialchars($payment_method) ?></td></tr>
                </table>
            </div>
        </div>

        <!-- CLIENT INFO -->
        <div class="client-row">
            <div class="client-col">
                <h4>Client Name</h4>
                <div class="cname"><?= htmlspecialchars($customer['name']) ?></div>
                <?php if ($customer['father_name']): ?>
                    <p>S/O: <?= htmlspecialchars($customer['father_name']) ?></p>
                <?php endif; ?>
                <?php if ($customer['address']): ?>
                    <p><?= htmlspecialchars($customer['address']) ?></p>
                <?php endif; ?>
                <?php if ($customer['phone']): ?>
                    <p>Phone: <?= htmlspecialchars($customer['phone']) ?></p>
                <?php endif; ?>
                <?php if ($gstin): ?>
                    <p><span class="gstin-text">GSTIN: <?= htmlspecialchars($gstin) ?></span></p>
                <?php endif; ?>
            </div>
            <div class="client-col">
                <h4><?= ($type === 'quotation') ? 'Quotation Details' : 'Invoice Details' ?></h4>
                <p><strong>Document Type:</strong> <?= htmlspecialchars($document_type) ?></p>
                <?php if ($customer['type']): ?>
                    <p><strong>Customer Type:</strong> <?= htmlspecialchars($customer['type']) ?></p>
                <?php endif; ?>
                <?php if ($tax_rate): ?>
                    <p><strong>Tax Rate:</strong> GST <?= htmlspecialchars($tax_rate) ?>%</p>
                <?php endif; ?>
                <p><strong>Created By:</strong> <?= htmlspecialchars($invoice['created_by']) ?></p>
            </div>
        </div>

        <!-- ITEMS TABLE -->
        <table class="items-table">
            <thead>
                <tr>
                    <th class="sno">S.No</th>
                    <th>Item Description</th>
                    <th>HSN/SAC</th>
                    <th class="text-center">Qty<br>UoM</th>
                    <th class="text-right">Price<br>(₹)</th>
                    <th class="text-right">Taxable Value<br>(₹)</th>
                    <?php if ($document_type === 'with GST'): ?>
                    <th class="text-right">GST<br>(₹)</th>
                    <?php endif; ?>
                    <th class="text-right">Amount<br>(₹)</th>
                </tr>
            </thead>
            <tbody>
                <?php for ($i = 0; $i < count($item_names); $i++):
                    $itemPrice = (float)($prices[$i] ?? 0);
                    $itemQty = (int)trim($quantities[$i] ?? 0);
                    $itemTotal = (float)($totals[$i] ?? 0);
                    $itemTaxable = $itemTotal;
                    $itemGst = 0;
                    $itemAmount = $itemTotal;
                    if ($document_type === 'with GST' && $tax_rate > 0) {
                        $itemGst = $itemTaxable * ($tax_rate / 100);
                        $itemAmount = $itemTaxable + $itemGst;
                    }
                ?>
                <tr>
                    <td class="sno"><?= $i + 1 ?></td>
                    <td>
                        <div class="item-name-cell"><?= htmlspecialchars(trim($item_names[$i])) ?></div>
                        <?php if (!empty(trim($descriptions[$i] ?? ''))): ?>
                            <div class="item-desc-cell"><?= htmlspecialchars(trim($descriptions[$i])) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">—</td>
                    <td class="text-center">
                        <?= $itemQty ?> 
                        <?php if (!empty(trim($unitsList[$i] ?? ''))): ?>
                            <br><small><?= htmlspecialchars(trim($unitsList[$i])) ?></small>
                        <?php endif; ?>
                    </td>
                    <td class="text-right"><?= indFormat($itemPrice) ?></td>
                    <td class="text-right"><?= indFormat($itemTaxable) ?></td>
                    <?php if ($document_type === 'with GST'): ?>
                    <td class="text-right"><?= indFormat($itemGst) ?><br><small style="color:#888;"><?= $tax_rate ?>%</small></td>
                    <?php endif; ?>
                    <td class="text-right"><?= indFormat($itemAmount) ?></td>
                </tr>
                <?php endfor; ?>

                <!-- total row -->
                <tr class="total-row-table">
                    <td colspan="<?= ($document_type === 'with GST') ? 4 : 3 ?>" style="text-align:right;">
                        <strong>Total</strong>
                        <?php if ($document_type === 'with GST'): ?>
                            &nbsp;&nbsp;<span style="color:#1a6fb5;">@<?= $tax_rate ?>%</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-right">&nbsp;</td>
                    <td class="text-right"><?= indFormat($subtotal) ?></td>
                    <?php if ($document_type === 'with GST'): ?>
                    <td class="text-right"><?= indFormat($gst_amount) ?></td>
                    <?php endif; ?>
                    <td class="text-right" style="font-weight:800;"><?= indFormat($grand_total) ?></td>
                </tr>
            </tbody>
        </table>

        <!-- BOTTOM: Bank Details + Summary -->
        <div class="bottom-section">
            <div class="bank-col">
                <p><strong>Payment Method:</strong> <?= htmlspecialchars($payment_method) ?></p>
                <p><strong>Paid Amount:</strong> ₹<?= indFormat((float)$invoice['paid_amount']) ?></p>
                <p><strong>Balance Amount:</strong> ₹<?= indFormat((float)$invoice['balance_amount']) ?></p>
                <p><strong>Status:</strong> <?= htmlspecialchars($status) ?></p>
                <p><strong>Created By:</strong> <?= htmlspecialchars($invoice['created_by']) ?></p>
            </div>
            <div class="summary-col">
                <div class="summary-row">
                    <span class="s-label">Total Taxable Value</span>
                    <span class="s-value">₹<?= indFormat($subtotal) ?></span>
                </div>
                <?php if ($document_type === 'with GST'): ?>
                <div class="summary-row">
                    <span class="s-label">Total Tax Amount (GST <?= $tax_rate ?>%)</span>
                    <span class="s-value">₹<?= indFormat($gst_amount) ?></span>
                </div>
                <?php endif; ?>
                <div class="summary-row">
                    <span class="s-label"><strong>Total Value (in figure)</strong></span>
                    <span class="s-value" style="font-size:12px; color:#1a6fb5;">₹<?= indFormat($grand_total) ?></span>
                </div>
                <div class="summary-row" style="background: #f8f9fa;">
                    <span class="s-label">Paid Amount</span>
                    <span class="s-value text-success">₹<?= indFormat($paid_amount) ?></span>
                </div>
                <?php if ($balance_amount < 0): ?>
                    <div class="summary-row" style="background: #fff5f5;">
                        <span class="s-label"><strong>Payment Return</strong></span>
                        <span class="s-value text-danger"><strong>₹<?= indFormat(abs($balance_amount)) ?></strong></span>
                    </div>
                    <div class="summary-row" style="background: #eef9ff; border-top: 1px solid #1a6fb5;">
                        <span class="s-label"><strong>Actual Received Amount</strong></span>
                        <span class="s-value text-primary" style="font-size: 13px;"><strong>₹<?= indFormat($paid_amount + $balance_amount) ?></strong></span>
                    </div>
                <?php else: ?>
                    <div class="summary-row" style="background: #fff5f5;">
                        <span class="s-label"><strong>Balance Due</strong></span>
                        <span class="s-value text-danger"><strong>₹<?= indFormat($balance_amount) ?></strong></span>
                    </div>
                <?php endif; ?>
                <div class="summary-row words-row">
                    <span class="s-label">Total Value (in words)</span>
                    <span class="s-value"><?= $amountInWords ?></span>
                </div>
            </div>
        </div>

        <!-- PAYMENT INFO -->
        <div class="payment-section">
            <div class="payment-info-box">
                <p><strong>Payment Method:</strong> <?= htmlspecialchars($payment_method) ?></p>
                <?php if ($store['store_email']): ?>
                    <p><strong>Store Email:</strong> <?= htmlspecialchars($store['store_email']) ?></p>
                <?php endif; ?>
            </div>
            <div class="payment-icons">
                <span>UPI</span>
                <span>Cash</span>
                <span>Digital</span>
                <span>BNPL</span>
            </div>
        </div>

        <?php if (!empty($payments_history)): ?>
        <!-- PAYMENT HISTORY TABLE -->
        <div style="margin-top: 20px;">
            <h5 style="font-size: 11px; text-transform: uppercase; color: #1a6fb5; margin-bottom: 8px; border-bottom: 1px solid #1a6fb5; padding-bottom: 3px;">Payment Transaction History</h5>
            <table style="width: 100%; border-collapse: collapse; font-size: 10px;">
                <thead>
                    <tr style="background: #f4f4f4; text-align: left;">
                        <th style="padding: 5px; border: 1px solid #ddd;">Date</th>
                        <th style="padding: 5px; border: 1px solid #ddd;">Method</th>
                        <th style="padding: 5px; border: 1px solid #ddd;">Notes</th>
                        <th style="padding: 5px; border: 1px solid #ddd; text-align: right;">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($payments_history as $pay): ?>
                        <tr>
                            <td style="padding: 5px; border: 1px solid #ddd;"><?= date('d-M-Y', strtotime($pay['payment_date'])) ?></td>
                            <td style="padding: 5px; border: 1px solid #ddd;"><?= htmlspecialchars($pay['payment_method']) ?></td>
                            <td style="padding: 5px; border: 1px solid #ddd; color: #666; font-style: italic;"><?= htmlspecialchars($pay['notes'] ?: '-') ?></td>
                            <td style="padding: 5px; border: 1px solid #ddd; text-align: right; font-weight: bold;">₹<?= indFormat($pay['amount']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- TERMS + SIGNATURE -->
        <div class="footer-section">
            <div class="terms-col">
                <h5>Terms & Conditions</h5>
                <p class="note-title">Note for Invoice</p>
                <ol>
                    <li>Check the invoice amount and confirm.</li>
                    <li>Payment should be made to the mentioned account only.</li>
                    <li>The 30-day return policy is applicable to non-broken products only.</li>
                </ol>
            </div>
            <div class="signature-col">
                <div class="sig-box">
                    <!-- <div class="sig-cursive">Signature</div> -->
                    <div class="sig-company">
                        <!-- For,  -->
                        <?= htmlspecialchars($store['store_name'] ?: 'Company Name') ?></div>
                    <div class="sig-label">Authorized Signatory</div>
                </div>
            </div>
        </div>

        <!-- Notes if any -->
        <?php if (!empty($invoice['notes'])): ?>
        <div style="margin-top: 12px; padding-top: 8px; border-top: 1px solid #eee;">
            <strong style="font-size:10px; color:#1a6fb5;">Notes:</strong>
            <p style="font-size:10px; color:#666; margin-top:3px;"><?= nl2br(htmlspecialchars($invoice['notes'])) ?></p>
        </div>
        <?php endif; ?>

    </div><!-- /invoice-content -->

    <!-- Computer generated label -->
    <div style="text-align:center; padding: 8px; font-size:8px; color:#aaa; position:absolute; bottom:8px; width:100%;">
        This is a computer-generated invoice.
    </div>

</div><!-- /a4-page -->

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.2/html2pdf.bundle.min.js"></script>
<script>
function downloadPDF() {
    const btn = document.getElementById('downloadPdfBtn');
    const originalHTML = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
    btn.disabled = true;

    const element = document.getElementById('invoicePage');
    const invoiceId = '<?= htmlspecialchars($invoice['invoice_id']) ?>';
    const customerName = '<?= htmlspecialchars($invoice['customer_name']) ?>';
    const fileName = 'Invoice_' + invoiceId + '_' + customerName.replace(/\s+/g, '_') + '.pdf';

    const opt = {
        margin:       5,
        filename:     fileName,
        image:        { type: 'jpeg', quality: 0.98 },
        html2canvas:  { scale: 2, useCORS: true, letterRendering: true, scrollY: 0 },
        jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' },
        pagebreak:    { mode: ['avoid-all'] }
    };

    html2pdf().set(opt).from(element).save().then(function() {
        btn.innerHTML = originalHTML;
        btn.disabled = false;
    }).catch(function() {
        btn.innerHTML = originalHTML;
        btn.disabled = false;
        alert('PDF generation failed. Please try again.');
    });
}
window.onload = function() {
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('download') === '1') {
        downloadPDF();
        // Optional: close window after download if it was a target="_blank"
        // setTimeout(() => window.close(), 5000); 
    }
};
</script>

</body>
</html>
