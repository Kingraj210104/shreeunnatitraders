<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$username = $_SESSION['user_name'] ?? '';
if (!$username) {
    die('Unauthorized');
}

if (!isset($_GET['id'])) {
    die('Expense ID required');
}

$id = $conn->real_escape_string($_GET['id']);
$sql = "SELECT * FROM factory_expenses WHERE id = '$id' LIMIT 1";
$result = $conn->query($sql);
if ($result->num_rows === 0) {
    die('Expense not found');
}
$expense = $result->fetch_assoc();

// Split multi-item data (handling potential nulls)
$item_descs = !empty($expense['description']) ? explode(',', $expense['description']) : [];
$units      = !empty($expense['unit']) ? explode(',', $expense['unit']) : [];
$qtys       = !empty($expense['quantity']) ? explode(',', $expense['quantity']) : [];
$prices     = !empty($expense['price']) ? explode(',', $expense['price']) : [];

$items = [];
$base_total = 0;
// Use the longest array count to ensure all details are captured
$loopCount = count($item_descs);
for ($i = 0; $i < $loopCount; $i++) {
    $q = (float)($qtys[$i] ?? 0);
    $p = (float)($prices[$i] ?? 0);
    $row_total = $q * $p;

    // Fallback for simple/summary expenses (like broad payments where item details are empty)
    if ($loopCount === 1 && $row_total == 0 && $expense['amount'] > 0) {
        $q = 1;
        $p = (float)$expense['amount'];
        $row_total = $p;
    }

    $items[] = [
        'desc'  => trim($item_descs[$i] ?? 'General Item'),
        'unit'  => trim($units[$i] ?? 'PCS'),
        'qty'   => $q,
        'price' => $p,
        'total' => $row_total
    ];
    $base_total += $row_total;
}

// Fetch factory/store settings (prioritizing Factory settings)
$store = ['store_name'=>'FACTORY MANAGEMENT','store_address'=>'','store_phone'=>'','store_email'=>'','tax_gstin'=>''];

// Identify Owner
$owner_id = $expense['created_for'] ?? $expense['addedBy'] ?? '';

// 1. Try Factory Settings (Smart Fetch)
$factStmt = $conn->prepare("SELECT * FROM factory_general_settings ORDER BY CASE WHEN created_by = ? THEN 0 ELSE 1 END, created_at DESC");
$factStmt->bind_param("s", $owner_id);
$factStmt->execute();
$factRes = $factStmt->get_result();
if ($fRow = $factRes->fetch_assoc()) {
    $store = [
        'store_name' => $fRow['factory_name'],
        'store_address' => $fRow['address'],
        'store_phone' => $fRow['number'],
        'store_email' => '', 
        'tax_gstin' => $fRow['tax_gstin'] ?? ''
    ];
} else {
    // 1b. Last ditch effort: Try ANY factory setting
    $lastRes = $conn->query("SELECT * FROM factory_general_settings ORDER BY created_at DESC LIMIT 1");
    if ($fRow = $lastRes->fetch_assoc()) {
        $store = [
            'store_name' => $fRow['factory_name'],
            'store_address' => $fRow['address'],
            'store_phone' => $fRow['number'],
            'store_email' => '', 
            'tax_gstin' => $fRow['tax_gstin'] ?? ''
        ];
    }
    // 2. Fallback to Store Settings
    $storeStmt = $conn->prepare("SELECT * FROM store_settings_general LIMIT 1");
    $storeStmt->execute();
    $storeResult = $storeStmt->get_result();
    if ($storeRow = $storeResult->fetch_assoc()) {
        $store = [
            'store_name' => $storeRow['store_name'],
            'store_address' => $storeRow['store_address'],
            'store_phone' => $storeRow['store_phone'],
            'store_email' => $storeRow['store_email'],
            'tax_gstin' => ''
        ];
    }
    $storeStmt->close();
}
$factStmt->close();

function indFormat($n) {
    return number_format((float)$n, 2);
}

