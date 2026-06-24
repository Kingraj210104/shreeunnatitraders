<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {

    if ($_POST['whatAction'] === 'add_customer') {
        $Name        = clean($_POST['name']);
        $father_name = clean($_POST['father_name'] ?? '');
        $village     = clean($_POST['village']      ?? '');
        $address     = clean($_POST['address']      ?? '');
        $type        = clean($_POST['type']);
        $contact     = clean($_POST['contact']);
        $current_date = date('Y-m-d');

        $allowedType = ['Contractor', 'Retail', 'Wholesale', 'Other'];
        if (!in_array($type, $allowedType)) {
            echo "<script>alert('Invalid customer type.'); window.location.href='store_dashboard.php?page=customers';</script>";
            exit;
        }

        $conn->begin_transaction();

        try {
            $result = $conn->query(
                "SELECT customer_Id FROM customer
                 ORDER BY CAST(SUBSTRING(customer_Id, 6) AS UNSIGNED) DESC
                 LIMIT 1 FOR UPDATE"
            );

            $newNum = ($result && $row = $result->fetch_assoc())
                ? (int) substr($row['customer_Id'], 5) + 1
                : 1;

            $newCustomerId = 'CUST-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

            $stmt = $conn->prepare(
                "INSERT INTO customer
                     (customer_Id, name, father_name, village, address, type, contact, date, created_by, created_for)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);

            $stmt->bind_param(
                "ssssssssss",
                $newCustomerId,
                $Name,
                $father_name,
                $village,
                $address,
                $type,
                $contact,
                $current_date,
                $user_name,
                $user_name
            );
            if (!$stmt->execute()) throw new Exception("Insert failed: " . $stmt->error);

            $conn->commit();
            $stmt->close();

            echo "<script>window.location.href='store_dashboard.php?page=customers&tab=all';</script>";
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            echo "<script>alert('Error: " . addslashes($e->getMessage()) . "');</script>";
            exit;
        }
    }

    if ($_POST['whatAction'] === 'edit_customer') {
        $customerId  = clean($_POST['customer_Id']);
        $Name        = clean($_POST['name']);
        $father_name = clean($_POST['father_name'] ?? '');
        $village     = clean($_POST['village']      ?? '');
        $address     = clean($_POST['address']      ?? '');
        $type        = clean($_POST['type']);
        $contact     = clean($_POST['contact']);

        $allowedType = ['Contractor', 'Retail', 'Wholesale'];
        if (!in_array($type, $allowedType)) {
            echo "<script>alert('Invalid customer type.'); window.location.href='store_dashboard.php?page=customers';</script>";
            exit;
        }

        $stmt = $conn->prepare(
            "UPDATE customer 
             SET name = ?, father_name = ?, village = ?, address = ?, type = ?, contact = ?
             WHERE customer_Id = ? AND created_for = ?"
        );
        if (!$stmt) {
            echo "<script>alert('Prepare failed: " . addslashes($conn->error) . "');</script>";
            exit;
        }

        $stmt->bind_param("ssssssss", $Name, $father_name, $village, $address, $type, $contact, $customerId, $user_name);
        
        if ($stmt->execute()) {
            echo "<script>window.location.href='store_dashboard.php?page=customers&tab=all';</script>";
        } else {
            echo "<script>alert('Update failed: " . addslashes($stmt->error) . "');</script>";
        }
        $stmt->close();
        exit;
    }

    if ($_POST['whatAction'] === 'delete_customer') {
        $customerId = clean($_POST['customer_Id']);
        
        $stmt = $conn->prepare("DELETE FROM customer WHERE customer_Id = ? AND created_for = ?");
        $stmt->bind_param("ss", $customerId, $user_name);
        
        if ($stmt->execute()) {
            echo "<script>window.location.href='store_dashboard.php?page=customers&tab=all&success=deleted';</script>";
        } else {
            echo "<script>alert('Delete failed: " . addslashes($stmt->error) . "'); window.location.href='store_dashboard.php?page=customers';</script>";
        }
        $stmt->close();
        exit;
    }

    if ($_POST['whatAction'] === 'add_advance' || $_POST['whatAction'] === 'refund_advance') {
        $customerId = clean($_POST['customer_Id'] ?? '');
        $customerName = clean($_POST['customer_name'] ?? '');
        $amount = (float)($_POST['amount'] ?? 0);
        $date = clean($_POST['date'] ?? date('Y-m-d'));
        $method = clean($_POST['payment_method'] ?? 'Cash');
        $notes = clean($_POST['notes'] ?? '');
        $type = ($_POST['whatAction'] === 'add_advance') ? 'Taken' : 'Refunded';

        if (!$customerId || !$customerName || $amount <= 0) {
            echo "<script>alert('Invalid data. Customer and Amount are required.'); window.location.href='store_dashboard.php?page=customers';</script>";
            exit;
        }

        $stmt = $conn->prepare("INSERT INTO customer_advances (customer_Id, customer_name, amount, date, type, payment_method, notes, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssdsssss", $customerId, $customerName, $amount, $date, $type, $method, $notes, $user_name);
        
        if ($stmt->execute()) {
            $msg = ($type === 'Taken') ? "Advance payment of ₹$amount received." : "Advance refund of ₹$amount processed.";
            echo "<script>alert('" . addslashes($msg) . "'); window.location.href='store_dashboard.php?page=customers&tab=all';</script>";
        } else {
            echo "<script>alert('Error processing advance: " . addslashes($stmt->error) . "'); window.location.href='store_dashboard.php?page=customers';</script>";
        }
        $stmt->close();
        exit;
    }
}

