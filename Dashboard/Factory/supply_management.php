<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

// --- SMART IDENTITY RESOLVER ---
$factory_identity = $user_name;
$identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$identity_stmt->bind_param("s", $user_name);
$identity_stmt->execute();
$identity_res = $identity_stmt->get_result();
if ($iRow = $identity_res->fetch_assoc()) {
    $factory_identity = $iRow['factory_name'];
} else {
    // Fallback: If current user_name doesn't match any created_by, maybe they are a sub-account.
    // Try to find if user 'Bhuvnesh's Factory' exists and get its name.
    $fallback_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by LIKE '%Factory%' LIMIT 1");
    $fallback_stmt->execute();
    if ($fRow = $fallback_stmt->get_result()->fetch_assoc()) {
        $factory_identity = $fRow['factory_name'];
    }
    $fallback_stmt->close();
}
$identity_stmt->close();
// -----------------------------

// --- AUTOMATED CUSTOMER SYNC (TRACKER) ---
// Sync 'shop_name' from retail_store_stock_request to factory_customers automatically
$sync_stmt = $conn->prepare("
    INSERT INTO factory_customers (customer_name, contact_person, type, created_for)
    SELECT DISTINCT shop_name, requested_by, 'Store', ?
    FROM retail_store_stock_request
    WHERE (request_to = ? OR request_to = ?)
    AND shop_name NOT IN (SELECT customer_name FROM factory_customers WHERE created_for = ?)
");
$sync_stmt->bind_param("ssss", $user_name, $user_name, $factory_identity, $user_name);
$sync_stmt->execute();
$sync_stmt->close();
// ------------------------------------------

// Count stats
$stmt = $conn->prepare("SELECT COUNT(*) as count FROM retail_store_stock_request WHERE status='Ordered' AND (request_to = ? OR request_to = ?)");
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$pending = $stmt->get_result()->fetch_assoc()['count'];
$stmt->close();

$stmt = $conn->prepare("SELECT COUNT(*) as count FROM retail_store_stock_request WHERE status='In Transit' AND (request_to = ? OR request_to = ?)");
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$in_transit = $stmt->get_result()->fetch_assoc()['count'];
$stmt->close();

$stmt = $conn->prepare("SELECT COUNT(*) as count FROM retail_store_stock_request WHERE status='Received' AND (request_to = ? OR request_to = ?) AND received_date <= CURDATE() AND received_date >= CURDATE() - INTERVAL 30 DAY");
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$delivered = $stmt->get_result()->fetch_assoc()['count'];
$stmt->close();

// Fetch available raw materials for dropdown selection
$rawMaterialsQuery = $conn->prepare("SELECT id, material, cost FROM factory_raw_material WHERE created_for = ? OR created_for = ? ORDER BY material");
$rawMaterialsQuery->bind_param("ss", $user_name, $factory_identity);
$rawMaterialsQuery->execute();
$rawMaterialsResult = $rawMaterialsQuery->get_result();
$rawMaterialsList = [];
while ($rmRow = $rawMaterialsResult->fetch_assoc()) {
    $rawMaterialsList[] = [
        'id' => $rmRow['id'],
        'material' => $rmRow['material'],
        'cost' => (float)$rmRow['cost']
    ];
}
$rawMaterialsQuery->close();
?>

<?php
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {
    if ($_POST['whatAction'] === 'updateStatus') {
        $trackingId = $_POST['tracking_id'];
        $status     = $_POST['status']; 
        $deliveryDate = $_POST['delivery_date'] ?? null;
        $startProduction = isset($_POST['start_production']) && $_POST['start_production'] === '1';

        try {
            // --- SMART IDENTITY RESOLVER --- (Already resolved globally at top)
            // -----------------------------

            // 0. Fetch the full request details for validation
            $stmt = $conn->prepare("SELECT * FROM retail_store_stock_request WHERE tracking_id = ? LIMIT 1");
            $stmt->bind_param("s", $trackingId);
            $stmt->execute();
            $reqRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$reqRow) throw new Exception("Request not found.");

            $reqQty = (float) $reqRow["quantity"];
            $reqItemRaw = $reqRow["item_name"];
            $itemName = trim(preg_replace('/\s\([^)]+\)$/', '', $reqItemRaw));

            // A. Check total available stock across all possible owners (User or Factory)
            $stockQuery = $conn->prepare("SELECT SUM(quantity) as total FROM factory_stock WHERE item_name = ? AND (created_for = ? OR created_for = ?) AND quantity > 0");
            $stockQuery->bind_param("sss", $itemName, $user_name, $factory_identity);
            $stockQuery->execute();
            $stockData = $stockQuery->get_result()->fetch_assoc();
            $availQty = (float) ($stockData['total'] ?? 0);
            $stockQuery->close();

            // B. Check if item is producible
            $prodQuery = $conn->prepare("SELECT id, units_per_peti, default_unit, raw_materials FROM factory_product WHERE productName = ? LIMIT 1");
            $prodQuery->bind_param("s", $itemName);
            $prodQuery->execute();
            $productMeta = $prodQuery->get_result()->fetch_assoc();
            $isProducible = ($productMeta) ? true : false;
            $prodQuery->close();

            $hasRecipe = false;
            if ($isProducible && !empty($productMeta['raw_materials'])) {
                $recipeArr = json_decode($productMeta['raw_materials'], true);
                if (is_array($recipeArr) && count($recipeArr) > 0) {
                    $hasRecipe = true;
                }
            }
            $prodStatus = $hasRecipe ? 'Pending' : 'Configure Raw Material';

            // C. Trigger production if status is Processing (and stock is short) OR if status is Dispatched and stock is short
            if (($status === 'Processing' || $status === 'Dispatched') && $availQty < $reqQty) {
                if ($startProduction) {
                    if ($isProducible) {
                        // CHECK FOR DUPLICATE: Skip if production already exists for this request
                        $dupCheck = $conn->prepare("SELECT id, status FROM factory_production WHERE TRIM(product) = TRIM(?) AND (created_for = ? OR created_for = ?) AND status NOT IN ('Completed') ORDER BY id DESC LIMIT 1");
                        $dupCheck->bind_param("sss", $itemName, $user_name, $factory_identity);
                        $dupCheck->execute();
                        $existingProd = $dupCheck->get_result()->fetch_assoc();
                        $dupCheck->close();

                        if ($existingProd) {
                            // Production already exists — update the request status but don't create another production run
                            $stmt = $conn->prepare("UPDATE retail_store_stock_request SET status = 'Processing' WHERE tracking_id = ?");
                            $stmt->bind_param("s", $trackingId);
                            $stmt->execute();
                            $stmt->close();

                            $existingId = $existingProd['id'];
                            $existingStatus = $existingProd['status'];
                            $infoMsg = "Production already exists for '{$itemName}' (Work Order: **{$existingId}**, Status: **{$existingStatus}**). No duplicate created. Request status updated to Processing.";
                            @header("Location: factory_dashboard.php?page=supply_management&info=" . urlencode($infoMsg));
                            exit;
                        }

                        // 2. GENERATE NEW PRODUCTION ID (PRD-XXX)
                        $result = $conn->query("SELECT id FROM factory_production ORDER BY CAST(SUBSTRING(id, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
                        $newNum = ($result && $row = $result->fetch_assoc()) ? (int) substr($row['id'], 4) + 1 : 1;
                        $newProductionId = 'PRD-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

                        // 3. AUTO-INSERT INTO PRODUCTION SCHEDULE (Only Missing Quantity)
                        $missingQty = $reqQty - $availQty; // Smarter calculation
                        $today = date('Y-m-d');
                        $pack_unit = $productMeta['default_unit'] ?: 'Peti';
                        $units_per_pack = intval($productMeta['units_per_peti'] ?: 1);

                        $insertProd = $conn->prepare("INSERT INTO factory_production (id, product, quantity, unit, pack_unit, units_per_pack, start_date, end_date, status, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $insertProd->bind_param("ssississss", $newProductionId, $itemName, $missingQty, $pack_unit, $pack_unit, $units_per_pack, $today, $today, $prodStatus, $factory_identity);
                        $insertProd->execute();
                        $insertProd->close();

                        // 4. Update the Retail Request Status to Processing
                        $stmt = $conn->prepare("UPDATE retail_store_stock_request SET status = 'Processing' WHERE tracking_id = ?");
                        $stmt->bind_param("s", $trackingId);
                        $stmt->execute();
                        $stmt->close();

                        if ($hasRecipe) {
                            $infoMsg = "Stock available ({$availQty}). Missing **{$missingQty} units** sent to Production (Work Order: **{$newProductionId}**).";
                        } else {
                            $infoMsg = "Stock available ({$availQty}). Missing **{$missingQty} units** sent to Production as **Configure Raw Material** (Work Order: **{$newProductionId}**). Please configure raw materials to start production.";
                        }
                        @header("Location: factory_dashboard.php?page=supply_management&info=" . urlencode($infoMsg));
                        exit;
                    } else {
                        // Strict block for non-producible items (like raw materials bought from vendors)
                        @header("Location: factory_dashboard.php?page=supply_management&error=" . urlencode("Insufficient stock. Only {$availQty} units of '{$itemName}' available, and it cannot be produced internally."));
                        exit;
                    }
                } else {
                    // Production not explicitly authorized
                    if ($status === 'Dispatched') {
                        // Dispatch strictly requires stock or production start
                        @header("Location: factory_dashboard.php?page=supply_management&error=" . urlencode("Cannot dispatch. Stock of '{$itemName}' is insufficient ({$availQty}/{$reqQty}) and production was not authorized."));
                        exit;
                    }
                    // For Processing, we just let it fall through to the status update code below.
                }
            }

            // 2. Proceed with database updates
            $conn->begin_transaction();
            
            if ($status === 'Dispatched' || $status === 'In Transit') {
                // Generate a new delivery ID if it doesn't exist
                $resId = $conn->query("SELECT delivery_id FROM retail_store_stock_request WHERE tracking_id = '$trackingId' LIMIT 1");
                $currRow = $resId->fetch_assoc();
                
                if (empty($currRow['delivery_id']) || $currRow['delivery_id'] === '-' || $currRow['delivery_id'] === 'null') {
                    $result = $conn->query("SELECT delivery_id FROM retail_store_stock_request WHERE delivery_id IS NOT NULL AND delivery_id != '-' AND delivery_id != 'null' ORDER BY CAST(SUBSTRING(delivery_id, 6) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
                    
                    if ($result && $row = $result->fetch_assoc()) {
                        $lastId = $row['delivery_id'];
                        $num = (int) substr($lastId, 5); 
                        $newNum = $num + 1;
                    } else {
                        $newNum = 1;
                    }
                    $newDeliveryId = 'DELS-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);
                } else {
                    $newDeliveryId = $currRow['delivery_id'];
                }

                $stmt = $conn->prepare("UPDATE retail_store_stock_request SET delivery_id = ?, delivery_date = ?, status = ? WHERE tracking_id = ?");
                $stmt->bind_param("ssss", $newDeliveryId, $deliveryDate, $status, $trackingId);
            } else {
                $stmt = $conn->prepare("UPDATE retail_store_stock_request SET status = ? WHERE tracking_id = ?");
                $stmt->bind_param("ss", $status, $trackingId);
            }
            $stmt->execute();
            $stmt->close();

            // 3. Finalize Stock Deduction for Dispatch (FIFO Iterative Deduction)
            if ($status === 'Dispatched') {
                $remainingToDeduct = $reqQty;

                // Select all batches with quantity > 0 across both identities (FIFO)
                $stockFetch = $conn->prepare("SELECT stock_id, quantity FROM factory_stock WHERE item_name = ? AND (created_for = ? OR created_for = ?) AND quantity > 0 ORDER BY record_date ASC, stock_id ASC");
                $stockFetch->bind_param("sss", $itemName, $user_name, $factory_identity);
                $stockFetch->execute();
                $stockResult = $stockFetch->get_result();

                while ($stockRow = $stockResult->fetch_assoc()) {
                    if ($remainingToDeduct <= 0) break;

                    $currentId = $stockRow['stock_id'];
                    $currentQty = (float) $stockRow['quantity'];
                    
                    if ($currentQty <= $remainingToDeduct) {
                        // Fully deplete this batch
                        $deductAmount = $currentQty;
                        $newQty = 0;
                        $newStatus = 'Out of Stock';
                    } else {
                        // Partially deplete this batch
                        $deductAmount = $remainingToDeduct;
                        $newQty = $currentQty - $deductAmount;
                        $newStatus = ($newQty < 10) ? 'Low Stock' : 'In Stock';
                    }

                    $updateStockStmt = $conn->prepare("UPDATE factory_stock SET quantity = ?, status = ? WHERE stock_id = ?");
                    $updateStockStmt->bind_param("dsi", $newQty, $newStatus, $currentId);
                    $updateStockStmt->execute();
                    $updateStockStmt->close();

                    $remainingToDeduct -= $deductAmount;
                }
                $stockFetch->close();
            }

            $conn->commit();
            if ($status === 'Dispatched') {
                $msg = "Workflow updated successfully. Stock deducted across " . ($reqQty - $remainingToDeduct) . " units.";
            } else {
                $msg = "Workflow updated successfully to status: " . htmlspecialchars($status);
            }
            @header("Location: factory_dashboard.php?page=supply_management&success=" . urlencode($msg));
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            error_log("Status update error: " . $e->getMessage());
            @header("Location: factory_dashboard.php?page=supply_management&error=" . urlencode("Database Error: " . $e->getMessage()));
            exit;
        }
    }
}

?>

<style>
    .tab-nav {
        background-color: #f8f9fa;
        padding: 10px 20px;
        border-radius: 8px;
        margin-bottom: 20px;
        display: flex;
        justify-content: space-between;
    }

    .tab-nav a {
        text-decoration: none;
        padding: 10px 15px;
        color: #000;
        font-weight: 500;
    }

    .tab-nav a.active {
        border-bottom: 3px solid #0d6efd;
        color: #0d6efd;
    }

    .table-heading {
        font-size: 1.5rem;
        font-weight: 600;
        margin-bottom: 15px;
    }

    .table-actions i {
        margin: 0 6px;
        cursor: pointer;
    }

    .badge {
        font-size: 0.8rem;
    }
</style>

<!-- Top Section -->
<div class="mb-4">
    <?php if (isset($_GET['success'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="fas fa-check-circle me-2"></i> <?= htmlspecialchars($_GET['success']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-triangle me-2"></i> <?= htmlspecialchars($_GET['error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['info'])): ?>
        <div class="alert alert-info alert-dismissible fade show" role="alert">
            <i class="fas fa-info-circle me-2"></i> <?= htmlspecialchars($_GET['info']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="d-flex justify-content-between align-items-center">
        <div>
            <h2 class="fw-bold">Factory Supply Management</h2>
            <p class="text-muted mb-0">Track and manage raw materials and supplies for production</p>
        </div>
    </div>
</div>

<div class="row mb-4">

    <!-- Search and Filters -->
    <div class="d-flex flex-column flex-md-row gap-3 align-items-md-center mb-4">
        <div class="flex-grow-1">
            <input type="hidden" name="page" value="billing">
            <div class="input-group">
                <span class="input-group-text bg-light border-end-0" id="searchInput"><i
                        class="fas fa-search"></i></span>
                <input type="text" class="form-control border-start-0 table-search" data-table="ordersTable"
                    placeholder="Search..." />
            </div>
        </div>
        <div class="d-flex gap-2">
            <div>
                <button class="btn btn-outline-primary gst-filter me-2" data-type="Ordered"
                    data-table="ordersTable">Ordered</button>
            </div>
            <div>
                <button class="btn btn-outline-primary gst-filter me-2" data-type="In Transit"
                    data-table="ordersTable">In Transit</button>
            </div>
            <div>
                <button class="btn btn-outline-primary gst-filter me-2" data-type="Received"
                    data-table="ordersTable">Received</button>
            </div>
            <div>
                <button class="btn btn-outline-danger reset-filters me-2" data-table="ordersTable">Remove
                    Filters</button>
            </div>
        </div>
    </div>
    <script>


        document.addEventListener("DOMContentLoaded", () => {

            // 🔍 Live Search Function
            document.querySelectorAll(".table-search").forEach(input => {
                input.addEventListener("input", () => {
                    const tableId = input.dataset.table;
                    const value = input.value.toLowerCase();
                    const rows = document.querySelectorAll(`#${tableId} tbody tr`);
                    rows.forEach(row => {
                        const text = row.textContent.toLowerCase();
                        row.style.display = text.includes(value) ? "" : "none";
                    });
                });
            });

            // 🧾 GST Filter Buttons
            document.querySelectorAll(".gst-filter").forEach(button => {
                button.addEventListener("click", () => {
                    const type = button.dataset.type.toLowerCase();
                    const tableId = button.dataset.table;
                    const rows = document.querySelectorAll(`#${tableId} tbody tr`);
                    rows.forEach(row => {
                        const docType = row.children[13]?.innerText.trim().toLowerCase();
                        row.style.display = docType === type ? "" : "none";
                    });
                });
            });

            // ❌ Remove Filters Button
            document.querySelectorAll(".reset-filters").forEach(button => {
                button.addEventListener("click", () => {
                    const tableId = button.dataset.table;
                    const rows = document.querySelectorAll(`#${tableId} tbody tr`);
                    rows.forEach(row => {
                        row.style.display = "";
                    });

                    // Also clear search inputs for that table
                    document.querySelectorAll(`.table-search[data-table='${tableId}']`).forEach(input => {
                        input.value = "";
                    });
                });
            });

            // ✅ Filter Helper Function
            function filterTable(tableId, conditionFn) {
                const rows = document.querySelectorAll(`#${tableId} tbody tr`);
                rows.forEach(row => {
                    row.style.display = conditionFn(row) ? "" : "none";
                });
            }
        });
    </script>
</div>

<div class="row mb-5 g-3">
    <div class="col-md-4">
        <div class="card text-center p-3">
            <div class="fs-1 mb-2"><i class="fa-regular fa-hourglass-half"></i></div>
            <h5 class="mb-0">Pending Orders</h5>
            <h3 class="fw-bold"><?= $pending ?></h3>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center p-3">
            <div class="fs-1 mb-2"><i class="fa-solid fa-truck-arrow-right"></i></div>
            <h5 class="mb-0">In Transit</h5>
            <h3 class="fw-bold"><?= $in_transit ?></h3>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center p-3">
            <div class="fs-1 mb-2"><i class="fa-solid fa-check"></i></div>
            <h5 class="mb-0">Delivered This Month</h5>
            <h3 class="fw-bold"><?= $delivered ?></h3>
        </div>
    </div>
</div>


<!-- Recent Supply Orders -->
<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="fw-bold">Recent Supply Orders</h4>
    <div>
        <button class="btn btn-outline-primary btn-sm" id="refreshBtn">
            <i class="fas fa-sync-alt"></i> Refresh
        </button>
    </div>
    <script>
        // Refresh Button (Reload page)
        document.getElementById('refreshBtn').addEventListener('click', function () {
            location.reload();
        });
    </script>
</div>

<div class="table-responsive mb-5">
    <table class="table table-bordered table-hover" id="ordersTable">
        <thead>
            <tr>
                <th>Request ID</th>
                <th>Tracking ID</th>
                <th>Delivery ID</th>
                <th>Date</th>
                <th>Shop Name</th>
                <th>Item Name</th>
                <th>Category</th>
                <th>Quantity</th>
                <th>Location</th>
                <th>Requested By</th>
                <th>Received By</th>
                <th>Delivery Date</th>
                <th>Received Date</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php

            $modalsHtml = '';
            $stmt = $conn->prepare("SELECT * FROM retail_store_stock_request WHERE (request_to = ? OR request_to = ?) ORDER BY request_id DESC");
            $stmt->bind_param("ss", $user_name, $factory_identity);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $status = htmlspecialchars($row['status']);
                    $id = htmlspecialchars($row['tracking_id']);

                    $reqItemRaw = $row["item_name"];
                    $itemNameClean = trim(preg_replace('/\s\([^)]+\)$/', '', $reqItemRaw));

                    // Check if item is producible
                    $prodQuery = $conn->prepare("SELECT id, units_per_peti, default_unit FROM factory_product WHERE productName = ? LIMIT 1");
                    $prodQuery->bind_param("s", $itemNameClean);
                    $prodQuery->execute();
                    $productMeta = $prodQuery->get_result()->fetch_assoc();
                    $isProducible = ($productMeta) ? true : false;
                    $prodQuery->close();

                    // Check total available stock
                    $stockQuery = $conn->prepare("SELECT SUM(quantity) as total FROM factory_stock WHERE item_name = ? AND (created_for = ? OR created_for = ?) AND quantity > 0");
                    $stockQuery->bind_param("sss", $itemNameClean, $user_name, $factory_identity);
                    $stockQuery->execute();
                    $stockData = $stockQuery->get_result()->fetch_assoc();
                    $availQty = (float) ($stockData['total'] ?? 0);
                    $stockQuery->close();

                    $reqQty = (float) $row["quantity"];

                    echo "<tr>";
                    echo "<td>" . htmlspecialchars($row['request_id']) . "</td>";
                    echo "<td>" . $id . "</td>";
                    echo "<td>" . htmlspecialchars($row['delivery_id'] ?? '-') . "</td>";
                    echo "<td>" . date('d-M-Y', strtotime($row['date'])) . "</td>";
                    echo "<td>" . htmlspecialchars($row['shop_name']) . "</td>";
                    echo "<td>" . htmlspecialchars($row['item_name']) . "</td>";
                    echo "<td>" . htmlspecialchars($row['category']) . "</td>";
                    echo "<td>" . htmlspecialchars($row['quantity']) . "</td>";
                    echo "<td>" . htmlspecialchars($row['location']) . "</td>";
                    echo "<td>" . htmlspecialchars($row['requested_by']) . "</td>";
                    echo "<td>" . htmlspecialchars($row['received_by'] ?? '-') . "</td>";
                    echo "<td>" . (!empty($row['delivery_date']) ? date('d-M-Y', strtotime($row['delivery_date'])) : '-') . "</td>";
                    echo "<td>" . (!empty($row['received_date']) ? date('d-M-Y', strtotime($row['received_date'])) : '-') . "</td>";
                    
                    // Status Badge Logic
                    $status = $row['status'];
                    $badgeClass = 'bg-secondary';
                    $icon = 'fa-info-circle';
                    if ($status === 'Ordered') { $badgeClass = 'bg-warning text-dark'; $icon = 'fa-clock'; }
                    elseif ($status === 'Processing') { $badgeClass = 'bg-info text-dark'; $icon = 'fa-cog fa-spin'; }
                    elseif ($status === 'In Transit' || $status === 'Dispatched') { $badgeClass = 'bg-primary'; $icon = 'fa-truck'; }
                    elseif ($status === 'Received' || $status === 'Delivered') { $badgeClass = 'bg-success'; $icon = 'fa-check-double'; }
                    elseif ($status === 'Cancelled') { $badgeClass = 'bg-danger'; $icon = 'fa-times-circle'; }

                    echo "<td><span class='badge {$badgeClass} rounded-pill px-3 py-2'><i class='fas {$icon} me-1'></i> " . htmlspecialchars($status) . "</span></td>";

                    echo "<td>";
                    echo '<div class="d-flex gap-2">';
                    if ($status === 'Ordered' || $status === 'Processing') {
                        echo '<button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#statusModal' . $id . '">
                        <i class="fa-regular fa-pen-to-square"></i>
                    </button>';
                    } else {
                        echo '<button class="btn btn-outline-secondary btn-sm" disabled>
                        <i class="fa-regular fa-pen-to-square"></i>
                    </button>';
                    }

                    // Add View Receipt Button for Dispatched/Delivered orders
                    if ($status !== 'Ordered' && $status !== 'Cancelled') {
                        echo '<a href="../Retail_Store/view_receipt.php?tracking_id=' . $id . '" target="_blank" class="btn btn-outline-info btn-sm">
                            <i class="fa-solid fa-file-invoice"></i>
                        </a>';
                    }
                    echo "</div>";
                    echo "</td>";
                    echo "</tr>";

                    // Modal for updating status
                    if ($status === 'Ordered' || $status === 'Processing') {
                        ob_start();
                        ?>
                         <div class="modal fade" id="statusModal<?= $id ?>" tabindex="-1"
                             aria-labelledby="statusModalLabel<?= $id ?>" aria-hidden="true">
                             <div class="modal-dialog">
                                 <form method="POST" action="factory_dashboard.php?page=supply_management" onsubmit="return handleStatusSubmit(this, <?= htmlspecialchars(json_encode($id), ENT_QUOTES, 'UTF-8') ?>, '<?= $isProducible ? '1' : '0' ?>', <?= htmlspecialchars(json_encode($itemNameClean), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($row['category']), ENT_QUOTES, 'UTF-8') ?>, <?= floatval($availQty) ?>, <?= floatval($reqQty) ?>)">
                                     <div class="modal-content">
                                        <div class="modal-header">
                                            <h5 class="modal-title" id="statusModalLabel<?= $id ?>">Update Request Status</h5>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal"
                                                aria-label="Close"></button>
                                        </div>
                                        <div class="modal-body">
                                            <input type="hidden" name="tracking_id" value="<?= $id ?>">
                                            
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">Select Status</label>
                                                <select name="status" class="form-select status-select" data-tid="<?= $id ?>" required onchange="toggleDeliveryDate(this)">
                                                    <option value="Ordered" <?= $status=='Ordered'?'selected':'' ?>>Ordered (Pending)</option>
                                                    <option value="Processing" <?= $status=='Processing'?'selected':'' ?>>Processing (Preparing...)</option>
                                                    <option value="Dispatched">Dispatched (Leaves Factory)</option>
                                                    <option value="Cancelled">Cancelled</option>
                                                </select>
                                            </div>

                                            <div class="mb-3 form-check">
                                                <input class="form-check-input" type="checkbox" name="start_production" id="startProductionCheck<?= $id ?>" value="1" checked>
                                                <label class="form-check-label text-primary fw-bold" for="startProductionCheck<?= $id ?>">
                                                    <i class="fas fa-industry me-1"></i> Start production if stock is insufficient
                                                </label>
                                            </div>

                                            <div class="mb-3 delivery-date-box" id="dateBox<?= $id ?>" style="display: none;">
                                                <label class="form-label fw-bold">Delivery Date</label>
                                                <input type="date" name="delivery_date" class="form-control" value="<?= date('Y-m-d') ?>">
                                                <small class="text-muted">Stock will be deducted upon dispatch.</small>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="submit" class="btn btn-primary" name="whatAction" value="updateStatus">Update Workflow</button>
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>
                        <?php
                        $modalsHtml .= ob_get_clean();
                    }
                }
            } else {
                echo "<tr><td colspan='15' class='text-center'>No stock requests found</td></tr>";
            }
            $stmt->close();
            ?>
        </tbody>
    </table>
</div>
<?php echo $modalsHtml; ?>

<script>
function toggleDeliveryDate(select) {
    const tid = select.dataset.tid;
    const dateBox = document.getElementById('dateBox' + tid);
    if (select.value === 'Dispatched') {
        dateBox.style.display = 'block';
        dateBox.querySelector('input').setAttribute('required', 'required');
    } else {
        dateBox.style.display = 'none';
        dateBox.querySelector('input').removeAttribute('required');
    }
}

let pendingWorkflowForm = null;

function handleStatusSubmit(form, trackingId, isProducible, itemName, category, availQty, reqQty) {
    try {
        const status = form.querySelector('.status-select').value;
        const startProdCheck = form.querySelector('input[name="start_production"]');
        const startProduction = startProdCheck ? startProdCheck.checked : false;

        console.log("handleStatusSubmit check:", { status, startProduction, availQty, reqQty, isProducible });

        if ((status === 'Processing' || status === 'Dispatched') && availQty < reqQty && startProduction && isProducible === '0') {
            pendingWorkflowForm = form;

            const configTrack = document.getElementById('config_tracking_id');
            const configName = document.getElementById('config_product_name');
            const displayName = document.getElementById('display_config_item_name');
            const configCat = document.getElementById('config_category');

            if (!configTrack || !configName || !displayName || !configCat) {
                throw new Error("One or more configuration modal fields are missing from the page.");
            }

            configTrack.value = trackingId;
            configName.value = itemName;
            displayName.textContent = itemName;
            configCat.value = category;

            if (typeof bootstrap === 'undefined') {
                throw new Error("Bootstrap library is not loaded. Cannot open configuration modal.");
            }

            // Hide current status modal
            const statusModalEl = document.getElementById('statusModal' + trackingId);
            if (!statusModalEl) {
                throw new Error("Status modal element statusModal" + trackingId + " not found.");
            }
            const statusModal = bootstrap.Modal.getOrCreateInstance(statusModalEl);
            statusModal.hide();

            // Show configuration modal
            const configModalEl = document.getElementById('configureProductModal');
            if (!configModalEl) {
                throw new Error("Configuration modal element configureProductModal not found.");
            }
            const configModal = bootstrap.Modal.getOrCreateInstance(configModalEl);
            configModal.show();

            return false; // Intercept submit
        }
    } catch (err) {
        console.error("handleStatusSubmit error:", err);
        alert("Workflow Error: " + err.message);
        return false; // Stop form submission if error occurs to let user see it
    }
    return true; // Allow submit
}
</script>

<!-- Check low stock -->
<?php
$low_stock_items = [];

$query = $conn->prepare("SELECT fs.item_name, fs.quantity, fs.status
FROM factory_stock fs
JOIN (
    SELECT item_name, MAX(CONCAT(record_date, LPAD(stock_id, 10, '0'))) AS latest_key
    FROM factory_stock
    WHERE status IN ('Low Stock', 'Out of Stock')
      AND created_by = ?
    GROUP BY item_name
) latest
    ON CONCAT(fs.record_date, LPAD(fs.stock_id, 10, '0')) = latest.latest_key
WHERE fs.status IN ('Low Stock', 'Out of Stock')
  AND fs.created_for = ?");
$query->bind_param("ss", $user_name, $user_name);
$query->execute();
$result = $query->get_result();

while ($row = $result->fetch_assoc()) {

    if ($row['status'] === 'Out of Stock') {
        $level = 'Critical';
    } else {
        $level = 'Low';
    }

    $low_stock_items[] = [
        'item' => $row['item_name'],
        'stock' => $row['quantity'], // e.g. '5 rolls'
        'level' => $level
    ];
}

$query->close();
?>

<!-- New Section: Low Stock and Supply Trends -->
<div class="row g-4">
    <!-- Low Stock Alert Section -->
    <div class="col-md-6">
        <div class="card p-3">
            <h5 class="fw-bold text-warning"><i class="bi bi-exclamation-circle"></i> Low Stock Alert</h5>
            <div class="space-y-4">
                <?php foreach ($low_stock_items as $item): ?>
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <span class="font-medium"><?php echo htmlspecialchars($item['item']); ?></span>
                        <span
                            class="<?php echo $item['level'] === 'Critical' ? 'text-danger' : 'text-warning'; ?> font-medium">
                            <?php echo htmlspecialchars($item['level']); ?>
                            (<?php echo htmlspecialchars($item['stock']); ?> left)
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Check popular products -->
    <?php
    $popular_products = [];
    $item_sales = [];

    $startOfMonth = date('Y-m-01');
    $endOfMonth = date('Y-m-t');

    $query = $conn->prepare("
        SELECT item_name, quantity 
        FROM invoice
        WHERE created_for = ? 
        AND date BETWEEN ? AND ?
    ");
    $query->bind_param("sss", $user_name, $startOfMonth, $endOfMonth);
    $query->execute();
    $result = $query->get_result();

    while ($row = $result->fetch_assoc()) {
        $items = explode(",", $row['item_name']);
        $quantities = explode(",", $row['quantity']);

        foreach ($items as $index => $item) {
            $item = trim($item);
            $qty = isset($quantities[$index]) ? (int) trim($quantities[$index]) : 0;

            if (!isset($item_sales[$item])) {
                $item_sales[$item] = 0;
            }
            $item_sales[$item] += $qty;
        }
    }
    $query->close();

    // Sort by sold quantity in descending order
    arsort($item_sales);

    // Take top 5 items
    $top_items = array_slice($item_sales, 0, 5, true);

    foreach ($top_items as $item => $qty) {
        // Calculate percentage based on max 1000 units
        $percentage = min(100, round(($qty / 1000) * 100));
        $popular_products[] = [
            'item' => $item,
            'quantity' => $qty,
            'percentage' => $percentage
        ];
    }

    ?>

    <!-- Supply Trends Card -->
    <div class="col-md-6">
        <div class="card p-3">
            <h5 class="fw-bold text-primary"><i class="bi bi-graph-up"></i> Supply Trends</h5>
            <p class="text-muted mb-4">Monthly procurement of top 3 raw materials</p>

            <div class="space-y-3">
                <?php foreach ($popular_products as $product): ?>
                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="text-sm font-medium"><?php echo htmlspecialchars($product['item']); ?></span>
                            <span class="text-sm text-muted"><?php echo htmlspecialchars($product['quantity']); ?></span>
                        </div>
                        <div class="progress bg-light h-2">
                            <div class="progress-bar bg-primary"
                                style="width: <?php echo htmlspecialchars($product['percentage']); ?>%"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

</div>

<!-- Configure Product Modal -->
<div class="modal fade" id="configureProductModal" tabindex="-1" aria-labelledby="configureProductModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow" style="border-radius: 16px;">
            <div class="modal-header bg-primary text-white border-0 py-3">
                <h5 class="modal-title fw-bold" id="configureProductModalLabel"><i class="fas fa-tools me-2"></i> Configure Product in Inventory</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <p class="text-muted small mb-4">
                    The item <strong id="display_config_item_name" class="text-dark"></strong> is not configured as a factory product in your inventory. Register it now to proceed with production scheduling.
                </p>
                <form id="configureProductForm">
                    <input type="hidden" id="config_tracking_id">
                    
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted text-uppercase">Product Name</label>
                        <input type="text" id="config_product_name" class="form-control border-0 bg-light py-2 px-3" style="border-radius: 8px;" readonly required>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted text-uppercase">Category</label>
                        <input type="text" id="config_category" class="form-control border-0 bg-light py-2 px-3" style="border-radius: 8px;" required>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col">
                            <label class="form-label small fw-bold text-muted text-uppercase">Base Unit</label>
                            <input type="text" id="config_default_unit" class="form-control border-0 bg-light py-2 px-3" style="border-radius: 8px;" value="Peti" required>
                        </div>
                        <div class="col">
                            <label class="form-label small fw-bold text-muted text-uppercase">Units per Pack</label>
                            <input type="number" id="config_default_pack_size" class="form-control border-0 bg-light py-2 px-3" style="border-radius: 8px;" value="1" min="1" required>
                        </div>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col">
                            <label class="form-label small fw-bold text-muted text-uppercase">MRP (₹)</label>
                            <input type="number" id="config_mrp" class="form-control border-0 bg-light py-2 px-3" style="border-radius: 8px;" value="0" min="0" step="0.01" required>
                        </div>
                        <div class="col">
                            <label class="form-label small fw-bold text-muted text-uppercase">Sale Price (₹)</label>
                            <input type="number" id="config_sale_price" class="form-control border-0 bg-light py-2 px-3" style="border-radius: 8px;" value="0" min="0" step="0.01" required>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label class="form-label small fw-bold text-muted text-uppercase">GST Rate (%)</label>
                        <input type="number" id="config_gst_rate" class="form-control border-0 bg-light py-2 px-3" style="border-radius: 8px;" value="18" min="0" max="100" step="0.01" required>
                    </div>

                    <div class="border-top pt-3 mt-3">
                        <h6 class="fw-bold mb-3"><i class="fas fa-cubes me-1"></i> Configure Raw Materials</h6>
                        
                        <div class="row g-2 mb-2">
                            <div class="col-7">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-1" style="font-size: 11px;">Select Raw Material</label>
                                <select id="config_raw_material_select" class="form-select border-0 bg-light py-2 px-2" style="border-radius: 8px; font-size: 13px;">
                                    <option value="">-- Select Material --</option>
                                    <?php foreach ($rawMaterialsList as $rm): ?>
                                        <option value="<?= htmlspecialchars($rm['id']) ?>" data-name="<?= htmlspecialchars($rm['material']) ?>" data-cost="<?= floatval($rm['cost']) ?>">
                                            <?= htmlspecialchars($rm['material']) ?> (₹<?= number_format($rm['cost'], 2) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-3">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-1" style="font-size: 11px;">Qty</label>
                                <input type="number" id="config_raw_material_qty" class="form-control border-0 bg-light py-2 px-2" style="border-radius: 8px; font-size: 13px;" placeholder="0" min="0" step="any">
                            </div>
                            <div class="col-2 d-flex align-items-end">
                                <button type="button" id="btn_add_config_rm" class="btn btn-outline-primary w-100 py-2" style="border-radius: 8px;"><i class="fas fa-plus"></i></button>
                            </div>
                        </div>

                        <!-- Configured recipe list -->
                        <div class="table-responsive mb-3 mt-2" style="max-height: 150px; overflow-y: auto;">
                            <table class="table table-sm table-bordered align-middle mb-0" id="tbl_config_rms" style="font-size: 13px; display: none;">
                                <thead class="table-light">
                                    <tr>
                                        <th>Material</th>
                                        <th>Qty</th>
                                        <th>Cost</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody id="config_rms_tbody"></tbody>
                            </table>
                            <div id="no_rms_configured_msg" class="text-muted small py-2 text-center border rounded bg-light">
                                No raw materials added yet.
                            </div>
                        </div>

                        <div class="mb-3 d-flex justify-content-between align-items-center">
                            <span class="small fw-bold text-muted">Total Raw Material Cost:</span>
                            <span class="fw-bold text-primary" id="lbl_config_total_rm_cost">₹0.00</span>
                        </div>

                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="config_rm_later" checked>
                            <label class="form-check-label text-warning small fw-bold" for="config_rm_later">
                                Configure raw materials later (starts production as "Configure Raw Material")
                            </label>
                        </div>
                    </div>

                    <div class="alert alert-info py-2 small mb-0 rounded-3">
                        <i class="fas fa-info-circle me-1"></i> You can configure additional charges on the <strong>Inventory page</strong> later.
                    </div>
                </form>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary py-2 px-3" style="border-radius: 8px;" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary py-2 px-4" style="border-radius: 8px;" id="btnSaveConfigProduct">
                    <span class="spinner-border spinner-border-sm d-none me-1" id="saveSpinner" role="status" aria-hidden="true"></span>
                    Register & Continue
                </button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    let selectedConfigRMs = [];

    // Add Raw Material to list
    const btnAddRM = document.getElementById('btn_add_config_rm');
    if (btnAddRM) {
        btnAddRM.addEventListener('click', function() {
            const selectEl = document.getElementById('config_raw_material_select');
            const qtyEl = document.getElementById('config_raw_material_qty');
            
            const rmId = selectEl.value;
            const qty = parseFloat(qtyEl.value) || 0;
            
            if (!rmId) {
                alert("Please select a raw material.");
                return;
            }
            if (qty <= 0) {
                alert("Please enter a quantity greater than 0.");
                return;
            }
            
            const selectedOpt = selectEl.options[selectEl.selectedIndex];
            const name = selectedOpt.dataset.name;
            const cost = parseFloat(selectedOpt.dataset.cost) || 0;
            
            // Check if already exists in list, if so update quantity
            const existing = selectedConfigRMs.find(item => item.id === rmId);
            if (existing) {
                existing.quantity += qty;
            } else {
                selectedConfigRMs.push({
                    id: rmId,
                    name: name,
                    quantity: qty,
                    cost: cost
                });
            }
            
            // Reset input values
            selectEl.value = '';
            qtyEl.value = '';
            
            // Uncheck "configure later" since user is configuring it now
            const checkLater = document.getElementById('config_rm_later');
            if (checkLater) {
                checkLater.checked = false;
            }
            
            renderConfigRMs();
        });
    }

    // Render Raw Materials Table
    function renderConfigRMs() {
        const tbody = document.getElementById('config_rms_tbody');
        const tbl = document.getElementById('tbl_config_rms');
        const emptyMsg = document.getElementById('no_rms_configured_msg');
        const totalLbl = document.getElementById('lbl_config_total_rm_cost');
        
        tbody.innerHTML = '';
        
        if (selectedConfigRMs.length === 0) {
            tbl.style.display = 'none';
            emptyMsg.style.display = 'block';
            totalLbl.textContent = '₹0.00';
            return;
        }
        
        tbl.style.display = 'table';
        emptyMsg.style.display = 'none';
        
        let totalCost = 0;
        selectedConfigRMs.forEach(rm => {
            const rowTotal = rm.quantity * rm.cost;
            totalCost += rowTotal;
            
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>${escapeHtml(rm.name)}</td>
                <td>${rm.quantity}</td>
                <td>₹${rowTotal.toFixed(2)}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="removeConfigRM('${rm.id}')">
                        <i class="fas fa-trash-alt"></i>
                    </button>
                </td>
            `;
            tbody.appendChild(tr);
        });
        
        totalLbl.textContent = '₹' + totalCost.toFixed(2);
    }

    // Expose removeConfigRM globally
    window.removeConfigRM = function(rmId) {
        selectedConfigRMs = selectedConfigRMs.filter(item => item.id !== rmId);
        renderConfigRMs();
    };

    function escapeHtml(str) {
        return str
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    const btnSave = document.getElementById('btnSaveConfigProduct');
    if (btnSave) {
        btnSave.addEventListener('click', function() {
            const trackingId = document.getElementById('config_tracking_id').value;
            const productName = document.getElementById('config_product_name').value.trim();
            const category = document.getElementById('config_category').value.trim();
            const defaultUnit = document.getElementById('config_default_unit').value.trim();
            const defaultPackSize = parseInt(document.getElementById('config_default_pack_size').value) || 1;
            const mrp = parseFloat(document.getElementById('config_mrp').value) || 0;
            const salePrice = parseFloat(document.getElementById('config_sale_price').value) || 0;
            const gstRate = parseFloat(document.getElementById('config_gst_rate').value) || 0;

            if (!category) {
                alert("Please enter a category.");
                return;
            }

            const configRmLater = document.getElementById('config_rm_later').checked;
            if (selectedConfigRMs.length === 0 && !configRmLater) {
                alert("Please add raw materials or check 'Configure raw materials later'.");
                return;
            }

            const saveSpinner = document.getElementById('saveSpinner');
            btnSave.disabled = true;
            saveSpinner.classList.remove('d-none');

            let totalRawCost = 0;
            const rawMaterialsPayload = selectedConfigRMs.map(rm => {
                totalRawCost += rm.quantity * rm.cost;
                return {
                    id: rm.id,
                    rmId: rm.id,
                    material: rm.name,
                    name: rm.name,
                    quantity: rm.quantity,
                    cost: rm.cost
                };
            });

            const formData = {
                productName: productName,
                category: category,
                rawMaterials: rawMaterialsPayload,
                totalRawCost: totalRawCost,
                labourCharge: 0,
                rentCharge: 0,
                electricityCharge: 0,
                otherCharges: [],
                otherCost: 0,
                totalProductCost: totalRawCost,
                mrpOfProduct: mrp,
                salePrice: salePrice,
                gst_rate: gstRate,
                profitLoss: salePrice - totalRawCost,
                default_unit: defaultUnit,
                default_pack_size: defaultPackSize,
                whatAction: "add_product"
            };

            fetch("inventory.php", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify(formData)
            })
            .then(res => res.json())
            .then(data => {
                btnSave.disabled = false;
                saveSpinner.classList.add('d-none');
                if (data.status === "success") {
                    const configModalEl = document.getElementById('configureProductModal');
                    const configModal = bootstrap.Modal.getOrCreateInstance(configModalEl);
                    if (configModal) configModal.hide();

                    if (pendingWorkflowForm) {
                        pendingWorkflowForm.submit();
                    }
                } else {
                    alert("Error registering product: " + data.message);
                }
            })
            .catch(err => {
                btnSave.disabled = false;
                saveSpinner.classList.add('d-none');
                console.error(err);
                alert("An error occurred while saving the product.");
            });
        });
    }
});
</script>