// Number to words
function numberToWords($number) {
    if ($number == 0) return 'Zero';
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $number = number_format($number, 2, '.', '');
    $parts = explode('.', $number);
    $intPart = (int) $parts[0];
    $words = ""; 
    if ($intPart >= 10000000) { $words .= numberToWords(floor($intPart / 10000000)) . " Crore "; $intPart %= 10000000; }
    if ($intPart >= 100000) { $words .= numberToWords(floor($intPart / 100000)) . " Lakh "; $intPart %= 100000; }
    if ($intPart >= 1000) { $words .= numberToWords(floor($intPart / 1000)) . " Thousand "; $intPart %= 1000; }
    if ($intPart >= 100) { $words .= $ones[floor($intPart / 100)] . " Hundred "; $intPart %= 100; }
    if ($intPart >= 20) { $words .= $tens[floor($intPart / 10)] . " "; $intPart %= 10; }
    if ($intPart > 0) { $words .= $ones[$intPart] . " "; }
    return trim($words);
}

$other_charges = json_decode($expense['other_charges_json'] ?? '[]', true) ?: [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Factory Expense Voucher - <?= htmlspecialchars($expense['id']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #f4f7f6; color: #333; margin: 0; padding: 20px; font-size: 13px; }
        .voucher-container { max-width: 800px; margin: 0 auto; background: #fff; padding: 40px; box-shadow: 0 0 20px rgba(0,0,0,0.1); border-radius: 8px; position: relative; }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #2d3e50; padding-bottom: 20px; margin-bottom: 20px; }
        .store-info h2 { color: #2d3e50; margin: 0 0 5px 0; font-size: 24px; font-weight: 700; }
        .voucher-title { text-align: right; }
        .voucher-title h1 { margin: 0; color: #2d3e50; font-size: 28px; }
        .meta-info { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; margin-bottom: 30px; }
        .meta-box span { display: block; color: #666; font-size: 11px; text-transform: uppercase; letter-spacing: 1px; }
        .meta-box strong { font-size: 14px; }
        .items-table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
        .items-table th { background: #f8f9fa; border: 1px solid #dee2e6; padding: 12px; text-align: left; font-size: 11px; text-transform: uppercase; color: #2d3e50; }
        .items-table td { border: 1px solid #dee2e6; padding: 12px; }
        .total-section { display: flex; justify-content: flex-end; }
        .total-box { width: 300px; }
        .total-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #eee; }
        .total-row.grand { border-bottom: none; color: #2d3e50; font-weight: 700; font-size: 18px; padding-top: 15px; }
        .footer { margin-top: 60px; display: flex; justify-content: space-between; }
        .sig-box { border-top: 1px solid #333; width: 150px; text-align: center; padding-top: 10px; font-size: 12px; font-weight: 600; }
        .actions { max-width: 800px; margin: 0 auto 10px auto; text-align: right; }
        .btn { padding: 10px 20px; border-radius: 6px; text-decoration: none; font-weight: 600; font-size: 13px; cursor: pointer; border: none; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; }
        .btn-print { background: #2d3e50; color: #fff; }
        .btn-print:hover { background: #1a252f; }
        .btn-download { background: #28a745; color: #fff; }
        .btn-download:hover { background: #218838; }
        @media print {
            body { background: #fff; padding: 0; }
            .voucher-container { box-shadow: none; width: 100%; max-width: 100%; padding: 20px; }
            .actions { display: none; }
        }
    </style>
</head>
<body>

<div class="actions">
    <button class="btn btn-print" onclick="window.print()"><i class="fas fa-print"></i> Print Voucher</button>
    <button class="btn btn-download" onclick="downloadPDF()" id="downloadBtn"><i class="fas fa-download"></i> Download PDF</button>
</div>

<div class="voucher-container" id="voucher">
    <div class="header">
        <div style="display: flex; align-items: center; gap: 20px;">
            <img src="../../public/unnati_logo.png" alt="Logo" style="max-width: 80px; max-height: 80px; object-fit: contain;">
            <div class="store-info">
                <h2><?= htmlspecialchars($store['store_name']) ?></h2>
                <p><?= nl2br(htmlspecialchars($store['store_address'] ?? '')) ?></p>
                <p><strong>Phone:</strong> <?= htmlspecialchars($store['store_phone'] ?? '') ?></p>
                <?php if(!empty($store['tax_gstin'])): ?>
                    <p><strong>GSTIN:</strong> <?= htmlspecialchars($store['tax_gstin'] ?? '') ?></p>
                <?php endif; ?>
            </div>
        </div>
        <div class="voucher-title">
            <h1>EXPENSE VOUCHER</h1>
            <p><strong>VOUCHER ID: <?= htmlspecialchars($expense['id'] ?? '') ?></strong></p>
        </div>
    </div>

    <div class="meta-info">
        <div class="meta-box">
            <span>Date</span>
            <strong><?= date('d-M-Y', strtotime($expense['date'])) ?></strong>
        </div>
        <div class="meta-box">
            <span>Category</span>
            <strong><?= htmlspecialchars($expense['category'] ?? '') ?></strong>
        </div>
        <div class="meta-box">
            <span>Payment Method</span>
            <strong><?= htmlspecialchars(($expense['Payment_Method'] ?? '') ?: 'N/A') ?></strong>
        </div>
        <div class="meta-box">
            <span>Paid From</span>
            <strong><?= htmlspecialchars($expense['senderName'] ?? $expense['addedBy'] ?? '') ?></strong>
        </div>
    </div>

    <?php if (!empty($expense['expense_note'])): ?>
    <div style="background: #f8f9fa; border: 1px solid #e9ecef; padding: 15px; border-radius: 6px; margin-bottom: 25px;">
        <span style="font-size: 10px; text-transform: uppercase; color: #2d3e50; font-weight: 700; display: block; margin-bottom: 5px;">Purpose of Expense</span>
        <strong style="font-size: 15px; color: #333;"><?= htmlspecialchars($expense['expense_note'] ?? '') ?></strong>
    </div>
    <?php endif; ?>

    <table class="items-table">
        <thead>
            <tr>
                <th>Description</th>
                <th>Unit</th>
                <th style="text-align: center;">Qty</th>
                <th style="text-align: right;">Price</th>
                <th style="text-align: right;">Total</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $item): ?>
            <tr>
                <td><?= htmlspecialchars($item['desc'] ?? '') ?></td>
                <td><?= htmlspecialchars($item['unit'] ?? '') ?></td>
                <td style="text-align: center;"><?= $item['qty'] ?></td>
                <td style="text-align: right;">₹ <?= indFormat($item['price']) ?></td>
                <td style="text-align: right;">₹ <?= indFormat($item['total']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="total-section">
        <div class="total-box">
            <div class="total-row">
                <span>Subtotal Amount:</span>
                <span>₹ <?= indFormat($base_total) ?></span>
            </div>
            <?php foreach ($other_charges as $oc): ?>
            <div class="total-row">
                <span><?= htmlspecialchars($oc['name'] ?? '') ?>:</span>
                <span>₹ <?= indFormat($oc['amount']) ?></span>
            </div>
            <?php endforeach; ?>
            <div class="total-row grand">
                <span>GRAND TOTAL:</span>
                <span>₹ <?= indFormat($expense['amount']) ?></span>
            </div>
        </div>
    </div>

    <p style="margin-top: 20px; font-style: italic; color: #666; font-size: 12px;">
        <strong>Amount in words:</strong> <?= numberToWords($expense['amount']) ?> Rupees Only.
    </p>

    <div class="footer">
        <div class="sig-box">Paid By<br><small><?= htmlspecialchars($expense['addedBy'] ?? '') ?></small></div>
        <div class="sig-box">Receiver Signature</div>
        <div class="sig-box">Authorized By</div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
function downloadPDF() {
    const element = document.getElementById('voucher');
    const opt = {
        margin: 10,
        filename: 'Factory_Expense_<?= $expense['id'] ?>.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
    };
    html2pdf().set(opt).from(element).save();
}
</script>
</body>
</html>
