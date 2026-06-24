<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$username = $_SESSION['user_name'];
if (!$username) {
    die('Unauthorized');
}

$id = $_GET['id'] ?? ''; // for invoice_payments table ID
$invoice_id = $_GET['invoice_id'] ?? ''; // for initial payments (invoice table)
$advance_id = $_GET['advance_id'] ?? ''; // for customer_advances table

$transaction = null;
$customer_details = null;
$type = ''; // 'initial', 'partial', or 'advance'

if ($id) {
    // Partial payment from invoice_payments
    $stmt = $conn->prepare("SELECT ip.*, i.customer_name, i.created_for, i.status, i.balance_amount FROM invoice_payments ip JOIN invoice i ON ip.invoice_id = i.invoice_id WHERE ip.id = ? AND i.created_for = ?");
    $stmt->bind_param("is", $id, $username);
    $stmt->execute();
    $res = $stmt->get_result();
    $transaction = $res->fetch_assoc();
    $stmt->close();
    $type = 'partial';
} elseif ($invoice_id) {
    // Initial payment from invoice
    $stmt = $conn->prepare("SELECT invoice_id, date as payment_date, paid_amount as amount, payment_method, notes, customer_name, status, balance_amount FROM invoice WHERE invoice_id = ? AND created_for = ?");
    $stmt->bind_param("ss", $invoice_id, $username);
    $stmt->execute();
    $res = $stmt->get_result();
    $transaction = $res->fetch_assoc();
    $stmt->close();
    $type = 'initial';
} elseif ($advance_id) {
    // Advance payment from customer_advances
    $stmt = $conn->prepare("SELECT id, customer_name, amount, date as payment_date, payment_method, notes, 'ADVANCE' as invoice_id, (CASE WHEN type='Taken' THEN 'Completed' ELSE 'Refunded' END) as status, 0 as balance_amount FROM customer_advances WHERE id = ? AND created_for = ?");
    $stmt->bind_param("is", $advance_id, $username);
    $stmt->execute();
    $res = $stmt->get_result();
    $transaction = $res->fetch_assoc();
    $stmt->close();
    $type = 'advance';
}

if (!$transaction) {
    die('Transaction not found');
}

// Fetch customer details
$customer_details = ['name'=>$transaction['customer_name'],'address'=>'','phone'=>'','contact'=>''];
$custStmt = $conn->prepare("SELECT * FROM customer WHERE name = ? AND created_for = ? LIMIT 1");
$custStmt->bind_param("ss", $transaction['customer_name'], $username);
$custStmt->execute();
$custResult = $custStmt->get_result();
if ($custRow = $custResult->fetch_assoc()) {
    $customer_details = [
        'name' => $custRow['name'] ?? $transaction['customer_name'],
        'father_name' => $custRow['father_name'] ?? '',
        'address' => $custRow['address'] ?? '',
        'phone' => $custRow['contact'] ?? '',
    ];
}
$custStmt->close();

// Fetch store settings
$store = ['store_name'=>'','store_address'=>'','store_phone'=>'','store_email'=>''];
$storeStmt = $conn->prepare("SELECT * FROM store_settings_general WHERE created_by = ? LIMIT 1");
$storeStmt->bind_param("s", $username);
$storeStmt->execute();
$storeResult = $storeStmt->get_result();
if ($storeRow = $storeResult->fetch_assoc()) {
    $store = [
        'store_name' => $storeRow['store_name'] ?? '',
        'store_address' => $storeRow['store_address'] ?? '',
        'store_phone' => $storeRow['store_phone'] ?? '',
        'store_email' => $storeRow['store_email'] ?? ''
    ];
}
$storeStmt->close();

function indFormat($amount) {
    if (!is_numeric($amount)) return '0.00';
    return number_format((float)$amount, 2);
}

