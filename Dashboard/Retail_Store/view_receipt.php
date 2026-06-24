<?php
session_start();
include '../../_conn.php';

if (!isset($_SESSION['user_name'])) {
    die("Unauthorized access.");
}

$trackingId = $_GET['tracking_id'] ?? '';
if (empty($trackingId)) {
    die("Invalid request.");
}

// Fetch Request Details
$stmt = $conn->prepare("SELECT * FROM retail_store_stock_request WHERE tracking_id = ? LIMIT 1");
$stmt->bind_param("s", $trackingId);
$stmt->execute();
$req = $stmt->get_result()->fetch_assoc();

if (!$req) {
    die("Receipt not found.");
}

// Fetch Factory Settings
$factory = ['name' => $req['request_to'], 'address' => '', 'phone' => '', 'gstin' => ''];
$fStmt = $conn->prepare("SELECT * FROM factory_general_settings WHERE factory_name = ? LIMIT 1");
$fStmt->bind_param("s", $req['request_to']);
$fStmt->execute();
$fRes = $fStmt->get_result();
if ($fRow = $fRes->fetch_assoc()) {
    $factory = [
        'name' => $fRow['factory_name'],
        'address' => $fRow['address'],
        'phone' => $fRow['number'],
        'gstin' => $fRow['tax_gstin']
    ];
}
$fStmt->close();

