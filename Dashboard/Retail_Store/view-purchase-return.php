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

// Fetch purchase return details
$stmt = $conn->prepare("SELECT * FROM purchase_return WHERE sales_return_id = ? AND (created_for = ? OR created_by = ?) LIMIT 1");
$stmt->bind_param("sss", $id, $username, $username);
$stmt->execute();
$res = $stmt->get_result();
if ($res->num_rows === 0) {
    die('Purchase return record not found');
}
$record = $res->fetch_assoc();
$stmt->close();

// Fetch store details
$store = ['store_name' => 'RETAIL STORE', 'store_address' => '', 'store_phone' => '', 'store_email' => '', 'tax_gstin' => ''];
$storeStmt = $conn->prepare("SELECT * FROM store_settings_general WHERE created_by = ? LIMIT 1");
$storeStmt->bind_param("s", $username);
$storeStmt->execute();
$storeResult = $storeStmt->get_result();
if ($storeRow = $storeResult->fetch_assoc()) {
    $store = [
        'store_name' => $storeRow['store_name'] ?? 'RETAIL STORE',
        'store_address' => $storeRow['store_address'] ?? '',
        'store_phone' => $storeRow['store_phone'] ?? '',
        'store_email' => $storeRow['store_email'] ?? '',
        'tax_gstin' => $storeRow['store_code'] ?? '' // Using store code or general code
    ];
}
$storeStmt->close();