// Number to words
function numberToWords($number) {
    if ($number == 0) return 'Zero';
    $prefix = "";
    if ($number < 0) {
        $prefix = "Negative ";
        $number = abs($number);
    }
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $number = number_format($number, 2, '.', '');
    $parts = explode('.', $number);
    $intPart = (int) $parts[0];
    $decPart = (int) ($parts[1] ?? 0);
    $words = ""; 
    $crore = floor($intPart / 10000000); $intPart %= 10000000; 
    $lakh = floor($intPart / 100000); $intPart %= 100000; 
    $thousand = floor($intPart / 1000); $intPart %= 1000; 
    $hundred = floor($intPart / 100); $intPart %= 100; 
    $ten = floor($intPart / 1);
    if ($crore) { $words .= ($crore < 20 ? $ones[$crore] : $tens[floor($crore/10)].' '.$ones[$crore%10]) . " Crore "; }
    if ($lakh) { $words .= ($lakh < 20 ? $ones[$lakh] : $tens[floor($lakh/10)].' '.$ones[$lakh%10]) . " Lakh "; }
    if ($thousand) { $words .= ($thousand < 20 ? $ones[$thousand] : $tens[floor($thousand/10)].' '.$ones[$thousand%10]) . " Thousand "; }
    if ($hundred) { $words .= $ones[$hundred] . " Hundred "; }
    if ($ten) { if ($words != "") $words .= "and "; $words .= ($ten < 20 ? $ones[$ten] : $tens[floor($ten/10)].' '.$ones[$ten%10]); }
    $words = $prefix . trim($words) . " Rupees";
    if ($decPart > 0) { $words .= " and " . ($decPart < 20 ? $ones[$decPart] : $tens[floor($decPart/10)].' '.$ones[$decPart%10]) . " Paise"; }
    return $words . " Only";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Payment Receipt - <?= htmlspecialchars($type === 'partial' ? 'TRN-'.str_pad($transaction['id'], 4, '0', STR_PAD_LEFT) : 'INIT-'.$transaction['invoice_id']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; background: #f8f9fa; color: #333; }
        .receipt-container { max-width: 600px; margin: 30px auto; background: white; padding: 40px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); border-radius: 8px; position: relative; }
        .receipt-header { text-align: center; border-bottom: 2px dashed #eee; padding-bottom: 20px; margin-bottom: 25px; }
        .store-info h2 { color: #1a6fb5; font-weight: 800; margin-bottom: 5px; }
        .receipt-label { text-transform: uppercase; letter-spacing: 2px; font-weight: 700; color: #888; font-size: 14px; margin-top: 10px; }
        .receipt-meta { display: flex; justify-content: space-between; margin-bottom: 20px; font-size: 14px; color: #666; }
        .transaction-details { border: 1px solid #f0f0f0; border-radius: 6px; padding: 20px; background: #fafafa; margin-bottom: 20px; }
        .detail-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f0f0f0; }
        .detail-row:last-child { border-bottom: none; }
        .amount-big { text-align: center; padding: 20px 0; border-top: 2px solid #1a6fb5; border-bottom: 2px solid #1a6fb5; margin: 20px 0; }
        .amount-big h1 { font-weight: 800; color: #1a6fb5; margin: 0; }
        .signature-section { margin-top: 40px; display: flex; justify-content: space-between; align-items: flex-end; }
        .sig-box { border-top: 1px solid #ddd; width: 150px; text-align: center; padding-top: 5px; font-size: 12px; }
        .no-print-zone { display: flex; justify-content: center; gap: 15px; margin-top: 20px; padding: 20px; }
        @media print {
            body { background: white; }
            .receipt-container { box-shadow: none; margin: 0; padding: 20px; width: 100%; max-width: 100%; }
            .no-print-zone { display: none; }
        }
    </style>
</head>
<body>

<div class="no-print-zone">
    <button class="btn btn-outline-primary" onclick="window.print()">
        <i class="fas fa-print me-2"></i> Print Receipt
    </button>
    <button class="btn btn-primary" onclick="downloadPDF()" id="downloadPdfBtn">
        <i class="fas fa-download me-2"></i> Download PDF
    </button>
    <a href="billing.php" class="btn btn-link">Back to Dashboard</a>
</div>

<div class="receipt-container" id="receiptContent">
    <div class="receipt-header">
        <div class="store-info">
            <h2><?= htmlspecialchars($store['store_name']) ?></h2>
            <p class="text-muted small mb-0">
                <?= nl2br(htmlspecialchars($store['store_address'])) ?><br>
                Phone: <?= htmlspecialchars($store['store_phone']) ?>
            </p>
        </div>
        <div class="receipt-label">Payment Receipt</div>
    </div>

    <div class="receipt-meta">
        <div>
            <strong>Receipt No:</strong> <?php 
                if ($type === 'partial') echo 'TRN-'.str_pad($transaction['id'], 4, '0', STR_PAD_LEFT);
                elseif ($type === 'initial') echo 'INIT-'.$transaction['invoice_id'];
                else echo 'ADV-'.str_pad($transaction['id'], 4, '0', STR_PAD_LEFT);
            ?><br>
            <strong>Date:</strong> <?= date('d-M-Y', strtotime($transaction['payment_date'])) ?>
        </div>
        <div class="text-end">
            <strong>Invoice #</strong> <?= htmlspecialchars($transaction['invoice_id']) ?><br>
            <strong>Status:</strong> <span class="badge <?= $transaction['status'] === 'Refund' ? 'bg-danger' : 'bg-success' ?>"><?= htmlspecialchars($transaction['status'] ?: 'Paid') ?></span>
        </div>
    </div>

    <div class="transaction-details">
        <div class="detail-row">
            <span>Customer Name:</span>
            <strong><?= htmlspecialchars($customer_details['name']) ?></strong>
        </div>
        <?php if (!empty($customer_details['father_name'])): ?>
        <div class="detail-row">
            <span>Father Name:</span>
            <strong><?= htmlspecialchars($customer_details['father_name']) ?></strong>
        </div>
        <?php endif; ?>
        <?php if ($customer_details['phone']): ?>
        <div class="detail-row">
            <span>Contact Number:</span>
            <strong><?= htmlspecialchars($customer_details['phone']) ?></strong>
        </div>
        <?php endif; ?>
        <?php if ($customer_details['address']): ?>
        <div class="detail-row">
            <span>Address:</span>
            <span class="text-end" style="max-width: 250px; font-size: 13px;"><?= nl2br(htmlspecialchars($customer_details['address'])) ?></span>
        </div>
        <?php endif; ?>
        <div class="detail-row">
            <span>Payment Method:</span>
            <strong><?= htmlspecialchars($transaction['payment_method']) ?></strong>
        </div>
        <?php if ($transaction['notes']): ?>
        <div class="detail-row">
            <span>Notes:</span>
            <span class="text-muted italic"><?= htmlspecialchars($transaction['notes']) ?></span>
        </div>
        <?php endif; ?>
        <div class="detail-row mt-2 pt-2 border-top">
            <span class="text-danger fw-bold">Remaining Due:</span>
            <strong class="text-danger">₹<?= indFormat($transaction['balance_amount']) ?></strong>
        </div>
    </div>

    <div class="amount-big">
        <div class="text-muted small text-uppercase mb-1">Total Amount Paid</div>
        <h1>₹<?= indFormat($transaction['amount']) ?></h1>
        <div class="mt-2 text-muted small"><?= numberToWords($transaction['amount']) ?></div>
    </div>

    <p class="text-center text-muted small" style="font-size: 11px;">
        Thank you for your business! This is a computer-generated receipt.
    </p>

    <div class="signature-section">
        <div class="sig-box">Customer Signature</div>
        <div class="sig-box">Authorized Signatory</div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.2/html2pdf.bundle.min.js"></script>
<script>
function downloadPDF() {
    const btn = document.getElementById('downloadPdfBtn');
    const originalHTML = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
    btn.disabled = true;

    const element = document.getElementById('receiptContent');
    const fileName = 'Receipt_<?php 
        if ($type === 'partial') echo 'TRN-'.str_pad($transaction['id'], 4, '0', STR_PAD_LEFT);
        elseif ($type === 'initial') echo 'INIT-'.$transaction['invoice_id'];
        else echo 'ADV-'.str_pad($transaction['id'], 4, '0', STR_PAD_LEFT);
    ?>.pdf';

    const opt = {
        margin:       10,
        filename:     fileName,
        image:        { type: 'jpeg', quality: 0.98 },
        html2canvas:  { scale: 2, useCORS: true, letterRendering: true },
        jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' }
    };

    html2pdf().set(opt).from(element).save().then(function() {
        btn.innerHTML = originalHTML;
        btn.disabled = false;
    }).catch(function() {
        btn.innerHTML = originalHTML;
        btn.disabled = false;
        alert('PDF generation failed.');
    });
}
window.onload = function() {
    if (new URLSearchParams(window.location.search).get('download') === '1') {
        downloadPDF();
    }
};
</script>

</body>
</html>
