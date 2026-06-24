<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {
    if (!function_exists('clean')) {
        function clean($input) { return trim($input); }
    }
    
    if ($_POST['whatAction'] === 'requestStock') {
        // Collect data for transaction
        $itemName = clean($_POST['item_Name']);
        $itemName = trim(preg_replace('/\s*\(.*?\)\s*/', '', $itemName));
        $category = clean($_POST['Category']);
        $requestTo = clean($_POST['request_to']);
        $shopName = clean($_POST['shopName']);
        $quantity = (float) clean($_POST['quantity']);
        $location = clean($_POST['location']);
        $status = "Ordered";
        $today = date("Y-m-d");

        try {
            $conn->begin_transaction();
            // Generate IDs
            $resReq = $conn->query("SELECT request_id FROM retail_store_stock_request ORDER BY CAST(SUBSTRING(request_id, 6) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
            $newReqNum = ($resReq && $row = $resReq->fetch_assoc()) ? (int) substr($row['request_id'], 5) + 1 : 1;
            $newRequestId = 'RQST-' . str_pad($newReqNum, 3, '0', STR_PAD_LEFT);

            $resTrk = $conn->query("SELECT tracking_id FROM retail_store_stock_request ORDER BY CAST(SUBSTRING(tracking_id, 6) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
            $newTrkNum = ($resTrk && $row = $resTrk->fetch_assoc()) ? (int) substr($row['tracking_id'], 6) + 1 : 1;
            $newTrackId = 'TRCK-' . str_pad($newTrkNum, 3, '0', STR_PAD_LEFT);

            $stmt = $conn->prepare("INSERT INTO retail_store_stock_request (date, request_id, tracking_id, request_to, shop_name, item_name, category, quantity, location, requested_by, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sssssssisss", $today, $newRequestId, $newTrackId, $requestTo, $shopName, $itemName, $category, $quantity, $location, $user_name, $status);
            $stmt->execute();
            $conn->commit();
            echo "<script>window.location.href='store_dashboard.php?page=supply&success=Stock+requested+successfully.';</script>";
            exit;
        } catch (Exception $e) { $conn->rollback(); die("Error: " . $e->getMessage()); }

    } elseif ($_POST['whatAction'] === 'markReceived') {
        $trackingId = clean($_POST['tracking_id']);
        $receivedDate = date("Y-m-d");

        try {
            $conn->begin_transaction();
            // 1. Fetch Request Details
            $stmt = $conn->prepare("SELECT item_name, category, quantity FROM retail_store_stock_request WHERE tracking_id = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param("s", $trackingId);
            $stmt->execute();
            $req = $stmt->get_result()->fetch_assoc();
            if (!$req) throw new Exception("Request not found.");

            $itemName = $req['item_name'];
            $category = $req['category'];
            $qty = (float) $req['quantity'];

            // 1.5 Fetch Product Pricing from Factory Product Table
            $price = 0;
            $salePrice = 0;
            
            // Clean item name for correct lookup (remove parenthetical suffixes like (Factory Product))
            $cleanItemName = trim(preg_replace('/\s*\(.*?\)\s*/', '', $itemName));
            
            $priceStmt = $conn->prepare("SELECT selling_price, mrp, gst_rate FROM factory_product WHERE productName = ? OR productName LIKE ? LIMIT 1");
            $searchPattern = "%$cleanItemName%";
            $priceStmt->bind_param("ss", $cleanItemName, $searchPattern);
            $priceStmt->execute();
            $pRes = $priceStmt->get_result()->fetch_assoc();
            $gst_rate = 0;
            if ($pRes) {
                $price = (float)$pRes['selling_price'];
                $salePrice = (float)$pRes['mrp'];
                $gst_rate = (float)($pRes['gst_rate'] ?? 0);
            }
            $priceStmt->close();

            // 2. Update Request Status
            $upd = $conn->prepare("UPDATE retail_store_stock_request SET status = 'Received', received_date = ?, received_by = ? WHERE tracking_id = ?");
            $upd->bind_param("sss", $receivedDate, $user_name, $trackingId);
            $upd->execute();

            // 3. Sync to Retail Inventory (retail_invetory - retaining typo)
            $checkInv = $conn->prepare("SELECT stock FROM retail_invetory WHERE item_name = ? AND inventory_of = ? LIMIT 1 FOR UPDATE");
            $checkInv->bind_param("ss", $itemName, $user_name);
            $checkInv->execute();
            $inv = $checkInv->get_result()->fetch_assoc();

            if ($inv) {
                $newStock = (float)$inv['stock'] + $qty;
                $updInv = $conn->prepare("UPDATE retail_invetory SET stock = ?, price = ?, sale_price = ?, gst_rate = ?, last_updated = ? WHERE item_name = ? AND inventory_of = ?");
                $updInv->bind_param("ddddsss", $newStock, $price, $salePrice, $gst_rate, $receivedDate, $itemName, $user_name);
                $updInv->execute();
            } else {
                $invId = 'INV-' . mt_rand(1000, 9999);
                $insInv = $conn->prepare("INSERT INTO retail_invetory (Id, item_name, category, stock, unit, price, sale_price, gst_rate, reorder_point, last_updated, status, inventory_of) VALUES (?, ?, ?, ?, 'PCS', ?, ?, ?, 5, ?, 'In stock', ?)");
                $insInv->bind_param("sssddddss", $invId, $itemName, $category, $qty, $price, $salePrice, $gst_rate, $receivedDate, $user_name);
                $insInv->execute();
            }

            $conn->commit();
            echo "<script>window.location.href='store_dashboard.php?page=supply&success=Inventory+synchronized+successfully.';</script>";
            exit;
        } catch (Exception $e) { $conn->rollback(); die("Error: " . $e->getMessage()); }
    }
}

// Include mock database
require_once 'database.php';

// Get data from database
$supply_requests = get_supply_requests();
$low_stock_items = get_low_stock_items();
$popular_products = get_popular_products();
$supply_analytics = get_supply_analytics();

// Handle actions
$success_message = '';
$error_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        $action = $_POST['action'];
        if ($action === 'create_order') {
            $success_message = 'Creating new store supply request...';
        } elseif ($action === 'track_shipment' && isset($_POST['request_id'])) {
            $success_message = "Tracking supply request {$_POST['request_id']}";
        } elseif ($action === 'refresh') {
            $success_message = 'Refreshing supply requests...';
        } elseif ($action === 'view_all') {
            $success_message = 'Viewing all supply requests...';
        } elseif ($action === 'request_low_stock') {
            $success_message = 'Requesting low stock items...';
        } elseif ($action === 'view_full_report') {
            $success_message = 'Viewing full popular products report...';
        }
    }
}

// Search and filter parameters
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';
$status_filter = isset($_GET['status']) && in_array($_GET['status'], ['All', 'Delivered', 'In Transit', 'Ordered']) ? $_GET['status'] : 'All';

// Filter supply requests
$filtered_requests = array_filter($supply_requests, function ($request) use ($search_query, $status_filter) {
    $matches_search = empty($search_query) ||
        stripos($request['id'], $search_query) !== false ||
        stripos($request['item'], $search_query) !== false ||
        stripos($request['source'], $search_query) !== false;
    $matches_status = $status_filter === 'All' || $request['status'] === $status_filter;
    return $matches_search && $matches_status;
});
?>

<div class="main-content">
    <h1><i class="fas fa-boxes text-primary me-2"></i> Store Supply Management</h1>
    <p class="text-muted">Track and manage inventory supplies for the retail store</p>

    <?php if ($success_message): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?php echo htmlspecialchars($success_message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($error_message): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?php echo htmlspecialchars($error_message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Search and Actions -->
    <div class="d-flex flex-column flex-md-row gap-3 align-items-md-center justify-content-between mb-4">
        <div class="flex-grow-1 d-flex flex-column flex-sm-row gap-2">
            <div class="input-group flex-grow-1">
                <span class="input-group-text bg-light border-end-0"><i class="fas fa-search"></i></span>
                <input type="text" id="searchInput" class="form-control border-start-0"
                    placeholder="Search products, orders, suppliers...">
            </div>
            <select id="statusFilter" class="form-select" style="max-width: 200px;">
                <option value="All">All Statuses</option>
                <option value="Ordered">Ordered (Pending)</option>
                <option value="Processing">Processing</option>
                <option value="Dispatched">Dispatched</option>
                <option value="In Transit">In Transit</option>
                <option value="Received">Received</option>
                <option value="Delivered">Delivered</option>
                <option value="Cancelled">Cancelled</option>
            </select>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#requestStock">
                <i class="fas fa-plus-circle me-1"></i> Request Stock
            </button>
        </div>
    </div>

    <script>
        document.addEventListener("DOMContentLoaded", function () {
            const searchInput = document.getElementById("globalSearch");

            searchInput.addEventListener("input", function () {
                // Remove previous highlights
                document.querySelectorAll("mark.search-highlight").forEach(el => {
                    const parent = el.parentNode;
                    parent.replaceChild(document.createTextNode(el.textContent), el);
                    parent.normalize(); // Combine adjacent text nodes
                });

                const query = searchInput.value.trim().toLowerCase();
                if (!query) return;

                const allElements = document.body.querySelectorAll("*:not(script):not(style)");

                let firstMatch = null;

                allElements.forEach(el => {
                    if (el.children.length === 0 && el.textContent.toLowerCase().includes(query)) {
                        const regex = new RegExp(`(${query})`, "i");
                        const newHTML = el.textContent.replace(regex, '<mark class="search-highlight">$1</mark>');
                        el.innerHTML = newHTML;

                        if (!firstMatch) firstMatch = el;
                    }
                });

                if (firstMatch) {
                    setTimeout(() => {
                        firstMatch.scrollIntoView({ behavior: "smooth", block: "center" });
                    }, 100);
                }
            });
        });
    </script>

    <!-- Request Stock Form -->
    <div class="modal fade" id="requestStock" tabindex="-1" aria-labelledby="requestStockLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="supply.php" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="requestStockLabel">Request Stock</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="request_to" class="form-label">Request to</label>
                            <select class="form-select" id="request_to" name="request_to" required>
                                <option>Select</option>
                                <?php

                                // Fetch transactions from the database
                                $result = $conn->query("SELECT user_name FROM users WHERE user_type IN ('Admin', 'Factory', 'Vendor')");

                                if ($result->num_rows > 0) {
                                    while ($row = $result->fetch_assoc()) {
                                        echo "<option>" . $row['user_name'] . "</option>";
                                    }
                                }
                                ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="shopName" class="form-label">Shop Name</label>
                            <input type="text" class="form-control" id="shopName" name="shopName" required>
                        </div>

                        <div class="mb-3">
                            <label for="item_Name" class="form-label">Item Name</label>
                            <input type="text" class="form-control" id="item_Name" name="item_Name" list="factoryItems" placeholder="Search or type item name..." required>
                            <datalist id="factoryItems">
                                <?php
                                // Fetch all official factory products
                                $prodRes = $conn->query("SELECT DISTINCT productName FROM factory_product ORDER BY productName");
                                while($pRow = $prodRes->fetch_assoc()) {
                                    $val = htmlspecialchars($pRow['productName']);
                                    echo "<option value='{$val}'>Factory Product</option>";
                                }
                                
                                // Fetch currently available stock batch items
                                $stockRes = $conn->query("SELECT DISTINCT item_name FROM factory_stock WHERE quantity > 0 ORDER BY item_name");
                                while($sRow = $stockRes->fetch_assoc()) {
                                    $val = htmlspecialchars($sRow['item_name']);
                                    echo "<option value='{$val}'>In Stock</option>";
                                }

                                // Also include existing retail items for convenience
                                $retailRes = $conn->query("SELECT DISTINCT item_name FROM retail_invetory WHERE inventory_of = '$user_name' ORDER BY item_name");
                                while($rRow = $retailRes->fetch_assoc()) {
                                    $val = htmlspecialchars($rRow['item_name']);
                                    echo "<option value='{$val}'>Existing</option>";
                                }
                                ?>
                            </datalist>
                            <small class="text-muted">Select from factory products, stock, or type a new item.</small>
                        </div>

                        <div class="mb-3">
                            <label for="Category" class="form-label">Category</label>
                            <input type="text" class="form-control" id="Category" name="Category" required>
                        </div>

                        <div class="mb-3">
                            <label for="quantity" class="form-label">Quantity</label>
                            <input type="number" class="form-control" id="quantity" name="quantity" required>
                        </div>

                        <div class="mb-3">
                            <label for="location" class="form-label">Location</label>
                            <input type="text" class="form-control" id="location" name="location" required>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" name="whatAction" value="requestStock">Request
                            Stock</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php

    // 1. Pending Requests (status = 'Ordered' or 'Processing')
    $pendingQuery = $conn->prepare("SELECT COUNT(*) AS total FROM retail_store_stock_request WHERE status IN ('Ordered', 'Processing') AND requested_by = ?");
    $pendingQuery->bind_param("s", $user_name);
    $pendingQuery->execute();
    $pendingResult = $pendingQuery->get_result()->fetch_assoc();
    $pendingRequests = $pendingResult['total'];

    // 2. In Transit (status = 'In Transit' or 'Dispatched')
    $transitQuery = $conn->prepare("SELECT COUNT(*) AS total FROM retail_store_stock_request WHERE status IN ('In Transit', 'Dispatched') AND requested_by = ?");
    $transitQuery->bind_param("s", $user_name);
    $transitQuery->execute();
    $transitResult = $transitQuery->get_result()->fetch_assoc();
    $inTransit = $transitResult['total'];

    // 3. Received This Week (delivery_date this week and not null)
    $receivedQuery = $conn->prepare("
    SELECT COUNT(*) AS total FROM retail_store_stock_request 
    WHERE requested_by = ? AND delivery_date IS NOT NULL 
    AND WEEK(delivery_date) = WEEK(CURRENT_DATE()) AND YEAR(delivery_date) = YEAR(CURRENT_DATE())
");
    $receivedQuery->bind_param("s", $user_name);
    $receivedQuery->execute();
    $receivedResult = $receivedQuery->get_result()->fetch_assoc();
    $receivedThisWeek = $receivedResult['total'];

    // 4. Low Stock Items (stock < reorder_point)
    $lowStockQuery = $conn->prepare("
    SELECT COUNT(*) AS total FROM retail_invetory 
    WHERE inventory_of = ? AND stock < reorder_point
");
    $lowStockQuery->bind_param("s", $user_name);
    $lowStockQuery->execute();
    $lowStockResult = $lowStockQuery->get_result()->fetch_assoc();
    $lowStockItems = $lowStockResult['total'];

    // Close connections
    $pendingQuery->close();
    $transitQuery->close();
    $receivedQuery->close();
    $lowStockQuery->close();
    ?>


    <!-- Quick Stats -->
    <div class="row row-cols-1 row-cols-md-4 g-4 mb-4">
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #0d6efd; cursor: pointer;" onclick="showStatDetailsModal('Pending')">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">Pending Requests</h6>
                            <h3 class="fw-bold"><?php echo $pendingRequests; ?></h3>
                        </div>
                        <i class="fas fa-box fa-2x text-primary opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #ffc107; cursor: pointer;" onclick="showStatDetailsModal('Transit')">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">In Transit</h6>
                            <h3 class="fw-bold"><?php echo $inTransit; ?></h3>
                        </div>
                        <i class="fas fa-truck fa-2x text-warning opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #198754; cursor: pointer;" onclick="showStatDetailsModal('ReceivedWeek')">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">Received This Week</h6>
                            <h3 class="fw-bold"><?php echo $receivedThisWeek; ?></h3>
                        </div>
                        <i class="fas fa-check-circle fa-2x text-success opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #dc3545; cursor: pointer;" onclick="showStatDetailsModal('LowStock')">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">Low Stock Items</h6>
                            <h3 class="fw-bold"><?php echo $lowStockItems; ?></h3>
                        </div>
                        <i class="fas fa-exclamation-circle fa-2x text-danger opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Supply Requests -->
    <div class="card card-border shadow-sm mb-4">
        <div class="card-body p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="mb-0">Recent Supply Requests</h5>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="refreshBtn">
                        <i class="fas fa-sync-alt me-1"></i> Refresh
                    </button>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-bordered table-hover" id="supplyTable">
                    <thead>
                        <tr>
                            <th>Request ID</th>
                            <th>Tracking ID</th>
                            <th>Delivery ID</th>
                            <th>Requested To</th>
                            <th>Item</th>
                            <th>Qty</th>
                            <th>Delivery Date</th>
                            <th>Received Date</th>
                            <th>Status</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $requests_array = [];
                        $result = $conn->query("SELECT * FROM retail_store_stock_request WHERE requested_by = '$user_name' ORDER BY date DESC");

                        if ($result->num_rows > 0) {
                            while ($row = $result->fetch_assoc()) {
                                $requests_array[] = $row;
                                $status = $row['status'];
                                $badgeClass = 'bg-secondary';
                                $icon = 'fa-info-circle';
                                if ($status === 'Ordered') { $badgeClass = 'bg-warning text-dark'; $icon = 'fa-clock'; }
                                elseif ($status === 'Processing') { $badgeClass = 'bg-info text-dark'; $icon = 'fa-cog fa-spin'; }
                                elseif ($status === 'Dispatched' || $status === 'In Transit') { $badgeClass = 'bg-primary'; $icon = 'fa-truck'; }
                                elseif ($status === 'Received' || $status === 'Delivered') { $badgeClass = 'bg-success'; $icon = 'fa-check-double'; }

                                $received_this_week = false;
                                if (!empty($row['delivery_date'])) {
                                    $dDate = strtotime($row['delivery_date']);
                                    if (date('W', $dDate) === date('W') && date('Y', $dDate) === date('Y')) {
                                        $received_this_week = true;
                                    }
                                }
                                $recWeekAttr = $received_this_week ? '1' : '0';
                                echo "<tr data-status='" . htmlspecialchars($status, ENT_QUOTES) . "' data-received-this-week='{$recWeekAttr}'>";
                                echo "<td>" . htmlspecialchars($row['request_id']) . "</td>";
                                echo "<td>" . htmlspecialchars($row['tracking_id']) . "</td>";
                                echo "<td>" . (!empty($row['delivery_id']) ? htmlspecialchars($row['delivery_id']) : '-') . "</td>";
                                echo "<td>" . htmlspecialchars($row['request_to']) . "</td>";
                                echo "<td>" . htmlspecialchars($row['item_name']) . "</td>";
                                echo "<td>" . htmlspecialchars($row['quantity']) . "</td>";
                                echo "<td>" . (!empty($row['delivery_date']) ? date('d-M-Y', strtotime($row['delivery_date'])) : '-') . "</td>";
                                echo "<td>" . (!empty($row['received_date']) ? date('d-M-Y', strtotime($row['received_date'])) : '-') . "</td>";
                                echo "<td><span class='badge {$badgeClass} rounded-pill px-3 py-2'><i class='fas {$icon} me-1'></i> " . htmlspecialchars($status) . "</span></td>";
                                
                                echo "<td class='text-center'>";
                                if ($status === 'Dispatched') {
                                    echo "<form method='POST' style='display:inline;' onsubmit=\"return confirm('Confirm receipt of " . $row['item_name'] . "? This will automatically update your shop inventory.');\">";
                                    echo "<input type='hidden' name='whatAction' value='markReceived'>";
                                    echo "<input type='hidden' name='tracking_id' value='" . $row['tracking_id'] . "'>";
                                    echo "<button type='submit' class='btn btn-success btn-sm'><i class='fas fa-check me-1'></i> Mark Received</button>";
                                    echo "</form>";
                                } elseif ($status === 'Received') {
                                    echo "<a href='view_receipt.php?tracking_id=" . $row['tracking_id'] . "' target='_blank' class='btn btn-outline-info btn-sm'><i class='fas fa-file-invoice me-1'></i> View Receipt</a>";
                                } else {
                                    echo "<span class='text-muted small'>No Action</span>";
                                }
                                echo "</td>";
                                echo "</tr>";
                            }
                        } else {
                            echo "<tr><td colspan='10' class='text-center'>No transactions found</td></tr>";
                        }
                        ?>
                    </tbody>
                </table>
                <script>
                    // Real-time Search and Status Filter Functionality
                    function applyMainFilter() {
                        const searchText = document.getElementById('searchInput').value.toLowerCase();
                        const statusVal = document.getElementById('statusFilter').value.toLowerCase();
                        const rows = document.querySelectorAll('#supplyTable tbody tr');

                        rows.forEach(row => {
                            const cells = Array.from(row.getElementsByTagName('td'));
                            const statusCell = row.getAttribute('data-status') ? row.getAttribute('data-status').toLowerCase() : '';
                            
                            const matchesSearch = cells.some(c => c.textContent.toLowerCase().includes(searchText));
                            const matchesStatus = (statusVal === 'all' || statusCell === statusVal);

                            row.style.display = (matchesSearch && matchesStatus) ? '' : 'none';
                        });
                    }

                    document.getElementById('searchInput').addEventListener('input', applyMainFilter);
                    document.getElementById('statusFilter').addEventListener('change', applyMainFilter);
                </script>
            </div>
        </div>
    </div>
    <script>
        // Refresh Button
        document.getElementById('refreshBtn').addEventListener('click', function () {
            window.location.reload();
        });

        function showStatDetailsModal(type) {
            const titleEl = document.getElementById('statDetailsModalTitle');
            const bodyEl = document.getElementById('statDetailsModalBody');
            const headerEl = document.getElementById('statDetailsModalHeader');
            
            // Reset header colors
            headerEl.className = 'modal-header';
            titleEl.className = 'modal-title fw-bold';
            
            let html = '';
            
            // Generate Search & Filter controls
            const controlsHtml = `
                <div class="row g-2 mb-3 align-items-center bg-light p-2 rounded border mx-0">
                    <div class="col-md-7">
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-white border-end-0"><i class="fas fa-search text-muted"></i></span>
                            <input type="text" id="modalSearchInput" class="form-control border-start-0" placeholder="Search in this list...">
                        </div>
                    </div>
                    <div class="col-md-5 d-flex align-items-center gap-2">
                        <span class="text-xs text-muted small fw-bold text-nowrap" id="modalStatusFilterLabel">${type === 'LowStock' ? 'Alert Level:' : 'Status:'}</span>
                        <select id="modalStatusFilter" class="form-select form-select-sm">
                            ${type === 'LowStock' ? `
                                <option value="All">All Levels</option>
                                <option value="Critical">Critical</option>
                                <option value="Low">Low</option>
                            ` : `
                                <option value="All">All Statuses</option>
                                <option value="Ordered">Ordered</option>
                                <option value="Processing">Processing</option>
                                <option value="Dispatched">Dispatched</option>
                                <option value="In Transit">In Transit</option>
                                <option value="Received">Received</option>
                                <option value="Delivered">Delivered</option>
                            `}
                        </select>
                    </div>
                </div>
            `;
            
            if (type === 'Pending') {
                headerEl.classList.add('bg-primary', 'text-white');
                titleEl.innerText = 'Pending Requests (Ordered / Processing)';
                
                const pending = (window.supplyRequests || []).filter(r => r.status === 'Ordered' || r.status === 'Processing');
                html = controlsHtml + buildRequestsTable(pending);
            } else if (type === 'Transit') {
                headerEl.classList.add('bg-warning', 'text-dark');
                titleEl.classList.add('text-dark');
                titleEl.innerText = 'In Transit / Dispatched Requests';
                
                const transit = (window.supplyRequests || []).filter(r => r.status === 'In Transit' || r.status === 'Dispatched');
                html = controlsHtml + buildRequestsTable(transit);
            } else if (type === 'ReceivedWeek') {
                headerEl.classList.add('bg-success', 'text-white');
                titleEl.innerText = 'Received This Week';
                
                const received = (window.supplyRequests || []).filter(r => {
                    if (!r.delivery_date) return false;
                    const dDate = new Date(r.delivery_date);
                    return isCurrentWeek(dDate);
                });
                html = controlsHtml + buildRequestsTable(received);
            } else if (type === 'LowStock') {
                headerEl.classList.add('bg-danger', 'text-white');
                titleEl.innerText = 'Low Stock Items Alert';
                
                html = controlsHtml + buildLowStockTable(window.lowStockItems || []);
            }
            
            bodyEl.innerHTML = html;
            
            // Attach event listeners for live search/filter inside the modal
            const searchInput = document.getElementById('modalSearchInput');
            const filterSelect = document.getElementById('modalStatusFilter');
            
            if (searchInput) {
                searchInput.addEventListener('input', applyModalFilter);
            }
            if (filterSelect) {
                filterSelect.addEventListener('change', applyModalFilter);
            }
            
            new bootstrap.Modal(document.getElementById('statDetailsModal')).show();
        }

        function applyModalFilter() {
            const searchText = document.getElementById('modalSearchInput').value.toLowerCase();
            const filterSelect = document.getElementById('modalStatusFilter');
            const filterVal = filterSelect ? filterSelect.value.toLowerCase() : 'all';
            
            const isLowStock = document.getElementById('modalStatusFilterLabel').innerText === 'Alert Level:';
            
            const rows = document.querySelectorAll('#modalTableBody tr');
            rows.forEach(row => {
                const cells = Array.from(row.getElementsByTagName('td'));
                
                // Matches text search across all columns
                const matchesSearch = cells.some(c => c.textContent.toLowerCase().includes(searchText));
                
                // Matches status or alert level dropdown
                let matchesFilter = false;
                if (isLowStock) {
                    // Alert level is at index 1
                    const level = cells[1] ? cells[1].textContent.trim().toLowerCase() : '';
                    matchesFilter = (filterVal === 'all' || level === filterVal);
                } else {
                    // Status is at index 8 (since table has 9 columns: 0 to 8)
                    const status = cells[8] ? cells[8].textContent.trim().toLowerCase() : '';
                    matchesFilter = (filterVal === 'all' || status === filterVal);
                }
                
                row.style.display = (matchesSearch && matchesFilter) ? '' : 'none';
            });
        }

        function isCurrentWeek(date) {
            const current = new Date();
            const startOfWeek = new Date(current);
            startOfWeek.setDate(current.getDate() - current.getDay());
            startOfWeek.setHours(0, 0, 0, 0);
            
            const endOfWeek = new Date(startOfWeek);
            endOfWeek.setDate(startOfWeek.getDate() + 6);
            endOfWeek.setHours(23, 59, 59, 999);
            
            return date >= startOfWeek && date <= endOfWeek;
        }

        function buildRequestsTable(requests) {
            if (!requests || requests.length === 0) {
                return '<div class="text-center py-4 text-muted">No matching supply requests found.</div>';
            }
            
            let rowsHtml = '';
            requests.forEach(r => {
                const dateFormatted = new Date(r.date).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
                const delDate = r.delivery_date ? new Date(r.delivery_date).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '-';
                const recDate = r.received_date ? new Date(r.received_date).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '-';
                
                let badgeClass = 'bg-secondary';
                if (r.status === 'Ordered') badgeClass = 'bg-warning text-dark';
                else if (r.status === 'Processing') badgeClass = 'bg-info text-dark';
                else if (r.status === 'Dispatched' || r.status === 'In Transit') badgeClass = 'bg-primary';
                else if (r.status === 'Received' || r.status === 'Delivered') badgeClass = 'bg-success';
                
                rowsHtml += `
                    <tr>
                        <td class="fw-bold">${escapeHtml(r.request_id)}</td>
                        <td>${escapeHtml(r.tracking_id)}</td>
                        <td>${escapeHtml(r.request_to)}</td>
                        <td>${escapeHtml(r.item_name)}</td>
                        <td>${escapeHtml(r.quantity)}</td>
                        <td>${dateFormatted}</td>
                        <td>${delDate}</td>
                        <td>${recDate}</td>
                        <td><span class="badge ${badgeClass}">${escapeHtml(r.status)}</span></td>
                    </tr>
                `;
            });
            
            return `
                <div class="table-responsive">
                    <table class="table table-hover table-striped table-bordered align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Request ID</th>
                                <th>Tracking ID</th>
                                <th>Requested To</th>
                                <th>Item</th>
                                <th>Qty</th>
                                <th>Date</th>
                                <th>Delivery Date</th>
                                <th>Received Date</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="modalTableBody">
                            ${rowsHtml}
                        </tbody>
                    </table>
                </div>
            `;
        }

        function buildLowStockTable(items) {
            if (!items || items.length === 0) {
                return '<div class="text-center py-4 text-muted">No low stock items. All inventory levels are optimal.</div>';
            }
            
            let rowsHtml = '';
            items.forEach(i => {
                const levelClass = i.level === 'Critical' ? 'text-danger fw-bold' : 'text-warning fw-bold';
                rowsHtml += `
                    <tr>
                        <td>${escapeHtml(i.item)}</td>
                        <td class="${levelClass}">${escapeHtml(i.level)}</td>
                        <td class="fw-bold">${escapeHtml(i.stock)}</td>
                    </tr>
                `;
            });
            
            return `
                <div class="table-responsive">
                    <table class="table table-hover table-striped table-bordered align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Item Name</th>
                                <th>Alert Level</th>
                                <th>Current Stock</th>
                            </tr>
                        </thead>
                        <tbody id="modalTableBody">
                            ${rowsHtml}
                        </tbody>
                    </table>
                </div>
            `;
        }

        function escapeHtml(str) {
            if (!str) return '';
            return str.toString()
                .replace(/&/g, "&amp;")
                .replace(/</g, "&lt;")
                .replace(/>/g, "&gt;")
                .replace(/"/g, "&quot;")
                .replace(/'/g, "&#039;");
        }
    </script>

    <!-- Check low stock -->
    <?php
    $low_stock_items = [];

    $query = $conn->prepare("SELECT item_name, stock, reorder_point, unit FROM retail_invetory WHERE inventory_of = ? AND stock < reorder_point");
    $query->bind_param("s", $user_name);
    $query->execute();
    $result = $query->get_result();

    while ($row = $result->fetch_assoc()) {
        $threshold = $row['reorder_point'] * 0.25;

        if ($row['stock'] <= $threshold) {
            $level = 'Critical';
        } else {
            $level = 'Low';
        }

        $low_stock_items[] = [
            'item' => $row['item_name'],
            'stock' => $row['stock'] . ' ' . $row['unit'], // e.g. '5 rolls'
            'level' => $level
        ];
    }

    $query->close();
    ?>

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

    <!-- Stock Insights -->
    <div class="row row-cols-1 row-cols-md-2 g-4">
        <!-- Low Stock Alert -->
        <div class="col">
            <div class="card card-border shadow-sm">
                <div class="card-body p-4">
                    <h5 class="mb-3"><i class="fas fa-exclamation-circle text-warning me-2"></i> Low Stock Alert</h5>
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
        </div>


        <!-- Popular Products -->
        <div class="col">
            <div class="card card-border shadow-sm">
                <div class="card-body p-4">
                    <h5 class="mb-3"><i class="fas fa-shopping-cart text-primary me-2"></i> Popular Products</h5>
                    <p class="text-muted mb-3">Most requested items this month</p>
                    <div class="space-y-3">
                        <?php foreach ($popular_products as $product): ?>
                            <div>
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span
                                        class="text-sm font-medium"><?php echo htmlspecialchars($product['item']); ?></span>
                                    <span
                                        class="text-sm text-muted"><?php echo htmlspecialchars($product['quantity']); ?></span>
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
    </div>
</div>

<!-- Stat Details Modal -->
<div class="modal fade" id="statDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content shadow-lg border-0">
            <div class="modal-header bg-primary text-white" id="statDetailsModalHeader">
                <h5 class="modal-title fw-bold" id="statDetailsModalTitle">Details</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4" id="statDetailsModalBody">
                <!-- Dynamic Table Will Load Here -->
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    window.supplyRequests = <?php echo json_encode($requests_array ?? []); ?>;
    window.lowStockItems = <?php echo json_encode($low_stock_items ?? []); ?>;
</script>

<style>
    .stat-card {
        transition: transform 0.2s, box-shadow 0.2s;
    }
    .stat-card:hover {
        transform: translateY(-3px);
        box-shadow: 0 4px 15px rgba(0,0,0,0.15) !important;
    }

    mark.search-highlight {
        background-color: yellow;
        color: black;
        padding: 0;
        border-radius: 2px;
    }

    .space-y-4>*+* {
        margin-top: 1rem;
    }

    .space-y-3>*+* {
        margin-top: 0.75rem;
    }

    .text-sm {
        font-size: 0.875rem;
    }

    .font-medium {
        font-weight: 500;
    }

    .font-bold {
        font-weight: 700;
    }

    .h-2 {
        height: 0.5rem;
    }
</style>