// Fetch vendor details
$vendor = ['name' => $record['customer_name'], 'address' => '', 'phone' => '', 'gstin' => '', 'contact' => ''];
$vendStmt = $conn->prepare("SELECT * FROM retail_vendors WHERE vendor_name = ? AND created_for = ? LIMIT 1");
$vendStmt->bind_param("ss", $record['customer_name'], $username);
$vendStmt->execute();
$vendResult = $vendStmt->get_result();
if ($vRow = $vendResult->fetch_assoc()) {
    $vendor = [
        'name' => $vRow['vendor_name'] ?? $record['customer_name'],
        'address' => $vRow['address'] ?? '',
        'phone' => $vRow['phone'] ?? '',
        'gstin' => $vRow['gstin'] ?? '',
        'contact' => ''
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

// Fetch Custom Logo
$logo_stmt = $conn->prepare("SELECT user_logo FROM users WHERE user_name = ? LIMIT 1");
$logo_stmt->bind_param("s", $username);
$logo_stmt->execute();
$user_logo_data = $logo_stmt->get_result()->fetch_assoc();
$brandLogo = !empty($user_logo_data['user_logo']) ? '../../' . $user_logo_data['user_logo'] : '../../public/unnati_logo.png';
$logo_stmt->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Purchase Return - <?= htmlspecialchars($id) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', system-ui, sans-serif; background: #e8e8e8; color: #333; font-size: 11px; }
        .invoice-container { max-width: 750px; margin: 30px auto; background: white; padding: 40px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); border-radius: 8px; position: relative; }
        .header-top { display: flex; justify-content: space-between; border-bottom: 2px solid #dc3545; padding-bottom: 20px; margin-bottom: 20px; }
        .logo-img { max-height: 60px; margin-bottom: 10px; }
        .bill-table th { background: #dc3545; color: white; padding: 10px; font-weight: 600; }
        .total-row { color: #dc3545; font-weight: bold; font-size: 16px; border-top: 2px solid #dc3545; }
        .no-print-zone { display: flex; justify-content: center; gap: 15px; margin-top: 20px; padding: 20px; }
        @media print { 
            .no-print-zone { display: none; } 
            .invoice-container { box-shadow: none; margin: 0; width: 100%; } 
            body { background: white; }
        }
    </style>
</head>
<body>
<div class="no-print-zone">
    <button class="btn btn-danger" onclick="window.print()"><i class="fas fa-print me-2"></i> Print Document</button>
    <button class="btn btn-primary" onclick="downloadPDF()" id="downloadPdfBtn"><i class="fas fa-download me-2"></i> Download PDF</button>
</div>
<div class="invoice-container" id="purchaseReturnPage">
    <div class="header-top">
        <div class="d-flex align-items-center gap-3">
            <img src="<?= $brandLogo ?>" alt="Company Logo" class="logo-img" onerror="this.style.display='none'">
            <div>
                <h2 style="color:#dc3545; font-weight:800; margin: 0; font-size: 18px;"><?= htmlspecialchars($store['store_name']) ?></h2>
                <p class="text-muted mb-0" style="font-size: 10px;">
                    <?= nl2br(htmlspecialchars($store['store_address'])) ?><br>
                    Phone: <?= htmlspecialchars($store['store_phone']) ?><br>
                    <?php if ($store['tax_gstin']): ?>GSTIN: <?= htmlspecialchars($store['tax_gstin']) ?><?php endif; ?>
                </p>
            </div>
        </div>
        <div style="text-align:right;">
            <div style="font-size:24px; font-weight:900; color:#dc3545;">DEBIT NOTE</div>
            <div style="font-size:14px; font-weight:700; color:#777;">PURCHASE RETURN</div>
            <div style="font-size:16px; color:#666;">#<?= htmlspecialchars($id) ?></div>
            <p class="mb-0">Date: <?= $date ?></p>
        </div>
    </div>
    <div class="row mb-4">
        <div class="col-6">
            <h6 style="color:#888; font-weight: 700; font-size: 9px; text-transform: uppercase;">RETURN TO VENDOR:</h6>
            <h5 class="fw-bold mb-1" style="font-size: 12px; color: #1a1a2e;"><?= htmlspecialchars($vendor['name']) ?></h5>
            <p class="text-muted" style="font-size: 10px; line-height: 1.4;">
               <?= htmlspecialchars($vendor['address']) ?><br>
               Ph: <?= htmlspecialchars($vendor['phone']) ?><br>
               <?= $vendor['gstin'] ? 'GSTIN: ' . htmlspecialchars($vendor['gstin']) : '' ?>
            </p>
        </div>
        <div class="col-6 text-end">
            <?php if(!empty($record['original_invoice_id'])): ?>
                <h6 style="color:#888; font-weight: 700; font-size: 9px; text-transform: uppercase;">ORIGINAL PURCHASE BILL:</h6>
                <p class="fw-bold" style="font-size: 12px;">#<?= htmlspecialchars($record['original_invoice_id']) ?></p>
            <?php endif; ?>
        </div>
    </div>
    <table class="table bill-table table-bordered">
        <thead>
            <tr>
                <th>Material / Item Description</th>
                <th class="text-center">Rate</th>
                <th class="text-center">Qty Returned</th>
                <th class="text-end">Total</th>
            </tr>
        </thead>
        <tbody>
            <?php for($i=0;$i<count($item_names);$i++): ?>
            <tr>
                <td><strong><?= htmlspecialchars($item_names[$i]) ?></strong><br><small class="text-muted"><?= htmlspecialchars($descriptions[$i]??'') ?></small></td>
                <td class="text-center">₹<?= indFormat($prices[$i]) ?></td>
                <td class="text-center"><?= htmlspecialchars($quantities[$i]) ?> <?= htmlspecialchars($unitsList[$i]??'') ?></td>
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
    <div style="margin-top:80px; display:flex; justify-content:space-between;">
        <div style="border-top:1px solid #ddd; width:200px; text-align:center; padding-top:5px;">Vendor Signature</div>
        <div style="border-top:1px solid #ddd; width:200px; text-align:center; padding-top:5px;">Authorized Signatory</div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.2/html2pdf.bundle.min.js"></script>
<script>
function downloadPDF() {
    const btn = document.getElementById('downloadPdfBtn');
    const originalHTML = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
    btn.disabled = true;

    const element = document.getElementById('purchaseReturnPage');
    const fileName = 'Purchase_Return_#<?= $record['sales_return_id'] ?>.pdf';

    const opt = {
        margin: 5,
        filename: fileName,
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, letterRendering: true },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
        pagebreak: { mode: ['avoid-all'] }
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
</script>
</body>
</html>
