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
    die('Invoice ID required');
}

$id = $conn->real_escape_string($_GET['id']);
$sql = "SELECT * FROM factory_purchase_records WHERE invoice_id = '$id' LIMIT 1";
$result = $conn->query($sql);
if ($result->num_rows === 0) {
    die('Purchase records not found');
}
$purchase = $result->fetch_assoc();

// Parse Comma-Separated Strings
$names = !empty($purchase['item_name']) ? explode(',', $purchase['item_name']) : [];
$cats = !empty($purchase['description']) ? explode(',', $purchase['description']) : [];
$units = !empty($purchase['unit']) ? explode(',', $purchase['unit']) : [];
$qtys = !empty($purchase['quantity']) ? explode(',', $purchase['quantity']) : [];
$prices = !empty($purchase['price']) ? explode(',', $purchase['price']) : [];
$totals = !empty($purchase['total']) ? explode(',', $purchase['total']) : [];

$items = [];
for ($i = 0; $i < count($names); $i++) {
    $items[] = [
        'name' => trim($names[$i] ?? ''),
        'cat' => trim($cats[$i] ?? ''),
        'unit' => trim($units[$i] ?? ''),
        'qty' => (float)($qtys[$i] ?? 0),
        'price' => (float)($prices[$i] ?? 0),
        'total' => (float)($totals[$i] ?? 0)
    ];
}

// Fetch factory settings
$store = ['store_name'=>'FACTORY MANAGEMENT','store_address'=>'','store_phone'=>'','store_email'=>'','tax_gstin'=>''];

// Identify Owner
$owner_id = $purchase['created_for'] ?? $purchase['created_by'] ?? '';

// Try Factory Settings (Smart Fetch)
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
    // Last ditch effort: Try ANY factory setting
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
}
$factStmt->close();

// Fetch vendor details
$vendor = ['name' => $purchase['customer_name'] ?? '', 'phone' => '', 'address' => '', 'gstin' => $purchase['gstin'] ?? ''];
if (!empty($vendor['name'])) {
    $vStmt = $conn->prepare("SELECT * FROM factory_vendors WHERE vendor_name = ? AND created_for = ? LIMIT 1");
    $vStmt->bind_param("ss", $vendor['name'], $owner_id);
    $vStmt->execute();
    $vRes = $vStmt->get_result();
    if ($vRow = $vRes->fetch_assoc()) {
        $vendor['phone'] = $vRow['phone'] ?? '';
        $vendor['address'] = $vRow['address'] ?? '';
        if (!empty($vRow['gstin'])) {
            $vendor['gstin'] = $vRow['gstin'];
        }
    }
    $vStmt->close();
}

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
    $words = ""; 
    if ($intPart >= 10000000) { $words .= numberToWords(floor($intPart / 10000000)) . " Crore "; $intPart %= 10000000; }
    if ($intPart >= 100000) { $words .= numberToWords(floor($intPart / 100000)) . " Lakh "; $intPart %= 100000; }
    if ($intPart >= 1000) { $words .= numberToWords(floor($intPart / 1000)) . " Thousand "; $intPart %= 1000; }
    if ($intPart >= 100) { $words .= $ones[floor($intPart / 100)] . " Hundred "; $intPart %= 100; }
    if ($intPart >= 20) { $words .= $tens[floor($intPart / 10)] . " "; $intPart %= 10; }
    if ($intPart > 0) { $words .= $ones[$intPart] . " "; }
    return trim($words);
}

