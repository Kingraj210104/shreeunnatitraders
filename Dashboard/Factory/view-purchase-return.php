<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$username = $_SESSION['user_name'] ?? '';
if (!$username) {
    die('Unauthorized');
}

$id = $_GET['id'] ?? '';
if (!$id) {
    die('ID required');
}

// Fetch return details
$stmt = $conn->prepare("SELECT * FROM factory_purchase_return WHERE purchase_return_id = ? AND (created_for = ? OR created_by = ?) LIMIT 1");
$stmt->bind_param("sss", $id, $username, $username);
$stmt->execute();
$res = $stmt->get_result();
if ($res->num_rows === 0) {
    die('Purchase return record not found');
}
$record = $res->fetch_assoc();
$stmt->close();

// Fetch factory settings
$factory = ['factory_name' => '', 'address' => '', 'number' => '', 'factory_email' => '', 'tax_gstin' => ''];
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
        'tax_gstin' => $fRow['tax_gstin'] ?? ''
    ];
}
$factStmt->close();

// Fetch vendor details
$vendor = ['name' => $record['customer_name'], 'address' => '', 'phone' => '', 'gstin' => '', 'contact' => ''];
$vendStmt = $conn->prepare("SELECT * FROM factory_vendors WHERE vendor_name = ? AND created_for = ? LIMIT 1");
$vendStmt->bind_param("ss", $record['customer_name'], $username);
$vendStmt->execute();
$vendResult = $vendStmt->get_result();
if ($vRow = $vendResult->fetch_assoc()) {
    $vendor = [
        'name' => $vRow['vendor_name'] ?? $record['customer_name'],
        'address' => $vRow['address'] ?? '',
        'phone' => $vRow['phone'] ?? '',
        'gstin' => $vRow['gstin'] ?? '',
        'contact' => $vRow['contact_person'] ?? ''
    ];
}
$vendStmt->close();

// Parse items
$item_names = explode(',', $record['item']);
$descriptions = explode(',', $record['description']);
$quantities = explode(',', $record['quantity']);
$prices = explode(',', $record['price']);
$unitsList = explode(',', $record['unit'] ?? '');
$totals = explode(',', $record['total']);

$subtotal = (float) $record['subtotal'];
$gst_amount = (float) $record['GST_amount'];
$grand_total = (float) $record['Grand_total'];
$tax_rate = $record['tax_rate'];
$date = date('d - M - Y', strtotime($record['date']));

function indFormat($n) {
    return number_format((float)$n, 2);
}

