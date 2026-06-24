<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$username = $_SESSION['user_name'] ?? '';
if (!$username) {
    die('Unauthorized');
}

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    die('Purchase ID required');
}

$id = (int)$_GET['id'];
$stmt = $conn->prepare("SELECT * FROM purchase_history WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    die('Purchase record not found');
}

$purchase = $result->fetch_assoc();
$stmt->close();

// Parse JSON data
$items = json_decode($purchase['items_json'] ?? '[]', true) ?: [];
$other_charges = json_decode($purchase['other_charges_json'] ?? '[]', true) ?: [];

$grand_total = (float)$purchase['grand_total'];
$bill_date = date('d - M - Y', strtotime($purchase['bill_date']));

$total_taxable = 0;
$total_gst = 0;
$gst_type = $purchase['gst_type'] ?? 'with';

foreach ($items as &$item) {
    $qty   = (float)($item['qty'] ?? 0);
    $price = (float)($item['price'] ?? 0);
    $rate  = (float)($item['gst_rate'] ?? 0);
    
    $taxable = $qty * $price;
    $gst_amt = ($gst_type === 'with') ? ($taxable * $rate / 100) : 0;
    
    $item['taxable'] = $taxable;
    $item['gst_amt'] = $gst_amt;
    
    $total_taxable += $taxable;
    $total_gst += $gst_amt;
}
unset($item);

$other_charges_total = 0;
foreach ($other_charges as $oc) {
    $other_charges_total += (float)($oc['amount'] ?? 0);
}

$transport_charge = (float)($purchase['transport_charge'] ?? 0);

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

// Number to words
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
$amountInWords = '₹ ' . number_format($grand_total, 2) . ' Only';

// Fetch Store Settings
$store = ['store_name'=>'RETAIL STORE','store_address'=>'','store_phone'=>'','store_email'=>'','tax_gstin'=>''];
$owner_id = $purchase['created_for'] ?? '';

// Try Store Settings
$storeStmt = $conn->prepare("SELECT * FROM store_settings_general WHERE created_by = ? LIMIT 1");
$storeStmt->bind_param("s", $owner_id);
$storeStmt->execute();
$storeResult = $storeStmt->get_result();
if ($storeRow = $storeResult->fetch_assoc()) {
    $store = [
        'store_name' => $storeRow['store_name'] ?? 'RETAIL STORE',
        'store_address' => $storeRow['store_address'] ?? '',
        'store_phone' => $storeRow['store_phone'] ?? '',
        'store_email' => $storeRow['store_email'] ?? '',
        'tax_gstin' => $storeRow['store_code'] ?? ''
    ];
}
$storeStmt->close();



