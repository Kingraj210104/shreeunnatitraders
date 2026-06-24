<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {

    if ($_POST['whatAction'] === 'addItem') {
        $itemName     = trim($_POST['itemName']     ?? '');
        $category     = trim($_POST['category']     ?? '');
        $price        = (float)($_POST['price']     ?? 0);
        $unit         = trim($_POST['unit']         ?? '');
        $stock        = (int)($_POST['stock']       ?? 0);
        $reorderPoint = (int)($_POST['reorderPoint']?? 0);
        $status       = trim($_POST['Status']       ?? '');
        $today        = date("Y-m-d");

        $allowedStatus = ['In stock', 'Low stock', 'Out of stock'];
        if (!in_array($status, $allowedStatus)) {
            echo "<script>alert('Invalid status value.'); window.location.href='store_dashboard.php?page=inventory';</script>";
            exit;
        }

        $conn->begin_transaction();

        try {
            $checkStmt = $conn->prepare(
                "SELECT Id, stock FROM retail_invetory
                 WHERE item_name = ? AND price = ? AND inventory_of = ?
                 LIMIT 1"
            );
            if (!$checkStmt) throw new Exception("Prepare failed [check]: " . $conn->error);
            $checkStmt->bind_param("sds", $itemName, $price, $user_name);
            $checkStmt->execute();
            $existing = $checkStmt->get_result()->fetch_assoc();
            $checkStmt->close();

            if ($existing) {
                $newStock = $existing['stock'] + $stock;
                $updStmt  = $conn->prepare(
                    "UPDATE retail_invetory
                     SET stock = ?, status = ?, last_updated = ?
                     WHERE Id = ? AND inventory_of = ?"
                );
                if (!$updStmt) throw new Exception("Prepare failed [update]: " . $conn->error);
                $updStmt->bind_param("issss", $newStock, $status, $today, $existing['Id'], $user_name);
                if (!$updStmt->execute()) throw new Exception("Update failed: " . $updStmt->error);
                $updStmt->close();

            } else {
                $idResult = $conn->query(
                    "SELECT Id FROM retail_invetory
                     WHERE inventory_of = '$user_name'
                     ORDER BY CAST(SUBSTRING(Id, 6) AS UNSIGNED) DESC
                     LIMIT 1 FOR UPDATE"
                );
                $newNum    = ($idResult && $idRow = $idResult->fetch_assoc()) ? (int)substr($idRow['Id'], 5) + 1 : 1;
                $newItemId = 'ITEM-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

                $insStmt = $conn->prepare(
                    "INSERT INTO retail_invetory
                     (Id, item_name, category, stock, unit, price,
                      last_updated, status, inventory_of, reorder_point)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                if (!$insStmt) throw new Exception("Prepare failed [insert]: " . $conn->error);
                $insStmt->bind_param(
                    "sssisdsssi",
                    $newItemId, $itemName, $category, $stock,
                    $unit, $price, $today, $status, $user_name, $reorderPoint
                );
                if (!$insStmt->execute()) throw new Exception("Insert failed: " . $insStmt->error);
                $insStmt->close();
            }

            $conn->commit();
            echo "<script>window.location.href='store_dashboard.php?page=inventory';</script>";
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            echo "<script>alert('Error: " . addslashes($e->getMessage()) . "');</script>";
            exit;
        }

    } else if ($_POST['whatAction'] === 'editPrice') {
        $itemId   = $_POST['itemId']   ?? '';
        $newPrice = $_POST['newPrice'] ?? 0;

        $stmt = $conn->prepare(
            "UPDATE retail_invetory SET price = ?, last_updated = NOW()
             WHERE Id = ? AND inventory_of = ?"
        );
        $stmt->bind_param("dss", $newPrice, $itemId, $user_name);
        $stmt->execute();
        $stmt->close();
        echo "<script>window.location.href='store_dashboard.php?page=inventory';</script>";
        exit;

    } else if ($_POST['whatAction'] === 'editGstRate') {
        $itemId     = $_POST['itemId']   ?? '';
        $newGstRate = (float)($_POST['newGstRate'] ?? 0);

        $stmt = $conn->prepare(
            "UPDATE retail_invetory SET gst_rate = ?, last_updated = NOW()
             WHERE Id = ? AND inventory_of = ?"
        );
        $stmt->bind_param("dss", $newGstRate, $itemId, $user_name);
        $stmt->execute();
        $stmt->close();
        echo "<script>window.location.href='store_dashboard.php?page=inventory';</script>";
        exit;

    } else if ($_POST['whatAction'] === 'deleteItem') {
        $itemId = $_POST['itemId'] ?? '';

        $stmt = $conn->prepare(
            "DELETE FROM retail_invetory WHERE Id = ? AND inventory_of = ?"
        );
        $stmt->bind_param("ss", $itemId, $user_name);
        $stmt->execute();
        $stmt->close();
        echo "<script>window.location.href='store_dashboard.php?page=inventory';</script>";
        exit;

    } else if ($_POST['whatAction'] === 'requestStock') {
        $itemName  = $_POST['item_Name'] ?? '';
        $itemName = trim(preg_replace('/\s*\(.*?\)\s*/', '', $itemName));
        $category  = $_POST['Category']  ?? '';
        $requestTo = $_POST['request_to']?? '';
        $shopName  = $_POST['shopName']  ?? '';
        $quantity  = (int)($_POST['quantity'] ?? 0);
        $location  = $_POST['location']  ?? '';
        $status    = "Ordered";
        $today     = date("Y-m-d");

        $conn->begin_transaction();

        try {
            $res    = $conn->query(
                "SELECT request_id FROM retail_store_stock_request
                 WHERE requested_by = '$user_name'
                 ORDER BY CAST(SUBSTRING(request_id, 6) AS UNSIGNED) DESC
                 LIMIT 1 FOR UPDATE"
            );
            $newNum       = ($res && $r = $res->fetch_assoc()) ? (int)substr($r['request_id'], 5) + 1 : 1;
            $newRequestId = 'RQST-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

            $res2       = $conn->query(
                "SELECT tracking_id FROM retail_store_stock_request
                 ORDER BY CAST(SUBSTRING(tracking_id, 6) AS UNSIGNED) DESC
                 LIMIT 1 FOR UPDATE"
            );
            $newNum2    = ($res2 && $r2 = $res2->fetch_assoc()) ? (int)substr($r2['tracking_id'], 5) + 1 : 1;
            $newTrackId = 'TRCK-' . str_pad($newNum2, 3, '0', STR_PAD_LEFT);

            $stmt = $conn->prepare(
                "INSERT INTO retail_store_stock_request
                 (date, request_id, tracking_id, request_to, shop_name,
                  item_name, category, quantity, location, requested_by, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
            $stmt->bind_param(
                "sssssssisss",
                $today, $newRequestId, $newTrackId, $requestTo, $shopName,
                $itemName, $category, $quantity, $location, $user_name, $status
            );
            if (!$stmt->execute()) throw new Exception("Insert failed: " . $stmt->error);
            $stmt->close();

            $conn->commit();
            echo "<script>window.location.href='store_dashboard.php?page=inventory';</script>";
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            echo "<script>alert('Error: " . addslashes($e->getMessage()) . "');</script>";
            exit;
        }
    }
}

// Include mock database
require_once 'database.php';

$inventory_items      = get_inventory_items();
$inventory_categories = get_inventory_categories();
$inventory_analytics  = get_inventory_analytics();
$inventory_stats      = get_inventory_stats();
$inventory_activities = get_inventory_activities();

$success_message = '';
$error_message   = '';

$search_query    = isset($_GET['search'])   ? trim($_GET['search']) : '';
$category_filter = isset($_GET['category']) && in_array($_GET['category'], $inventory_categories)
                    ? $_GET['category'] : 'All Categories';
$tab             = isset($_GET['tab'])      && in_array($_GET['tab'], ['all', 'low', 'out'])
                    ? $_GET['tab'] : 'all';

$filtered_items = array_filter($inventory_items, function ($item) use ($search_query, $category_filter, $tab) {
    $matches_search   = empty($search_query) ||
                        stripos($item['id'],       $search_query) !== false ||
                        stripos($item['name'],     $search_query) !== false ||
                        stripos($item['category'], $search_query) !== false;
    $matches_category = $category_filter === 'All Categories' || $item['category'] === $category_filter;
    $matches_tab      = $tab === 'all'
                     || ($tab === 'low' && $item['status'] === 'Low Stock')
                     || ($tab === 'out' && $item['stock'] == 0);
    return $matches_search && $matches_category && $matches_tab;
});
?>
<div class="main-content">
    <h1><i class="fas fa-warehouse text-primary me-2"></i> Store Inventory Management</h1>
    <p class="text-muted">Manage and track your retail store inventory</p>

    <?php if ($success_message): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($success_message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if ($error_message): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($error_message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Add New Item Modal -->
    <div class="modal fade" id="addItem" tabindex="-1" aria-labelledby="addItemLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="store_dashboard.php?page=inventory" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="addItemLabel">Add Item</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">

                        <?php
                        $existingItemsStmt = $conn->prepare(
                            "SELECT item_name, category, price, unit, reorder_point, status
                             FROM retail_invetory
                             WHERE inventory_of = ?
                             ORDER BY item_name ASC"
                        );
                        $existingItemsStmt->bind_param("s", $user_name);
                        $existingItemsStmt->execute();
                        $existingItemsResult = $existingItemsStmt->get_result();
                        $existingItems = [];
                        while ($ei = $existingItemsResult->fetch_assoc()) {
                            if (!isset($existingItems[$ei['item_name']])) {
                                $existingItems[$ei['item_name']] = $ei;
                            }
                        }
                        $existingItemsStmt->close();
                        ?>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Item Name</label>
                            <select class="form-select" id="itemNameSelect" onchange="handleItemSelect(this)" required>
                                <option value="">-- Select an item --</option>
                                <option value="__new__">&#10133; Add New Item</option>
                                <?php foreach ($existingItems as $eiName => $eiData): ?>
                                    <option value="<?= htmlspecialchars($eiName) ?>"
                                        data-category="<?= htmlspecialchars($eiData['category'])      ?>"
                                        data-price="<?=    htmlspecialchars($eiData['price'])         ?>"
                                        data-unit="<?=     htmlspecialchars($eiData['unit'])          ?>"
                                        data-reorder="<?=  htmlspecialchars($eiData['reorder_point']) ?>"
                                        data-status="<?=   htmlspecialchars($eiData['status'])        ?>">
                                        <?= htmlspecialchars($eiName) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <input type="hidden" name="itemName" id="itemNameHidden">

                        <div class="mb-3 d-none" id="newItemNameWrap">
                            <label class="form-label fw-semibold">New Item Name</label>
                            <input type="text" class="form-control" id="newItemNameInput"
                                   placeholder="Type the new item name...">
                            <small class="text-muted">This item does not exist yet — a brand new entry will be created.</small>
                        </div>

                        <div class="alert alert-info py-2 px-3 d-none" id="existingItemNotice">
                            <i class="fas fa-info-circle me-1"></i>
                            Fields pre-filled from existing record. Stock entered will be
                            <strong>added</strong> to current stock. Changing the price will
                            create a <strong>new entry</strong>.
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Category</label>
                            <input type="text" class="form-control" name="category" id="addCategory" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Price</label>
                            <input type="number" step="0.01" class="form-control" name="price" id="addPrice" required>
                            <small class="text-muted">
                                Same name + same price → stock added to existing entry.
                                Different price → new entry created.
                            </small>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Unit</label>
                            <select name="unit" class="form-select" id="addUnit">
                                <option value="PCS">PCS</option>
                                <option value="KG">KG</option>
                                <option value="BOX">BOX</option>
                                <option value="SET">SET</option>
                                <option value="mm">mm</option>
                                <option value="cm">cm</option>
                                <option value="in">in</option>
                                <option value="ft">ft</option>
                                <option value="m">m</option>
                                <option value="sq ft">sq ft</option>
                                <option value="sq m">sq m</option>
                                <option value="sq yd">sq yd</option>
                                <option value="ac">ac</option>
                                <option value="ha">ha</option>
                                <option value="mg">mg</option>
                                <option value="g">g</option>
                                <option value="lb">lb</option>
                                <option value="q">q</option>
                                <option value="t">t</option>
                                <option value="ml">ml</option>
                                <option value="L">L</option>
                                <option value="sec">sec</option>
                                <option value="min">min</option>
                                <option value="hr">hr</option>
                                <option value="PKT">PKT</option>
                                <option value="BDL">BDL</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Stock to Add</label>
                            <input type="number" class="form-control" name="stock" min="1" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Reorder Point</label>
                            <input type="number" class="form-control" name="reorderPoint" id="addReorder" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Status</label>
                            <select class="form-select" name="Status" id="addStatus" required>
                                <option value="In stock">In stock</option>
                                <option value="Low stock">Low stock</option>
                                <option value="Out of stock">Out of stock</option>
                            </select>
                        </div>

                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="addItemSubmitBtn"
                                name="whatAction" value="addItem" onclick="return prepareItemName()">Add</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Request Stock Modal -->
    <div class="modal fade" id="requestStock" tabindex="-1" aria-labelledby="requestStockLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="store_dashboard.php?page=inventory" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="requestStockLabel">Request Stock</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Request to</label>
                            <select class="form-select" name="request_to" required>
                                <option value="">Select</option>
                                <?php
                                $res = $conn->query("SELECT user_name FROM users WHERE user_type IN ('Admin','Factory','Vendor')");
                                while ($r = $res->fetch_assoc()) {
                                    echo "<option>" . htmlspecialchars($r['user_name']) . "</option>";
                                }
                                ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Shop Name</label>
                            <input type="text" class="form-control" name="shopName" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Item Name</label>
                            <select class="form-select" name="item_Name" id="requestItemSelect"
                                    onchange="fillRequestCategory(this)" required>
                                <option value="">Select Item</option>
                                <?php
                                // Fetch item_name AND category so we can embed category as data attribute
                                $res = $conn->query(
                                    "SELECT item_name, category
                                     FROM retail_invetory
                                     WHERE inventory_of = '$user_name'
                                     ORDER BY item_name ASC"
                                );
                                while ($r = $res->fetch_assoc()) {
                                    echo '<option value="' . htmlspecialchars($r['item_name']) . '"'
                                       . ' data-category="' . htmlspecialchars($r['category']) . '">'
                                       . htmlspecialchars($r['item_name'])
                                       . '</option>';
                                }
                                ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Category</label>
                            <!-- Auto-filled when an item is selected; user can still override -->
                            <input type="text" class="form-control" name="Category" id="requestCategory"
                                   placeholder="Auto-filled from selected item" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Quantity</label>
                            <input type="number" class="form-control" name="quantity" min="1" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Location</label>
                            <input type="text" class="form-control" name="location" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" name="whatAction" value="requestStock">Request Stock</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Price Modal -->
    <div class="modal fade" id="editPriceModal" tabindex="-1" aria-labelledby="editPriceLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="store_dashboard.php?page=inventory" class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editPriceLabel">Edit Item Price</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="whatAction" value="editPrice">
                    <input type="hidden" name="itemId" id="editItemId">
                    <div class="mb-3">
                        <label class="form-label">Item</label>
                        <input type="text" class="form-control" id="editItemName" readonly>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">New Price</label>
                        <input type="number" step="0.01" class="form-control" id="newPrice" name="newPrice" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary">Update Price</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit GST Rate Modal -->
    <div class="modal fade" id="editGstModal" tabindex="-1" aria-labelledby="editGstLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="store_dashboard.php?page=inventory" class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editGstLabel">Edit GST Rate</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="whatAction" value="editGstRate">
                    <input type="hidden" name="itemId" id="editGstItemId">
                    <div class="mb-3">
                        <label class="form-label">Item</label>
                        <input type="text" class="form-control" id="editGstItemName" readonly>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">GST Rate (%)</label>
                        <select class="form-select" id="newGstRate" name="newGstRate" required>
                            <option value="0">0%</option>
                            <option value="5">5%</option>
                            <option value="12">12%</option>
                            <option value="18">18%</option>
                            <option value="28">28%</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary">Update GST Rate</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Search and Actions -->
    <div class="d-flex flex-column flex-md-row gap-3 align-items-md-center justify-content-between mb-4">
        <div class="flex-grow-1">
            <div class="input-group">
                <span class="input-group-text bg-light border-end-0"><i class="fas fa-search"></i></span>
                <input type="text" id="searchInput" class="form-control border-start-0" placeholder="Search inventory...">
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addItem">
                <i class="fas fa-plus-circle me-1"></i> Add New Item
            </button>
            <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#requestStock">
                <i class="fas fa-truck me-1"></i> Request Stock
            </button>
            <button class="btn btn-outline-primary btn-sm" onclick="exportTableToCSV()">
                <i class="fas fa-download me-1"></i> Export
            </button>
        </div>
    </div>

    <!-- Tabs -->
    <div class="card card-border shadow-sm mb-4">
        <div class="card-body p-4">
            <ul class="nav nav-tabs">
                <li class="nav-item">
                    <a href="?page=inventory&tab=all" class="nav-link <?= $tab === 'all' ? 'active' : '' ?>">All Items</a>
                </li>
                <li class="nav-item">
                    <a href="?page=inventory&tab=low" class="nav-link <?= $tab === 'low' ? 'active' : '' ?>">Low Stock</a>
                </li>
                <li class="nav-item">
                    <a href="?page=inventory&tab=out" class="nav-link <?= $tab === 'out' ? 'active' : '' ?>">Out of Stock</a>
                </li>
            </ul>
        </div>
    </div>

    <?php
    $hasDeletePermission = false;
    $permStmt = $conn->prepare("SELECT Permission FROM user_management WHERE User_Name = ?");
    $permStmt->bind_param("s", $user_name);
    $permStmt->execute();
    $permRow = $permStmt->get_result()->fetch_assoc();
    $permStmt->close();
    if ($permRow) {
        $perms = json_decode($permRow['Permission'], true);
        $hasDeletePermission = is_array($perms) && in_array('Delete', $perms);
    }
    ?>

    <!-- All Items Tab -->
    <?php if ($tab === 'all'): ?>
        <div class="card card-border shadow-sm mb-4">
            <div class="card-body p-4">
                <h5 class="mb-3">Inventory Items</h5>
                <p class="text-muted mb-3">Manage all your store inventory items</p>
                <div class="table-responsive">
                    <table class="table table-bordered table-hover" id="supplyTable">
                        <thead>
                            <tr>
                                <th>ID</th><th>Item Name</th><th>Category</th>
                                <th>Stock</th><th>Price</th><th>Last Updated</th>
                                <th>Status</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php
                        $result = $conn->query("SELECT * FROM retail_invetory WHERE inventory_of = '$user_name' ORDER BY Id DESC");
                        if ($result && $result->num_rows > 0) {
                            while ($row = $result->fetch_assoc()) {
                                $priceValue = $row['price'] ?? 0;
                                $gstRateValue = (int)($row['gst_rate'] ?? 0);
                                echo "<tr>";
                                echo "<td>" . htmlspecialchars($row['Id'])          . "</td>";
                                echo "<td>" . htmlspecialchars($row['item_name'])   . "</td>";
                                echo "<td>" . htmlspecialchars($row['category'])    . "</td>";
                                echo "<td>" . htmlspecialchars($row['stock'])       . "</td>";
                                echo "<td>₹" . number_format((float)$priceValue, 2, '.', ',') . "/" . htmlspecialchars($row['unit']) . " <span class='badge bg-info'>" . $gstRateValue . "% GST</span></td>";
                                echo "<td>" . date('d-M-Y', strtotime($row['last_updated'])) . "</td>";
                                echo "<td>" . htmlspecialchars($row['status'])      . "</td>";
                                echo '<td><div class="d-flex gap-1">
                                    <button class="btn btn-outline-primary btn-sm"
                                        data-bs-toggle="modal" data-bs-target="#editPriceModal"
                                        data-id="'    . htmlspecialchars($row['Id'])        . '"
                                        data-name="'  . htmlspecialchars($row['item_name']) . '"
                                        data-price="' . htmlspecialchars($row['price'])     . '"
                                        title="Edit Price">
                                        <i class="fa-regular fa-pen-to-square"></i>
                                    </button>
                                    <button class="btn btn-outline-info btn-sm"
                                        data-bs-toggle="modal" data-bs-target="#editGstModal"
                                        data-id="'    . htmlspecialchars($row['Id'])        . '"
                                        data-name="'  . htmlspecialchars($row['item_name']) . '"
                                        data-gst="'   . $gstRateValue                       . '"
                                        title="Edit GST Rate">
                                        <i class="fa-solid fa-percent"></i>
                                    </button>';
                                if ($hasDeletePermission) {
                                    echo '<form method="POST" action="store_dashboard.php?page=inventory" style="display:inline;">
                                        <input type="hidden" name="whatAction" value="deleteItem">
                                        <input type="hidden" name="itemId" value="' . htmlspecialchars($row['Id']) . '">
                                        <button type="submit" class="btn btn-outline-danger btn-sm"
                                            onclick="return confirm(\'Delete this item?\')">
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                    </form>';
                                }
                                echo '</div></td></tr>';
                            }
                        } else {
                            echo "<tr><td colspan='8' class='text-center'>No items found</td></tr>";
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'low'): ?>
        <div class="card card-border shadow-sm mb-4">
            <div class="card-body p-4">
                <h5 class="mb-3">Low Stock Items</h5>
                <p class="text-muted mb-3">Items that need to be restocked soon</p>
                <div class="table-responsive">
                    <table class="table table-bordered table-hover" id="inventoryTable">
                        <thead>
                            <tr>
                                <th>ID</th><th>Item Name</th><th>Category</th>
                                <th>Current Stock</th><th>Reorder Point</th><th>Price</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php
                        $result = $conn->query("SELECT * FROM retail_invetory WHERE inventory_of = '$user_name' AND stock <= reorder_point AND stock > 0 ORDER BY Id DESC");
                        if ($result && $result->num_rows > 0) {
                            while ($row = $result->fetch_assoc()) {
                                $priceValue = $row['price'] ?? 0;
                                echo "<tr>
                                    <td>" . htmlspecialchars($row['Id'])           . "</td>
                                    <td>" . htmlspecialchars($row['item_name'])    . "</td>
                                    <td>" . htmlspecialchars($row['category'])     . "</td>
                                    <td class='text-danger'>" . htmlspecialchars($row['stock']) . "</td>
                                    <td>" . htmlspecialchars($row['reorder_point']). "</td>
                                    <td>₹" . number_format((float)$priceValue, 2, '.', ',')  . "/" . htmlspecialchars($row['unit']) . "</td>
                                    <td><button class='btn btn-outline-primary btn-sm' data-bs-toggle='modal' data-bs-target='#requestStock'>
                                        <i class='fas fa-truck me-1'></i> Order Now
                                    </button></td>
                                </tr>";
                            }
                        } else {
                            echo "<tr><td colspan='7' class='text-center'>No low stock items</td></tr>";
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    <?php elseif ($tab === 'out'): ?>
        <div class="card card-border shadow-sm mb-4">
            <div class="card-body p-4">
                <h5 class="mb-3">Out of Stock Items</h5>
                <p class="text-muted mb-3">Items that need immediate attention</p>
                <div class="table-responsive">
                    <table class="table table-bordered table-hover" id="outofStock">
                        <thead>
                            <tr>
                                <th>ID</th><th>Item Name</th><th>Category</th>
                                <th>Current Stock</th><th>Reorder Point</th><th>Price</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php
                        $result = $conn->query("SELECT * FROM retail_invetory WHERE inventory_of = '$user_name' AND stock = 0 ORDER BY Id DESC");
                        if ($result && $result->num_rows > 0) {
                            while ($row = $result->fetch_assoc()) {
                                echo "<tr>
                                    <td>" . htmlspecialchars($row['Id'])           . "</td>
                                    <td>" . htmlspecialchars($row['item_name'])    . "</td>
                                    <td>" . htmlspecialchars($row['category'])     . "</td>
                                    <td class='text-danger'>" . htmlspecialchars($row['stock']) . "</td>
                                    <td>" . htmlspecialchars($row['reorder_point']). "</td>
                                    <td>₹" . number_format((float)$row['price'], 2, '.', ',') . "/" . htmlspecialchars($row['unit']) . "</td>
                                    <td><button class='btn btn-outline-primary btn-sm' data-bs-toggle='modal' data-bs-target='#requestStock'>
                                        <i class='fas fa-truck me-1'></i> Order Now
                                    </button></td>
                                </tr>";
                            }
                        } else {
                            echo "<tr><td colspan='7' class='text-center'>No out of stock items</td></tr>";
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Stock Level Summary + Statistics -->
    <div class="row row-cols-1 row-cols-lg-2 g-4 mb-4">
        <div class="col">
            <div class="card card-border shadow-sm">
                <div class="card-body p-4">
                    <h5 class="mb-3">Stock Level Summary</h5>
                    <?php
                    $stmt = $conn->prepare("SELECT item_name, stock, reorder_point FROM retail_invetory WHERE inventory_of = ?");
                    $stmt->bind_param("s", $user_name);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    while ($row = $result->fetch_assoc()) {
                        $itemName     = htmlspecialchars($row['item_name']);
                        $stock        = (int)$row['stock'];
                        $reorderPoint = (int)$row['reorder_point'];
                        $maxStock     = max($reorderPoint * 2, 1);
                        $percentage   = min(100, ($stock / $maxStock) * 100);
                    ?>
                        <div class="mb-2">
                            <div class="d-flex justify-content-between">
                                <span><?= $itemName ?></span>
                                <span><?= $stock ?> unit</span>
                            </div>
                            <div class="progress bg-light">
                                <div class="progress-bar bg-primary" style="width: <?= $percentage ?>%"></div>
                                <div class="progress-bar bg-warning" style="width: <?= 100 - $percentage ?>%"></div>
                            </div>
                        </div>
                    <?php } $stmt->close(); ?>
                </div>
            </div>
        </div>

        <?php
        $stmt1 = $conn->prepare("SELECT SUM(stock) AS total FROM retail_invetory WHERE inventory_of = ?");
        $stmt1->bind_param("s", $user_name); $stmt1->execute();
        $totalItems = $stmt1->get_result()->fetch_assoc()['total'] ?? 0; $stmt1->close();

        $stmt2 = $conn->prepare("SELECT COUNT(*) AS lowStock FROM retail_invetory WHERE inventory_of = ? AND stock <= reorder_point");
        $stmt2->bind_param("s", $user_name); $stmt2->execute();
        $lowStockItems = $stmt2->get_result()->fetch_assoc()['lowStock'] ?? 0; $stmt2->close();

        $stmt3 = $conn->prepare("SELECT COUNT(*) AS transit FROM retail_store_stock_request WHERE requested_by = ? AND status = 'Ordered'");
        $stmt3->bind_param("s", $user_name); $stmt3->execute();
        $itemsInTransit = $stmt3->get_result()->fetch_assoc()['transit'] ?? 0; $stmt3->close();

        $stmt4 = $conn->prepare("SELECT SUM(stock * price) AS totalValue FROM retail_invetory WHERE inventory_of = ?");
        $stmt4->bind_param("s", $user_name); $stmt4->execute();
        $inventoryValue = '₹' . number_format((float)($stmt4->get_result()->fetch_assoc()['totalValue'] ?? 0), 2); $stmt4->close();
        ?>

        <div class="col">
            <div class="card card-border shadow-sm">
                <div class="card-body p-4">
                    <h5 class="mb-3">Inventory Statistics</h5>
                    <div class="row row-cols-1 row-cols-md-2 g-4">
                        <div class="col">
                            <div class="bg-primary-subtle p-3 rounded">
                                <h6 class="text-primary mb-1">Total Stock Units</h6>
                                <p class="fs-4 fw-bold"><?= htmlspecialchars((string)$totalItems) ?></p>
                            </div>
                        </div>
                        <div class="col">
                            <div class="bg-success-subtle p-3 rounded">
                                <h6 class="text-success mb-1">Requested Items</h6>
                                <p class="fs-4 fw-bold"><?= htmlspecialchars((string)$itemsInTransit) ?></p>
                            </div>
                        </div>
                        <div class="col" style="cursor: pointer;" onclick="window.location.href='?page=inventory&tab=low'">
                            <div class="bg-warning-subtle p-3 rounded">
                                <h6 class="text-warning mb-1">Low Stock Items</h6>
                                <p class="fs-4 fw-bold"><?= htmlspecialchars((string)$lowStockItems) ?></p>
                                <p class="text-muted small">Need reordering soon</p>
                            </div>
                        </div>
                        <div class="col">
                            <div class="bg-purple-subtle p-3 rounded">
                                <h6 class="mb-1">Inventory Value</h6>
                                <p class="fs-4 fw-bold"><?= htmlspecialchars($inventoryValue) ?></p>
                                <p class="small">At retail prices</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
    mark.search-highlight { background-color: yellow; color: black; padding: 0; border-radius: 2px; }
    .bg-purple-subtle { background-color: #6f42c1 !important; color: #fff; }
</style>

<script>
    // Search
    document.getElementById('searchInput').addEventListener('input', function () {
        const q    = this.value.toLowerCase();
        const rows = document.querySelectorAll('#supplyTable tbody tr, #inventoryTable tbody tr, #outofStock tbody tr');
        rows.forEach(row => {
            row.style.display = Array.from(row.cells).some(c => c.textContent.toLowerCase().includes(q)) ? '' : 'none';
        });
    });

    // Export CSV
    function exportTableToCSV(filename = 'inventory.csv') {
        const table = document.querySelector('#supplyTable, #inventoryTable, #outofStock');
        if (!table) return;
        const csv = Array.from(table.querySelectorAll('tr'))
            .map(row => Array.from(row.querySelectorAll('th, td')).map(c => `"${c.innerText.trim()}"`).join(','))
            .join('\n');
        const link  = document.createElement('a');
        link.href     = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
        link.download = filename;
        link.click();
        URL.revokeObjectURL(link.href);
    }

    /**
     * Auto-fills the Category field in the Request Stock modal
     * when the user selects an item from the dropdown.
     * The user can still override it manually afterwards.
     */
    function fillRequestCategory(sel) {
        const category = sel.options[sel.selectedIndex]?.getAttribute('data-category') ?? '';
        document.getElementById('requestCategory').value = category;
    }

    // Reset Request Stock modal category when it reopens
    document.addEventListener('DOMContentLoaded', function () {
        document.getElementById('requestStock').addEventListener('show.bs.modal', function () {
            document.getElementById('requestItemSelect').value = '';
            document.getElementById('requestCategory').value  = '';
        });

        // Edit Price modal pre-fill
        document.getElementById('editPriceModal').addEventListener('show.bs.modal', function (e) {
            const btn = e.relatedTarget;
            document.getElementById('editItemId').value   = btn.getAttribute('data-id')    || '';
            document.getElementById('editItemName').value = btn.getAttribute('data-name')  || '';
            document.getElementById('newPrice').value     = btn.getAttribute('data-price') || '';
        });

        // Edit GST Rate modal pre-fill
        document.getElementById('editGstModal').addEventListener('show.bs.modal', function (e) {
            const btn = e.relatedTarget;
            document.getElementById('editGstItemId').value   = btn.getAttribute('data-id')   || '';
            document.getElementById('editGstItemName').value = btn.getAttribute('data-name') || '';
            document.getElementById('newGstRate').value     = parseInt(btn.getAttribute('data-gst')) || 0;
        });

        // Reset Add Item modal every time it opens
        document.getElementById('addItem').addEventListener('show.bs.modal', function () {
            document.getElementById('itemNameSelect').value   = '';
            document.getElementById('itemNameHidden').value   = '';
            document.getElementById('newItemNameInput').value = '';
            document.getElementById('newItemNameWrap').classList.add('d-none');
            document.getElementById('existingItemNotice').classList.add('d-none');
            document.getElementById('addCategory').value  = '';
            document.getElementById('addPrice').value     = '';
            document.getElementById('addReorder').value   = '';
            document.getElementById('addUnit').selectedIndex   = 0;
            document.getElementById('addStatus').selectedIndex = 0;
        });
    });

    function handleItemSelect(sel) {
        const val          = sel.value;
        const newWrap      = document.getElementById('newItemNameWrap');
        const notice       = document.getElementById('existingItemNotice');
        const hiddenInput  = document.getElementById('itemNameHidden');
        const newNameInput = document.getElementById('newItemNameInput');

        if (val === '__new__') {
            newWrap.classList.remove('d-none');
            notice.classList.add('d-none');
            newNameInput.focus();
            hiddenInput.value = '';
            document.getElementById('addCategory').value       = '';
            document.getElementById('addPrice').value          = '';
            document.getElementById('addReorder').value        = '';
            document.getElementById('addUnit').selectedIndex   = 0;
            document.getElementById('addStatus').selectedIndex = 0;

        } else if (val === '') {
            newWrap.classList.add('d-none');
            notice.classList.add('d-none');
            hiddenInput.value = '';

        } else {
            newWrap.classList.add('d-none');
            notice.classList.remove('d-none');
            hiddenInput.value = val;

            const opt    = sel.options[sel.selectedIndex];
            const unit   = opt.getAttribute('data-unit')   || 'PCS';
            const status = opt.getAttribute('data-status') || 'In stock';

            document.getElementById('addCategory').value = opt.getAttribute('data-category') || '';
            document.getElementById('addPrice').value    = opt.getAttribute('data-price')    || '';
            document.getElementById('addReorder').value  = opt.getAttribute('data-reorder')  || '';

            const unitSel = document.getElementById('addUnit');
            for (let i = 0; i < unitSel.options.length; i++) {
                if (unitSel.options[i].value === unit) { unitSel.selectedIndex = i; break; }
            }

            const statusSel = document.getElementById('addStatus');
            for (let i = 0; i < statusSel.options.length; i++) {
                if (statusSel.options[i].value === status) { statusSel.selectedIndex = i; break; }
            }
        }
    }

    function prepareItemName() {
        const sel      = document.getElementById('itemNameSelect');
        const hidden   = document.getElementById('itemNameHidden');
        const newInput = document.getElementById('newItemNameInput');

        if (sel.value === '__new__') {
            const typed = newInput.value.trim();
            if (!typed) {
                alert('Please enter a name for the new item.');
                newInput.focus();
                return false;
            }
            hidden.value = typed;
        } else if (sel.value === '') {
            alert('Please select an item or choose "Add New Item".');
            sel.focus();
            return false;
        } else {
            hidden.value = sel.value;
        }
        return true;
    }
</script>