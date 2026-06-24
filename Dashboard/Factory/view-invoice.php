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
$table = ($type === 'quotation') ? 'factory_quotation' : 'factory_invoice';

// --- SMART IDENTITY LOOKUP ---
$factory_identity = $username; 
$identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$identity_stmt->bind_param("s", $username);
$identity_stmt->execute();
$identity_res = $identity_stmt->get_result();
if ($iRow = $identity_res->fetch_assoc()) {
    $factory_identity = $iRow['factory_name'];
}
$identity_stmt->close();
// -----------------------------

$stmt = $conn->prepare("SELECT * FROM $table WHERE invoice_id = ? AND (created_for = ? OR created_for = ?) LIMIT 1");
$stmt->bind_param("sss", $invoice_id, $username, $factory_identity);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) {
    die(ucfirst($type) . ' not found');
}
$invoice = $result->fetch_assoc();

// Fetch factory settings
$factory = ['factory_name'=>'','address'=>'','number'=>'','factory_email'=>'','tax_gstin'=>'','manager'=>''];
$factStmt = $conn->prepare("SELECT * FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$factStmt->bind_param("s", $username);
$factStmt->execute();
$factResult = $factStmt->get_result();
if ($fRow = $factResult->fetch_assoc()) {
    $factory = [
        'factory_name' => $fRow['factory_name'] ?? '',
        'address' => $fRow['address'] ?? '',
        'number' => $fRow['number'] ?? '',
        'factory_email' => $fRow['factory_email'] ?? '',
        'tax_gstin' => $fRow['tax_gstin'] ?? '',
        'manager' => $fRow['manager'] ?? ''
    ];
}
$factStmt->close();

// Fetch customer details
$customer = [
    'name' => $invoice['customer_name'],
    'address' => !empty($invoice['customer_address']) ? $invoice['customer_address'] : '',
    'contact' => !empty($invoice['customer_contact']) ? $invoice['customer_contact'] : '',
    'location' => !empty($invoice['customer_location']) ? $invoice['customer_location'] : '',
    'type' => '',
    'father_name' => ''
];

$custStmt = $conn->prepare("SELECT * FROM factory_customer WHERE name = ? AND (created_for = ? OR created_for = ?) LIMIT 1");
$custStmt->bind_param("sss", $invoice['customer_name'], $username, $factory_identity);
$custStmt->execute();
$custResult = $custStmt->get_result();
if ($custRow = $custResult->fetch_assoc()) {
    if (empty($customer['address'])) $customer['address'] = $custRow['address'] ?? '';
    if (empty($customer['contact'])) $customer['contact'] = $custRow['contact'] ?? '';
    $customer['type'] = $custRow['type'] ?? '';
    $customer['father_name'] = $custRow['father_name'] ?? '';
}
$custStmt->close();

// Parse CSV items
$item_names = explode(',', $invoice['item_name']);
$descriptions = explode(',', $invoice['description']);
$quantities = explode(',', $invoice['quantity']);
$prices = explode(',', $invoice['price']);
$totals = explode(',', $invoice['total']);
$unitsList = explode(',', $invoice['unit'] ?? '');

// Fetch default pack sizes for these items from factory_product
$packSizes = [];
$namesEscaped = [];
foreach ($item_names as $name) {
    if (trim($name) !== '') {
        $namesEscaped[] = "'" . $conn->real_escape_string(trim($name)) . "'";
    }
}
if (!empty($namesEscaped)) {
    $namesIn = implode(',', $namesEscaped);
    $prod_res = $conn->query("SELECT productName, default_pack_size FROM factory_product WHERE productName IN ($namesIn)");
    if ($prod_res) {
        while ($pRow = $prod_res->fetch_assoc()) {
            $packSizes[trim($pRow['productName'])] = (int)$pRow['default_pack_size'];
        }
    }
}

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

$paid_amount = (float)($invoice['paid_amount'] ?? 0);
$balance_amount = (float)($invoice['balance_amount'] ?? $grand_total - $paid_amount);

// Fetch payment history
$payments_history = [];
$h_res = $conn->query("SELECT * FROM factory_invoice_payments WHERE invoice_id = '" . $invoice['invoice_id'] . "' ORDER BY payment_date DESC, id DESC");
if ($h_res && $h_res->num_rows > 0) {
    while($h_row = $h_res->fetch_assoc()) {
        $payments_history[] = $h_row;
    }
}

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
    $ps = '';
    if ($decPart > 0) { $ps = ' and ' . numberToWords($decPart) . ' Paise'; }
    return $result . $ps;
}
$amountInWords = '₹ ' . numberToWords($grand_total) . ' Only';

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
    <title><?= ($type === 'quotation') ? 'Factory Quotation' : 'Factory Tax Invoice' ?> <?= htmlspecialchars($invoice['invoice_id']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', Arial, sans-serif; background: #e8e8e8; color: #222; font-size: 11px; line-height: 1.4; }
        .action-bar { max-width: 750px; margin: 15px auto 10px; display: flex; gap: 10px; justify-content: flex-end; }
        .action-bar .btn { padding: 8px 20px; border: none; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 6px; transition: all 0.2s; }
        .btn-print-inv { background: #fff; color: #1a6fb5; border: 1px solid #1a6fb5; }
        .a4-page { width: 750px; min-height: 1123px; margin: 0 auto 20px; background: #fff; box-shadow: 0 2px 20px rgba(0,0,0,0.15); position: relative; }
        .invoice-content { padding: 28px 32px 20px; }
        .top-header { display: flex; justify-content: space-between; align-items: flex-start; }
        .header-logo-container { display: flex; align-items: center; gap: 15px; margin-bottom: 8px; }
        .invoice-logo { max-width: 120px; max-height: 80px; object-fit: contain; }
        .company-block h2 { font-size: 15px; font-weight: 800; color: #1a1a2e; }
        .company-block p { font-size: 10px; color: #555; }
        .tax-invoice-title { font-size: 20px; font-weight: 800; color: #1a6fb5; }
        .invoice-id-big { font-size: 24px; font-weight: 800; color: #1a6fb5; }
        .amount-meta-row { display: flex; justify-content: space-between; align-items: flex-start; margin: 14px 0; }
        .amount-due-box { background: #1a6fb5; color: #fff; border-radius: 6px; padding: 8px 18px; display: flex; align-items: center; gap: 20px; }
        .meta-table td { font-size: 10px; padding: 1px 0; }
        .meta-table .mvalue { font-weight: 600; min-width: 90px; text-align: right; }
        .client-row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 14px; border-bottom: 1px solid #ddd; padding-bottom: 10px; }
        .client-col h4 { font-size: 11px; color: #1a6fb5; margin-bottom: 3px; }
        .items-table { width: 100%; border-collapse: collapse; font-size: 10px; }
        .items-table thead { background: #1a6fb5; color: #fff; }
        .items-table th, .items-table td { border: 1px solid #ddd; padding: 8px; }
        .bottom-section { display: grid; grid-template-columns: 42% 58%; border: 1px solid #ddd; border-top: none; }
        .bank-col, .summary-col { padding: 12px; }
        .summary-row { display: flex; justify-content: space-between; padding: 6px 0; border-bottom: 1px solid #eee; }
        .footer-section { margin-top: 22px; padding-top: 12px; border-top: 1px solid #ddd; display: flex; justify-content: space-between; }
        @media print { .action-bar { display: none; } .a4-page { box-shadow: none; margin: 0; } }
    </style>
</head>
<body>
<div class="action-bar"><button class="btn btn-print-inv" onclick="window.print()"><i class="fas fa-print"></i> Print</button></div>
<div class="a4-page">
    <div class="invoice-content">
        <div class="top-header">
            <div class="header-logo-container">
                <img src="<?= $brandLogo ?>" class="invoice-logo">
                <div class="company-block">
                    <h2><?= htmlspecialchars($factory['factory_name']) ?></h2>
                    <p><?= htmlspecialchars($factory['address']) ?><br>Contact: <?= htmlspecialchars($factory['number']) ?></p>
                </div>
            </div>
            <div class="invoice-title-block" style="text-align:right;">
                <div class="tax-invoice-title"><?= ($type === 'quotation') ? 'QUOTATION' : 'FACTORY INVOICE' ?></div>
                <div class="invoice-id-big"><?= $invoice['invoice_id'] ?></div>
            </div>
        </div>
        <div class="amount-meta-row">
            <div class="amount-due-box">
                <span class="lbl">Amount Due:</span><span class="amt">₹<?= indFormat($balance_amount) ?></span>
            </div>
            <div class="meta-table">
                <table>
                    <tr><td>Date:</td><td class="mvalue"><?= $date ?></td></tr>
                    <tr><td>Payment Method:</td><td class="mvalue"><?= $payment_method ?></td></tr>
                </table>
            </div>
        </div>
        <div class="client-row">
            <div class="client-col">
                <h4>Bill To:</h4>
                <div style="font-size:12px; font-weight:700;"><?= htmlspecialchars($customer['name']) ?></div>
                <p><?= htmlspecialchars($customer['address']) ?></p>
                <?php if(!empty($customer['location'])): ?>
                <p>Location: <?= htmlspecialchars($customer['location']) ?></p>
                <?php endif; ?>
                <p>Contact: <?= htmlspecialchars($customer['contact']) ?></p>
            </div>
            <div class="client-col">
                <h4>Details:</h4>
                <p>Status: <?= $status ?></p>
                <p>GSTIN: <?= $gstin ?></p>
            </div>
        </div>
        <table class="items-table">
            <thead><tr><th>#</th><th>Description</th><th>Packs</th><th>Qty</th><th>Price</th><th>Total</th></tr></thead>
            <tbody>
                <?php for($i=0;$i<count($item_names);$i++): 
                    $itemName = trim($item_names[$i]);
                    $upk = isset($packSizes[$itemName]) && $packSizes[$itemName] > 0 ? (int)$packSizes[$itemName] : 1;
                    $qty = (float)$quantities[$i];
                    $packsNum = $qty / $upk;
                    $packsText = (floor($packsNum) == $packsNum) ? number_format($packsNum, 0) : number_format($packsNum, 2);
                ?>
                <tr>
                    <td><?= $i+1 ?></td>
                    <td><strong><?= htmlspecialchars($item_names[$i]) ?></strong><br><small><?= htmlspecialchars($descriptions[$i]??'') ?></small></td>
                    <td><?= $packsText ?></td>
                    <td><?= $quantities[$i] ?> <?= $unitsList[$i]??'' ?></td>
                    <td>₹<?= indFormat($prices[$i]) ?></td>
                    <td>₹<?= indFormat($totals[$i]) ?></td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>
        <div class="bottom-section">
            <div class="bank-col">
                <p><strong>Notes:</strong><br><?= nl2br(htmlspecialchars($invoice['notes'])) ?></p>
            </div>
            <div class="summary-col">
                <div class="summary-row"><span>Subtotal</span><span>₹<?= indFormat($subtotal) ?></span></div>
                <?php if((float)($invoice['transport_charges'] ?? 0) > 0): ?>
                <div class="summary-row"><span>Transport Charges</span><span>₹<?= indFormat($invoice['transport_charges']) ?></span></div>
                <?php endif; ?>
                <?php if((float)($invoice['other_charges'] ?? 0) > 0): ?>
                <div class="summary-row"><span>Other Charges</span><span>₹<?= indFormat($invoice['other_charges']) ?></span></div>
                <?php endif; ?>
                <?php if($gst_amount > 0): ?>
                <div class="summary-row"><span>GST (<?= $tax_rate ?>%)</span><span>₹<?= indFormat($gst_amount) ?></span></div>
                <?php endif; ?>
                <div class="summary-row"><strong>Grand Total</strong><strong>₹<?= indFormat($grand_total) ?></strong></div>
                <div class="summary-row" style="color:green;"><span>Paid</span><span>₹<?= indFormat($paid_amount) ?></span></div>
                <div class="summary-row" style="color:red;"><strong>Balance</strong><strong>₹<?= indFormat($balance_amount) ?></strong></div>
                <p class="small mt-2"><em>In Words: <?= $amountInWords ?></em></p>
            </div>
        </div>
        <div class="footer-section">
            <div><p>Terms & Conditions:<br>1. Goods once sold will not be taken back.<br>2. Subject to local jurisdiction.</p></div>
            <div style="text-align:right; margin-top:20px;"><p style="border-top:1px solid #333; width:200px; display:inline-block; padding-top:5px;">Authorized Signatory</p></div>
        </div>
    </div>
</div>
</body>
</html>