// Include mock database
require_once 'database.php';

$success_message = '';
$error_message   = '';

$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';
$tab = isset($_GET['tab']) && in_array($_GET['tab'], ['all', 'retail', 'wholesale', 'contractor'])
    ? $_GET['tab'] : 'all';

function get_status_badge($status)
{
    $cfg = [
        'Active'   => ['class' => 'bg-green-subtle text-green',  'label' => 'Active'],
        'Inactive' => ['class' => 'bg-gray-subtle text-gray',    'label' => 'Inactive'],
    ];
    $c = $cfg[$status] ?? $cfg['Active'];
    return "<span class='badge {$c['class']}'>{$c['label']}</span>";
}

function get_type_badge($type)
{
    $cfg = [
        'Retail'     => ['class' => 'bg-primary-subtle text-primary',     'label' => 'Retail'],
        'Wholesale'  => ['class' => 'bg-secondary-subtle text-secondary', 'label' => 'Wholesale'],
        'Contractor' => ['class' => 'bg-info-subtle text-info',           'label' => 'Contractor'],
        'Other'      => ['class' => 'bg-purple-subtle text-purple',         'label' => 'Other'],
    ];
    $c = $cfg[$type] ?? $cfg['Other'];
    return "<span class='badge {$c['class']}'>{$c['label']}</span>";
}
?>