$gst_type = $purchase['document_type']; // 'with GST' or 'without GST'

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
    <title>Purchase Bill - <?= htmlspecialchars($purchase['invoice_id']) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #f0f2f5; color: #1a1a2e; margin: 0; padding: 20px; font-size: 12px; }
        .invoice-container { max-width: 850px; margin: 0 auto; background: #fff; padding: 40px; box-shadow: 0 4px 15px rgba(0,0,0,0.08); border-radius: 8px; position: relative; }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #e67e22; padding-bottom: 25px; margin-bottom: 25px; }
        .company-info h2 { color: #e67e22; margin: 0 0 8px 0; font-size: 26px; font-weight: 700; }
        .company-info p { margin: 2px 0; color: #555; line-height: 1.5; }
        .invoice-title { text-align: right; }
        .invoice-title h1 { margin: 0; color: #e67e22; font-size: 30px; font-weight: 800; letter-spacing: -1px; }
        .invoice-title span { color: #777; font-size: 14px; font-weight: 600; }
        
        .meta-section { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-bottom: 30px; }
        .billing-box h4 { text-transform: uppercase; color: #e67e22; font-size: 11px; margin-bottom: 10px; letter-spacing: 1px; border-bottom: 1px solid #eee; padding-bottom: 5px; }
        .billing-box .name { font-size: 15px; font-weight: 700; margin-bottom: 4px; display: block; }
        
        .items-table { width: 100%; border-collapse: collapse; margin-bottom: 25px; }
        .items-table th { background: #f8f9fa; border: 1px solid #eee; padding: 12px 10px; text-align: left; color: #e67e22; font-weight: 700; font-size: 11px; text-transform: uppercase; }
        .items-table td { border: 1px solid #eee; padding: 12px 10px; vertical-align: top; }
        
        .totals-area { display: flex; justify-content: flex-end; margin-top: 20px; }
        .totals-box { width: 320px; }
        .total-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f1f1f1; font-size: 13px; }
        .total-row.grand { border-bottom: none; background: #fff7ed; padding: 12px 10px; color: #e67e22; font-weight: 800; font-size: 20px; margin-top: 5px; border-radius: 4px; }
        
        .footer { margin-top: 70px; display: flex; justify-content: space-between; }
        .sig-box { border-top: 1px solid #ccc; width: 180px; text-align: center; padding-top: 10px; font-weight: 600; color: #555; }
        
        .actions { max-width: 850px; margin: 0 auto 15px auto; text-align: right; }
        .btn { padding: 10px 22px; border-radius: 6px; text-decoration: none; font-weight: 600; font-size: 13px; cursor: pointer; border: none; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; }
        .btn-print { background: #e67e22; color: #fff; }
        .btn-print:hover { background: #d35400; }
        .btn-download { background: #2ecc71; color: #fff; }
        .btn-download:hover { background: #27ae60; }
        
        @media print {
            body { background: #fff; padding: 0; }
            .invoice-container { box-shadow: none; width: 100%; max-width: 100%; padding: 0; }
            .actions { display: none; }
        }
    </style>
</head>
<body>

<div class="actions">
    <button class="btn btn-print" onclick="window.print()"><i class="fas fa-print"></i> Print Bill</button>
    <button class="btn btn-download" onclick="downloadPDF()" id="downloadBtn"><i class="fas fa-download"></i> Download PDF</button>
</div>

<div class="invoice-container" id="purchaseBill">
    <div class="header">
        <div style="display: flex; align-items: center; gap: 20px;">
            <img src="<?= $brandLogo ?>" alt="Logo" style="max-width: 85px; max-height: 85px; object-fit: contain;">
            <div class="company-info">
                <h2><?= htmlspecialchars($store['store_name'] ?? '') ?></h2>
                <p><?= nl2br(htmlspecialchars($store['store_address'] ?? '')) ?></p>
                <p><strong>Phone:</strong> <?= htmlspecialchars($store['store_phone'] ?? '') ?></p>
                <?php if(!empty($store['tax_gstin'])): ?>
                    <p><strong>GSTIN:</strong> <?= htmlspecialchars($store['tax_gstin'] ?? '') ?></p>
                <?php endif; ?>
            </div>
        </div>
        <div class="invoice-title">
            <h1>PURCHASE BILL</h1>
            <span>BILL ID: <?= htmlspecialchars($purchase['invoice_id'] ?? '') ?></span>
        </div>
    </div>

    <div class="meta-section">
        <div class="billing-box">
            <h4>SUPPLIER DETAILS</h4>
            <span class="name"><?= htmlspecialchars($vendor['name'] ?? '') ?></span>
            <?php if (!empty($vendor['address'])): ?>
                <p><?= nl2br(htmlspecialchars($vendor['address'])) ?></p>
            <?php endif; ?>
            <?php if (!empty($vendor['phone'])): ?>
                <p><strong>Phone:</strong> <?= htmlspecialchars($vendor['phone']) ?></p>
            <?php endif; ?>
            <?php if (!empty($vendor['gstin'])): ?>
                <p><strong>GSTIN:</strong> <?= htmlspecialchars($vendor['gstin']) ?></p>
            <?php endif; ?>
        </div>
        <div class="billing-box" style="text-align: right;">
            <h4>BILLING SUMMARY</h4>
            <p><strong>Date:</strong> <?= date('d M Y', strtotime($purchase['date'])) ?></p>
            <p><strong>Due Date:</strong> <?= date('d M Y', strtotime($purchase['due_date'])) ?></p>
            <p><strong>Status:</strong> <?= htmlspecialchars($purchase['status'] ?? '') ?></p>
        </div>
    </div>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 40px;">#</th>
                <th>Material / Item</th>
                <th>Category</th>
                <th style="text-align: center;">Qty</th>
                <th style="text-align: right;">Rate (₹)</th>
                <th style="text-align: right;">Total (₹)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $index => $item): ?>
            <tr>
                <td><?= $index + 1 ?></td>
                <td><strong><?= htmlspecialchars($item['name'] ?? '') ?></strong></td>
                <td><?= htmlspecialchars(($item['cat'] ?? '') ?: 'Raw Material') ?></td>
                <td style="text-align: center;"><?= $item['qty'] ?> <?= htmlspecialchars($item['unit']) ?></td>
                <td style="text-align: right;"><?= indFormat($item['price']) ?></td>
                <td style="text-align: right;"><?= indFormat($item['total']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <div class="totals-area">
        <div class="totals-box">
            <div class="total-row">
                <span>Subtotal (Excl. Tax):</span>
                <span>₹ <?= indFormat($purchase['subtotal']) ?></span>
            </div>
            <?php if ($gst_type === 'with GST'): ?>
            <div class="total-row">
                <span>GST (<?= htmlspecialchars($purchase['tax_rate']) ?>%):</span>
                <span>₹ <?= indFormat($purchase['GST_amount']) ?></span>
            </div>
            <?php endif; ?>
            <?php if((float)$purchase['transport_charges'] > 0): ?>
            <div class="total-row">
                <span>Transport Charges:</span>
                <span>₹ <?= indFormat($purchase['transport_charges']) ?></span>
            </div>
            <?php endif; ?>
            <?php if((float)$purchase['other_charges'] > 0): ?>
            <div class="total-row">
                <span>Other Charges:</span>
                <span>₹ <?= indFormat($purchase['other_charges']) ?></span>
            </div>
            <?php endif; ?>
            <div class="total-row grand">
                <span>GRAND TOTAL:</span>
                <span>₹ <?= indFormat($purchase['grand_total']) ?></span>
            </div>
            <div class="total-row" style="margin-top: 10px; color: #2ecc71; font-weight: 700;">
                <span>Amount Paid:</span>
                <span>₹ <?= indFormat($purchase['paid_amount']) ?></span>
            </div>
            <div class="total-row" style="color: #e74c3c; font-weight: 700; border-bottom: none;">
                <span>Balance Due:</span>
                <span>₹ <?= indFormat($purchase['balance_amount']) ?></span>
            </div>
        </div>
    </div>

    <div style="margin-top: 30px;">
        <p style="font-weight: 600; color: #555; margin-bottom: 5px;">Total in Words:</p>
        <p style="font-style: italic; color: #e67e22; font-size: 13px;"><?= numberToWords($purchase['grand_total']) ?> Rupees Only.</p>
    </div>

    <?php if (!empty($purchase['notes'])): ?>
    <div style="margin-top: 25px; padding: 10px; border: 1px dashed #ccc; border-radius: 4px;">
        <span style="font-size: 9px; text-transform: uppercase; color: #888; font-weight: 700;">Merchant Notes:</span>
        <p style="margin: 5px 0 0 0; color: #444;"><?= nl2br(htmlspecialchars($purchase['notes'])) ?></p>
    </div>
    <?php endif; ?>

    <div class="footer">
        <div class="sig-box">Store Manager</div>
        <div class="sig-box">Accountant</div>
        <div class="sig-box">Authorized Signatory</div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
function downloadPDF() {
    const element = document.getElementById('purchaseBill');
    const opt = {
        margin: 10,
        filename: 'Purchase_Bill_<?= $purchase['invoice_id'] ?>.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
    };
    html2pdf().set(opt).from(element).save();
}
</script>
</body>
</html>
