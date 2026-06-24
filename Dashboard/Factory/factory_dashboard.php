<?php
session_start();
ob_start();
if (!(isset($_SESSION["uid"]) && isset($_SESSION["user_type"]) && isset($_SESSION["session_id"]))) {
    header("location:../../login.php");
    exit;
} else {
    if (in_array($_SESSION["user_type"], ['Faculty', 'Store', 'Vendor'])) {
        header("location:../index.php");
        exit;

    } else if (!($_SESSION["user_type"] == 'Factory')) {
        header("location:../../login.php");
        exit;
    }
}

$page = isset($_GET['page']) ? $_GET['page'] : 'dashboard';

include '../../_conn.php';
$user_name = $_SESSION['user_name'];

// --- SMART IDENTITY LOOKUP ---
$factory_identity = $user_name;
$identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$identity_stmt->bind_param("s", $user_name);
$identity_stmt->execute();
$identity_res = $identity_stmt->get_result();
if ($iRow = $identity_res->fetch_assoc()) {
    $factory_identity = $iRow['factory_name'];
}
$identity_stmt->close();
// -----------------------------

// --- Early JSON API Interception ---
// If this is an AJAX JSON POST, route directly to the handler file and exit
// BEFORE any HTML is output. This prevents the full page shell from corrupting JSON responses.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    $allowed_api_pages = ['purchase_bill', 'raw_materials', 'inventory', 'production', 'billing_system', 'vendors', 'expenses', 'supply_management', 'payments'];
    if (in_array($page, $allowed_api_pages)) {
        ini_set('display_errors', 0);
        $hasDeletePermission = isset($_SESSION['hasDeletePermission']) ? $_SESSION['hasDeletePermission'] : true;
        include $page . '.php';
        exit;
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Factory Dashboard - Unnati Factory</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.5/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="../../public/css/styles.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">

    <style>
        body {
            font-family: sans-serif;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            color: #333;
        }
    </style>
</head>

<body class="bg-secondary bg-opacity-10">
    <?php
    include '_factory_nav.php';
    ?>
    <main>
        <?php if ($page === 'dashboard'): ?>
            <h1>Dashboard</h1>
            <p>Welcome back to your business management dashboard</p>

            <?php
            $stmt_prod = $conn->prepare("SELECT COUNT(*) as count FROM factory_production WHERE created_for=? OR created_for=?");
            $stmt_prod->bind_param("ss", $user_name, $factory_identity);
            $stmt_prod->execute();
            $production = $stmt_prod->get_result()->fetch_assoc()['count'];
            $stmt_prod->close();

            $pendingVal = 'Ordered';
            $stmt_pend = $conn->prepare("SELECT COUNT(*) as count FROM retail_store_stock_request WHERE status=? AND (request_to=? OR request_to=?)");
            $stmt_pend->bind_param("sss", $pendingVal, $user_name, $factory_identity);
            $stmt_pend->execute();
            $pending = $stmt_pend->get_result()->fetch_assoc()['count'];
            $stmt_pend->close();

            // Get total stock value (current month)
            $totalValueSql = "
                SELECT SUM(fs.value) AS total_value
                FROM factory_stock fs
                INNER JOIN (
                    SELECT item_name, MAX(stock_id) AS max_stock_id
                    FROM factory_stock
                    WHERE created_for = ? OR created_for = ?
                    GROUP BY item_name
                ) latest ON fs.item_name = latest.item_name AND fs.stock_id = latest.max_stock_id
                WHERE fs.created_for = ? OR fs.created_for = ?
            ";
            $stmt_total = $conn->prepare($totalValueSql);
            $stmt_total->bind_param("ssss", $user_name, $factory_identity, $user_name, $factory_identity);
            $stmt_total->execute();
            $totalValueResult = $stmt_total->get_result();

            $totalValue = 0;
            if ($totalValueResult->num_rows > 0) {
                $row = $totalValueResult->fetch_assoc();
                $totalValue = $row['total_value'] ?? 0;
            }
            $stmt_total->close();

            $stmt_work = $conn->prepare("SELECT COUNT(*) as count FROM factory_workers WHERE created_for = ? OR created_for = ?");
            $stmt_work->bind_param("ss", $user_name, $factory_identity);
            $stmt_work->execute();
            $worker = $stmt_work->get_result()->fetch_assoc()['count'];
            $stmt_work->close();
            ?>

            <div class="row g-3 mb-4">
                <!-- Metrics Row -->
                <div class="row g-3">
                    <div class="col-sm-6 col-lg-3">
                        <div class="card p-3 border-start border-3 border-primary">
                            <h6>Today's Production</h6>
                            <h3><?= $production ?></h3>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <div class="card p-3 border-start border-3 border-success">
                            <h6>Pending Orders</h6>
                            <h3><?= $pending ?></h3>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <div class="card p-3 border-start border-3 border-warning">
                            <h6>Total Stock Value</h6>
                            <h3>₹<?php echo number_format($totalValue, 2); ?></h3>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3">
                        <div class="card p-3 border-start border-3 border-info">
                            <h6>Total Workers</h6>
                            <h3><?= $worker ?></h3>
                        </div>
                    </div>
                </div>
            </div>

            <style>
            .dashboard-card { transition: all 0.3s ease; border: none; border-radius: 12px; cursor: pointer; text-decoration: none; }
            .dashboard-card:hover { transform: translateY(-3px); box-shadow: 0 8px 15px rgba(0,0,0,0.1); }
            .card-icon-wrapper { width: 44px; height: 44px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; margin-bottom: 12px; }
            </style>
            <div class="mb-4">
                <h5 class="fw-bold mb-3 text-secondary">Quick Actions</h5>
                <div class="row g-3">
                    <div class="col-6 col-md-4 col-lg-2">
                        <div class="card dashboard-card bg-white h-100 p-3 shadow-sm border" data-bs-toggle="modal" data-bs-target="#scheduleModal">
                            <div class="card-icon-wrapper bg-primary bg-opacity-10 text-primary"><i class="bi bi-calendar-plus"></i></div>
                            <h6 class="fw-bold mb-0 text-dark">Production</h6><span class="text-muted small">Schedule</span>
                        </div>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <div class="card dashboard-card bg-white h-100 p-3 shadow-sm border" data-bs-toggle="modal" data-bs-target="#addMaterialModal">
                            <div class="card-icon-wrapper bg-success bg-opacity-10 text-success"><i class="bi bi-box-seam"></i></div>
                            <h6 class="fw-bold mb-0 text-dark">Materials</h6><span class="text-muted small">Add Stock</span>
                        </div>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <div class="card dashboard-card bg-white h-100 p-3 shadow-sm border" data-bs-toggle="modal" data-bs-target="#addWorkerModal">
                            <div class="card-icon-wrapper bg-warning bg-opacity-10 text-warning"><i class="bi bi-person-plus"></i></div>
                            <h6 class="fw-bold mb-0 text-dark">Worker</h6><span class="text-muted small">Add Staff</span>
                        </div>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <a href="factory_dashboard.php?page=billing_system" class="card dashboard-card bg-white h-100 p-3 shadow-sm border" style="text-decoration:none;">
                            <div class="card-icon-wrapper bg-info bg-opacity-10 text-info"><i class="bi bi-receipt"></i></div>
                            <h6 class="fw-bold mb-0 text-dark">Invoice</h6><span class="text-muted small">New Billing</span>
                        </a>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <a href="factory_dashboard.php?page=expenses" class="card dashboard-card bg-white h-100 p-3 shadow-sm border" style="text-decoration:none;">
                            <div class="card-icon-wrapper bg-danger bg-opacity-10 text-danger"><i class="bi bi-cash-coin"></i></div>
                            <h6 class="fw-bold mb-0 text-dark">Expense</h6><span class="text-muted small">Log Outflow</span>
                        </a>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <a href="factory_dashboard.php?page=inventory&trigger=addProduct" class="card dashboard-card bg-white h-100 p-3 shadow-sm border" style="text-decoration:none;">
                            <div class="card-icon-wrapper bg-dark bg-opacity-10 text-dark"><i class="bi bi-box-seam-fill"></i></div>
                            <h6 class="fw-bold mb-0 text-dark">Product</h6><span class="text-muted small">Register</span>
                        </a>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <a href="factory_dashboard.php?page=reports" class="card dashboard-card bg-white h-100 p-3 shadow-sm border" style="text-decoration:none;">
                            <div class="card-icon-wrapper bg-secondary bg-opacity-10 text-secondary"><i class="bi bi-graph-up"></i></div>
                            <h6 class="fw-bold mb-0 text-dark">Reports</h6><span class="text-muted small">Analytics</span>
                        </a>
                    </div>
                </div>
            </div>
            
            <div class="modals-container">

                <div class="modal fade" id="scheduleModal" tabindex="-1" aria-labelledby="scheduleModalLabel"
                    aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <form action="production.php" method="POST">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="scheduleModalLabel">Add Production Schedule</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"
                                        aria-label="Close"></button>
                                </div>

                                <div class="modal-body">

                                    <div class="mb-3">
                                        <label for="productInput" class="form-label">Product *</label>
                                        <select class="form-select" id="productInput" name="productInput" required>
                                            <option value="">-- Select Product --</option>
                                            <?php
                                            $stmt_prod_list = $conn->prepare("SELECT productName FROM factory_product WHERE (created_for = ? OR created_for = ?) ORDER BY productName");
                                            $stmt_prod_list->bind_param("ss", $user_name, $factory_identity);
                                            $stmt_prod_list->execute();
                                            $prod_query = $stmt_prod_list->get_result();
                                            if ($prod_query) {
                                                while ($pRow = $prod_query->fetch_assoc()) {
                                                    echo '<option value="' . htmlspecialchars($pRow['productName']) . '">' . htmlspecialchars($pRow['productName']) . '</option>';
                                                }
                                            }
                                            $stmt_prod_list->close();
                                            ?>
                                        </select>
                                    </div>
                                    <div class="mb-3">
                                        <label for="quantityInput" class="form-label">Quantity</label>
                                        <input type="number" class="form-control" id="quantityInput" name="quantityInput"
                                            required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="unit" class="form-label">Per Unit</label>
                                        <input type="text" class="form-control" id="unit" name="unit" required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="startDateInput" class="form-label">Start Date</label>
                                        <input type="date" class="form-control" id="startDateInput" name="startDateInput"
                                            required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="endDateInput" class="form-label">End Date</label>
                                        <input type="date" class="form-control" id="endDateInput" name="endDateInput"
                                            required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="statusInput" class="form-label">Status</label>
                                        <select class="form-select" id="statusInput" name="statusInput" required>
                                            <option selected disabled value="">Choose...</option>
                                            <option value="Pending">Pending</option>
                                            <option value="Scheduled">Scheduled</option>
                                            <option value="Completed">Completed</option>
                                        </select>
                                    </div>

                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary"
                                            data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-primary" name="whatAction"
                                            value="addProduction">Save</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                <!-- Material Modal Follows -->

                <?php
                // Get names for Add expense form dropdown
                $itemSql = "SELECT DISTINCT addedBy FROM factory_expenses ORDER BY addedBy";
                $itemResult = $conn->query($itemSql);
                $items = [];
                if ($itemResult->num_rows > 0) {
                    while ($row = $itemResult->fetch_assoc()) {
                        $items[] = $row['addedBy'];
                    }
                }
                ?>
                <?php
                // Get names for Add expense form dropdown
                $unitSql = "SELECT DISTINCT unit FROM factory_raw_material ORDER BY unit";
                $unitResult = $conn->query($unitSql);
                $units = [];
                if ($unitResult->num_rows > 0) {
                    while ($row = $unitResult->fetch_assoc()) {
                        $units[] = $row['unit'];
                    }
                }
                ?>

                <!-- Modal Structure -->
                <div class="modal fade" id="addMaterialModal" tabindex="-1" aria-labelledby="addMaterialModalLabel"
                    aria-hidden="true">
                    <div class="modal-dialog modal-lg modal-dialog-centered">
                        <div class="modal-content shadow-lg border-0 rounded-4">
                            <!-- Modal Header -->
                            <div class="modal-header">
                                <h5 class="modal-title" id="addMaterialModalLabel">Add Materials</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <!-- Modal Body -->
                            <div class="modal-body p-4">
                                <!-- Form to add materials -->
                                <form action="raw_materials.php" method="POST">
                                    <h6 class="text-uppercase text-muted small fw-bold mb-3">Item Details</h6>
                                    <div class="row g-3">
                                        <div class="col-md-6 mb-3">
                                            <label for="materialName" class="form-label fw-semibold">Material Name <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control bg-light border-0" id="materialName" name="materialName"
                                                required placeholder="e.g. Polyethylene">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label for="category" class="form-label fw-semibold">Category <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control bg-light border-0" id="category" name="category" required placeholder="e.g. Raw Material">
                                        </div>
                                    </div>
                                    <div class="row g-3">
                                        <div class="col-md-6 mb-3">
                                            <label for="createdBy" class="form-label fw-semibold">Logged By</label>
                                            <select class="form-select bg-light border-0" id="createdBy" name="createdBy"
                                                onchange="toggleItemInput()">
                                                <option value="">Select Name</option>
                                                <?php foreach ($items as $item): ?>
                                                    <option value="<?php echo htmlspecialchars($item); ?>">
                                                        <?php echo htmlspecialchars($item); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                                <option value="Other">Other</option>
                                            </select>
                                            <input type="text" class="form-control mt-2 border-primary" id="customCreatedBy"
                                                name="customCreatedBy" style="display:none;" placeholder="Enter new name">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label for="description" class="form-label fw-semibold">Short Description</label>
                                            <input type="text" class="form-control bg-light border-0" id="description" name="description"
                                                required placeholder="Brief notes...">
                                        </div>
                                    </div>                                    <h6 class="text-uppercase text-muted small fw-bold mb-3 mt-4">Stock &amp; Costing</h6>
                                    <div class="row g-3">
                                        <div class="col-md-4 mb-3">
                                            <label for="unit" class="form-label fw-semibold">Unit Type</label>
                                            <select class="form-select bg-light border-0" id="unit" name="unit" onchange="toggleUnitInput()">
                                                <option value="">Select Unit</option>
                                                <?php foreach ($units as $unit): ?>
                                                    <option value="<?php echo htmlspecialchars($unit); ?>">
                                                        <?php echo htmlspecialchars($unit); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                                <option value="Other">Other</option>
                                            </select>
                                            <input type="text" class="form-control mt-2 border-primary" id="customUnit" name="customUnit"
                                                style="display:none;" placeholder="Enter new unit">
                                        </div>
                                        <div class="col-md-4 mb-3">
                                            <label for="materialquantity" class="form-label fw-semibold">Quantity</label>
                                            <input type="number" step="0.01" class="form-control bg-light border-0" id="materialquantity"
                                                name="materialquantity" placeholder="0.00">
                                        </div>
                                        <div class="col-md-4 mb-3">
                                            <label for="cost" class="form-label fw-semibold">Cost/Unit (₹)</label>
                                            <input type="number" step="0.01" class="form-control bg-light border-0" id="cost" name="cost" placeholder="0.00">
                                        </div>
                                    </div>

                                    <div class="mb-3">
                                        <label for="amount" class="form-label fw-bold">Total Valuation (Calculated)</label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-success text-white border-0">₹</span>
                                            <input type="number" class="form-control bg-success bg-opacity-10 fw-bold border-0" id="amount" name="amount" readonly>
                                        </div>
                                    </div>

                                    <script>
                                        const dashboardMatQtyInput = document.getElementById('materialquantity');
                                        const dashboardMatCostInput = document.getElementById('cost');
                                        const dashboardMatAmountInput = document.getElementById('amount');

                                        function updateDashboardAmount() {
                                            const qtyValue = parseFloat(dashboardMatQtyInput.value) || 0;
                                            const costValue = parseFloat(dashboardMatCostInput.value) || 0;
                                            const totalAmount = qtyValue * costValue;
                                            dashboardMatAmountInput.value = totalAmount.toFixed(2);
                                        }

                                        dashboardMatQtyInput.addEventListener('input', updateDashboardAmount);
                                        dashboardMatCostInput.addEventListener('input', updateDashboardAmount);
                                    </script>
                                    <div class="mb-3">
                                        <label for="number" class="form-label">Mobile Number</label>
                                        <input type="number" class="form-control" id="number" name="number">
                                    </div>
                                    <div class="mb-3">
                                        <label for="date" class="form-label">Date</label>
                                        <input type="date" class="form-control" id="date" name="date" required>
                                    </div>

                                    <div class="container mt-5">
                                        <!-- <form method="POST" action="your_php_file.php"> replace with actual PHP handler -->
                                        <!-- Payment Method Dropdown -->
                                        <div class="mb-3">
                                            <label for="method" class="form-label">Method</label>
                                            <select class="form-select" id="method" name="method" required
                                                onchange="togglePaymentFields()">
                                                <option value="" disabled selected>Select Payment Method</option>
                                                <option value="Digital payment">Digital payment</option>
                                                <option value="Cash">Cash</option>
                                                <option value="Payment gateway">Payment gateway</option>
                                            </select>
                                        </div>

                                        <!-- Fields for Digital Payment -->
                                        <div id="digitalFields" style="display: none;">
                                            <div class="mb-3">
                                                <label for="bankName" class="form-label">Bank Account Name</label>
                                                <input type="text" class="form-control" id="bankName" name="bankName">
                                            </div>
                                            <div class="mb-3">
                                                <label for="accountNumber" class="form-label">Account Number</label>
                                                <input type="text" class="form-control" id="accountNumber"
                                                    name="accountNumber">
                                            </div>
                                        </div>

                                        <!-- Field for Cash -->
                                        <div id="cashFields" style="display: none;">
                                            <div class="mb-3">
                                                <label for="senderName" class="form-label">Sender Name</label>
                                                <input type="text" class="form-control" id="senderName" name="senderName">
                                            </div>
                                        </div>
                                        <!-- ✅ JavaScript for conditional fields -->
                                        <script>
                                            function togglePaymentFields() {
                                                const method = document.getElementById("method").value;
                                                const digitalFields = document.getElementById("digitalFields");
                                                const cashFields = document.getElementById("cashFields");

                                                digitalFields.style.display = (method === "Digital payment") ? "block" : "none";
                                                cashFields.style.display = (method === "Cash") ? "block" : "none";
                                            }
                                        </script>
                                        <!-- Material Fields -->
                                        <div class="mb-3">
                                            <label for="Status" class="form-label">Stock Status</label>
                                            <select class="form-select" id="Status" name="Status" required>
                                                <option value="In stock">In stock</option>
                                                <option value="Low stock">Low stock</option>
                                                <option value="Out Of stock">Out Of stock</option>
                                            </select>
                                        </div>

                                        <div class="mb-3">
                                            <label for="status" class="form-label">Expense Status</label>
                                            <select class="form-select" id="status" name="status" required>
                                                <option value="" disabled selected>Select Status</option>
                                                <option value="Pending">Pending</option>
                                                <option value="Approved">Approved</option>
                                                <option value="Rejected">Rejected</option>
                                            </select>
                                        </div>

                                        <div class="mb-3">
                                            <label for="materialprimarysupplier" class="form-label">Primary Supplier</label>
                                            <input type="text" class="form-control" id="materialprimarysupplier"
                                                name="materialprimarysupplier" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="materialReorder" class="form-label">Reorder Point</label>
                                            <input type="text" class="form-control" id="materialReorder"
                                                name="materialReorder" required>
                                        </div>

                                        <!-- Submit Button -->
                                        <button type="submit" class="btn btn-primary" name="whatAction" value="addItem">Add
                                            Material</button>



                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                </div>

                <script>
                    function toggleItemInput() {
                        const select = document.getElementById('createdBy');
                        const customInput = document.getElementById('customCreatedBy');

                        if (select && customInput) {
                            if (select.value === 'Other') {
                                customInput.style.display = 'block';
                                customInput.required = true;
                            } else {
                                customInput.style.display = 'none';
                                customInput.required = false;
                            }
                        }
                    }

                    // Run this once on page load in case "Other" is already selected
                    window.addEventListener('DOMContentLoaded', toggleItemInput);

                    function toggleUnitInput() {
                        const unit = document.getElementById('unit');
                        const customUnit = document.getElementById('customUnit');

                        if (unit && customUnit) {
                            if (unit.value === 'Other') {
                                customUnit.style.display = 'block';
                                customUnit.required = true;
                            } else {
                                customUnit.style.display = 'none';
                                customUnit.required = false;
                            }
                        }
                    }

                    // Run this once on page load in case "Other" is already selected
                    window.addEventListener('DOMContentLoaded', toggleUnitInput);
                </script>

                <!-- Worker Modal Follows -->

                <!-- Modal Structure -->
                <div class="modal fade" id="addWorkerModal" tabindex="-1" aria-labelledby="addWorkerModalLabel"
                    aria-hidden="true">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <form action="factory_dashboard.php?page=workers" method="POST">
                                <!-- Modal Header -->
                                <div class="modal-header">
                                    <h5 class="modal-title" id="addWorkerModalLabel">Add Worker</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"
                                        aria-label="Close"></button>
                                </div>
                                <!-- Modal Body -->
                                <div class="modal-body">
                                    <!-- Form to add worker -->
                                    <div class="mb-3">
                                        <label for="workerName" class="form-label">Worker Name</label>
                                        <input type="text" class="form-control" id="workerName" name="workerName" required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="department" class="form-label">Department</label>
                                        <input type="text" class="form-control" id="department" name="department" required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="role" class="form-label">Role</label>
                                        <input type="text" class="form-control" id="role" name="role" required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="shift" class="form-label">Shift</label>
                                        <select class="form-select" id="shift" name="shift" required>
                                            <option value="">Select Shift</option>
                                            <option value="Morning">Morning</option>
                                            <option value="Evening">Evening</option>
                                            <option value="Night">Night</option>
                                        </select>
                                    </div>
                                    <div class="mb-3">
                                        <label for="per_day_salary" class="form-label">Per Day Salary (₹)</label>
                                        <input type="number" step="0.01" class="form-control" id="per_day_salary" name="per_day_salary" placeholder="Enter daily wage" value="0">
                                    </div>
                                    <button type="submit" class="btn btn-success" name="whatAction" value="addWorker">Add
                                        Worker</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

            </div> <!-- end modals-container -->

            <?php
            // Check if user has Delete permission
            $hasDeletePermission = false;
            $permissionSql = "SELECT Permission FROM user_management WHERE User_Name = ?";
            $stmt_perm = $conn->prepare($permissionSql);
            $stmt_perm->bind_param("s", $user_name);
            $stmt_perm->execute();
            $permissionResult = $stmt_perm->get_result();
            if ($permissionResult->num_rows > 0) {
                $permissionRow = $permissionResult->fetch_assoc();
                $permissions = json_decode($permissionRow['Permission'], true);
                $hasDeletePermission = in_array('Delete', $permissions);
            }
            $stmt_perm->close();
            ?>

            <div class="card shadow-sm p-4 mt-4">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <h2 class="fw-bold">Production Schedule</h2>
                        <p class="text-muted">Upcoming and in-progress production runs</p>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr class="text-muted">
                                <th>ID</th>
                                <th>Product</th>
                                <th>Quantity</th>
                                <th>Start Date</th>
                                <th>End Date</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php

                            // Fetch transactions from the database
                            $stmt_sched = $conn->prepare("SELECT * FROM factory_production WHERE (created_for = ? OR created_for = ?) ORDER BY id DESC LIMIT 5");
                            $stmt_sched->bind_param("ss", $user_name, $factory_identity);
                            $stmt_sched->execute();
                            $result = $stmt_sched->get_result();

                            if ($result->num_rows > 0) {
                                while ($row = $result->fetch_assoc()) {
                                    $status = htmlspecialchars($row['status']);
                                    $id = htmlspecialchars($row['id']);

                                    echo "<tr>";
                                    echo "<td>" . $id . "</td>";
                                    echo "<td>" . htmlspecialchars($row['product']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['quantity']) . " " . htmlspecialchars($row['unit']) . "</td>";
                                    echo "<td>" . date('d-M-Y', strtotime($row['start_date'])) . "</td>";
                                    echo "<td>" . date('d-M-Y', strtotime($row['end_date'])) . "</td>";
                                    echo "<td>" . $status . "</td>";
                                    echo "<td>";
                                    if ($status !== 'Completed' && $hasDeletePermission) {
                                        echo ' <div class="d-flex gap-2"> 
                                                    <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#statusModal' . $id . '">
                                                        <i class="fa-regular fa-pen-to-square"></i>
                                                    </button>
                                                    <form method="post" action="" onsubmit="return confirm(&quot;Are you sure you want to delete this production item?&quot;);">
                                                        <input type="hidden" name="production_id" value=' . $id . '>
                                                        <button type="submit" name="deleteProduction" class="btn btn-danger btn-sm">
                                                            <i class="fa-solid fa-trash"></i> Delete
                                                        </button>
                                                    </form>
                                                </div>
                                    ';
                                    } else if ($hasDeletePermission) {
                                        echo '<form method="post" action="" onsubmit="return confirm(&quot;Are you sure you want to delete this production item?&quot;);">
                                        <input type="hidden" name="production_id" value=' . $id . '>
                                        <button type="submit" name="deleteProduction" class="btn btn-danger btn-sm">
                                            <i class="fa-solid fa-trash"></i> Delete
                                        </button>
                                    </form>';
                                    } else {
                                        echo '<button class="btn btn-outline-secondary btn-sm" disabled>
                                                    <i class="fa-regular fa-pen-to-square"></i>
                                                </button>';
                                    }
                                    echo "</td>";

                                    // Modal for updating status
                                    if ($status !== 'Completed') {
                                        ?>
                                        <div class="modal fade" id="statusModal<?= $id ?>" tabindex="-1"
                                            aria-labelledby="statusModalLabel<?= $id ?>" aria-hidden="true">
                                            <div class="modal-dialog">
                                                <form method="POST" action="production.php">
                                                    <div class="modal-content">
                                                        <div class="modal-header">
                                                            <h5 class="modal-title" id="statusModalLabel<?= $id ?>">Update Status</h5>
                                                            <button type="button" class="btn-close" data-bs-dismiss="modal"
                                                                aria-label="Close"></button>
                                                        </div>
                                                        <div class="modal-body">
                                                            <input type="hidden" name="tracking_id" value="<?= $id ?>">
                                                            <label class="form-label">Status</label>
                                                            <!-- <input type="date" name="delivery_date" class="form-control"
                                                    placeholder="Delivery Date" required> -->
                                                            <select class="form-select" name="status" required>
                                                                <option value="">Select Status</option>
                                                                <?php if ($status === 'Scheduled') {
                                                                    ?>
                                                                    <option value="Pending">Pending</option>
                                                                <?php } else if ($status === 'Pending') { ?>
                                                                        <option value="Scheduled">Scheduled</option>
                                                                <?php } ?>
                                                                <option value="Completed">Completed</option>
                                                            </select>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="submit" class="btn btn-primary" name="whatAction"
                                                                value="updateProduct">Update</button>
                                                            <button type="button" class="btn btn-secondary"
                                                                data-bs-dismiss="modal">Cancel</button>
                                                        </div>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                        <?php
                                    }
                                }
                            }
                            $stmt_sched->close();
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php
            if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteProduction']) && $hasDeletePermission) {
                $production_id = $conn->real_escape_string($_POST['production_id']);

                // Prepare and execute delete query
                $deleteSql = "DELETE FROM factory_production WHERE id = ? AND created_for = ?";
                $stmt = $conn->prepare($deleteSql);
                $stmt->bind_param("ss", $production_id, $user_name);

                if ($stmt->execute()) {
                    echo "<script>alert('Production item deleted successfully!'); window.location.href=window.location.href;</script>";
                } else {
                    echo "<script>alert('Error deleting production: " . $conn->error . "');</script>";
                }

                $stmt->close();
            }
            ?>

            <div class="card p-3 my-4 shadow-sm">

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                        <h2 class="fw-bold">Raw Material Stock</h2>
                        <p class="text-muted">Current raw materials inventory status</p>
                    </div>
                    <div>
                        <button id="refreshBtn" class="btn btn-outline-secondary me-2">Refresh</button>
                        <script>
                            // Refresh Button (Reload page)
                            document.getElementById('refreshBtn').addEventListener('click', function () {
                                location.reload();
                            });
                        </script>

                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table align-middle" id="rawmaterialsTable">
                        <thead class="table-light">
                            <tr>
                                <th>ID</th>
                                <th>Material</th>
                                <th>Category</th>
                                <th>Quantity</th>
                                <th>Reorder Point</th>
                                <th>Status</th>
                                <th>Primary Supplier</th>
                                <?php if ($hasDeletePermission): ?>
                                    <th>Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php

                            // Fetch transactions from the database
                            $stmt_raw = $conn->prepare("SELECT * FROM factory_raw_material WHERE (created_for = ? OR created_for = ?) ORDER BY id DESC LIMIT 5");
                            $stmt_raw->bind_param("ss", $user_name, $factory_identity);
                            $stmt_raw->execute();
                            $result = $stmt_raw->get_result();

                            if ($result->num_rows > 0) {
                                while ($row = $result->fetch_assoc()) {
                                    echo "<tr>";
                                    echo "<td>" . htmlspecialchars($row['id']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['material']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['category']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['quantity']) . " " . htmlspecialchars($row['unit']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['reorder_point']) . " " . htmlspecialchars($row['unit']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['Status']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['primary_supplier']) . "</td>";
                                    if ($hasDeletePermission) {
                                        echo "<td>
                                    <form method='post' action='' onsubmit='return confirm(\"Are you sure you want to delete this raw material item?\");'>
                                        <input type='hidden' name='raw_id' value='" . htmlspecialchars($row['id']) . "'>
                                        <button type='submit' name='deleteRawMaterial' class='btn btn-danger btn-sm'>
                                            <i class='fa-solid fa-trash'></i> Delete
                                        </button>
                                    </form>
                                  </td>";
                                    }
                                    echo "</tr>";
                                }
                            }
                            $stmt_raw->close();
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php
            if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteRawMaterial']) && $hasDeletePermission) {
                $raw_id = $conn->real_escape_string($_POST['raw_id']);

                // Prepare and execute delete query
                $deleteSql = "DELETE FROM factory_raw_material WHERE id = ? AND created_for = ?";
                $stmt = $conn->prepare($deleteSql);
                $stmt->bind_param("ss", $raw_id, $user_name);

                if ($stmt->execute()) {
                    echo "<script>alert('Raw material item deleted successfully!'); window.location.href=window.location.href;</script>";
                } else {
                    echo "<script>alert('Error deleting raw material: " . $conn->error . "');</script>";
                }

                $stmt->close();
            }
            ?>

            <div class="col-md-12 card p-3 shadow-sm my-4 table-responsive">
                <div id="dashboardStockSection">
                    <div class="container-fluid d-flex justify-content-between align-items-center">
                        <div class="justify-content-start">
                            <h1>Current Stock</h1>
                        </div>
                        <div class="justify-content-end">
                            <a href="factory_dashboard.php?page=dashboard&view=<?php echo isset($_GET['view']) && $_GET['view'] === 'all' ? 'none' : 'all'; ?>"
                                class="btn btn-outline-primary">
                                <?php echo isset($_GET['view']) && $_GET['view'] === 'all' ? 'Show Less' : 'View All'; ?>
                            </a>
                        </div>
                    </div>

                    <table id="Table" class="table table-bordered table-hover">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Record Date</th>
                                <th>Item Name</th>
                                <th>Category</th>
                                <th>Quantity</th>
                                <th>Sale Value Total</th>
                                <th>Sale Value Per Piece</th>
                                <th>Total Manufacturing Cost</th>
                                <th>Manufacturing Cost Per Piece</th>
                                <th>Previous Stock</th>
                                <th>Previous Stock Value</th>
                                <th>Total Stock</th>
                                <th>Total Stock Value</th>
                                <th>Avg Previous Sale</th>
                                <th>Avg New Sale</th>
                                <th>Status</th>
                                <?php if ($hasDeletePermission): ?>
                                    <th>Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            // Adjust SQL query to limit to 5 or show all
                            $limit = (isset($_GET['view']) && $_GET['view'] === 'all') ? 999999 : 5;
                            $sql = "SELECT * FROM factory_stock WHERE (created_for = ? OR created_for = ?) ORDER BY stock_id DESC LIMIT ?";
                            $stmt_stock = $conn->prepare($sql);
                            $stmt_stock->bind_param("ssi", $user_name, $factory_identity, $limit);
                            $stmt_stock->execute();
                            $result = $stmt_stock->get_result();
                            if ($result->num_rows > 0) {
                                while ($row = $result->fetch_assoc()) {
                                    $status = htmlspecialchars($row['status']);
                                    echo "<tr>
                                <td>" . htmlspecialchars($row['stock_id']) . "</td>
                                <td>" . htmlspecialchars($row['record_date']) . "</td>
                                <td>" . htmlspecialchars($row['item_name']) . "</td>
                                <td>" . htmlspecialchars($row['category']) . "</td>
                                <td>" . htmlspecialchars($row['quantity']) . " " . htmlspecialchars($row['pack_unit'] ?: 'PCS') . "</td>
                                <td>₹" . number_format($row['value'], 2) . "</td>
                                <td>" . (intval($row['quantity']) * intval($row['units_per_pack'] ?: 1)) . " Units</td>
                                <td>-</td>
                                <td>-</td>
                                <td>-</td>
                                <td>-</td>
                                <td>-</td>
                                <td>-</td>
                                <td>-</td>
                                <td>-</td>
                                <td>";
                                    if ($status == 'In stock') {
                                        echo '<span class="badge rounded-pill" style="background-color: #198754; color: white; padding: 8px 16px;">In Stock</span>';
                                    } elseif ($status == 'Low stock') {
                                        echo '<span class="badge rounded-pill" style="background-color: #ffc107; color: white; padding: 8px 16px;">Low Stock</span>';
                                    } elseif ($status == 'Out of stock') {
                                        echo '<span class="badge rounded-pill" style="background-color: #dc3545; color: white; padding: 8px 16px;">Out of Stock</span>';
                                    }
                                    echo "</td>";
                                    if ($hasDeletePermission) {
                                        echo "<td>
                                    <form method='post' action='' onsubmit='return confirm(\"Are you sure you want to delete this stock item?\");'>
                                        <input type='hidden' name='stock_id' value='" . htmlspecialchars($row['stock_id']) . "'>
                                        <input type='hidden' name='item_name' value='" . htmlspecialchars($row['item_name']) . "'>
                                        <input type='hidden' name='quantity' value='" . htmlspecialchars($row['quantity']) . "'>
                                        <button type='submit' name='deleteStock' class='btn btn-danger btn-sm'>
                                            <i class='fa-solid fa-trash'></i> Delete
                                        </button>
                                    </form>
                                  </td>";
                                    }
                                    echo "</tr>";
                                }
                            }
                            $stmt_stock->close();
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php
            if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteStock']) && $hasDeletePermission) {
                $stock_id = $conn->real_escape_string($_POST['stock_id']);
                $productName = $conn->real_escape_string($_POST['item_name']);
                $quantity = floatval($_POST['quantity']);

                // Prepare and execute delete query
                $deleteSql = "DELETE FROM factory_stock WHERE stock_id = ? AND created_for = ?";
                $stmt = $conn->prepare($deleteSql);
                $stmt->bind_param("ss", $stock_id, $user_name);

                if ($stmt->execute()) {
                    // 1. Get product's raw materials from factory_product table
                    $productSql = "SELECT raw_materials FROM factory_product WHERE productName = ? AND created_for = ?";
                    $productStmt = $conn->prepare($productSql);
                    $productStmt->bind_param("ss", $productName, $user_name);
                    $productStmt->execute();
                    $productResult = $productStmt->get_result();

                    if ($productResult && $productRow = $productResult->fetch_assoc()) {
                        $rawMaterialsArr = json_decode($productRow['raw_materials'], true);

                        // 2. Subtract quantity for each raw material
                        if (is_array($rawMaterialsArr)) {
                            foreach ($rawMaterialsArr as $rm) {
                                $rawMaterialId = $rm['id'];
                                $usedQtyPerProduct = floatval($rm['quantity']);
                                $totalUsedQty = intval($usedQtyPerProduct * $quantity);

                                // Update factory_raw_material table: subtract usedQty from quantity
                                $updateSql = "UPDATE factory_raw_material SET quantity = quantity + ? WHERE id = ? AND created_for = ?";
                                $updateStmt = $conn->prepare($updateSql);
                                $updateStmt->bind_param("iss", $totalUsedQty, $rawMaterialId, $user_name);
                                $updateStmt->execute();
                                $updateStmt->close();
                            }
                        }
                    }
                    $productStmt->close();

                    echo "<script>alert('Stock item deleted successfully!'); window.location.href=window.location.href;</script>";
                } else {
                    echo "<script>alert('Error deleting stock: " . $conn->error . "');</script>";
                }

                $stmt->close();
            }
            ?>


            <div class="col-md-12 card p-3 shadow-sm my-4 table-responsive">
                <div id="workers">
                    <h1>Workers Directory</h1>
                    <p>Complete list of factory workers with status and details</p>
                    <table class="table table-bordered table-hover" id="supplyTable">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Worker Name</th>
                                <th>Department</th>
                                <th>Role</th>
                                <th>Shift</th>
                                <!-- <th>Status</th>
                                <th>Attendance</th> -->
                                <?php if ($hasDeletePermission): ?>
                                    <th>Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php

                            // Fetch transactions from the database
                            $stmt_workers = $conn->prepare("SELECT * FROM factory_workers WHERE (created_for = ? OR created_for = ?) ORDER BY id DESC LIMIT 5");
                            $stmt_workers->bind_param("ss", $user_name, $factory_identity);
                            $stmt_workers->execute();
                            $result = $stmt_workers->get_result();

                            if ($result->num_rows > 0) {
                                while ($row = $result->fetch_assoc()) {
                                    echo "<tr>";
                                    echo "<td>" . htmlspecialchars($row['id']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['name']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['department']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['role']) . "</td>";
                                    echo "<td>" . htmlspecialchars($row['shift']) . "</td>";
                                    if ($hasDeletePermission) {
                                        echo "<td>
                                    <form method='post' action='' onsubmit='return confirm(\"Are you sure you want to delete this worker?\");'>
                                        <input type='hidden' name='worker_id' value='" . htmlspecialchars($row['id']) . "'>
                                        <button type='submit' name='deleteWorker' class='btn btn-danger btn-sm'>
                                            <i class='fa-solid fa-trash'></i> Delete
                                        </button>
                                    </form>
                                  </td>";
                                    }
                                    echo "</tr>";
                                }
                            }
                            $stmt_workers->close();
                            ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php
            if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteWorker']) && $hasDeletePermission) {
                $worker_id = $conn->real_escape_string($_POST['worker_id']);

                // Prepare and execute delete query
                $deleteSql = "DELETE FROM factory_workers WHERE id = ? AND created_for = ?";
                $stmt = $conn->prepare($deleteSql);
                $stmt->bind_param("ss", $worker_id, $user_name);

                if ($stmt->execute()) {
                    echo "<script>alert('Worker deleted successfully!'); window.location.href=window.location.href;</script>";
                } else {
                    echo "<script>alert('Error deleting worker: " . $conn->error . "');</script>";
                }

                $stmt->close();
            }
            ?>

        <?php elseif ($page === 'production'): ?>
            <?php include 'production.php'; ?>

        <?php elseif ($page === 'billing_system'): ?>
            <?php include 'billing_system.php'; ?>

        <?php elseif ($page === 'supply_management'): ?>
            <?php include 'supply_management.php'; ?>

        <?php elseif ($page === 'purchase_bill'): ?>
            <?php include 'purchase_bill.php'; ?>

        <?php elseif ($page === 'vendors'): ?>
            <?php include 'vendors.php'; ?>


        <?php elseif ($page === 'raw_materials'): ?>
            <?php include 'raw_materials.php'; ?>

        <?php elseif ($page === 'inventory'): ?>
            <?php include 'inventory.php'; ?>

        <?php elseif ($page === 'workers'): ?>
            <?php include 'workers.php'; ?>

        <?php elseif ($page === 'expenses'): ?>
            <?php include 'expenses.php'; ?>

        <?php elseif ($page === 'payments'): ?>
            <?php include 'payments.php'; ?>

        <?php elseif ($page === 'customers'): ?>
            <?php include 'customers.php'; ?>

        <?php elseif ($page === 'after_sales_service'): ?>
            <?php include 'after_sales_service.php'; ?>

        <?php elseif ($page === 'reports'): ?>
            <?php include 'reports.php'; ?>

        <?php elseif ($page === 'settings'): ?>
            <?php include 'settings.php'; ?>

        <?php endif; ?>
    </main>
    <!-- Unified Toast Container -->
    <div class="toast-container position-fixed top-0 start-50 translate-middle-x p-3" style="z-index: 1100;">
        <div id="liveToast" class="toast align-items-center border-0 shadow-lg" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body" id="toastMessage" style="font-weight: 500;"></div>
                <button type="button" class="btn-close me-2 m-auto" id="toastCloseBtn" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.5/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    window.showToast = function(message, type = 'success') {
        const toastEl = document.getElementById('liveToast');
        const toastMsg = document.getElementById('toastMessage');
        const closeBtn = document.getElementById('toastCloseBtn');
        
        // Reset classes
        toastEl.className = 'toast align-items-center border-0 shadow-lg';
        closeBtn.className = 'btn-close me-2 m-auto';
        
        if (type === 'success') {
            toastEl.classList.add('bg-success', 'text-white');
            closeBtn.classList.add('btn-close-white');
        } else if (type === 'danger' || type === 'error') {
            toastEl.classList.add('bg-danger', 'text-white');
            closeBtn.classList.add('btn-close-white');
        } else if (type === 'warning') {
            toastEl.classList.add('bg-warning', 'text-dark');
        } else {
            toastEl.classList.add('bg-info', 'text-white');
            closeBtn.classList.add('btn-close-white');
        }
        
        toastMsg.innerText = message;
        const toast = new bootstrap.Toast(toastEl, { delay: 4000 });
        toast.show();
    };
    </script>
</body>

</html>