// Fetch Store Settings
$store = ['name' => $req['shop_name'], 'address' => $req['location'], 'phone' => '', 'email' => ''];
$sStmt = $conn->prepare("SELECT * FROM store_settings_general WHERE store_name = ? LIMIT 1");
$sStmt->bind_param("s", $req['shop_name']);
$sStmt->execute();
$sRes = $sStmt->get_result();
if ($sRow = $sRes->fetch_assoc()) {
    $store = [
        'name' => $sRow['store_name'],
        'address' => $sRow['store_address'],
        'phone' => $sRow['store_phone'],
        'email' => $sRow['store_email']
    ];
}
$sStmt->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receiving Receipt - <?php echo $req['tracking_id']; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap');
        body { background-color: #f8f9fa; font-family: 'Inter', sans-serif; color: #333; font-size: 14px; }
        .receipt-container { max-width: 850px; margin: 40px auto; background: white; padding: 50px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); }
        .header-section { border-bottom: 2px solid #f1f1f1; padding-bottom: 30px; margin-bottom: 30px; }
        .logo-box { max-width: 120px; margin-bottom: 15px; }
        .receipt-label { font-size: 11px; text-transform: uppercase; color: #6c757d; font-weight: 700; letter-spacing: 1px; margin-bottom: 4px; }
        .receipt-value { font-size: 15px; font-weight: 600; color: #212529; }
        .status-received { color: #198754; font-weight: 700; text-transform: uppercase; border: 2px solid #198754; padding: 6px 16px; border-radius: 8px; display: inline-block; font-size: 14px; }
        .table thead { background-color: #1a6fb5; color: white; border-bottom: 2px solid #dee2e6; }
        .table th { border: none; font-size: 11px; text-transform: uppercase; padding: 15px; }
        .table td { vertical-align: middle; padding: 15px; border-bottom: 1px solid #eee; }
        .btn-print { border-radius: 8px; padding: 10px 25px; transition: all 0.3s; font-weight: 500; }
        @media print {
            .btn-print, .no-print { display: none !important; }
            body { background: white; padding: 0; }
            .receipt-container { box-shadow: none; margin: 0; padding: 20px; width: 100%; max-width: 100%; }
            .table thead { background-color: #1a6fb5 !important; -webkit-print-color-adjust: exact; }
        }
    </style>
</head>
<body>

    <div class="container no-print mt-4 text-center">
        <button onclick="window.print()" class="btn btn-primary btn-print shadow-sm">
            <i class="fas fa-print me-2"></i> Print Receipt
        </button>
        <button onclick="window.close()" class="btn btn-outline-secondary btn-print ms-2">
            <i class="fas fa-times me-2"></i> Close
        </button>
    </div>

    <div class="receipt-container">
        <!-- Brand Header -->
        <div class="header-section">
            <div class="row align-items-start">
                <div class="col-md-7">
                    <?php if (file_exists('../../public/unnati_logo.png')): ?>
                        <div class="logo-box">
                            <img src="../../public/unnati_logo.png" alt="Company Logo" class="img-fluid">
                        </div>
                    <?php endif; ?>
                    <h2 class="fw-bold text-primary mb-0"><?php echo htmlspecialchars($factory['name']); ?></h2>
                    <p class="text-muted small mb-0">
                        <?php echo htmlspecialchars($factory['address']); ?><br>
                        Phone: <?php echo htmlspecialchars($factory['phone']); ?> 
                        <?php if($factory['gstin']): ?> | GSTIN: <?php echo htmlspecialchars($factory['gstin']); ?><?php endif; ?>
                    </p>
                </div>
                <div class="col-md-5 text-md-end">
                    <h2 class="fw-bold mb-0">SUPPLY RECEIPT</h2>
                    <p class="text-muted small mb-3">Delivery Acknowledgement</p>
                    <div class="status-received"><i class="fas fa-check-circle me-1"></i> <?php echo strtoupper($req['status']); ?></div>
                </div>
            </div>
        </div>

        <!-- Info Grid -->
        <div class="row g-4 mb-5">
            <div class="col-md-6">
                <div class="receipt-label">Shipped To</div>
                <div class="receipt-value"><?php echo htmlspecialchars($store['name']); ?></div>
                <div class="text-muted small mt-1">
                    <i class="fas fa-map-marker-alt me-1"></i> <?php echo htmlspecialchars($store['address']); ?><br>
                    <?php if($store['phone']): ?><i class="fas fa-phone me-1"></i> <?php echo htmlspecialchars($store['phone']); ?><?php endif; ?>
                </div>
            </div>
            <div class="col-md-6 text-md-end">
                <div class="receipt-label">Voucher Info</div>
                <div class="receipt-value">Tracking ID: <?php echo htmlspecialchars($req['tracking_id']); ?></div>
                <div class="text-muted small">
                    Request ID: <?php echo htmlspecialchars($req['request_id']); ?><br>
                    Delivery ID: <span class="text-primary fw-bold"><?php echo htmlspecialchars($req['delivery_id'] ?: 'Pending'); ?></span>
                </div>
            </div>
        </div>

        <!-- Line Item Table -->
        <div class="table-responsive mb-5 border rounded-3 overflow-hidden">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Item Description</th>
                        <th>Category</th>
                        <th class="text-center">Units per Pack</th>
                        <th class="text-center">Quantity</th>
                        <th class="text-center">Total Units</th>
                        <th class="text-center">Cost per Unit</th>
                        <th class="text-center">Total Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    // Fetch extended product details for the receipt
                    $reqItemRaw = $req['item_name'];
                    // Clean name (e.g. "Bisleri (Pack)" -> "Bisleri") to match master product list
                    $cleanName = trim(preg_replace('/\s\([^)]+\)$/', '', $reqItemRaw));
                    $searchTerm = "%" . $cleanName . "%";
                    $provider = $req['request_to'];

                    // Search for product details with fallback to cleaned name
                    $prodStmt = $conn->prepare("SELECT selling_price, units_per_peti, default_unit FROM factory_product WHERE (productName = ? OR productName = ? OR productName LIKE ?) AND (created_for = ? OR created_by = ?) LIMIT 1");
                    $prodStmt->bind_param("sssss", $reqItemRaw, $cleanName, $searchTerm, $provider, $provider);
                    $prodStmt->execute();
                    $prodData = $prodStmt->get_result()->fetch_assoc();
                    $prodStmt->close();

                    $costPerUnit = (float)($prodData['selling_price'] ?? 0);
                    $unitsPerPack = (int)($prodData['units_per_peti'] ?? 1);
                    $unitType = $prodData['default_unit'] ?? 'PCS';
                    
                    $qtyPacks = (float)$req['quantity'];
                    $totalUnits = $qtyPacks * $unitsPerPack;
                    $totalAmount = $totalUnits * $costPerUnit;
                    ?>
                    <tr>
                        <td class="fw-bold text-dark">
                            <?php echo htmlspecialchars($req['item_name']); ?>
                        </td>
                        <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($req['category']); ?></span></td>
                        <td class="text-center"><?php echo $unitsPerPack; ?> <?php echo $unitType; ?>/Pack</td>
                        <td class="text-center"><?php echo $qtyPacks; ?> Packs</td>
                        <td class="text-center fw-bold"><?php echo number_format($totalUnits, 0); ?> <?php echo $unitType; ?></td>
                        <td class="text-center">₹<?php echo number_format($costPerUnit, 2); ?></td>
                        <td class="text-center fw-bold text-primary">₹<?php echo number_format($totalAmount, 2); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Receipt Logistics -->
        <div class="row border-top pt-4 g-4">
            <div class="col-md-4">
                <div class="receipt-label">Dispatched On</div>
                <div class="receipt-value"><?php echo !empty($req['delivery_date']) ? date('d M Y', strtotime($req['delivery_date'])) : '-'; ?></div>
            </div>
            <div class="col-md-4 text-center">
                <div class="receipt-label">Received On</div>
                <div class="receipt-value"><?php echo !empty($req['received_date']) ? date('d M Y', strtotime($req['received_date'])) : date('d M Y'); ?></div>
            </div>
            <div class="col-md-4 text-md-end">
                <div class="receipt-label">Acknowledged By</div>
                <div class="receipt-value"><?php echo htmlspecialchars($req['received_by'] ?: $_SESSION['user_name']); ?></div>
            </div>
        </div>

        <div class="mt-5 pt-4 text-center border-top">
            <p class="text-muted small mb-0" style="font-style: italic;">
                <i class="fas fa-info-circle me-1"></i>
                This document serves as an electronic acknowledgement of receipt. Shop inventory has been automatically updated.
            </p>
        </div>
    </div>

</body>
</html>
