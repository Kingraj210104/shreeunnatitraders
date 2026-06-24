<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

// Authentication check
if (!(isset($_SESSION["uid"]) && isset($_SESSION["user_type"]) && isset($_SESSION["session_id"]))) {
    header("location:../../login.php");
    exit;
} else {
    if (in_array($_SESSION["user_type"], ['Factory', 'Admin', 'Vendor'])) {
        header("location:../index.php");
        exit;
    } else if ($_SESSION["user_type"] != 'Store') {
        header("location:../../login.php");
        exit;
    }
}
/* ─── AJAX Handlers (Invoice/Expense View/Print) ─── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);

    if (!function_exists('convert_number_to_words')) {
        function convert_number_to_words($number) {
            $hyphen      = '-'; $conjunction = ' and '; $separator   = ', '; $negative    = 'negative '; $decimal     = ' point ';
            $dictionary  = [0=>'zero',1=>'one',2=>'two',3=>'three',4=>'four',5=>'five',6=>'six',7=>'seven',8=>'eight',9=>'nine',10=>'ten',11=>'eleven',12=>'twelve',13=>'thirteen',14=>'fourteen',15=>'fifteen',16=>'sixteen',17=>'seventeen',18=>'eighteen',19=>'nineteen',20=>'twenty',30=>'thirty',40=>'forty',50=>'fifty',60=>'sixty',70=>'seventy',80=>'eighty',90=>'ninety',100=>'hundred',1000=>'thousand',100000=>'lakh',10000000=>'crore'];
            if (!is_numeric($number)) return false;
            if ($number < 0) return $negative . convert_number_to_words(abs($number));
            $string = $fraction = null;
            if (strpos($number, '.') !== false) { list($number, $fraction) = explode('.', $number); }
            switch (true) {
                case $number < 21: $string = $dictionary[$number]; break;
                case $number < 100: $tens = ((int) ($number / 10)) * 10; $units = $number % 10; $string = $dictionary[$tens]; if ($units) $string .= $hyphen . $dictionary[$units]; break;
                case $number < 1000: $hundreds = $number / 100; $remainder = $number % 100; $string = $dictionary[(int) $hundreds] . ' ' . $dictionary[100]; if ($remainder) $string .= $conjunction . convert_number_to_words($remainder); break;
                default:
                    $baseUnit = 1000;
                    if ($number >= 10000000) $baseUnit = 10000000;
                    else if ($number >= 100000) $baseUnit = 100000;
                    $numBaseUnits = (int) ($number / $baseUnit); $remainder = $number % $baseUnit;
                    $string = convert_number_to_words($numBaseUnits) . ' ' . $dictionary[$baseUnit];
                    if ($remainder) { $string .= $remainder < 100 ? $conjunction : $separator; $string .= convert_number_to_words($remainder); }
                    break;
            }
            if (null !== $fraction && is_numeric($fraction)) { $string .= $decimal; foreach (str_split((string) $fraction) as $number) { $string .= $dictionary[$number] . ' '; } }
            return $string;
        }
    }

    if (isset($data['invoice_id']) && !empty($data['invoice_id'])) {
        try {
            $_GET['invoice_id'] = $data['invoice_id'];
            include 'view-invoice.php';
            exit;
        } catch (Exception $e) { echo "Error: " . $e->getMessage(); exit; }
    } else if (isset($data['expense_id']) && !empty($data['expense_id'])) {
        try {
            $exp_id = $conn->real_escape_string($data['expense_id']);
            $expense = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM expenses WHERE id = '$exp_id'"));
            $store = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM store_settings_general LIMIT 1"));
            if (!$expense) throw new Exception("Expense not found.");
            
            ob_start();
            ?>
            <div class="p-4 border">
                <div class="text-center mb-4"><h2 class="mb-0 text-danger"><?= htmlspecialchars($store['store_name']) ?></h2><p class="text-muted">EXPENSE VOUCHER</p></div>
                <div class="row mb-3">
                    <div class="col-6"><strong>Voucher ID:</strong> <?= $expense['id'] ?><br><strong>Date:</strong> <?= date('d M Y', strtotime($expense['date'])) ?></div>
                    <div class="col-6 text-end"><strong>Status:</strong> <span class="badge bg-success"><?= $expense['status'] ?></span><br><strong>Method:</strong> <?= $expense['method'] ?></div>
                </div>
                <hr>
                <table class="table table-bordered">
                    <thead><tr class="table-light"><th>Category</th><th>Details / Vendor</th><th class="text-end">Amount</th></tr></thead>
                    <tbody><tr><td><?= htmlspecialchars($expense['category']) ?></td><td><?= htmlspecialchars($expense['vendor']) ?> <br><small class="text-muted">Added by: <?= $expense['addedBy'] ?></small></td><td class="text-end fw-bold">₹<?= number_format($expense['amount'], 2) ?></td></tr></tbody>
                </table>
            </div>
            <?php
            echo ob_get_clean();
            exit;
        } catch (Exception $e) { echo "Error: " . $e->getMessage(); exit; }
    }
}

// Page routing
$page = isset($_GET['page']) ? $_GET['page'] : 'dashboard';
$valid_pages = ['dashboard', 'billing', 'supply', 'inventory', 'inventory_purchase', 'vendors', 'expenses', 'customers', 'orders', 'payments', 'after_service', 'reports', 'settings', 'view-customer-settlement'];
if (!in_array($page, $valid_pages)) {
    $page = 'dashboard';
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {

    function clean($input)
    {
        return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
    }

    if ($_POST['whatAction'] === 'process_return') {
        $invoice_id = clean($_POST['invoice_id']);
        $status = 'Refund';

        $conn->begin_transaction();

        try {
            $stmt = $conn->prepare("UPDATE invoice SET status = ? WHERE invoice_id = ?");
            if (!$stmt) {
                throw new Exception("Prepare failed: " . $conn->error);
            }

            $stmt->bind_param("ss", $status, $invoice_id);

            if (!$stmt->execute()) {
                throw new Exception("Execute failed: " . $stmt->error);
            }

            $conn->commit();
            $stmt->close();

            header("Location: store_dashboard.php?page=dashboard");
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            http_response_code(500);
            echo json_encode([
                "success" => false,
                "message" => "Return entry failed: " . $e->getMessage()
            ]);
            exit;
        }
    }
}


// Include database connection
require_once 'database.php';

// === AJAX Handler for Dashboard Lists ===
if (isset($_GET['action']) && $_GET['action'] === 'get_dashboard_list') {
    header('Content-Type: application/json');
    $type   = $_GET['type'] ?? '';
    $period = $_GET['period'] ?? '';
    $start  = '';
    $end    = date('Y-m-d');

    if ($period === 'today') { $start = date('Y-m-d'); }
    else if ($period === 'week') { $start = date('Y-m-d', strtotime('monday this week')); }
    else if ($period === 'month') { $start = date('Y-m-01'); }
    else if ($period === 'year') { $start = date('Y-01-01'); }

    $data = [];
    try {
        if ($type === 'sales') {
            $query = "SELECT invoice_id, date, customer_name, grand_total, status FROM invoice WHERE created_for = ? AND DATE(date) BETWEEN ? AND ? AND invoice_id NOT LIKE 'QT-%' AND invoice_id NOT LIKE 'QTWO-%' ORDER BY date DESC, invoice_id DESC";
            $stmt  = $conn->prepare($query);
            $stmt->bind_param("sss", $user_name, $start, $end);
            $stmt->execute();
            $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } else if ($type === 'expenses') {
            $query = "SELECT id, date, category, addedBy, amount, vendor, status FROM expenses WHERE DATE(date) BETWEEN ? AND ? ORDER BY date DESC, id DESC";
            $stmt  = $conn->prepare($query);
            $stmt->bind_param("ss", $start, $end);
            $stmt->execute();
            $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } else if ($type === 'advances') {
            $query = "SELECT id, date, customer_name, amount, type, payment_method FROM customer_advances WHERE created_for = ? AND DATE(date) BETWEEN ? AND ? ORDER BY date DESC, id DESC";
            $stmt  = $conn->prepare($query);
            $stmt->bind_param("sss", $user_name, $start, $end);
            $stmt->execute();
            $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } else if ($type === 'income') {
            $query = "
                (SELECT 'Invoice Payment' COLLATE utf8mb4_unicode_ci as source, 
                        ip.invoice_id COLLATE utf8mb4_unicode_ci as ref, 
                        i.customer_name COLLATE utf8mb4_unicode_ci as customer_name, 
                        ip.amount, 
                        ip.payment_date as date 
                 FROM invoice_payments ip JOIN invoice i ON ip.invoice_id = i.invoice_id 
                 WHERE i.created_for = ? AND DATE(ip.payment_date) BETWEEN ? AND ?)
                UNION ALL
                (SELECT 'Initial Payment' COLLATE utf8mb4_unicode_ci, 
                        i.invoice_id COLLATE utf8mb4_unicode_ci, 
                        i.customer_name COLLATE utf8mb4_unicode_ci, 
                        i.paid_amount as amount, 
                        i.date 
                 FROM invoice i 
                 WHERE i.created_for = ? AND DATE(i.date) BETWEEN ? AND ? AND i.paid_amount > 0 AND i.invoice_id NOT IN (SELECT invoice_id FROM invoice_payments))
                UNION ALL
                (SELECT 'Advance' COLLATE utf8mb4_unicode_ci as source, 
                        customer_Id COLLATE utf8mb4_unicode_ci as ref, 
                        customer_name COLLATE utf8mb4_unicode_ci as customer_name, 
                        (CASE WHEN type='Taken' THEN amount ELSE -amount END) as amount, 
                        date 
                 FROM customer_advances 
                 WHERE created_for = ? AND DATE(date) BETWEEN ? AND ?)
                ORDER BY date DESC
            ";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("sssssssss", $user_name, $start, $end, $user_name, $start, $end, $user_name, $start, $end);
            $stmt->execute();
            $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } else if ($type === 'get_customer_advance') {
            $invoice_id = $_GET['invoice_id'] ?? '';
            // 1. Get customer ID and name from invoice
            $inv_stmt = $conn->prepare("SELECT customer_Id, customer_name FROM invoice WHERE invoice_id = ? AND created_for = ?");
            $inv_stmt->bind_param("ss", $invoice_id, $user_name);
            $inv_stmt->execute();
            $inv_res = $inv_stmt->get_result()->fetch_assoc();
            
            if (!$inv_res) throw new Exception("Invoice not found.");
            $c_id = $inv_res['customer_Id'];
            $c_name = $inv_res['customer_name'];

            // 2. Calculate net advance balance
            if (!empty($c_id)) {
                // Precise match using ID
                $adv_stmt = $conn->prepare("SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) as balance FROM customer_advances WHERE customer_Id = ? AND created_for = ?");
                $adv_stmt->bind_param("ss", $c_id, $user_name);
            } else {
                // Fallback to Name-based for legacy/unlinked data
                $adv_stmt = $conn->prepare("SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) as balance FROM customer_advances WHERE customer_name = ? AND created_for = ?");
                $adv_stmt->bind_param("ss", $c_name, $user_name);
            }
            $adv_stmt->execute();
            $data = [
                'balance' => (float)($adv_stmt->get_result()->fetch_assoc()['balance'] ?? 0), 
                'customer_name' => $c_name,
                'customer_Id' => $c_id
            ];
        } else if ($type === 'get_customer_advance_by_name') {
            $c_name = $_GET['customer_name'] ?? '';
            $adv_stmt = $conn->prepare("SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) as balance FROM customer_advances WHERE customer_name = ? AND created_for = ?");
            $adv_stmt->bind_param("ss", $c_name, $user_name);
            $adv_stmt->execute();
            $data = ['balance' => (float)($adv_stmt->get_result()->fetch_assoc()['balance'] ?? 0)];
        } else if ($type === 'get_customer_advance_by_id') {
            $c_id = $_GET['customer_Id'] ?? '';
            $adv_stmt = $conn->prepare("SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) as balance FROM customer_advances WHERE customer_Id = ? AND created_for = ?");
            $adv_stmt->bind_param("ss", $c_id, $user_name);
            $adv_stmt->execute();
            $data = ['balance' => (float)($adv_stmt->get_result()->fetch_assoc()['balance'] ?? 0)];
        }
        echo json_encode(["success" => true, "data" => $data]);
    } catch (Exception $e) {
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Retail Store Dashboard - Shree Unnati Wires & Traders</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.5/dist/css/bootstrap.min.css" rel="stylesheet"
        crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="../../public/css/styles.css">
    <style>
        .stat-card { cursor: pointer; transition: transform 0.2s, box-shadow 0.2s; }
        .stat-card:hover { transform: translateY(-5px); box-shadow: 0 8px 15px rgba(0,0,0,0.1) !important; }
        .stat-card .card-body { position: relative; }
        .stat-card::after { content: '\f061'; font-family: 'Font Awesome 6 Free'; font-weight: 900; position: absolute; right: 20px; bottom: 20px; opacity: 0; transition: opacity 0.2s, right 0.2s; color: #ccc; }
        .stat-card:hover::after { opacity: 1; right: 15px; }
    </style>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.2/html2pdf.bundle.min.js"></script>
</head>

<body>
    <?php include '_retail_nav.php'; ?>

    <!-- Main Content -->
    <main>
        <?php if ($page === 'dashboard'): ?>
            <div class="main-content">
                <h1>Retail Store Dashboard</h1>
                <p>Manage store operations, sales, and inventory</p>

                <?php

                $currentMonth = date('Y-m');
                $lastMonth = date('Y-m', strtotime('-1 month'));

                // 1. Store Visitors
                function getStoreVisitors($conn, $user_name, $month)
                {
                    try {
                        $query = "SELECT COUNT(DISTINCT TRIM(LOWER(customer_name))) as count FROM invoice WHERE created_for = ? AND DATE_FORMAT(date, '%Y-%m') = ?";
                        $stmt = $conn->prepare($query);
                        if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                        $stmt->bind_param("ss", $user_name, $month);
                        $stmt->execute();
                        return $stmt->get_result()->fetch_assoc()['count'] ?? 0;
                    } catch (Exception $e) {
                        error_log("getStoreVisitors error: " . $e->getMessage());
                        return 0;
                    }
                }

                $visitorsCurrent = getStoreVisitors($conn, $user_name, $currentMonth);
                $visitorsLast    = getStoreVisitors($conn, $user_name, $lastMonth);
                $visitorsChange  = ($visitorsLast > 0) ? round((($visitorsCurrent - $visitorsLast) / $visitorsLast) * 100, 1) : 0;

                // 2. Pending Orders
                try {
                    $query2 = "SELECT COUNT(*) as count FROM invoice WHERE created_for = ? AND status = 'Pending'";
                    $stmt2 = $conn->prepare($query2);
                    if (!$stmt2) throw new Exception("Prepare failed: " . $conn->error);
                    $stmt2->bind_param("s", $user_name);
                    $stmt2->execute();
                    $pending_orders = $stmt2->get_result()->fetch_assoc()['count'] ?? 0;
                } catch (Exception $e) {
                    error_log("Pending orders error: " . $e->getMessage());
                    $pending_orders = 0;
                }

                // 3. Average Basket
                function getAvgBasket($conn, $user_name, $month)
                {
                    try {
                        $query = "SELECT AVG(grand_total) as avg FROM invoice WHERE created_for = ? AND DATE_FORMAT(date, '%Y-%m') = ?";
                        $stmt = $conn->prepare($query);
                        if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                        $stmt->bind_param("ss", $user_name, $month);
                        $stmt->execute();
                        return round($stmt->get_result()->fetch_assoc()['avg'] ?? 0, 2);
                    } catch (Exception $e) {
                        error_log("getAvgBasket error: " . $e->getMessage());
                        return 0;
                    }
                }

                $avgCurrent = getAvgBasket($conn, $user_name, $currentMonth);
                $avgLast    = getAvgBasket($conn, $user_name, $lastMonth);
                $avgChange  = ($avgLast > 0) ? round((($avgCurrent - $avgLast) / $avgLast) * 100, 1) : 0;
                ?>

                <!-- Cards Row 1 -->
                <div class="row">
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #198754;" onclick="location.href='?page=customers'">
                            <div class="card-body">
                                <h6 class="text-muted">Store Visitors</h6>
                                <h3 class="fw-bold"><?php echo $visitorsCurrent; ?></h3>
                                <p class="<?php echo ($visitorsChange >= 0) ? 'text-success' : 'text-danger'; ?>">
                                    <?php echo ($visitorsChange >= 0 ? '+' : '') . $visitorsChange; ?>% vs last month
                                </p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #ffc107; cursor: pointer;" onclick="location.href='?page=billing&status=Pending'">
                            <div class="card-body">
                                <h6 class="text-muted">Pending Orders</h6>
                                <h3 class="fw-bold"><?php echo $pending_orders; ?></h3>
                                <p>Live unpaid orders</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #6f42c1; cursor: pointer;" onclick="location.href='?page=reports&metric=avg_basket'">
                            <div class="card-body">
                                <h6 class="text-muted">Average Basket</h6>
                                <h3 class="fw-bold">₹<?php echo number_format($avgCurrent); ?></h3>
                                <p class="<?php echo ($avgChange >= 0) ? 'text-success' : 'text-danger'; ?>">
                                    <?php echo ($avgChange >= 0 ? '+' : '') . $avgChange; ?>% vs last month
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                <?php
                date_default_timezone_set('Asia/Kolkata');

                function getSalesAmount($conn, $user_name, $startDate, $endDate)
                {
                    try {
                        // Only Invoices grand_total (minus refunds if any)
                        $query = "SELECT SUM(grand_total) as total FROM invoice WHERE created_for = ? AND DATE(date) BETWEEN ? AND ? AND invoice_id NOT LIKE 'QT-%' AND invoice_id NOT LIKE 'QTWO-%'";
                        $stmt = $conn->prepare($query);
                        if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                        $stmt->bind_param("sss", $user_name, $startDate, $endDate);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        return $result->fetch_assoc()['total'] ?? 0;
                    } catch (Exception $e) {
                        return 0;
                    }
                }

                function getAdvancesAmount($conn, $user_name, $startDate, $endDate)
                {
                    try {
                        // Advances Taken minus Refunds
                        $query = "SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) as total FROM customer_advances WHERE created_for = ? AND DATE(date) BETWEEN ? AND ?";
                        $stmt = $conn->prepare($query);
                        $stmt->bind_param("sss", $user_name, $startDate, $endDate);
                        $stmt->execute();
                        return $stmt->get_result()->fetch_assoc()['total'] ?? 0;
                    } catch (Exception $e) { return 0; }
                }

                function getIncomeAmount($conn, $user_name, $startDate, $endDate)
                {
                    try {
                        // Total Cash = Initial paid on invoices + Partial payments + Net advances
                        $query = "SELECT (
                            IFNULL((SELECT SUM(paid_amount) FROM invoice WHERE created_for = ? AND DATE(date) BETWEEN ? AND ? AND invoice_id NOT IN (SELECT invoice_id FROM invoice_payments)), 0) + 
                            IFNULL((SELECT SUM(ip.amount) FROM invoice_payments ip JOIN invoice i ON ip.invoice_id = i.invoice_id WHERE i.created_for = ? AND DATE(ip.payment_date) BETWEEN ? AND ?), 0) + 
                            IFNULL((SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) FROM customer_advances WHERE created_for = ? AND DATE(date) BETWEEN ? AND ?), 0)
                        ) as total";
                        $stmt = $conn->prepare($query);
                        $stmt->bind_param("sssssssss", $user_name, $startDate, $endDate, $user_name, $startDate, $endDate, $user_name, $startDate, $endDate);
                        $stmt->execute();
                        return $stmt->get_result()->fetch_assoc()['total'] ?? 0;
                    } catch (Exception $e) { return 0; }
                }

                function getPercentageChange($current, $previous)
                {
                    if ($previous == 0)
                        return $current > 0 ? 100 : 0;
                    return round((($current - $previous) / $previous) * 100, 1);
                }

                // === TIME PERIODS ===
                $today     = date('Y-m-d');
                $yesterday = date('Y-m-d', strtotime('-1 day'));
                $mondayThisWeek = date('Y-m-d', strtotime('monday this week'));
                $mondayLastWeek = date('Y-m-d', strtotime('monday last week'));
                $sundayLastWeek = date('Y-m-d', strtotime('sunday last week'));
                $firstDayThisMonth = date('Y-m-01');
                $firstDayLastMonth = date('Y-m-01', strtotime('first day of last month'));
                $lastDayLastMonth  = date('Y-m-t', strtotime('last month'));
                $firstDayThisYear = date('Y-01-01');

                // === SALES ===
                $todaySales     = getSalesAmount($conn, $user_name, $today, $today);
                $yesterdaySales = getSalesAmount($conn, $user_name, $yesterday, $yesterday);
                $todayChange    = getPercentageChange($todaySales, $yesterdaySales);
                $thisWeekSales = getSalesAmount($conn, $user_name, $mondayThisWeek, $today);
                $thisMonthSales = getSalesAmount($conn, $user_name, $firstDayThisMonth, $today);

                // === ADVANCES ===
                $todayAdv = getAdvancesAmount($conn, $user_name, $today, $today);
                $thisWeekAdv = getAdvancesAmount($conn, $user_name, $mondayThisWeek, $today);
                $thisMonthAdv = getAdvancesAmount($conn, $user_name, $firstDayThisMonth, $today);

                // === TOTAL INCOME (GRAND TOTAL) ===
                $todayIncome = getIncomeAmount($conn, $user_name, $today, $today);
                $thisWeekIncome = getIncomeAmount($conn, $user_name, $mondayThisWeek, $today);
                $thisMonthIncome = getIncomeAmount($conn, $user_name, $firstDayThisMonth, $today);
                $thisYearIncome = getIncomeAmount($conn, $user_name, $firstDayThisYear, $today);

                // === EXPENSES ===
                function getExpensesAmount($conn, $startDate, $endDate) {
                    try {
                        $query = "SELECT SUM(amount) as total FROM expenses WHERE DATE(date) BETWEEN ? AND ?";
                        $stmt = $conn->prepare($query);
                        if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                        $stmt->bind_param("ss", $startDate, $endDate);
                        $stmt->execute();
                        return $stmt->get_result()->fetch_assoc()['total'] ?? 0;
                    } catch (Exception $e) { return 0; }
                }

                $todayExp     = getExpensesAmount($conn, $today, $today);
                $thisWeekExp  = getExpensesAmount($conn, $mondayThisWeek, $today);
                $thisMonthExp = getExpensesAmount($conn, $firstDayThisMonth, $today);
                ?>

                <!-- Row 1: Sales Analysis -->
                <div class="d-flex align-items-center gap-2 mb-3 mt-4">
                    <div class="bg-primary rounded-circle d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;">
                        <i class="fas fa-shopping-cart text-white fa-sm"></i>
                    </div>
                    <h5 class="mb-0 fw-bold">Pure Sales (Invoices)</h5>
                </div>
                <div class="row">
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #0d6efd;" onclick="showDashboardList('sales', 'today')">
                            <div class="card-body">
                                <h6 class="text-muted">Today's Sales</h6>
                                <h3 class="fw-bold">₹<?= number_format($todaySales) ?></h3>
                                <p class="<?= $todayChange >= 0 ? 'text-success' : 'text-danger' ?> mb-0 small">
                                    <?= ($todayChange >= 0 ? '+' : '') . $todayChange ?>% vs yesterday
                                </p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #0d6efd;" onclick="showDashboardList('sales', 'week')">
                            <div class="card-body">
                                <h6 class="text-muted">This Week Sales</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisWeekSales) ?></h3>
                                <p class="text-secondary mb-0 small">Total invoices this week</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #0d6efd;" onclick="showDashboardList('sales', 'month')">
                            <div class="card-body">
                                <h6 class="text-muted">This Month Sales</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisMonthSales) ?></h3>
                                <p class="text-secondary mb-0 small">Total invoices this month</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Row 2: Customer Advances -->
                <div class="d-flex align-items-center gap-2 mb-3 mt-2">
                    <div class="bg-info rounded-circle d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;">
                        <i class="fas fa-hand-holding-dollar text-white fa-sm"></i>
                    </div>
                    <h5 class="mb-0 fw-bold">Customer Advances</h5>
                </div>
                <div class="row">
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #0dcaf0;" onclick="showDashboardList('advances', 'today')">
                            <div class="card-body">
                                <h6 class="text-muted">Today's Advances</h6>
                                <h3 class="fw-bold">₹<?= number_format($todayAdv) ?></h3>
                                <p class="text-secondary mb-0 small">Advances collected today</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #0dcaf0;" onclick="showDashboardList('advances', 'week')">
                            <div class="card-body">
                                <h6 class="text-muted">Week Advances</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisWeekAdv) ?></h3>
                                <p class="text-secondary mb-0 small">Advances collected this week</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #0dcaf0;" onclick="showDashboardList('advances', 'month')">
                            <div class="card-body">
                                <h6 class="text-muted">Month Advances</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisMonthAdv) ?></h3>
                                <p class="text-secondary mb-0 small">Advances collected this month</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Row 3: Business Expenses -->
                <div class="d-flex align-items-center gap-2 mb-3 mt-2">
                    <div class="bg-danger rounded-circle d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;">
                        <i class="fas fa-file-invoice-dollar text-white fa-sm"></i>
                    </div>
                    <h5 class="mb-0 fw-bold">Business Expenses</h5>
                </div>
                <div class="row">
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #dc3545;" onclick="showDashboardList('expenses', 'today')">
                            <div class="card-body">
                                <h6 class="text-muted">Today's Expenses</h6>
                                <h3 class="fw-bold">₹<?= number_format($todayExp) ?></h3>
                                <p class="text-secondary mb-0 small">Expenditures for today</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #dc3545;" onclick="showDashboardList('expenses', 'week')">
                            <div class="card-body">
                                <h6 class="text-muted">Week Expenses</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisWeekExp) ?></h3>
                                <p class="text-secondary mb-0 small">Expenditures this week</p>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4 col-sm-6 mb-4">
                        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #dc3545;" onclick="showDashboardList('expenses', 'month')">
                            <div class="card-body">
                                <h6 class="text-muted">Month Expenses</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisMonthExp) ?></h3>
                                <p class="text-secondary mb-0 small">Expenditures this month</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Row 4: Grand Total Income -->
                <div class="d-flex align-items-center gap-2 mb-3 mt-2">
                    <div class="bg-success rounded-circle d-flex align-items-center justify-content-center" style="width: 32px; height: 32px;">
                        <i class="fas fa-wallet text-white fa-sm"></i>
                    </div>
                    <h5 class="mb-0 fw-bold">Grand Total Income (Cash Inflow)</h5>
                </div>
                <div class="row">
                    <div class="col-md-3 col-sm-6 mb-4">
                        <div class="card stat-card border-0 shadow-sm bg-success text-white" onclick="showDashboardList('income', 'today')">
                            <div class="card-body">
                                <h6 class="opacity-75">Today Income</h6>
                                <h3 class="fw-bold">₹<?= number_format($todayIncome) ?></h3>
                                <div class="small">Money received today</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6 mb-4">
                        <div class="card stat-card border-0 shadow-sm bg-success text-white" onclick="showDashboardList('income', 'week')">
                            <div class="card-body">
                                <h6 class="opacity-75">Week Income</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisWeekIncome) ?></h3>
                                <div class="small">Money received this week</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6 mb-4">
                        <div class="card stat-card border-0 shadow-sm bg-success text-white" onclick="showDashboardList('income', 'month')">
                            <div class="card-body">
                                <h6 class="opacity-75">Month Income</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisMonthIncome) ?></h3>
                                <div class="small">Money received this month</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3 col-sm-6 mb-4">
                        <div class="card stat-card border-0 shadow-sm bg-primary text-white" onclick="showDashboardList('income', 'year')">
                            <div class="card-body">
                                <h6 class="opacity-75">Year Income (YTD)</h6>
                                <h3 class="fw-bold">₹<?= number_format($thisYearIncome) ?></h3>
                                <div class="small">Since Jan 1st, <?= date('Y') ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Bar chart & alerts -->
                <div class="row mb-4"
                    style="background: white; padding: 20px; border-radius: 12px; box-shadow: 0 2px 6px rgba(0, 0, 0, 0.05);">
                    <div class="col-md-8 col-sm-12 mb-4 text-center">
                        <h3>Sales Performance (Last 7 Days)</h3>
                        <p>Daily revenue breakdown</p>
                        <canvas id="barChart"></canvas>
                    </div>
                </div>

                <!-- Pie charts -->
                <div class="chart-container mb-4">
                    <div class="chart-box">
                        <h3>Inventory Stock</h3>
                        <div style="position: relative; width: 100%; max-width: 300px; margin: 0 auto;">
                            <canvas id="productChart"></canvas>
                        </div>
                    </div>
                    <div class="chart-box">
                        <h3>Sales by Payment Method</h3>
                        <div style="position: relative; width: 100%; max-width: 300px; margin: 0 auto;">
                            <canvas id="salesByCategory"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Inventory Status -->
                <div class="card mb-4">
                    <div class="alert-card p-3">
                        <?php
                        try {
                            // Query count of items where stock <= reorder_point
                            $lowCountStmt = $conn->prepare("SELECT COUNT(*) AS low_count FROM retail_invetory WHERE inventory_of = ? AND stock <= reorder_point AND stock > 0");
                            $lowCountStmt->bind_param("s", $user_name);
                            $lowCountStmt->execute();
                            $lowCount = $lowCountStmt->get_result()->fetch_assoc()['low_count'] ?? 0;
                            $lowCountStmt->close();

                            if ($lowCount > 0) {
                                echo '<div class="alert alert-warning d-flex align-items-center justify-content-between p-3 mb-3 border-warning-subtle shadow-sm" style="border-radius: 8px;">
                                        <div>
                                            <i class="fas fa-exclamation-triangle text-warning me-2 fs-5"></i>
                                            <span class="fw-bold text-dark">' . $lowCount . ' items are short / low in stock in store inventory!</span>
                                        </div>
                                        <a href="?page=inventory&tab=low" class="btn btn-warning btn-sm fw-bold">View Low Stock List</a>
                                      </div>';
                            }

                            $sql  = "SELECT item_name, stock, reorder_point FROM retail_invetory WHERE inventory_of = ?";
                            $stmt = $conn->prepare($sql);
                            if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                            $stmt->bind_param("s", $user_name);
                            $stmt->execute();
                            $result = $stmt->get_result();

                            while ($row = $result->fetch_assoc()) {
                                $itemName    = htmlspecialchars($row['item_name']);
                                $stock       = (int) $row['stock'];
                                $reorderPoint = (int) $row['reorder_point'];
                                $maxStock    = max($reorderPoint * 2, 1);
                                $percentage  = min(100, ($stock / $maxStock) * 100);
                                ?>
                                <div class="mb-2">
                                    <div class="d-flex justify-content-between">
                                        <span class="stock-label"><?= $itemName ?></span>
                                        <span class="stock-count"><?= $stock ?> unit left</span>
                                    </div>
                                    <div class="progress bg-light">
                                        <div class="progress-bar bg-primary" style="width: <?= $percentage ?>%"></div>
                                        <div class="progress-bar bg-warning" style="width: <?= 100 - $percentage ?>%"></div>
                                    </div>
                                </div>
                                <?php
                            }
                            $stmt->close();
                        } catch (Exception $e) {
                            error_log("Inventory status error: " . $e->getMessage());
                            echo '<p class="text-danger">Unable to load inventory status.</p>';
                        }
                        ?>
                    </div>
                </div>

                <!-- Quick Access -->
                <div class="card p-4 shadow-sm mb-4 border-0" style="background: #f8f9fa;">
                    <h5 class="mb-4 fw-bold text-dark"><i class="fas fa-bolt text-warning me-2"></i>Quick Access</h5>
                    <div class="row g-3">
                        <div class="col-md-2 col-sm-4 col-6">
                            <a href="?page=billing" class="btn btn-white w-100 py-3 shadow-sm border-0 d-flex flex-column align-items-center gap-2 quick-access-btn">
                                <i class="fas fa-file-invoice-dollar fa-2x text-primary"></i>
                                <span class="small fw-bold">Create Invoice</span>
                            </a>
                        </div>
                        <div class="col-md-2 col-sm-4 col-6">
                            <a href="?page=inventory" class="btn btn-white w-100 py-3 shadow-sm border-0 d-flex flex-column align-items-center gap-2 quick-access-btn">
                                <i class="fas fa-box fa-2x text-success"></i>
                                <span class="small fw-bold">Inventory</span>
                            </a>
                        </div>
                        <div class="col-md-2 col-sm-4 col-6">
                            <a href="?page=expenses" class="btn btn-white w-100 py-3 shadow-sm border-0 d-flex flex-column align-items-center gap-2 quick-access-btn">
                                <i class="fas fa-receipt fa-2x text-danger"></i>
                                <span class="small fw-bold">Add Expense</span>
                            </a>
                        </div>
                        <div class="col-md-2 col-sm-4 col-6">
                            <a href="?page=inventory_purchase" class="btn btn-white w-100 py-3 shadow-sm border-0 d-flex flex-column align-items-center gap-2 quick-access-btn">
                                <i class="fas fa-truck-loading fa-2x text-warning"></i>
                                <span class="small fw-bold">Purchase Bill</span>
                            </a>
                        </div>
                        <div class="col-md-2 col-sm-4 col-6">
                            <a href="?page=customers" class="btn btn-white w-100 py-3 shadow-sm border-0 d-flex flex-column align-items-center gap-2 quick-access-btn">
                                <i class="fas fa-users fa-2x text-info"></i>
                                <span class="small fw-bold">Customers</span>
                            </a>
                        </div>
                        <div class="col-md-2 col-sm-4 col-6">
                            <a href="?page=reports" class="btn btn-white w-100 py-3 shadow-sm border-0 d-flex flex-column align-items-center gap-2 quick-access-btn">
                                <i class="fas fa-chart-bar fa-2x text-purple"></i>
                                <span class="small fw-bold">Reports</span>
                            </a>
                        </div>
                    </div>
                </div>

                <style>
                    .quick-access-btn {
                        transition: all 0.3s ease;
                        background: white;
                    }
                    .quick-access-btn:hover {
                        transform: translateY(-5px);
                        box-shadow: 0 5px 15px rgba(0,0,0,0.1) !important;
                        background: #fff;
                    }
                    .text-purple { color: #6f42c1; }
                </style>

                <?php
                // Check if user has Delete permission
                $hasDeletePermission = false;
                try {
                    $permissionSql    = "SELECT Permission FROM user_management WHERE User_Name = ?";
                    $permissionStmt   = $conn->prepare($permissionSql);
                    if (!$permissionStmt) throw new Exception("Prepare failed: " . $conn->error);
                    $permissionStmt->bind_param("s", $user_name);
                    $permissionStmt->execute();
                    $permissionResult = $permissionStmt->get_result();
                    if ($permissionResult->num_rows > 0) {
                        $permissionRow       = $permissionResult->fetch_assoc();
                        $permissions         = json_decode($permissionRow['Permission'], true);
                        $hasDeletePermission = is_array($permissions) && in_array('Delete', $permissions);
                    }
                    $permissionStmt->close();
                } catch (Exception $e) {
                    error_log("Permission check error: " . $e->getMessage());
                    $hasDeletePermission = false;
                }
                ?>

                <!-- Recent Sales Table -->
                <div class="card p-3 shadow-sm my-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0">Recent Transactions</h5>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover">
                            <thead>
                                <tr>
                                    <th>Invoice ID</th>
                                    <th>Sales ID</th>
                                    <th>Payment ID</th>
                                    <th>Customer</th>
                                    <th>Date</th>
                                    <th>Due Date</th>
                                    <th>Document Type</th>
                                    <th>Tax Rate</th>
                                    <th>Items</th>
                                    <th>Description</th>
                                    <th>Quantity</th>
                                    <th>Notes</th>
                                    <th>GST Amount</th>
                                    <th>Grand Total</th>
                                    <th>Created By</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                try {
                                    $txnQuery = "
                                         (SELECT 'invoice' COLLATE utf8mb4_unicode_ci as type, 
                                                 invoice_id COLLATE utf8mb4_unicode_ci as invoice_id, 
                                                 Sales_Id COLLATE utf8mb4_unicode_ci as Sales_Id, 
                                                 payment_id COLLATE utf8mb4_unicode_ci as payment_id, 
                                                 customer_name COLLATE utf8mb4_unicode_ci as customer_name, 
                                                 date, 
                                                 due_date, 
                                                 document_type COLLATE utf8mb4_unicode_ci as document_type, 
                                                 tax_rate, 
                                                 item_name COLLATE utf8mb4_unicode_ci as item_name, 
                                                 description COLLATE utf8mb4_unicode_ci as description, 
                                                 quantity, 
                                                 notes COLLATE utf8mb4_unicode_ci as notes, 
                                                 GST_amount, 
                                                 grand_total, 
                                                 created_by COLLATE utf8mb4_unicode_ci as created_by, 
                                                 status COLLATE utf8mb4_unicode_ci as status 
                                          FROM invoice WHERE created_for = ?)
                                         UNION
                                         (SELECT 'advance' COLLATE utf8mb4_unicode_ci, 
                                                 CAST(id AS CHAR) COLLATE utf8mb4_unicode_ci, 
                                                 'N/A' COLLATE utf8mb4_unicode_ci, 
                                                 'N/A' COLLATE utf8mb4_unicode_ci, 
                                                 customer_name COLLATE utf8mb4_unicode_ci, 
                                                 date, 
                                                 date as due_date, 
                                                 'Advance' COLLATE utf8mb4_unicode_ci, 
                                                 0 as tax_rate, 
                                                 'Customer Advance' COLLATE utf8mb4_unicode_ci, 
                                                 type COLLATE utf8mb4_unicode_ci, 
                                                 1 as quantity, 
                                                 notes COLLATE utf8mb4_unicode_ci, 
                                                 0 as GST_amount, 
                                                 amount as grand_total, 
                                                 created_for COLLATE utf8mb4_unicode_ci, 
                                                 (CASE WHEN type='Taken' THEN 'Completed' ELSE 'Refunded' END) COLLATE utf8mb4_unicode_ci
                                          FROM customer_advances WHERE created_for = ?)
                                         ORDER BY date DESC, invoice_id DESC LIMIT 50
                                     ";
                                    $txnStmt = $conn->prepare($txnQuery);
                                    if (!$txnStmt) throw new Exception("Prepare failed: " . $conn->error);
                                    $txnStmt->bind_param("ss", $user_name, $user_name);
                                    $txnStmt->execute();
                                    $result = $txnStmt->get_result();

                                    if ($result->num_rows > 0) {
                                        while ($row = $result->fetch_assoc()) {
                                            $invoiceData = json_encode(['invoice_id' => $row['invoice_id']]);
                                            echo "<tr data-invoice='" . htmlspecialchars($invoiceData, ENT_QUOTES) . "'>";
                                            echo "<td>" . htmlspecialchars($row['invoice_id']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['Sales_Id']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['payment_id']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['customer_name']) . "</td>";
                                            echo "<td>" . date('d-M-Y', strtotime($row['date'])) . "</td>";
                                            echo "<td>" . date('d-M-Y', strtotime($row['due_date'])) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['document_type']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['tax_rate']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['item_name']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['description']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['quantity']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['notes']) . "</td>";
                                            echo "<td>₹" . number_format($row['GST_amount'], 2) . "</td>";
                                            echo "<td>₹" . number_format($row['grand_total'], 2) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['created_by']) . "</td>";
                                            echo "<td>" . htmlspecialchars($row['status']) . "</td>";
                                            echo '<td><div class="d-flex gap-2">';
                                            if ($row['type'] === 'advance') {
                                                echo '<a href="view-payment.php?advance_id=' . urlencode($row['invoice_id']) . '" class="btn btn-outline-primary btn-sm" title="View"><i class="fa-regular fa-eye"></i></a>';
                                            } else {
                                                echo '<a href="view-invoice.php?invoice_id=' . urlencode($row['invoice_id']) . '" target="_blank" class="btn btn-outline-primary btn-sm" title="View"><i class="fa-regular fa-eye"></i></a>
                                                      <a href="view-invoice.php?invoice_id=' . urlencode($row['invoice_id']) . '&print=1" target="_blank" class="btn btn-outline-primary btn-sm" title="Print"><i class="fa-solid fa-print"></i></a>
                                                      <a href="view-invoice.php?invoice_id=' . urlencode($row['invoice_id']) . '&download=1" target="_blank" class="btn btn-outline-success btn-sm" title="Download"><i class="fa-solid fa-download"></i></a>';
                                            }
                                            if ($hasDeletePermission && $row['status'] !== 'Refund' && $row['type'] !== 'advance'): ?>
                                                <form method="post" action=""
                                                    onsubmit="return confirm('Are you sure you want to cancel this invoice?');">
                                                    <input type="hidden" name="invoice_id"
                                                        value="<?php echo htmlspecialchars($row['invoice_id']); ?>">
                                                    <button type="submit" name="cancelInvoice" class="btn btn-danger btn-sm">
                                                        <i class="fa-solid fa-xmark"></i> Cancel
                                                    </button>
                                                </form>
                                            <?php endif;
                                            echo '</div></td>';
                                            echo "</tr>";
                                        }
                                    } else {
                                        echo "<tr><td colspan='17' class='text-center'>No transactions found</td></tr>";
                                    }
                                    $txnStmt->close();
                                } catch (Exception $e) {
                                    error_log("Transactions fetch error: " . $e->getMessage());
                                    echo "<tr><td colspan='17' class='text-center text-danger'>Failed to load transactions.</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php
                if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['cancelInvoice']) && $hasDeletePermission) {
                    $invoice_id = $conn->real_escape_string($_POST['invoice_id']);

                    $conn->begin_transaction();

                    try {
                        // 1. Fetch items & quantities from invoice
                        $fetchStmt = $conn->prepare("SELECT item_name, quantity FROM invoice WHERE invoice_id = ? AND created_for = ?");
                        if (!$fetchStmt) throw new Exception("Prepare failed: " . $conn->error);
                        $fetchStmt->bind_param("ss", $invoice_id, $user_name);
                        $fetchStmt->execute();
                        $fetchResult = $fetchStmt->get_result();
                        $invoiceRow  = $fetchResult->fetch_assoc();
                        $fetchStmt->close();

                        if (!$invoiceRow) {
                            throw new Exception("Invoice not found or access denied.");
                        }

                        $itemNames = explode(",", $invoiceRow['item_name']);
                        $quantities = explode(",", $invoiceRow['quantity']);

                        // 2. Mark invoice as Refund and negate grand_total
                        $updateInvoiceStmt = $conn->prepare("UPDATE invoice SET grand_total = -grand_total, status = 'Refund' WHERE invoice_id = ? AND created_for = ?");
                        if (!$updateInvoiceStmt) throw new Exception("Prepare failed: " . $conn->error);
                        $updateInvoiceStmt->bind_param("ss", $invoice_id, $user_name);
                        if (!$updateInvoiceStmt->execute()) throw new Exception("Invoice update failed: " . $updateInvoiceStmt->error);
                        $updateInvoiceStmt->close();

                        // 3. Restore stock for each item
                        for ($i = 0; $i < count($itemNames); $i++) {
                            $item = trim($itemNames[$i]);
                            $qty  = intval($quantities[$i] ?? 0);

                            if ($item === '' || $qty <= 0) continue;

                            $latestStockStmt = $conn->prepare(
                                "SELECT Id FROM retail_invetory WHERE item_name = ? AND inventory_of = ? ORDER BY last_updated DESC, Id DESC LIMIT 1"
                            );
                            if (!$latestStockStmt) throw new Exception("Prepare failed: " . $conn->error);
                            $latestStockStmt->bind_param("ss", $item, $user_name);
                            $latestStockStmt->execute();
                            $latestStockResult = $latestStockStmt->get_result();

                            if ($latestStockRow = $latestStockResult->fetch_assoc()) {
                                $latestStockId = $latestStockRow['Id'];
                                $updateStmt = $conn->prepare("UPDATE retail_invetory SET stock = stock + ? WHERE Id = ?");
                                if (!$updateStmt) throw new Exception("Prepare failed: " . $conn->error);
                                $updateStmt->bind_param("ii", $qty, $latestStockId);
                                if (!$updateStmt->execute()) throw new Exception("Stock update failed: " . $updateStmt->error);
                                $updateStmt->close();
                            }
                            $latestStockStmt->close();
                        }

                        $conn->commit();
                        echo "<script>alert('Invoice cancelled successfully!'); window.location.href = window.location.href;</script>";

                    } catch (Exception $e) {
                        $conn->rollback();
                        error_log("Cancel invoice error: " . $e->getMessage());
                        echo "<script>alert('Error cancelling invoice: " . addslashes($e->getMessage()) . "');</script>";
                    }
                }
                ?>

                <!-- Process Return Modal -->
                <div class="modal fade" id="processReturn" tabindex="-1" aria-labelledby="processReturnLabel"
                    aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <form action="store_dashboard.php" method="POST">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="processReturnLabel">Process Return</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"
                                        aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="mb-3">
                                        <label for="invoice_id" class="form-label">Invoice Id</label>
                                        <input type="text" class="form-control" id="invoice_id" name="invoice_id" required>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary" name="whatAction"
                                        value="process_return">Submit</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Dashboard List Modal -->
                <div class="modal fade" id="dashboardListModal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
                        <div class="modal-content">
                            <div class="modal-header bg-primary text-white">
                                <h5 class="modal-title" id="dashListTitle">Transaction List</h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div class="table-responsive">
                                    <table class="table table-hover table-bordered align-middle" id="dashListTable">
                                        <thead class="table-light">
                                            <tr id="dashListHeader"></tr>
                                        </thead>
                                        <tbody id="dashListBody">
                                            <tr><td colspan="100%" class="text-center">Loading...</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Invoice Modal Template -->
                <div class="modal fade" id="invoiceModal" tabindex="-1">
                    <div class="modal-dialog modal-xl">
                        <div class="modal-content p-4" id="invoiceContent">
                            <!-- Bill content gets dynamically inserted here using JS -->
                        </div>
                    </div>
                </div>

            </div>

            <!-- Add Customer Modal -->
            <div class="modal fade" id="addCustomer" tabindex="-1" aria-labelledby="addCustomerLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form action="customers.php" method="POST">
                            <div class="modal-header">
                                <h5 class="modal-title" id="addCustomerLabel">Add Customer</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div class="mb-3">
                                    <label for="name" class="form-label">Name</label>
                                    <input type="text" class="form-control" id="name" name="name" required>
                                </div>
                                <div class="mb-3">
                                    <label for="type" class="form-label">Type</label>
                                    <select class="form-select" id="type" name="type" required>
                                        <option value="Retail">Retail</option>
                                        <option value="Wholesale">Wholesale</option>
                                        <option value="Contractor">Contractor</option>
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label for="contact" class="form-label">Contact</label>
                                    <input type="tel" class="form-control" id="contact" name="contact" required>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-primary" name="whatAction"
                                    value="add_customer">Save Customer</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

        <?php elseif ($page === 'view-customer-settlement'): ?>
            <?php include 'view-customer-settlement.php'; ?>

        <?php else: ?>
            <?php
            $page_file = $page . '.php';
            if (file_exists($page_file)) {
                include $page_file;
            } else {
                echo '<div class="container-fluid"><h1>Page Not Found</h1><p>The requested page is not available.</p></div>';
            }
            ?>
        <?php endif; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.5/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Chart Data: Sales Performance (Last 7 Days) -->
    <?php
    date_default_timezone_set('Asia/Kolkata');

    $labels    = [];
    $salesData = [];

    try {
        for ($i = 6; $i >= 0; $i--) {
            $date    = date('Y-m-d', strtotime("-$i days"));
            $dayName = date('D', strtotime($date));
            $labels[] = $dayName;

            $query = "SELECT SUM(grand_total) as total FROM invoice WHERE created_for = ? AND DATE(date) = ?";
            $stmt  = $conn->prepare($query);
            if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
            $stmt->bind_param("ss", $user_name, $date);
            $stmt->execute();
            $result    = $stmt->get_result()->fetch_assoc();
            $salesData[] = (int) ($result['total'] ?? 0);
            $stmt->close();
        }
    } catch (Exception $e) {
        error_log("Sales chart error: " . $e->getMessage());
        $labels    = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $salesData = [0, 0, 0, 0, 0, 0, 0];
    }
    ?>

    <!-- Chart Data: Inventory Stock by Category -->
    <?php
    $categoryLabels = [];
    $stockCounts    = [];

    try {
        $category_query = $conn->prepare("SELECT DISTINCT category FROM retail_invetory WHERE inventory_of = ?");
        if (!$category_query) throw new Exception("Prepare failed: " . $conn->error);
        $category_query->bind_param("s", $user_name);
        $category_query->execute();
        $category_result = $category_query->get_result();

        while ($row = $category_result->fetch_assoc()) {
            $category        = $row['category'];
            $categoryLabels[] = $category;

            $stock_query = $conn->prepare("SELECT SUM(stock) as total FROM retail_invetory WHERE inventory_of = ? AND category = ?");
            if (!$stock_query) throw new Exception("Prepare failed: " . $conn->error);
            $stock_query->bind_param("ss", $user_name, $category);
            $stock_query->execute();
            $stock_result = $stock_query->get_result()->fetch_assoc();
            $stockCounts[] = (int) ($stock_result['total'] ?? 0);
            $stock_query->close();
        }
        $category_query->close();
    } catch (Exception $e) {
        error_log("Inventory chart error: " . $e->getMessage());
        $categoryLabels = [];
        $stockCounts    = [];
    }
    ?>

    <!-- Chart Data: Sales by Payment Method -->
    <?php
    $paymentLabels = [];
    $paymentCounts = [];

    try {
        $stmt = $conn->prepare("
            SELECT payment_method, SUM(grand_total) as total
            FROM invoice
            WHERE created_for = ?
            GROUP BY payment_method
        ");
        if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
        $stmt->bind_param("s", $user_name);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $paymentLabels[] = $row['payment_method'];
            $paymentCounts[] = (float) $row['total'];
        }
        $stmt->close();
    } catch (Exception $e) {
        error_log("Payment chart error: " . $e->getMessage());
        $paymentLabels = [];
        $paymentCounts = [];
    }
    ?>

    <script>
        <?php if ($page === 'dashboard'): ?>
        // Bar Chart
        const barChartCtx = document.getElementById('barChart').getContext('2d');
        new Chart(barChartCtx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($labels) ?>,
                datasets: [{
                    label: 'Daily Sales (₹)',
                    data: <?= json_encode($salesData) ?>,
                    backgroundColor: '#0d6efd',
                    borderColor: '#0d6efd',
                    borderWidth: 1
                }]
            },
            options: {
                maintainAspectRatio: true,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true } }
            }
        });

        // Inventory Pie Chart
        const productChartCtx = document.getElementById('productChart').getContext('2d');
        new Chart(productChartCtx, {
            type: 'pie',
            data: {
                labels: <?= json_encode($categoryLabels) ?>,
                datasets: [{
                    data: <?= json_encode($stockCounts) ?>,
                    backgroundColor: ['#0d6efd', '#198754', '#ffc107', '#6f42c1']
                }]
            },
            options: {
                responsive: true,
                plugins: { legend: { position: 'bottom' } }
            }
        });

        // Payment Method Pie Chart
        const pieCtx = document.getElementById('salesByCategory').getContext('2d');
        new Chart(pieCtx, {
            type: 'pie',
            data: {
                labels: <?= json_encode($paymentLabels) ?>,
                datasets: [{
                    data: <?= json_encode($paymentCounts) ?>,
                    backgroundColor: ['#0d6efd', '#20c997', '#ffc107', '#fd7e14']
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { color: '#333', font: { size: 14 } }
                    }
                }
            }
        });
        <?php endif; ?>

        // Sidebar Toggle
        const hamburger = document.getElementById('hamburger');
        const sidebar   = document.getElementById('sidebar');
        const overlay   = document.getElementById('overlay');

        hamburger.addEventListener('click', () => {
            sidebar.classList.toggle('open');
            overlay.classList.toggle('show');
        });

        overlay.addEventListener('click', () => {
            sidebar.classList.remove('open');
            overlay.classList.remove('show');
        });

        document.querySelectorAll('.sidebar nav a').forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth <= 768) {
                    sidebar.classList.remove('open');
                    overlay.classList.remove('show');
                }
            });
        });
    </script>

    <script>
        // Global listener for dynamically added buttons (View, Print, Download)
        document.addEventListener('click', function (e) {
            const btn = e.target.closest('.view-invoice, .print-invoice, .download-invoice, .view-txn, .print-txn');
            if (!btn) return;

            const row = btn.closest('tr');
            if (!row) return;

            // Handle both legacy and new data attributes
            const txnData = row.dataset.txn ? JSON.parse(row.dataset.txn) : (row.dataset.invoice ? JSON.parse(row.dataset.invoice) : null);
            if (!txnData) {
                console.error('Transaction data missing on row');
                return;
            }

            const isExpense = txnData.type === 'expense';
            const txnId     = txnData.invoice_id || txnData.expense_id || txnData.id;
            const action    = (btn.classList.contains('print-invoice') || btn.classList.contains('print-txn')) ? 'print' : 
                              (btn.classList.contains('download-invoice') ? 'download' : 'view');

            fetch('store_dashboard.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ 
                    invoice_id: txnData.invoice_id || (isExpense ? null : txnId), 
                    expense_id: txnData.expense_id || (isExpense ? txnId : null) 
                })
            })
            .then(res => {
                if (!res.ok) throw new Error('Server returned ' + res.status);
                return res.text();
            })
            .then(html => {
                const contentEl = document.getElementById('invoiceContent');
                if (!contentEl) throw new Error('Preview container not found');
                contentEl.innerHTML = html;

                if (action === 'view') {
                    new bootstrap.Modal(document.getElementById('invoiceModal')).show();
                } else if (action === 'print') {
                    const printWindow = window.open('', '', 'width=900,height=650');
                    if (printWindow) {
                        printWindow.document.write(html);
                        printWindow.document.close();
                        setTimeout(() => {
                            printWindow.focus();
                            printWindow.print();
                            printWindow.close();
                        }, 500);
                    }
                } else if (action === 'download') {
                    // Use html2pdf for professional invoices (Invoices only, Expenses stay as HTML for now)
                    if (!isExpense) {
                        const tempEl = document.createElement('div');
                        tempEl.innerHTML = html;
                        tempEl.style.position = 'absolute';
                        tempEl.style.left = '-9999px';
                        document.body.appendChild(tempEl);

                        const element = tempEl.querySelector('#invoicePage') || tempEl;
                        const opt = {
                            margin: 0,
                            filename: `Invoice_${txnId}.pdf`,
                            image: { type: 'jpeg', quality: 0.98 },
                            html2canvas: { scale: 2, useCORS: true, letterRendering: true, width: 794, windowWidth: 794 },
                            jsPDF: { unit: 'px', format: [794, 1123], orientation: 'portrait', hotfixes: ['px_scaling'] },
                            pagebreak: { mode: ['avoid-all'] }
                        };

                        html2pdf().set(opt).from(element).save().then(() => {
                            document.body.removeChild(tempEl);
                        }).catch(err => {
                            console.error('PDF Download error:', err);
                            alert('PDF generation failed. Fallback to HTML.');
                            const blob = new Blob([html], { type: 'text/html' });
                            const url = URL.createObjectURL(blob);
                            const link = document.createElement('a');
                            link.href = url;
                            link.download = `Invoice_${txnId}.html`;
                            link.click();
                        });
                    } else {
                        // Fallback/Simple for Expenses
                        const blob = new Blob([html], { type: 'text/html' });
                        const url = URL.createObjectURL(blob);
                        const link = document.createElement('a');
                        link.href = url;
                        link.download = `Expense_${txnId}.html`;
                        link.click();
                        URL.revokeObjectURL(url);
                    }
                }
            })
            .catch(err => {
                console.error('Action load error:', err);
                alert('Failed to load transaction details. Please try again.');
            });
        });
    /* ─── Dashboard List Fetching ─── */
    function showDashboardList(type, period) {
        const modal = new bootstrap.Modal(document.getElementById('dashboardListModal'));
        const titleEl = document.getElementById('dashListTitle');
        const headEl  = document.getElementById('dashListHeader');
        const bodyEl  = document.getElementById('dashListBody');

        let typeTitle = 'Transactions';
        if (type === 'sales') typeTitle = 'Sales List';
        else if (type === 'expenses') typeTitle = 'Expenses List';
        else if (type === 'advances') typeTitle = 'Advances List';
        else if (type === 'income') typeTitle = 'Cash Inflow List';

        titleEl.textContent = typeTitle + ' (' + period.toUpperCase() + ')';
        bodyEl.innerHTML = '<tr><td colspan="100%" class="text-center"><div class="spinner-border text-primary"></div></td></tr>';
        modal.show();

        fetch(`store_dashboard.php?action=get_dashboard_list&type=${type}&period=${period}`)
            .then(res => res.json())
            .then(res => {
                if (!res.success) throw new Error(res.message);
                
                let htmlHead = '';
                if (type === 'sales') {
                    htmlHead = '<th>Invoice ID</th><th>Date</th><th>Customer</th><th>Amount</th><th>Status</th><th>Actions</th>';
                } else if (type === 'expenses') {
                    htmlHead = '<th>Voucher ID</th><th>Date</th><th>Category</th><th>Payer/AddedBy</th><th>Amount</th><th>Status</th><th>Actions</th>';
                } else if (type === 'advances') {
                    htmlHead = '<th>Adv ID</th><th>Date</th><th>Customer</th><th>Amount</th><th>Type</th><th>Actions</th>';
                } else if (type === 'income') {
                    htmlHead = '<th>Source</th><th>Ref</th><th>Customer</th><th>Amount</th><th>Date</th>';
                }
                headEl.innerHTML = htmlHead;

                let htmlBody = '';
                if (res.data.length === 0) {
                    htmlBody = '<tr><td colspan="100%" class="text-center text-muted">No records found for this period.</td></tr>';
                } else {
                    res.data.forEach(item => {
                        if (type === 'sales') {
                            const itemData = JSON.stringify({ invoice_id: item.invoice_id });
                            htmlBody += `<tr data-invoice='${itemData}'>
                                <td class="fw-bold">${item.invoice_id}</td>
                                <td>${new Date(item.date).toLocaleDateString('en-IN', {day:'2-digit', month:'short', year:'numeric'})}</td>
                                <td>${item.customer_name}</td>
                                <td class="fw-bold">₹${parseFloat(item.grand_total).toLocaleString('en-IN', {minimumFractionDigits:2})}</td>
                                <td><span class="badge ${item.status==='Paid'?'bg-success':'bg-warning'}">${item.status}</span></td>
                                <td>
                                    <div class="d-flex gap-1">
                                        <a href="view-invoice.php?invoice_id=${encodeURIComponent(item.invoice_id)}" target="_blank" class="btn btn-outline-primary btn-sm" title="View"><i class="fa-regular fa-eye"></i></a>
                                        <a href="view-invoice.php?invoice_id=${encodeURIComponent(item.invoice_id)}&print=1" target="_blank" class="btn btn-outline-primary btn-sm" title="Print"><i class="fa-solid fa-print"></i></a>
                                        <a href="view-invoice.php?invoice_id=${encodeURIComponent(item.invoice_id)}&download=1" target="_blank" class="btn btn-outline-success btn-sm" title="Download"><i class="fa-solid fa-download"></i></a>
                                    </div>
                                </td>
                            </tr>`;
                        } else if (type === 'expenses') {
                            htmlBody += `<tr>
                                <td class="fw-bold">${item.id}</td>
                                <td>${new Date(item.date).toLocaleDateString('en-IN', {day:'2-digit', month:'short', year:'numeric'})}</td>
                                <td><span class="badge bg-light text-dark border">${item.category}</span></td>
                                <td>${item.addedBy} <br><small class="text-muted">${item.vendor}</small></td>
                                <td class="fw-bold text-danger">₹${parseFloat(item.amount).toLocaleString('en-IN', {minimumFractionDigits:2})}</td>
                                <td><span class="badge bg-info">${item.status}</span></td>
                                <td>
                                    <div class="d-flex gap-1">
                                        <button class="btn btn-outline-primary btn-sm view-expense" title="View"><i class="fa-regular fa-eye"></i></button>
                                        <button class="btn btn-outline-primary btn-sm print-expense" title="Print"><i class="fa-solid fa-print"></i></button>
                                    </div>
                                </td>
                            </tr>`;
                        } else if (type === 'advances') {
                            htmlBody += `<tr>
                                <td class="fw-bold">ADV-${String(item.id).padStart(4, '0')}</td>
                                <td>${new Date(item.date).toLocaleDateString('en-IN', {day:'2-digit', month:'short', year:'numeric'})}</td>
                                <td>${item.customer_name}</td>
                                <td class="fw-bold ${item.type==='Taken'?'text-success':'text-danger'}">₹${parseFloat(item.amount).toLocaleString('en-IN', {minimumFractionDigits:2})}</td>
                                <td><span class="badge ${item.type==='Taken'?'bg-success':'bg-danger'}">${item.type}</span></td>
                                <td>
                                    <a href="view-payment.php?advance_id=${item.id}" class="btn btn-outline-primary btn-sm"><i class="fa-regular fa-eye"></i></a>
                                </td>
                            </tr>`;
                        } else if (type === 'income') {
                            htmlBody += `<tr>
                                <td><span class="badge bg-light text-dark border">${item.source}</span></td>
                                <td class="small text-muted">${item.ref}</td>
                                <td>${item.customer_name}</td>
                                <td class="fw-bold text-success">₹${parseFloat(item.amount).toLocaleString('en-IN', {minimumFractionDigits:2})}</td>
                                <td>${new Date(item.date).toLocaleDateString('en-IN', {day:'2-digit', month:'short', year:'numeric'})}</td>
                            </tr>`;
                        }
                    });
                }
                bodyEl.innerHTML = htmlBody;
            })
            .catch(err => {
                console.error(err);
                bodyEl.innerHTML = `<tr><td colspan="100%" class="text-center text-danger">Error fetching data: ${err.message}</td></tr>`;
            });
    }
    </script>

    <?php
    ?>
</body>

</html>