// Fetch Payment History
$payments = [];
$pRes = $conn->query("SELECT * FROM purchase_payments WHERE purchase_id = '{$purchase['id']}' ORDER BY payment_date ASC");
if ($pRes) {
    while ($pRow = $pRes->fetch_assoc()) $payments[] = $pRow;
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
    <title>Purchase Bill #<?= $purchase['id'] ?></title>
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

        .a4-page {
            width: 750px;
            min-height: 1123px;
            margin: 0 auto 20px;
            background: #fff;
            box-shadow: 0 2px 20px rgba(0,0,0,0.15);
            position: relative;
        }
        .invoice-content {
            padding: 28px 32px 20px;
        }

        .top-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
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
        .title-block {
            text-align: right;
        }
        .title-block .doc-title {
            font-size: 22px;
            font-weight: 800;
            color: #e67e22;
            letter-spacing: 1px;
        }
        .title-block .doc-id {
            font-size: 14px;
            font-weight: 700;
            color: #555;
        }

        .amount-meta-row {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            margin: 14px 0;
            gap: 10px;
        }
        .amount-box {
            background: #e67e22;
            color: #fff;
            border-radius: 6px;
            padding: 8px 18px;
            display: flex;
            align-items: center;
            gap: 20px;
        }
        .amount-box .lbl { font-size: 10px; font-weight: 600; }
        .amount-box .amt { font-size: 18px; font-weight: 800; }

        .meta-table { text-align: right; }
        .meta-table table { margin-left: auto; }
        .meta-table td { padding: 1px 0; font-size: 10px; }
        .meta-table .mlabel { color: #777; padding-right: 14px; text-align: right; }
        .meta-table .mvalue { font-weight: 600; color: #222; text-align: right; min-width: 100px; }

        .supplier-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid #ddd;
        }
        .info-col h4 {
            font-size: 11px;
            font-weight: 700;
            color: #e67e22;
            margin-bottom: 3px;
        }
        .info-col .cname {
            font-size: 12px;
            font-weight: 700;
            color: #222;
            margin-bottom: 2px;
        }
        .info-col p {
            font-size: 10px;
            color: #555;
            margin: 1px 0;
        }
        .gst-text {
            font-size: 10px;
            font-weight: 600;
            color: #e67e22;
            font-family: 'Courier New', monospace;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 0;
            font-size: 10px;
        }
        .items-table thead {
            background: #e67e22;
            color: #fff;
        }
        .items-table thead th {
            padding: 7px 8px;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            border: 1px solid #d4710e;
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
        .item-name-cell { font-weight: 600; color: #e67e22; }
        .total-row-table td {
            font-weight: 700;
            background: #f8f9fa;
            border: 1px solid #ddd;
            padding: 7px 8px;
        }

        .bottom-section {
            display: grid;
            grid-template-columns: 1fr 1fr;
            border: 1px solid #ddd;
            border-top: none;
        }
        .left-col {
            padding: 12px;
            border-right: 1px solid #ddd;
            font-size: 10px;
        }
        .left-col p { margin: 2px 0; color: #444; }
        .left-col strong { color: #222; }
        .right-col { padding: 0; }
        .summary-row {
            display: flex;
            justify-content: space-between;
            padding: 6px 12px;
            border-bottom: 1px solid #eee;
            font-size: 10px;
        }
        .summary-row:last-child { border-bottom: none; }
        .summary-row .s-label { color: #555; font-weight: 500; }
        .summary-row .s-value { font-weight: 700; color: #222; }
        .summary-row.words-row { background: #f8f9fa; }
        .summary-row.words-row .s-value { font-style: italic; color: #e67e22; font-size: 9.5px; }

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
            color: #e67e22;
            margin-bottom: 6px;
        }
        .terms-col ol { padding-left: 16px; margin: 0; }
        .terms-col li { font-size: 9.5px; color: #666; margin-bottom: 2px; line-height: 1.4; }
        .signature-col {
            text-align: right;
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
            align-items: flex-end;
        }
        .sig-box { text-align: center; margin-top: auto; }
        .sig-cursive { font-family: 'Brush Script MT', 'Segoe Script', cursive; font-size: 28px; color: #333; margin-bottom: 2px; }
        .sig-company { font-size: 9px; font-weight: 700; color: #555; margin-bottom: 2px; }
        .sig-label { font-size: 9px; color: #888; font-weight: 600; padding-top: 6px; border-top: 1.5px solid #999; display: inline-block; min-width: 140px; }

        .other-charges-section {
            margin-top: 0;
            border: 1px solid #ddd;
            border-top: none;
            padding: 10px 12px;
        }
        .other-charges-section h5 {
            font-size: 10px;
            font-weight: 700;
            color: #e67e22;
            margin-bottom: 6px;
        }
        .charge-row {
            display: flex;
            justify-content: space-between;
            font-size: 10px;
            padding: 2px 0;
        }

        @media print {
            body { background: #fff !important; }
            .action-bar { display: none !important; }
            .a4-page { box-shadow: none !important; margin: 0 !important; }
            .items-table thead, .amount-box { print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        }
    </style>
</head>
<body>

<div class="action-bar" id="actionBar">
    <!-- <button class="btn btn-back" onclick="history.back()"><i class="fas fa-arrow-left"></i> Back</button> -->
    <button class="btn btn-print-inv" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
    <button class="btn btn-download" onclick="downloadPDF()" id="downloadPdfBtn"><i class="fas fa-download"></i> Download PDF</button>
</div>

<div class="a4-page" id="purchasePage">
    <div class="invoice-content">

        <!-- TOP HEADER -->
        <div class="top-header">
            <div class="header-logo-container">
                <img src="<?= $brandLogo ?>" alt="Company Logo" class="invoice-logo">
                <div class="company-block">
                    <h2><?= htmlspecialchars($store['store_name']) ?></h2>
                    <p>
                        <?= nl2br(htmlspecialchars($store['store_address'])) ?><br>
                        Phone: <?= htmlspecialchars($store['store_phone']) ?><br>
                        <?php if ($store['tax_gstin']): ?>
                            GSTIN: <span class="gst-text"><?= htmlspecialchars($store['tax_gstin']) ?></span>
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <div class="title-block">
                <div class="doc-title">PURCHASE BILL</div>
                <div class="doc-id">#<?= $purchase['id'] ?></div>
            </div>
        </div>

        <!-- AMOUNT + META -->
        <div class="amount-meta-row">
            <div class="meta-table">
                <table>
                    <tr><td class="mlabel">Bill Date:</td><td class="mvalue"><?= $bill_date ?></td></tr>
                    <tr><td class="mlabel">Bill No:</td><td class="mvalue"><?= htmlspecialchars($purchase['bill_no'] ?: '—') ?></td></tr>
                </table>
            </div>
            <div class="amount-box">
                <span class="lbl">GRAND TOTAL:</span>
                <span class="amt">₹<?= indFormat($grand_total) ?></span>
            </div>
        </div>

        <!-- SUPPLIER INFO -->
        <div class="supplier-row">
            <div class="info-col">
                <h4>Supplier Details</h4>
                <div class="cname"><?= htmlspecialchars($purchase['s_name']) ?></div>
                <?php if (!empty($purchase['s_phone'])): ?>
                    <p><strong>Phone:</strong> <?= htmlspecialchars($purchase['s_phone']) ?></p>
                <?php endif; ?>
                <?php if ($purchase['s_gst']): ?>
                    <p><span class="gst-text">GSTIN: <?= htmlspecialchars($purchase['s_gst']) ?></span></p>
                <?php endif; ?>
                <?php if (!empty($purchase['s_address'])): ?>
                    <p><strong>Address:</strong> <?= htmlspecialchars($purchase['s_address']) ?></p>
                <?php endif; ?>
            </div>
            <div class="info-col">
                <h4>Purchase Summary</h4>
                <p><strong>Total Items:</strong> <?= count($items) ?></p>
                <p><strong>Bill Date:</strong> <?= $bill_date ?></p>
                <p><strong>Bill No:</strong> <?= htmlspecialchars($purchase['bill_no'] ?: '—') ?></p>
                <?php if (!empty($purchase['vehicle_no'])): ?>
                    <p><strong>Vehicle No:</strong> <?= htmlspecialchars($purchase['vehicle_no']) ?></p>
                <?php endif; ?>
                <?php if (!empty($purchase['bilty_no'])): ?>
                    <p><strong>Bilty No:</strong> <?= htmlspecialchars($purchase['bilty_no']) ?></p>
                <?php endif; ?>
                <?php if (!empty($purchase['transport_name'])): ?>
                    <p><strong>Transport:</strong> <?= htmlspecialchars($purchase['transport_name']) ?></p>
                <?php endif; ?>
                <?php if (!empty($purchase['booking_location'])): ?>
                    <p><strong>Booking:</strong> <?= htmlspecialchars($purchase['booking_location']) ?></p>
                <?php endif; ?>
                <p><strong>Delivery:</strong> <?= htmlspecialchars($purchase['delivery_location']) ?></p>
                <p><strong>Payment Method:</strong> <?= htmlspecialchars($purchase['payment_method'] ?: 'Cash') ?></p>
            </div>
        </div>

        <table class="items-table">
            <thead>
                <tr>
                    <th class="sno">S.No</th>
                    <th>Item Name</th>
                    <th>Description</th>
                    <th class="text-center">Unit</th>
                    <th class="text-center">Qty</th>
                    <th class="text-right">Price (₹)</th>
                    <?php if ($gst_type === 'with'): ?>
                        <th class="text-center">GST %</th>
                        <th class="text-right">GST Amt (₹)</th>
                    <?php endif; ?>
                    <th class="text-right">Total (₹)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $i => $item): ?>
                <tr>
                    <td class="sno"><?= $i + 1 ?></td>
                    <td><span class="item-name-cell"><?= htmlspecialchars($item['name'] ?? '') ?></span></td>
                    <td><?= htmlspecialchars($item['description'] ?? '—') ?></td>
                    <td class="text-center"><?= htmlspecialchars($item['unit'] ?? '—') ?></td>
                    <td class="text-center"><?= (float)($item['qty'] ?? 0) ?></td>
                    <td class="text-right"><?= indFormat((float)($item['price'] ?? 0)) ?></td>
                    <?php if ($gst_type === 'with'): ?>
                        <td class="text-center"><?= (int)($item['gst_rate'] ?? 0) ?>%</td>
                        <td class="text-right"><?= indFormat($item['gst_amt'] ?? 0) ?></td>
                    <?php endif; ?>
                    <td class="text-right"><?= indFormat((float)($item['total'] ?? 0)) ?></td>
                </tr>
                <?php endforeach; ?>

                <tr class="total-row-table">
                    <td colspan="<?= ($gst_type === 'with' ? 8 : 6) ?>" style="text-align:right;"><strong>Total Taxable Amount</strong></td>
                    <td class="text-right" style="font-weight:800;">₹<?= indFormat($total_taxable) ?></td>
                </tr>
            </tbody>
        </table>

        <!-- OTHER CHARGES -->
        <?php if (!empty($other_charges)): ?>
        <div class="other-charges-section">
            <h5>Other Charges</h5>
            <?php foreach ($other_charges as $oc): ?>
            <div class="charge-row">
                <span><?= htmlspecialchars($oc['name'] ?? 'Charge') ?></span>
                <span style="font-weight:600;">₹<?= indFormat((float)($oc['amount'] ?? 0)) ?></span>
            </div>
            <?php endforeach; ?>
            <div class="charge-row" style="border-top:1px solid #ddd; padding-top:4px; margin-top:4px;">
                <span><strong>Other Charges Total</strong></span>
                <span style="font-weight:700;">₹<?= indFormat($other_charges_total) ?></span>
            </div>
        </div>
        <?php endif; ?>

        <!-- SUMMARY -->
        <div class="bottom-section">
            <div class="left-col">
                <p><strong>Supplier:</strong> <?= htmlspecialchars($purchase['s_name']) ?></p>
                <?php if ($purchase['s_gst']): ?>
                    <p><strong>GSTIN:</strong> <?= htmlspecialchars($purchase['s_gst']) ?></p>
                <?php endif; ?>
                <p><strong>Bill No:</strong> <?= htmlspecialchars($purchase['bill_no'] ?: '—') ?></p>
                <p><strong>Bill Date:</strong> <?= $bill_date ?></p>
            </div>
            <div class="right-col">
                <div class="summary-row">
                    <span class="s-label">Taxable Amount</span>
                    <span class="s-value">₹<?= indFormat($total_taxable) ?></span>
                </div>
                <?php if ($total_gst > 0): ?>
                <div class="summary-row">
                    <span class="s-label">Total GST</span>
                    <span class="s-value">₹<?= indFormat($total_gst) ?></span>
                </div>
                <?php endif; ?>
                <?php if ($transport_charge > 0): ?>
                <div class="summary-row">
                    <span class="s-label">Transport Charges</span>
                    <span class="s-value">₹<?= indFormat($transport_charge) ?></span>
                </div>
                <?php endif; ?>
                <?php if ($other_charges_total > 0): ?>
                <div class="summary-row">
                    <span class="s-label">Other Charges</span>
                    <span class="s-value">₹<?= indFormat($other_charges_total) ?></span>
                </div>
                <?php endif; ?>
                <div class="summary-row">
                    <span class="s-label"><strong>Grand Total (<?= strtoupper($gst_type) ?> GST)</strong></span>
                    <span class="s-value" style="font-size:12px; color:#e67e22;">₹<?= indFormat($grand_total) ?></span>
                </div>
                <div class="summary-row">
                    <span class="s-label">Total Amount Paid</span>
                    <span class="s-value" style="color:#27ae60;">₹<?= indFormat($purchase['amount_paid']) ?></span>
                </div>
                <div class="summary-row">
                    <span class="s-label"><strong>Balance Due</strong></span>
                    <span class="s-value" style="color:#c0392b;"><strong>₹<?= indFormat($grand_total - $purchase['amount_paid']) ?></strong></span>
                </div>
                <div class="summary-row words-row">
                    <span class="s-label">Total (in words)</span>
                    <span class="s-value"><?= $amountInWords ?></span>
                </div>
            </div>
        </div>

        <!-- FOOTER -->
        <div class="footer-section">
            <div class="terms-col">
                <h5>Notes</h5>
                <ol>
                    <li>Verify all items received against this purchase bill.</li>
                    <li>Report any discrepancy within 24 hours.</li>
                    <li>Inventory has been updated automatically.</li>
                </ol>
            </div>
            <?php if (!empty($payments)): ?>
            <div class="payments-col" style="margin-top: 15px;">
                <h5 style="margin-bottom: 5px;">Payment History</h5>
                <table style="width: 100%; border-collapse: collapse; font-size: 10px;">
                    <thead>
                        <tr style="background: #f8f9fa;">
                            <th style="padding: 4px; border: 1px solid #ddd; text-align: left;">Date</th>
                            <th style="padding: 4px; border: 1px solid #ddd; text-align: left;">Method</th>
                            <th style="padding: 4px; border: 1px solid #ddd; text-align: right;">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($payments as $p): ?>
                        <tr>
                            <td style="padding: 4px; border: 1px solid #ddd;"><?= date('d-M-Y', strtotime($p['payment_date'])) ?></td>
                            <td style="padding: 4px; border: 1px solid #ddd;"><?= htmlspecialchars($p['payment_method']) ?></td>
                            <td style="padding: 4px; border: 1px solid #ddd; text-align: right;">₹<?= indFormat($p['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <div class="signature-col">
                <div class="sig-box">
                    <div class="sig-cursive">Signature</div>
                    <div class="sig-company">Received By</div>
                    <div class="sig-label">Authorized Signatory</div>
                </div>
            </div>
        </div>

    </div>

    <div style="text-align:center; padding:8px; font-size:8px; color:#aaa; position:absolute; bottom:8px; width:100%;">
        This is a computer-generated purchase bill.
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.2/html2pdf.bundle.min.js"></script>
<script>
function downloadPDF() {
    const btn = document.getElementById('downloadPdfBtn');
    const originalHTML = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
    btn.disabled = true;

    const element = document.getElementById('purchasePage');
    const fileName = 'Purchase_Bill_#<?= $purchase['id'] ?>_<?= htmlspecialchars($purchase['s_name']) ?>.pdf';

    const opt = {
        margin: 5,
        filename: fileName.replace(/\s+/g, '_'),
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, letterRendering: true, scrollY: 0 },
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
