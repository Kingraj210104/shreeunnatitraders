<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$username = $_SESSION['user_name'] ?? '';
if (!$username) {
    die('Unauthorized');
}

$vendor_name = $_GET['vendor_name'] ?? '';
if (empty($vendor_name)) {
    die('Vendor name required');
}

// Smart Identity Lookup
$factory_identity = $username;
$identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$identity_stmt->bind_param("s", $username);
$identity_stmt->execute();
$identity_res = $identity_stmt->get_result();
if ($iRow = $identity_res->fetch_assoc()) {
    $factory_identity = $iRow['factory_name'];
}
$identity_stmt->close();

$sql = "SELECT * FROM factory_purchase_records WHERE (created_for = ? OR created_for = ?) AND customer_name = ? ORDER BY date DESC";
$stmt = $conn->prepare($sql);
$stmt->bind_param("sss", $username, $factory_identity, $vendor_name);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    die('No bills found for this vendor');
}

// Fetch factory settings
$store = ['store_name'=>'FACTORY MANAGEMENT','store_address'=>'','store_phone'=>'','store_email'=>'','tax_gstin'=>''];
$factStmt = $conn->prepare("SELECT * FROM factory_general_settings WHERE created_by = ? OR factory_name = ? ORDER BY created_at DESC LIMIT 1");
$factStmt->bind_param("ss", $username, $factory_identity);
$factStmt->execute();
$fRow = $factStmt->get_result()->fetch_assoc();
if ($fRow) {
    $store = [
        'store_name' => $fRow['factory_name'],
        'store_address' => $fRow['address'],
        'store_phone' => $fRow['number'],
        'tax_gstin' => $fRow['tax_gstin'] ?? ''
    ];
}
$factStmt->close();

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
    <title>All Bills - <?= htmlspecialchars($vendor_name ?? '') ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #fff; color: #1a1a2e; margin: 0; padding: 0; font-size: 11px; }
        .bill-wrapper { page-break-after: always; padding: 20px; border-bottom: 1px dashed #ccc; }
        .bill-wrapper:last-child { page-break-after: auto; border-bottom: none; }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #e67e22; padding-bottom: 15px; margin-bottom: 15px; }
        .company-info h2 { color: #e67e22; margin: 0 0 5px 0; font-size: 20px; font-weight: 700; }
        .company-info p { margin: 1px 0; color: #555; }
        .invoice-title { text-align: right; }
        .invoice-title h1 { margin: 0; color: #e67e22; font-size: 22px; font-weight: 800; }
        
        .meta-section { display: flex; justify-content: space-between; margin-bottom: 15px; }
        .billing-box h4 { text-transform: uppercase; color: #e67e22; font-size: 10px; margin-bottom: 5px; border-bottom: 1px solid #eee; }
        
        .items-table { width: 100%; border-collapse: collapse; margin-bottom: 15px; }
        .items-table th { background: #f8f9fa; border: 1px solid #eee; padding: 8px 5px; text-align: left; color: #e67e22; font-weight: 700; font-size: 10px; }
        .items-table td { border: 1px solid #eee; padding: 8px 5px; }
        
        .totals-area { display: flex; justify-content: flex-end; }
        .totals-box { width: 250px; }
        .total-row { display: flex; justify-content: space-between; padding: 4px 0; border-bottom: 1px solid #f1f1f1; }
        .total-row.grand { border-bottom: none; background: #fff7ed; padding: 8px 5px; color: #e67e22; font-weight: 800; font-size: 16px; border-radius: 4px; }
        
        #download-msg { position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%); background: rgba(0,0,0,0.8); color: #fff; padding: 20px 40px; border-radius: 10px; font-size: 18px; z-index: 10000; text-align: center; }
    </style>
</head>
<body>

<div id="download-msg">
    <p>Generating PDF for all bills...</p>
    <p style="font-size: 14px;">Please wait, this might take a few seconds.</p>
</div>

<div id="content-to-print">
    <?php while ($purchase = $result->fetch_assoc()): 
        $names = explode(',', $purchase['item_name']);
        $units = explode(',', $purchase['unit']);
        $qtys = explode(',', $purchase['quantity']);
        $prices = explode(',', $purchase['price']);
        $totals = explode(',', $purchase['total']);
        $gst_type = $purchase['document_type'];
    ?>
    <div class="bill-wrapper">
        <div class="header">
            <div style="display: flex; align-items: center; gap: 15px;">
                <img src="<?= $brandLogo ?>" alt="Logo" style="max-width: 60px; max-height: 60px;">
                <div class="company-info">
                    <h2><?= htmlspecialchars($store['store_name'] ?? '') ?></h2>
                    <p><?= htmlspecialchars($store['store_address'] ?? '') ?></p>
                    <p>Phone: <?= htmlspecialchars($store['store_phone'] ?? '') ?></p>
                </div>
            </div>
            <div class="invoice-title">
                <h1>PURCHASE BILL</h1>
                <span style="font-weight: 700;">ID: <?= htmlspecialchars($purchase['invoice_id'] ?? '') ?></span>
            </div>
        </div>

        <div class="meta-section">
            <div class="billing-box">
                <h4>VENDOR</h4>
                <p><strong><?= htmlspecialchars($purchase['customer_name'] ?? '') ?></strong></p>
            </div>
            <div class="billing-box" style="text-align: right;">
                <h4>SUMMARY</h4>
                <p>Date: <?= date('d M Y', strtotime($purchase['date'])) ?></p>
                <p>Status: <?= htmlspecialchars($purchase['status'] ?? '') ?></p>
            </div>
        </div>

        <table class="items-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Item Name</th>
                    <th>Qty</th>
                    <th style="text-align: right;">Rate</th>
                    <th style="text-align: right;">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php for($i=0; $i<count($names); $i++): ?>
                <tr>
                    <td><?= $i+1 ?></td>
                    <td><?= htmlspecialchars($names[$i] ?? '') ?></td>
                    <td><?= $qtys[$i] ?> <?= htmlspecialchars($units[$i] ?? '') ?></td>
                    <td style="text-align: right;"><?= indFormat($prices[$i]) ?></td>
                    <td style="text-align: right;"><?= indFormat($totals[$i]) ?></td>
                </tr>
                <?php endfor; ?>
            </tbody>
        </table>

        <div class="totals-area">
            <div class="totals-box">
                <div class="total-row"><span>Subtotal:</span><span>₹ <?= indFormat($purchase['subtotal']) ?></span></div>
                <?php if($gst_type === 'with GST'): ?>
                <div class="total-row"><span>GST (<?= $purchase['tax_rate'] ?>%):</span><span>₹ <?= indFormat($purchase['GST_amount']) ?></span></div>
                <?php endif; ?>
                <div class="total-row grand"><span>GRAND TOTAL:</span><span>₹ <?= indFormat($purchase['grand_total']) ?></span></div>
                <div class="total-row" style="color: #2ecc71;"><span>Paid:</span><span>₹ <?= indFormat($purchase['paid_amount']) ?></span></div>
                <div class="total-row" style="color: #e74c3c;"><span>Balance:</span><span>₹ <?= indFormat($purchase['balance_amount']) ?></span></div>
            </div>
        </div>
    </div>
    <?php endwhile; ?>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
window.onload = function() {
    const element = document.getElementById('content-to-print');
    const opt = {
        margin: 5,
        filename: 'All_Bills_<?= addslashes($vendor_name) ?>.pdf',
        image: { type: 'jpeg', quality: 0.95 },
        html2canvas: { scale: 1.5 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
    };
    html2pdf().set(opt).from(element).save().then(() => {
        document.getElementById('download-msg').innerHTML = '<p>Download Complete!</p><p style="font-size: 14px;">You can close this tab now.</p>';
    });
};
</script>
</body>
</html>
