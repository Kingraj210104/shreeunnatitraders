<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$username = $_SESSION['user_name'];
if (!$username) {
    die('Unauthorized');
}

$id = $_GET['id'] ?? '';
$type = $_GET['type'] ?? 'sales_return'; // 'sales_return' or 'credit_note'

if (!$id) {
    die('ID required');
}

$table = ($type === 'credit_note') ? 'credit_note' : 'sales_return';
$id_col = 'sales_return_id';

$stmt = $conn->prepare("SELECT * FROM $table WHERE $id_col = ? LIMIT 1");
$stmt->bind_param("s", $id);
$stmt->execute();
$res = $stmt->get_result();
if ($res->num_rows === 0) {
    die('Record not found');
}
$record = $res->fetch_assoc();
$stmt->close();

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
$customer = ['name'=>$record['customer_name'],'address'=>'','phone'=>'','type'=>'','father_name'=>''];
$custStmt = $conn->prepare("SELECT * FROM customer WHERE name = ? AND created_for = ? LIMIT 1");
$custStmt->bind_param("ss", $record['customer_name'], $username);
$custStmt->execute();
$custResult = $custStmt->get_result();
if ($custRow = $custResult->fetch_assoc()) {
    $customer = [
        'name' => $custRow['name'] ?? $record['customer_name'],
        'address' => $custRow['address'] ?? '',
        'phone' => $custRow['customer_phone'] ?? ($custRow['phone'] ?? ''),
        'type' => $custRow['type'] ?? '',
        'father_name' => $custRow['father_name'] ?? ''
    ];
}
$custStmt->close();

// Parse CSV items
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

function indFormat($amount) {
    if (!is_numeric($amount)) return '0.00';
    return number_format((float)$amount, 2);
}