function numberToWords($number) {
    if ($number == 0) return 'Zero';
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $number = number_format($number, 2, '.', '');
    $parts = explode('.', $number);
    $intPart = (int) $parts[0];
    $decPart = (int) ($parts[1] ?? 0);
    $words = ""; 
    if ($intPart >= 10000000) { $words .= numberToWords(floor($intPart / 10000000)) . " Crore "; $intPart %= 10000000; }
    if ($intPart >= 100000) { $words .= numberToWords(floor($intPart / 100000)) . " Lakh "; $intPart %= 100000; }
    if ($intPart >= 1000) { $words .= numberToWords(floor($intPart / 1000)) . " Thousand "; $intPart %= 1000; }
    if ($intPart >= 100) { $words .= $ones[floor($intPart / 100)] . " Hundred "; $intPart %= 100; }
    if ($intPart >= 20) { $words .= $tens[floor($intPart / 10)] . " "; $intPart %= 10; }
    if ($intPart > 0) { $words .= $ones[$intPart] . " "; }
    $words = trim($words) . " Rupees";
    if ($decPart > 0) { $words .= " and " . ($decPart < 20 ? $ones[$decPart] : $tens[floor($decPart/10)].' '.$ones[$decPart%10]) . " Paise"; }
    return $words . " Only";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Purchase Return - <?= htmlspecialchars($id) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Inter', system-ui, sans-serif; background: #f8f9fa; color: #333; font-size: 11px; }
        .invoice-container { max-width: 750px; margin: 30px auto; background: white; padding: 40px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); border-radius: 8px; }
        .header-top { display: flex; justify-content: space-between; border-bottom: 2px solid #dc3545; padding-bottom: 20px; margin-bottom: 20px; }
        .logo-img { max-height: 60px; margin-bottom: 10px; }
        .bill-table th { background: #dc3545; color: white; padding: 10px; }
        .total-row { color: #dc3545; font-weight: bold; font-size: 16px; border-top: 2px solid #dc3545; }
        @media print { .no-print { display: none; } .invoice-container { box-shadow: none; margin: 0; width: 100%; } }
    </style>
</head>
<body>
<div class="no-print text-center p-3"><button class="btn btn-danger" onclick="window.print()"><i class="fas fa-print"></i> Print Document</button></div>
<div class="invoice-container">
    <div class="header-top">
        <div>
            <img src="../../public/unnati_logo.png" class="logo-img" onerror="this.style.display='none'"><br>
            <h2 style="color:#dc3545; font-weight:800;"><?= htmlspecialchars($factory['factory_name']) ?></h2>
            <p><?= htmlspecialchars($factory['address']) ?><br>Contact: <?= htmlspecialchars($factory['number']) ?></p>
        </div>
        <div style="text-align:right;">
            <div style="font-size:24px; font-weight:900; color:#dc3545;">DEBIT NOTE</div>
            <div style="font-size:14px; font-weight:700; color:#777;">PURCHASE RETURN</div>
            <div style="font-size:16px; color:#666;">#<?= htmlspecialchars($id) ?></div>
            <p>Date: <?= $date ?></p>
        </div>
    </div>
    <div class="row mb-4">
        <div class="col-6">
            <h6 style="color:#888;">RETURN TO VENDOR:</h6>
            <h5><?= htmlspecialchars($vendor['name']) ?></h5>
            <p><?= htmlspecialchars($vendor['address']) ?><br>
               Ph: <?= htmlspecialchars($vendor['phone']) ?><br>
               <?= $vendor['gstin'] ? 'GSTIN: ' . htmlspecialchars($vendor['gstin']) : '' ?>
            </p>
        </div>
        <div class="col-6 text-end">
            <?php if($record['original_invoice_id']): ?>
                <h6 style="color:#888;">ORIGINAL PURCHASE BILL:</h6>
                <p>#<?= htmlspecialchars($record['original_invoice_id']) ?></p>
            <?php endif; ?>
        </div>
    </div>
    <table class="table bill-table">
        <thead><tr><th>Material / Item Description</th><th class="text-center">Rate</th><th class="text-center">Qty Returned</th><th class="text-end">Total</th></tr></thead>
        <tbody>
            <?php for($i=0;$i<count($item_names);$i++): ?>
            <tr>
                <td><strong><?= htmlspecialchars($item_names[$i]) ?></strong><br><small><?= htmlspecialchars($descriptions[$i]??'') ?></small></td>
                <td class="text-center">₹<?= indFormat($prices[$i]) ?></td>
                <td class="text-center"><?= $quantities[$i] ?> <?= $unitsList[$i]??'' ?></td>
                <td class="text-end">₹<?= indFormat($totals[$i]) ?></td>
            </tr>
            <?php endfor; ?>
        </tbody>
    </table>
    <div class="row mt-4">
        <div class="col-6">
            <p><strong>Reason for Return:</strong><br><?= nl2br(htmlspecialchars($record['notes'])) ?></p>
            <p><strong>Refund Method:</strong> <?= htmlspecialchars($record['payment_method']) ?></p>
        </div>
        <div class="col-6">
            <div class="d-flex justify-content-between mb-1"><span>Subtotal:</span><span>₹<?= indFormat($subtotal) ?></span></div>
            <div class="d-flex justify-content-between mb-1"><span>GST (<?= $tax_rate ?>%):</span><span>₹<?= indFormat($gst_amount) ?></span></div>
            <div class="d-flex justify-content-between total-row p-2"><span>Grand Total:</span><span>₹<?= indFormat($grand_total) ?></span></div>
            <p class="small text-end mt-1"><em>In Words: <?= numberToWords($grand_total) ?></em></p>
        </div>
    </div>
    <div style="margin-top:50px; display:flex; justify-content:space-between;">
        <div style="border-top:1px solid #ddd; width:200px; text-align:center; padding-top:5px;">Vendor Signature</div>
        <div style="border-top:1px solid #ddd; width:200px; text-align:center; padding-top:5px;">Authorized Signatory</div>
    </div>
</div>
</body>
</html>