<div class="main-content">
    <h1><i class="fas fa-users text-primary me-2"></i> Customer Management</h1>
    <p class="text-muted">Manage and track your store customers</p>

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

    <!-- Search and Actions -->
    <div class="d-flex flex-column flex-md-row gap-3 align-items-md-center justify-content-between mb-4">
        <div class="flex-grow-1">
            <form method="GET" action="?page=customers" class="d-flex align-items-center gap-2">
                <input type="hidden" name="page"  value="customers">
                <input type="hidden" name="tab"   value="<?= htmlspecialchars($tab) ?>">
                <div class="input-group">
                    <span class="input-group-text bg-light border-end-0"><i class="fas fa-search"></i></span>
                    <input type="text" name="search" class="form-control border-start-0" id="searchInput"
                           placeholder="Search customers..."
                           value="<?= htmlspecialchars($search_query) ?>">
                </div>
            </form>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addCustomer">
                <i class="fas fa-user-plus me-1"></i> Add Customer
            </button>
            <button class="btn btn-outline-primary btn-sm" onclick="exportTableToCSV()">
                <i class="fas fa-download me-1"></i> Export
            </button>
        </div>
    </div>

    <?php
    date_default_timezone_set("Asia/Kolkata");
    $current_month = date('m');
    $current_year  = date('Y');

    if ($current_month == 1) { $last_month = 12; $last_year = $current_year - 1; }
    else                     { $last_month = $current_month - 1; $last_year = $current_year; }

    function percent_change($old, $new) {
        if ($old == 0) return $new == 0 ? 0 : 100;
        return round((($new - $old) / $old) * 100, 1);
    }

    $stmt1 = $conn->prepare("SELECT COUNT(*) AS total FROM customer WHERE created_for = ?");
    $stmt1->bind_param("s", $user_name); $stmt1->execute();
    $currentTotalCustomers = $stmt1->get_result()->fetch_assoc()['total'] ?? 0; $stmt1->close();

    $stmt2 = $conn->prepare("SELECT COUNT(*) AS total FROM customer WHERE created_for = ? AND MONTH(date) = ? AND YEAR(date) = ?");
    $stmt2->bind_param("sii", $user_name, $last_month, $last_year); $stmt2->execute();
    $lastTotalCustomers = $stmt2->get_result()->fetch_assoc()['total'] ?? 0; $stmt2->close();

    $stmtNow = $conn->prepare("SELECT COUNT(*) AS total FROM customer WHERE created_for = ? AND MONTH(date) = ? AND YEAR(date) = ?");
    $stmtNow->bind_param("sii", $user_name, $current_month, $current_year); $stmtNow->execute();
    $currentNewThisMonth = $stmtNow->get_result()->fetch_assoc()['total'] ?? 0; $stmtNow->close();

    $stmtLast = $conn->prepare("SELECT COUNT(*) AS total FROM customer WHERE created_for = ? AND MONTH(date) = ? AND YEAR(date) = ?");
    $stmtLast->bind_param("sii", $user_name, $last_month, $last_year); $stmtLast->execute();
    $lastNewThisMonth = $stmtLast->get_result()->fetch_assoc()['total'] ?? 0; $stmtLast->close();

    $stmtAvgC = $conn->prepare("SELECT AVG(grand_total) AS avg FROM invoice WHERE created_for = ? AND MONTH(date) = ? AND YEAR(date) = ?");
    $stmtAvgC->bind_param("sii", $user_name, $current_month, $current_year); $stmtAvgC->execute();
    $currentAvgPurchase = $stmtAvgC->get_result()->fetch_assoc()['avg'] ?? 0; $stmtAvgC->close();

    $stmtAvgL = $conn->prepare("SELECT AVG(grand_total) AS avg FROM invoice WHERE created_for = ? AND MONTH(date) = ? AND YEAR(date) = ?");
    $stmtAvgL->bind_param("sii", $user_name, $last_month, $last_year); $stmtAvgL->execute();
    $lastAvgPurchase = $stmtAvgL->get_result()->fetch_assoc()['avg'] ?? 0; $stmtAvgL->close();

    // Repeat rate
    $repeatQuery = "SELECT customer_name, COUNT(*) AS purchases FROM invoice WHERE created_for = ? AND MONTH(date) = ? AND YEAR(date) = ? GROUP BY customer_name";
    $stmtRC = $conn->prepare($repeatQuery);
    $stmtRC->bind_param("sii", $user_name, $current_month, $current_year); $stmtRC->execute();
    $resRC = $stmtRC->get_result();
    $tc = 0; $tp = 0;
    while ($r = $resRC->fetch_assoc()) { $tc++; $tp += $r['purchases']; }
    $currentRepeatRate = $tc > 0 ? ($tp / $tc) * 100 : 0; $stmtRC->close();

    $stmtRL = $conn->prepare($repeatQuery);
    $stmtRL->bind_param("sii", $user_name, $last_month, $last_year); $stmtRL->execute();
    $resRL = $stmtRL->get_result();
    $tcl = 0; $tpl = 0;
    while ($r = $resRL->fetch_assoc()) { $tcl++; $tpl += $r['purchases']; }
    $lastRepeatRate = $tcl > 0 ? ($tpl / $tcl) * 100 : 0; $stmtRL->close();

    $customer_analytics = [
        'totalCustomers'       => $currentTotalCustomers,
        'totalCustomersChange' => percent_change($lastTotalCustomers, $currentTotalCustomers),
        'newThisMonth'         => $currentNewThisMonth,
        'newThisMonthChange'   => percent_change($lastNewThisMonth, $currentNewThisMonth),
        'avgPurchase'          => round($currentAvgPurchase),
        'avgPurchaseChange'    => percent_change($lastAvgPurchase, $currentAvgPurchase),
        'repeatRate'           => round($currentRepeatRate),
        'repeatRateChange'     => percent_change($lastRepeatRate, $currentRepeatRate),
    ];
    ?>

    <!-- Customer Analytics Cards -->
    <div class="row row-cols-1 row-cols-md-4 g-4 mb-4">
        <?php
        $cards = [
            ['label' => 'Total Customers', 'value' => $customer_analytics['totalCustomers'],             'change' => $customer_analytics['totalCustomersChange'], 'color' => '#0d6efd', 'icon' => 'fa-users',       'prefix' => ''],
            ['label' => 'New This Month',  'value' => $customer_analytics['newThisMonth'],               'change' => $customer_analytics['newThisMonthChange'],   'color' => '#198754', 'icon' => 'fa-user-plus',  'prefix' => ''],
            ['label' => 'Avg. Purchase',   'value' => '₹' . number_format($customer_analytics['avgPurchase']), 'change' => $customer_analytics['avgPurchaseChange'], 'color' => '#6f42c1', 'icon' => 'fa-rupee-sign', 'prefix' => ''],
            ['label' => 'Repeat Rate',     'value' => $customer_analytics['repeatRate'] . '%',           'change' => $customer_analytics['repeatRateChange'],     'color' => '#ffc107', 'icon' => 'fa-clock',      'prefix' => ''],
        ];
        foreach ($cards as $card):
            $sign = $card['change'] >= 0 ? '+' : '';
        ?>
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left:5px solid <?= $card['color'] ?>;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted"><?= htmlspecialchars($card['label']) ?></h6>
                            <h3 class="fw-bold"><?= $card['value'] ?></h3>
                            <p class="text-xs text-muted mt-1"><?= $sign . $card['change'] ?>% from last month</p>
                        </div>
                        <i class="fas <?= $card['icon'] ?> fa-2x opacity-75" style="color:<?= $card['color'] ?>"></i>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Tabs -->
    <div class="card card-border shadow-sm mb-4">
        <div class="card-body p-4">
            <ul class="nav nav-tabs mb-3">
                <?php foreach (['all' => 'All Customers', 'retail' => 'Retail', 'wholesale' => 'Wholesale', 'contractor' => 'Contractor', 'other' => 'Other'] as $key => $label): ?>
                <li class="nav-item">
                    <a href="?page=customers&tab=<?= $key ?>"
                       class="nav-link <?= $tab === $key ? 'active' : '' ?>"><?= $label ?></a>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <!-- Customer Table -->
    <?php
    // Build WHERE clause
    $typeFilter = ($tab !== 'all') ? "AND type = '" . ucfirst($tab) . "'" : '';
    $result = $conn->query(
        "SELECT *, 
                IFNULL((SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) 
                        FROM customer_advances ca 
                        WHERE ca.customer_Id COLLATE utf8mb4_general_ci = customer.customer_Id COLLATE utf8mb4_general_ci
                          AND ca.created_for COLLATE utf8mb4_general_ci = customer.created_for COLLATE utf8mb4_general_ci), 0) as advance_balance
         FROM customer
         WHERE created_for = '$user_name' $typeFilter
         ORDER BY customer_Id DESC"
    );
    $tableId = ($tab === 'all') ? 'customerTable' : 'retailTable';
    ?>
    <div class="card card-border shadow-sm mb-4">
        <div class="card-body p-4">
            <h5 class="mb-3"><?= $tab === 'all' ? 'Customer Database' : htmlspecialchars(ucfirst($tab)) . ' Customers' ?></h5>
            <div class="table-responsive">
                <table class="table table-bordered table-hover" id="<?= $tableId ?>">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Father's Name</th>
                            <th>Village</th>
                            <th>Address</th>
                            <th>Type</th>
                            <th>Available Advance</th>
                            <th>Contact</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ($result && $result->num_rows > 0): ?>
                        <?php while ($row = $result->fetch_assoc()): ?>
                            <tr>
                                <td><?= htmlspecialchars($row['customer_Id']) ?></td>
                                <td><?= htmlspecialchars($row['name'])        ?></td>
                                <td><?= htmlspecialchars($row['father_name'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($row['village']     ?? '—') ?></td>
                                <td><?= htmlspecialchars($row['address']     ?? '—') ?></td>
                                <td><?= htmlspecialchars($row['type'])        ?></td>
                                <td class="fw-bold text-success">₹<?= number_format($row['advance_balance'], 2) ?></td>
                                <td><?= htmlspecialchars($row['contact'])     ?></td>
                                 <td>
                                     <div class="d-flex gap-2">
                                         <button class="btn btn-outline-success btn-sm" 
                                                 onclick='takeAdvance(<?= json_encode($row) ?>)' title="Take Advance">
                                             <i class="fas fa-hand-holding-usd"></i>
                                         </button>
                                         <button class="btn btn-outline-danger btn-sm" 
                                                 onclick='giveAdvance(<?= json_encode($row) ?>)' title="Refund/Give Advance">
                                             <i class="fas fa-undo"></i>
                                         </button>
                                         <a href="store_dashboard.php?page=view-customer-settlement&customer_Id=<?= urlencode($row['customer_Id']) ?>" 
                                            class="btn btn-outline-info btn-sm" title="View Settlement">
                                             <i class="fas fa-file-invoice"></i>
                                         </a>
                                         <button class="btn btn-outline-primary btn-sm" 
                                                 onclick='editCustomer(<?= json_encode($row) ?>)' title="Edit Details">
                                             <i class="fas fa-edit"></i>
                                         </button>
                                         <button class="btn btn-outline-danger btn-sm" 
                                                 onclick="deleteCustomer('<?= $row['customer_Id'] ?>')" title="Delete">
                                             <i class="fas fa-trash"></i>
                                         </button>
                                     </div>
                                 </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="7" class="text-center">No customers found</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <?php
    // Customer Segmentation
    $customer_segmentation = [];
    $stmtT = $conn->prepare("SELECT COUNT(*) as total FROM customer WHERE created_for = ?");
    $stmtT->bind_param("s", $user_name); $stmtT->execute();
    $total_customers = $stmtT->get_result()->fetch_assoc()['total'] ?? 0; $stmtT->close();

    if ($total_customers > 0) {
        $stmtS = $conn->prepare("SELECT type, COUNT(*) as count FROM customer WHERE created_for = ? GROUP BY type");
        $stmtS->bind_param("s", $user_name); $stmtS->execute();
        $resS = $stmtS->get_result();
        while ($row = $resS->fetch_assoc()) {
            $customer_segmentation[] = [
                'type'       => $row['type'],
                'percentage' => round(($row['count'] / $total_customers) * 100, 2),
            ];
        }
        $stmtS->close();
    }

    // Top Spending Categories
    $top_spending_categories = [];
    $stmtCat = $conn->prepare(
        "SELECT i.category, SUM(inv.grand_total) AS total_sales
         FROM invoice inv
         JOIN products i ON inv.item_name = i.name
         WHERE inv.created_for = ?
         GROUP BY i.category
         ORDER BY total_sales DESC"
    );
    $stmtCat->bind_param("s", $user_name); $stmtCat->execute();
    $resCat = $stmtCat->get_result();
    $total_sales_all = 0; $category_sales = [];
    while ($row = $resCat->fetch_assoc()) {
        $category_sales[$row['category']] = $row['total_sales'];
        $total_sales_all += $row['total_sales'];
    }
    $stmtCat->close();
    if ($total_sales_all > 0) {
        foreach ($category_sales as $cat => $sales) {
            $top_spending_categories[] = ['category' => $cat, 'percentage' => round(($sales / $total_sales_all) * 100, 2)];
        }
    }

    // Top Customers
    $top_customers = [];
    $stmtCust = $conn->prepare("SELECT customer_Id, name, type FROM customer WHERE created_for = ?");
    $stmtCust->bind_param("s", $user_name); $stmtCust->execute();
    $custRes = $stmtCust->get_result();
    while ($customer = $custRes->fetch_assoc()) {
        $stmtInv = $conn->prepare("SELECT SUM(grand_total) AS totalSpent FROM invoice WHERE customer_name = ? AND created_for = ?");
        $stmtInv->bind_param("ss", $customer['name'], $user_name); $stmtInv->execute();
        $customer['totalSpent'] = (float)($stmtInv->get_result()->fetch_assoc()['totalSpent'] ?? 0);
        $stmtInv->close();
        $top_customers[] = $customer;
    }
    $stmtCust->close();
    usort($top_customers, fn($a, $b) => $b['totalSpent'] <=> $a['totalSpent']);
    $top_customers = array_slice($top_customers, 0, 5);
    ?>

    <!-- Analytics panels -->
    <div class="row row-cols-1 row-cols-lg-2 g-4 mb-4">
        <div class="col">
            <div class="card card-border shadow-sm">
                <div class="card-body p-4">
                    <h5 class="mb-3">Customer Segmentation</h5>
                    <div class="row row-cols-1 row-cols-md-2 g-4 mt-2">
                        <div class="col">
                            <h6 class="text-sm font-medium mb-2">Customer Types</h6>
                            <?php foreach ($customer_segmentation as $seg): ?>
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="text-sm"><?= htmlspecialchars($seg['type']) ?></span>
                                    <span class="text-sm font-medium"><?= $seg['percentage'] ?>%</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="col">
                            <h6 class="text-sm font-medium mb-2">Top Spending Categories</h6>
                            <?php foreach ($top_spending_categories as $cat): ?>
                                <div class="d-flex justify-content-between mb-1">
                                    <span class="text-sm"><?= htmlspecialchars($cat['category']) ?></span>
                                    <span class="text-sm font-medium"><?= $cat['percentage'] ?>%</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card card-border shadow-sm">
                <div class="card-body p-4">
                    <h5 class="mb-3">Top Customers</h5>
                    <?php foreach ($top_customers as $i => $customer): ?>
                        <div class="d-flex align-items-center justify-content-between p-3 bg-light rounded mb-2">
                            <div class="d-flex align-items-center gap-3">
                                <div class="d-flex align-items-center justify-content-center rounded-circle bg-primary text-white fw-bold"
                                     style="width:2rem;height:2rem;">
                                    <?= $i + 1 ?>
                                </div>
                                <div>
                                    <p class="fw-medium mb-0"><?= htmlspecialchars($customer['name']) ?></p>
                                    <p class="text-xs text-muted mb-0"><?= htmlspecialchars($customer['type']) ?></p>
                                </div>
                            </div>
                            <div class="text-end">
                                <p class="fw-bold mb-0">₹<?= number_format($customer['totalSpent'], 0) ?></p>
                                <p class="text-xs text-muted mb-0">Lifetime Value</p>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Add Customer Modal -->
    <div class="modal fade" id="addCustomer" tabindex="-1" aria-labelledby="addCustomerLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="store_dashboard.php?page=customers" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="addCustomerLabel">Add Customer</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">

                        <div class="mb-3">
                            <label class="form-label">Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="name" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Father's Name</label>
                            <input type="text" class="form-control" name="father_name"
                                   placeholder="Optional">
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Village</label>
                            <input type="text" class="form-control" name="village"
                                   placeholder="Optional">
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Address</label>
                            <textarea class="form-control" name="address" rows="2"
                                      placeholder="Optional"></textarea>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Type <span class="text-danger">*</span></label>
                            <select class="form-select" name="type" required>
                                <option value="Retail">Retail</option>
                                <option value="Wholesale">Wholesale</option>
                                <option value="Contractor">Contractor</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Contact</label>
                            <input type="tel" class="form-control" name="contact"
                                   maxlength="10">
                        </div>

                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" name="whatAction" value="add_customer">
                            Save Customer
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Customer Modal -->
    <div class="modal fade" id="editCustomerModal" tabindex="-1" aria-labelledby="editCustomerLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="store_dashboard.php?page=customers" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="editCustomerLabel">Edit Customer</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="customer_Id" id="edit_customer_Id">

                        <div class="mb-3">
                            <label class="form-label">Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="name" id="edit_name" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Father's Name</label>
                            <input type="text" class="form-control" name="father_name" id="edit_father_name" placeholder="Optional">
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Village</label>
                            <input type="text" class="form-control" name="village" id="edit_village" placeholder="Optional">
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Address</label>
                            <textarea class="form-control" name="address" id="edit_address" rows="2" placeholder="Optional"></textarea>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Type <span class="text-danger">*</span></label>
                            <select class="form-select" name="type" id="edit_type" required>
                                <option value="Retail">Retail</option>
                                <option value="Wholesale">Wholesale</option>
                                <option value="Contractor">Contractor</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Contact</label>
                            <input type="tel" class="form-control" name="contact" id="edit_contact" maxlength="10">
                        </div>

                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" name="whatAction" value="edit_customer">
                            Update Customer
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Advance Modal -->
    <div class="modal fade" id="advanceModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="store_dashboard.php?page=customers" method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="advanceModalTitle">Record Advance Payment</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="customer_Id" id="adv_customer_Id">
                        <input type="hidden" name="customer_name" id="adv_customer_name">
                        <input type="hidden" name="whatAction" id="adv_action" value="add_advance">

                        <div class="mb-3">
                            <label class="form-label">Customer</label>
                            <input type="text" class="form-control bg-light" id="adv_display_name" readonly>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Amount (₹) <span class="text-danger">*</span></label>
                            <input type="number" step="0.01" class="form-control" name="amount" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Date</label>
                            <input type="date" class="form-control" name="date" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Payment Method</label>
                            <select class="form-select" name="payment_method" required>
                                <option value="Cash">Cash</option>
                                <option value="Digital payment">Digital / UPI</option>
                                <option value="Payment gateway">Card / Gateway</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Notes</label>
                            <textarea class="form-control" name="notes" rows="2" placeholder="Optional notes..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success" id="adv_submit_btn">Save Advance</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

</div>

<style>
    .space-y-2>*+*  { margin-top: 0.5rem;  }
    .space-y-3>*+*  { margin-top: 0.75rem; }
    .text-sm        { font-size: 0.875rem;  }
    .text-xs        { font-size: 0.75rem;   }
    .font-medium, .fw-medium { font-weight: 500; }
    .font-bold      { font-weight: 700;     }
    .bg-green-subtle        { background-color: #d4edda !important; }
    .text-green             { color: #155724 !important; }
    .bg-gray-subtle         { background-color: #e2e3e5 !important; }
    .text-gray              { color: #41464b !important; }
    .bg-primary-subtle      { background-color: #cfe2ff !important; }
    .bg-secondary-subtle    { background-color: #e2e3e5 !important; }
    .bg-info-subtle         { background-color: #cff4fc !important; }
    .text-info              { color: #0dcaf0 !important; }
    .bg-purple-subtle       { background-color: #e2d9f3 !important; }
    .text-purple            { color: #6f42c1 !important; }
</style>

<script>
    function editCustomer(data) {
        document.getElementById('edit_customer_Id').value = data.customer_Id;
        document.getElementById('edit_name').value = data.name;
        document.getElementById('edit_father_name').value = data.father_name || '';
        document.getElementById('edit_village').value = data.village || '';
        document.getElementById('edit_address').value = data.address || '';
        document.getElementById('edit_type').value = data.type;
        document.getElementById('edit_contact').value = data.contact;
        
        const modal = new bootstrap.Modal(document.getElementById('editCustomerModal'));
        modal.show();
    }

    function takeAdvance(data) {
        document.getElementById('adv_customer_Id').value = data.customer_Id;
        document.getElementById('adv_customer_name').value = data.name;
        document.getElementById('adv_display_name').value = data.name;
        document.getElementById('adv_action').value = 'add_advance';
        document.getElementById('advanceModalTitle').innerText = 'Take Advance Payment (Income)';
        document.getElementById('adv_submit_btn').innerText = 'Save Advance';
        document.getElementById('adv_submit_btn').className = 'btn btn-success';
        
        const modal = new bootstrap.Modal(document.getElementById('advanceModal'));
        modal.show();
    }

    function giveAdvance(data) {
        document.getElementById('adv_customer_Id').value = data.customer_Id;
        document.getElementById('adv_customer_name').value = data.name;
        document.getElementById('adv_display_name').value = data.name;
        document.getElementById('adv_action').value = 'refund_advance';
        document.getElementById('advanceModalTitle').innerText = 'Refund/Give Advance (Expense)';
        document.getElementById('adv_submit_btn').innerText = 'Process Refund';
        document.getElementById('adv_submit_btn').className = 'btn btn-danger';
        
        const modal = new bootstrap.Modal(document.getElementById('advanceModal'));
        modal.show();
    }

    function deleteCustomer(id) {
        if (confirm('Are you sure you want to delete this customer? This action cannot be undone.')) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'store_dashboard.php?page=customers';
            
            const actionInput = document.createElement('input');
            actionInput.type = 'hidden';
            actionInput.name = 'whatAction';
            actionInput.value = 'delete_customer';
            
            const idInput = document.createElement('input');
            idInput.type = 'hidden';
            idInput.name = 'customer_Id';
            idInput.value = id;
            
            form.appendChild(actionInput);
            form.appendChild(idInput);
            document.body.appendChild(form);
            form.submit();
        }
    }

    // Live search
    document.getElementById('searchInput').addEventListener('input', function () {
        const q    = this.value.toLowerCase();
        const rows = document.querySelectorAll('#customerTable tbody tr, #retailTable tbody tr');
        rows.forEach(row => {
            row.style.display = Array.from(row.cells).some(c => c.textContent.toLowerCase().includes(q)) ? '' : 'none';
        });
    });

    // Export CSV
    function exportTableToCSV(filename = 'customers.csv') {
        const table = document.querySelector('#customerTable, #retailTable');
        if (!table) return;
        const csv = Array.from(table.querySelectorAll('tr'))
            .map(row => Array.from(row.querySelectorAll('th, td')).slice(0, -1)
                .map(c => `"${c.innerText.trim().replace(/"/g,'""')}"`)
                .join(','))
            .join('\n');
        const a = document.createElement('a');
        a.href     = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8;' }));
        a.download = filename;
        a.click();
        URL.revokeObjectURL(a.href);
    }
</script>