// Number to words for Indian Rupees
function numberToWords($number) {
    if ($number == 0) return 'Zero';
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $number = number_format($number, 2, '.', '');
    $parts = explode('.', $number);
    $intPart = (int) $parts[0];
    $decPart = (int) ($parts[1] ?? 0);
    $words = ""; $crore = floor($intPart / 10000000); $intPart %= 10000000; $lakh = floor($intPart / 100000); $intPart %= 100000; $thousand = floor($intPart / 1000); $intPart %= 1000; $hundred = floor($intPart / 100); $intPart %= 100; $ten = floor($intPart / 1);
    if ($crore) { $words .= ($crore < 20 ? $ones[$crore] : $tens[floor($crore/10)].' '.$ones[$crore%10]) . " Crore "; }
    if ($lakh) { $words .= ($lakh < 20 ? $ones[$lakh] : $tens[floor($lakh/10)].' '.$ones[$lakh%10]) . " Lakh "; }
    if ($thousand) { $words .= ($thousand < 20 ? $ones[$thousand] : $tens[floor($thousand/10)].' '.$ones[$thousand%10]) . " Thousand "; }
    if ($hundred) { $words .= $ones[$hundred] . " Hundred "; }
    if ($ten) { if ($words != "") $words .= "and "; $words .= ($ten < 20 ? $ones[$ten] : $tens[floor($ten/10)].' '.$ones[$ten%10]); }
    $words = trim($words) . " Rupees";
    if ($decPart > 0) { $words .= " and " . ($decPart < 20 ? $ones[$decPart] : $tens[floor($decPart/10)].' '.$ones[$decPart%10]) . " Paise"; }
    return $words . " Only";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= ($type === 'credit_note' ? 'Credit Note' : 'Sales Return') ?> - <?= htmlspecialchars($id) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; background: #f8f9fa; color: #333; }
        .invoice-container { max-width: 750px; margin: 30px auto; background: white; padding: 40px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); border-radius: 8px; }
        .header-top { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 30px; border-bottom: 2px solid #f0f0f0; padding-bottom: 20px; }
        .logo-section h2 { color: #1a6fb5; font-weight: 800; margin-bottom: 5px; }
        .invoice-title-block { text-align: right; }
        .original-label { font-size: 11px; text-transform: uppercase; color: #1a6fb5; font-weight: 700; border: 1px solid #1a6fb5; display: inline-block; padding: 2px 8px; border-radius: 4px; margin-bottom: 10px; }
        .tax-invoice-title { font-size: 28px; font-weight: 900; color: #333; line-height: 1; }
        .invoice-id-big { font-size: 16px; color: #666; margin-top: 5px; }
        .meta-section { display: grid; grid-template-columns: 1fr 1fr; gap: 30px; margin-bottom: 30px; }
        .meta-box h6 { text-transform: uppercase; color: #888; letter-spacing: 1px; margin-bottom: 10px; font-size: 12px; }
        .bill-table th { background: #1a6fb5; color: white; text-transform: uppercase; font-size: 11px; letter-spacing: 0.5px; border: none; padding: 12px 8px; }
        .bill-table td { padding: 12px 8px; border-bottom: 1px solid #eee; }
        .summary-section { display: flex; justify-content: flex-end; margin-top: 20px; }
        .summary-table { width: 100%; border-left: 1px solid #f0f0f0; }
        .summary-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f0f0f0; }
        .summary-row.total-row { border-top: 2px solid #1a6fb5; color: #1a6fb5; font-weight: bold; font-size: 18px; margin-top: 10px; }
        .no-print-zone { display: flex; justify-content: center; gap: 15px; margin-top: 20px; padding: 20px; }
        .logo-img { max-height: 60px; margin-bottom: 10px; }
        @media print {
            body { background: white; }
            .invoice-container { box-shadow: none; margin: 0; padding: 20px; width: 100%; max-width: 100%; }
            .no-print-zone { display: none; }
        }
    </style>
</head>
<body>

<div class="no-print-zone">
    <button class="btn btn-outline-primary" onclick="window.print()">
        <i class="fas fa-print me-2"></i> Print Document
    </button>
    <button class="btn btn-primary" onclick="downloadPDF()" id="downloadPdfBtn">
        <i class="fas fa-download me-2"></i> Download PDF
    </button>
</div>

<div class="invoice-container">
    <div class="header-top">
        <div class="logo-section">
            <img src="../../public/unnati_logo.png" alt="Company Logo" class="logo-img">
            <h2><?= htmlspecialchars($store['store_name']) ?></h2>
            <p class="text-muted small mb-0">
                <?= nl2br(htmlspecialchars($store['store_address'])) ?><br>
                <?php if ($store['store_email']): ?><?= htmlspecialchars($store['store_email']) ?><br><?php endif; ?>
                <?php if ($store['store_phone']): ?>Phone: <?= htmlspecialchars($store['store_phone']) ?><br><?php endif; ?>
            </p>
        </div>
        <div class="invoice-title-block">
            <div class="original-label"><?= ($type === 'credit_note' ? 'CREDIT NOTE' : 'SALES RETURN') ?></div>
            <div class="tax-invoice-title"><?= ($type === 'credit_note' ? 'CREDIT NOTE' : 'SALES RETURN') ?></div>
            <div class="invoice-id-big"><?= htmlspecialchars($record['sales_return_id']) ?></div>
            <div class="mt-3 small">
                <strong>Date:</strong> <?= $date ?><br>
                <strong>Method:</strong> <?= htmlspecialchars($record['payment_method']) ?>
            </div>
        </div>
    </div>

    <div class="meta-section">
        <div class="meta-box">
            <h6>Bill To:</h6>
            <h5 class="mb-1"><?= htmlspecialchars($customer['name']) ?></h5>
            <p class="text-muted small">
                <?= nl2br(htmlspecialchars($customer['address'])) ?><br>
                Phone: <?= htmlspecialchars($customer['phone']) ?>
            </p>
        </div>
        <div class="meta-box text-end">
            <?php if (!empty($record['original_invoice_id'])): ?>
                <h6>Original Invoice:</h6>
                <p class="mb-0"><strong>#<?= htmlspecialchars($record['original_invoice_id']) ?></strong></p>
            <?php endif; ?>
        </div>
    </div>

    <table class="table bill-table">
        <thead>
            <tr>
                <th width="40%">Item & Description</th>
                <th class="text-center">Rate</th>
                <th class="text-center">Qty / Unit</th>
                <th class="text-end">Total</th>
            </tr>
        </thead>
        <tbody>
            <?php for ($i = 0; $i < count($item_names); $i++): 
                $itemTotal = (float)($totals[$i] ?? 0);
            ?>
            <tr>
                <td>
                    <strong><?= htmlspecialchars(trim($item_names[$i])) ?></strong><br>
                    <span class="small text-muted"><?= htmlspecialchars(trim($descriptions[$i] ?? '')) ?></span>
                </td>
                <td class="text-center">₹<?= indFormat($prices[$i]) ?></td>
                <td class="text-center">
                    <?= htmlspecialchars(trim($quantities[$i])) ?>
                    <?php if (!empty(trim($unitsList[$i] ?? ''))): ?>
                        <br><small class="text-muted"><?= htmlspecialchars(trim($unitsList[$i])) ?></small>
                    <?php endif; ?>
                </td>
                <td class="text-end">₹<?= indFormat($itemTotal) ?></td>
            </tr>
            <?php endfor; ?>
        </tbody>
    </table>

    <div class="row align-items-start border border-top-0 m-0">
        <div class="col-6 p-3">
            <?php if ($record['notes']): ?>
                <div class="">
                    <h6 class="text-muted small text-uppercase">Notes:</h6>
                    <p class="small mb-2"><?= nl2br(htmlspecialchars($record['notes'])) ?></p>
                </div>
            <?php endif; ?>
            <div class="">
                <h6 class="text-muted small text-uppercase">Terms & Conditions:</h6>
                <p class="small text-muted mb-0" style="font-size: 10px;">
                    1. This is a computer generated document.<br>
                    2. Valid only with company seal and authorized signature.
                </p>
            </div>
        </div>
        <div class="col-6 p-0">
            <div class="summary-table ms-auto">
                <div class="summary-row">
                    <span class="ps-3">Subtotal:</span>
                    <span class="pe-3">₹<?= indFormat($subtotal) ?></span>
                </div>
                <div class="summary-row">
                    <span class="ps-3">GST (<?= $tax_rate ?>%):</span>
                    <span class="pe-3">₹<?= indFormat($gst_amount) ?></span>
                </div>
                <div class="summary-row total-row" style="border-top: 1px solid #1a6fb5;">
                    <span class="ps-3">Grand Total:</span>
                    <span class="pe-3">₹<?= indFormat($grand_total) ?></span>
                </div>
            </div>
            <div class="text-end mt-1 pe-3">
                <small class="text-muted">In Words: <?= numberToWords($grand_total) ?></small>
            </div>
        </div>
    </div>

    <div style="margin-top: 80px;" class="row">
        <div class="col-6">
            <div style="border-top: 1px solid #ddd; width: 180px; margin-top: 40px;" class="text-center pt-2">
                <small>Customer Signature</small>
            </div>
        </div>
        <div class="col-6 text-end">
            <div class="pt-2">
                <p class="mb-0">For <strong><?= htmlspecialchars($store['store_name']) ?></strong></p>
                <div style="height: 60px;"></div>
                <small>Authorized Signatory</small>
            </div>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.2/html2pdf.bundle.min.js"></script>
<script>
    function downloadPDF() {
        const btn = document.getElementById('downloadPdfBtn');
        const originalHTML = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
        btn.disabled = true;

        const element = document.querySelector('.invoice-container');
        const id = '<?= htmlspecialchars($id) ?>';
        const fileName = 'Sales_Return_' + id + '.pdf';

        const opt = {
            margin:       5,
            filename:     fileName,
            image:        { type: 'jpeg', quality: 0.98 },
            html2canvas:  { scale: 2, useCORS: true, letterRendering: true },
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
        if (urlParams.get('print') === '1') {
            setTimeout(function() { window.print(); }, 500);
        } else if (urlParams.get('download') === '1') {
            downloadPDF();
        }
    }
</script>
</body>
</html>
