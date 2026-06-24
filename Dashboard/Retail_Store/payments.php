<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$user_name = $_SESSION['user_name'];


// Include mock database
require_once 'database.php';

// Get data from database
$transactions = get_transactions();
$payment_analytics = get_payment_analytics();
$payment_method_data = get_payment_method_data();
$daily_revenue_data = get_daily_revenue_data();
$payment_methods = get_payment_methods();

// Handle actions
$success_message = '';
$error_message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        $action = $_POST['action'];
        $payment_id = isset($_POST['payment_id']) ? $_POST['payment_id'] : '';
        switch ($action) {
            case 'process_new_payment':
                $success_message = 'Process New Payment operation initiated successfully.';
                break;
            case 'generate_payment_report':
                $success_message = 'Generate Payment Report operation initiated successfully.';
                break;
            case 'view_details':
                $success_message = "View Details for payment #$payment_id operation initiated successfully.";
                break;
            case 'print_receipt':
                $success_message = "Print Receipt for payment #$payment_id operation initiated successfully.";
                break;
            case 'send_receipt':
                $success_message = "Send Receipt for payment #$payment_id operation initiated successfully.";
                break;
            case 'mark_completed':
                $success_message = "Mark as Completed for payment #$payment_id operation initiated successfully.";
                break;
            case 'configure_upi':
                $success_message = 'Configure UPI Payments operation initiated successfully.';
                break;
            case 'configure_cash':
                $success_message = 'Configure Cash Payments operation initiated successfully.';
                break;
            case 'configure_card':
                $success_message = 'Configure Card Payments operation initiated successfully.';
                break;
            case 'configure_qr':
                $success_message = 'Configure QR Code Payments operation initiated successfully.';
                break;
            case 'process_payment':
                $success_message = 'Process Payment operation initiated successfully.';
                break;
            case 'check_payment_status':
                $success_message = 'Check Payment Status operation initiated successfully.';
                break;
            case 'generate_payment_reports':
                $success_message = 'Generate Payment Reports operation initiated successfully.';
                break;
            case 'reconcile_payments':
                $success_message = 'Reconcile Payments operation initiated successfully.';
                break;
            case 'search_payments':
                $search_query = isset($_POST['search']) ? trim($_POST['search']) : '';
                $success_message = "Searching for \"$search_query\"";
                break;
        }
    }
}

// Search and filter parameters
$search_query = isset($_GET['search']) ? trim($_GET['search']) : '';
$allowed_methods = ['all', 'digital payment', 'cash', 'bnpl', 'payment gateway', 'none'];
$filter_method = isset($_GET['method']) && in_array(strtolower(trim($_GET['method'])), $allowed_methods) ? strtolower(trim($_GET['method'])) : 'all';
$tab = isset($_GET['tab']) && in_array($_GET['tab'], ['transactions', 'analytics', 'methods']) ? $_GET['tab'] : 'transactions';

// Filter transactions
$filtered_transactions = array_filter($transactions, function ($transaction) use ($search_query, $filter_method) {
    if ($filter_method === 'all') return true;
    return strtolower(trim($transaction['method'] ?? '')) === strtolower(trim($filter_method));
});

// Method badge function
function get_method_badge($method)
{
    $m = strtolower(trim($method));
    $method_config = [
        'digital payment' => ['class' => 'bg-blue-subtle text-blue', 'label' => 'Digital / UPI', 'icon' => 'fa-mobile-alt'],
        'cash' => ['class' => 'bg-green-subtle text-green', 'label' => 'Cash', 'icon' => 'fa-money-bill'],
        'payment gateway' => ['class' => 'bg-purple-subtle text-purple', 'label' => 'Gateway', 'icon' => 'fa-credit-card'],
        'bnpl' => ['class' => 'bg-warning-subtle text-warning', 'label' => 'BNPL', 'icon' => 'fa-clock'],
        'none' => ['class' => 'bg-dark-subtle text-dark', 'label' => 'None', 'icon' => 'fa-ban'],
    ];
    $config = isset($method_config[$m]) ? $method_config[$m] : ['class' => 'bg-secondary-subtle text-secondary', 'label' => $method, 'icon' => 'fa-credit-card'];
    return "<span class='badge {$config['class']} d-flex align-items-center gap-1'><i class='fas {$config['icon']}'></i> {$config['label']}</span>";
}

// Status badge function
function get_status_badge($status)
{
    $status_config = [
        'Completed' => ['class' => 'bg-green-subtle text-green', 'label' => 'Completed', 'icon' => 'fa-check'],
        'Pending' => ['class' => 'bg-warning-subtle text-warning', 'label' => 'Pending', 'icon' => 'fa-sync'],
        'Failed' => ['class' => 'bg-danger-subtle text-danger', 'label' => 'Failed', 'icon' => 'fa-exclamation-circle']
    ];
    $config = isset($status_config[$status]) ? $status_config[$status] : $status_config['Pending'];
    return "<span class='badge {$config['class']} d-flex align-items-center gap-1'><i class='fas {$config['icon']}'></i> {$config['label']}</span>";
}
?>

<div class="main-content">
    <h1><i class="fas fa-credit-card text-primary me-2"></i> Payment System</h1>
    <p class="text-muted">Process payments and manage transactions</p>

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

    <?php
    $today = date("Y-m-d");

    // Prepare analytics array
    $payment_analytics = [
        'todaysTransactions' => 0,
        'todaysRevenue' => 0,
        'pendingPayments' => 0,
        'refundTransactions' => 0
    ];

    $qt_exclude_sql = "AND invoice_id NOT LIKE 'QT-%' AND invoice_id NOT LIKE 'QTWO-%'";
    $user_filter = "LOWER(TRIM(created_for)) = LOWER(TRIM('$user_name'))";

    // Total transactions today (exclude quotations)
    $sql = "SELECT (
                (SELECT COUNT(*) FROM invoice WHERE date = '$today' AND $user_filter $qt_exclude_sql) + 
                (SELECT COUNT(*) FROM customer_advances WHERE date = '$today' AND created_for = '$user_name')
            ) AS count";
    $result = $conn->query($sql);
    $row = $result->fetch_assoc();
    $payment_analytics['todaysTransactions'] = $row['count'] ?? 0;

    // Total revenue today (only successful, exclude quotations)
    // NOTE: We subtract Advance Refunds (Refunded type) from revenue
    $sql = "SELECT (
                IFNULL((SELECT SUM(grand_total) FROM invoice WHERE (status = 'Completed' OR status = 'Paid') AND date = '$today' AND $user_filter $qt_exclude_sql), 0) + 
                IFNULL((SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) FROM customer_advances WHERE date = '$today' AND created_for = '$user_name'), 0)
            ) AS revenue";
    $result = $conn->query($sql);
    $row = $result->fetch_assoc();
    $payment_analytics['todaysRevenue'] = $row['revenue'] ?? 0;

    // Pending payments count (exclude quotations)
    $sql = "SELECT COUNT(*) AS pending FROM invoice WHERE status = 'Pending' AND $user_filter $qt_exclude_sql";
    $result = $conn->query($sql);
    $row = $result->fetch_assoc();
    $payment_analytics['pendingPayments'] = $row['pending'] ?? 0;

    // Refund transactions count (exclude quotations)
    $sql = "SELECT (
                (SELECT COUNT(*) FROM invoice WHERE status = 'Refund' AND $user_filter $qt_exclude_sql) + 
                (SELECT COUNT(*) FROM customer_advances WHERE type = 'Refunded' AND date = '$today' AND created_for = '$user_name')
            ) AS refund";
    $result = $conn->query($sql);
    $row = $result->fetch_assoc();
    $payment_analytics['refundTransactions'] = $row['refund'] ?? 0;

    // Payment method totals (for methods tab + filter buttons, exclude quotations)
    $method_totals = [];
    $sql = "SELECT LOWER(TRIM(payment_method)) AS pm, SUM(grand_total) AS total, COUNT(*) AS cnt 
            FROM invoice 
            WHERE $user_filter AND invoice_id NOT LIKE 'QT-%' AND invoice_id NOT LIKE 'QTWO-%' 
            GROUP BY LOWER(TRIM(payment_method))";
    $result = $conn->query($sql);
    while ($row = $result->fetch_assoc()) {
        $method_totals[$row['pm']] = ['total' => (float)$row['total'], 'count' => (int)$row['cnt']];
    }

    ?>


    <!-- Payment Overview -->
    <div class="row row-cols-1 row-cols-md-4 g-4 mb-4">
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #0d6efd;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">Today's Transactions</h6>
                            <h3 class="fw-bold">
                                <?php echo htmlspecialchars($payment_analytics['todaysTransactions']); ?>
                            </h3>
                        </div>
                        <i class="fas fa-exchange-alt fa-2x text-primary opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #198754;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">Today's Revenue</h6>
                            <h3 class="fw-bold">₹<?php echo number_format($payment_analytics['todaysRevenue'], 0); ?>
                            </h3>
                        </div>
                        <i class="fas fa-dollar-sign fa-2x text-success opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #ffc107;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">Pending Payments</h6>
                            <h3 class="fw-bold"><?php echo htmlspecialchars($payment_analytics['pendingPayments']); ?>
                            </h3>
                        </div>
                        <i class="fas fa-exclamation-circle fa-2x text-warning opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card stat-card card-border shadow-sm" style="border-left: 5px solid #dc3545;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-muted">Refund Transactions</h6>
                            <h3 class="fw-bold">
                                <?php echo htmlspecialchars($payment_analytics['refundTransactions']); ?>
                            </h3>
                        </div>
                        <i class="fas fa-exclamation-circle fa-2x text-danger opacity-75"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Tabs -->
    <div class="card card-border shadow-sm mb-4">
        <div class="card-body p-4">
            <ul class="nav nav-tabs mb-3">
                <li class="nav-item">
                    <a href="?page=payments&tab=transactions"
                        class="nav-link <?php echo $tab === 'transactions' ? 'active' : ''; ?>">Transactions</a>
                </li>
                <li class="nav-item">
                    <a href="?page=payments&tab=analytics"
                        class="nav-link <?php echo $tab === 'analytics' ? 'active' : ''; ?>">Analytics</a>
                </li>
                <li class="nav-item">
                    <a href="?page=payments&tab=methods"
                        class="nav-link <?php echo $tab === 'methods' ? 'active' : ''; ?>">Payment Methods</a>
                </li>
            </ul>
        </div>
    </div>

    <!-- Transactions Tab -->
    <?php if ($tab === 'transactions'): ?>
        <div class="d-flex flex-column flex-md-row gap-3 align-items-md-center justify-content-between mb-3">
            <div class="flex-grow-1">
                <div class="input-group">
                    <span class="input-group-text bg-light border-end-0"><i class="fas fa-search"></i></span>
                    <input type="text" name="search" class="form-control border-start-0 table-search"
                        data-table="transaction" placeholder="Search payments by ID, customer, or amount...">
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-success btn-sm" onclick="exportTableToCSV('payments_export.csv')">
                    <i class="fas fa-download me-1"></i> Download CSV
                </button>
            </div>
        </div>

        <!-- Method Filter Buttons -->
        <div class="d-flex flex-wrap gap-2 mb-4">
            <?php
            $methods_filter = [
                'all' => ['label' => 'All', 'icon' => 'fa-list', 'color' => 'primary'],
                'Digital payment' => ['label' => 'Digital / UPI', 'icon' => 'fa-mobile-alt', 'color' => 'info'],
                'Cash' => ['label' => 'Cash', 'icon' => 'fa-money-bill', 'color' => 'success'],
                'BNPL' => ['label' => 'BNPL', 'icon' => 'fa-clock', 'color' => 'warning'],
                'Payment gateway' => ['label' => 'Gateway', 'icon' => 'fa-credit-card', 'color' => 'secondary'],
                'None' => ['label' => 'None', 'icon' => 'fa-ban', 'color' => 'dark']
            ];
            foreach ($methods_filter as $mKey => $mInfo):
                $mLowerKey = strtolower($mKey);
                $isActive = (strtolower($filter_method) === $mLowerKey) || ($mLowerKey === 'all' && strtolower($filter_method) === 'all');
                $btnClass = $isActive ? "btn btn-{$mInfo['color']} btn-sm" : "btn btn-outline-{$mInfo['color']} btn-sm";
                $total = ($mLowerKey === 'all') ? array_sum(array_column($method_totals, 'total')) : ($method_totals[$mLowerKey]['total'] ?? 0);
                $count = ($mLowerKey === 'all') ? array_sum(array_column($method_totals, 'count')) : ($method_totals[$mLowerKey]['count'] ?? 0);
            ?>
                <a href="?page=payments&tab=transactions&method=<?= urlencode($mKey) ?>" class="<?= $btnClass ?> d-flex align-items-center gap-1 text-decoration-none">
                    <i class="fas <?= $mInfo['icon'] ?>"></i>
                    <?= $mInfo['label'] ?>
                    <span class="badge bg-light text-dark ms-1"><?= $count ?></span>
                    <small class="ms-1">(₹<?= number_format($total, 0) ?>)</small>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="card card-border shadow-sm mb-4">
            <div class="card-body p-4">
                <h5 class="mb-3">Recent Transactions</h5>
                <p class="text-muted mb-3">Process and manage payment transactions</p>
                <div class="table-responsive">
                    <table class="table table-bordered table-hover" id="transaction">
                        <thead>
                            <tr>
                                <th>Payment ID</th>
                                <th>Invoice ID</th>
                                <th>Customer</th>
                                <th>Date</th>
                                <th>Amount</th>
                                <th>Method</th>
                                <th>Status</th>
                                <th>Actions</th>

                            </tr>
                        </thead>
                        <tbody>
                            <?php
                             // Show both initial payments (from invoice table) and partial payments (from invoice_payments table)
                             $queryHistory = "
                                 (SELECT ip.id, 
                                         ip.invoice_id COLLATE utf8mb4_unicode_ci as invoice_id, 
                                         i.customer_name COLLATE utf8mb4_unicode_ci as customer_name, 
                                         ip.payment_date, 
                                         ip.amount, 
                                         ip.payment_method COLLATE utf8mb4_unicode_ci as payment_method, 
                                         i.status COLLATE utf8mb4_unicode_ci as status, 
                                         'partial' COLLATE utf8mb4_unicode_ci as type 
                                  FROM invoice_payments ip 
                                  JOIN invoice i ON ip.invoice_id = i.invoice_id 
                                  WHERE i.created_for = '$user_name')
                                 UNION 
                                 (SELECT 0 as id, 
                                         i.invoice_id COLLATE utf8mb4_unicode_ci, 
                                         i.customer_name COLLATE utf8mb4_unicode_ci, 
                                         i.date as payment_date, 
                                         i.paid_amount as amount, 
                                         i.payment_method COLLATE utf8mb4_unicode_ci, 
                                         i.status COLLATE utf8mb4_unicode_ci, 
                                         'initial' COLLATE utf8mb4_unicode_ci
                                  FROM invoice i 
                                  WHERE i.created_for = '$user_name' 
                                    AND i.paid_amount > 0 
                                    AND i.invoice_id NOT IN (SELECT DISTINCT invoice_id FROM invoice_payments))
                                 UNION
                                 (SELECT id, 
                                         'ADVANCE' COLLATE utf8mb4_unicode_ci, 
                                         customer_name COLLATE utf8mb4_unicode_ci, 
                                         date as payment_date, 
                                         amount, 
                                         payment_method COLLATE utf8mb4_unicode_ci, 
                                         (CASE WHEN type='Taken' THEN 'Completed' ELSE 'Refunded' END) COLLATE utf8mb4_unicode_ci, 
                                         'advance' COLLATE utf8mb4_unicode_ci
                                  FROM customer_advances
                                  WHERE created_for = '$user_name')
                                 ORDER BY payment_date DESC, id DESC
                             ";
                             
                             // Add method filter if set
                             if (strtolower($filter_method) !== 'all' && $filter_method !== '') {
                                 $safe_method = $conn->real_escape_string($filter_method);
                                 // We need to wrap the UNION in another query to filter it
                                 $queryHistory = "SELECT * FROM ($queryHistory) AS combined WHERE LOWER(TRIM(payment_method)) = LOWER(TRIM('$safe_method')) ORDER BY payment_date DESC, id DESC";
                             }

                             $result = $conn->query($queryHistory);

                             if ($result && $result->num_rows > 0) {
                                 while ($row = $result->fetch_assoc()) {
                                     $status = htmlspecialchars($row['status']);
                                     $id = $row['invoice_id'];
                                     if ($row['type'] === 'initial') {
                                         $type_label = '<span class="badge bg-info">Initial</span>';
                                         $id_str = "INIT-" . htmlspecialchars($row['invoice_id']);
                                         $viewLink = "view-payment.php?invoice_id=" . urlencode($row['invoice_id']);
                                     } elseif ($row['type'] === 'partial') {
                                         $type_label = '<span class="badge bg-primary">Partial</span>';
                                         $id_str = "TRN-" . str_pad($row['id'], 4, '0', STR_PAD_LEFT);
                                         $viewLink = "view-payment.php?id=" . urlencode($row['id']);
                                     } else { // advance
                                         $type_label = '<span class="badge bg-success">Advance</span>';
                                         $id_str = "ADV-" . str_pad($row['id'], 4, '0', STR_PAD_LEFT);
                                         $viewLink = "view-payment.php?advance_id=" . urlencode($row['id']);
                                     }

                                     echo "<tr>";
                                     echo "<td>" . $id_str . "</td>";
                                     echo "<td>" . htmlspecialchars($row['invoice_id']) . " " . $type_label . "</td>";
                                     echo "<td>" . htmlspecialchars($row['customer_name']) . "</td>";
                                     echo "<td>" . date('d-M-Y', strtotime($row['payment_date'])) . "</td>";
                                     echo "<td>₹" . number_format($row['amount'], 2) . "</td>";
                                     echo "<td>" . htmlspecialchars($row['payment_method']) . "</td>";
                                     echo "<td>" . $status . "</td>";

                                     echo "<td><div class='d-flex gap-2'>";
                                     if ($status === 'Pending') {
                                         echo '<button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#statusModal' . preg_replace('/[^a-zA-Z0-9]/', '', $id) . '">
                             <i class="fa-solid fa-hand-holding-dollar"></i> Pay
                           </button>';
                                     }
                                     echo "<a href='$viewLink' class='btn btn-outline-primary btn-sm' title='View' target='_blank'><i class='fa-regular fa-eye'></i></a>";
                                     echo "<a href='$viewLink&download=1' class='btn btn-outline-success btn-sm' title='Download PDF' target='_blank'><i class='fa-solid fa-download'></i></a>";
                                     if ($row['type'] === 'initial') {
                                         echo "<a href='store_dashboard.php?page=billing&edit_id=" . urlencode($row['invoice_id']) . "' class='btn btn-outline-warning btn-sm' title='Edit Invoice'><i class='fa-solid fa-edit'></i></a>";
                                     } else {
                                         echo "<button class='btn btn-outline-warning btn-sm' onclick='editTransaction(" . json_encode($row) . ")' title='Edit Payment'><i class='fa-solid fa-edit'></i></button>";
                                     }
                                     
                                     // Check for overpayment
                                     $checkInv = $conn->prepare("SELECT balance_amount FROM invoice WHERE invoice_id = ?");
                                     $checkInv->bind_param("s", $id);
                                     $checkInv->execute();
                                     $checkRes = $checkInv->get_result()->fetch_assoc();
                                     if ($checkRes && (float)$checkRes['balance_amount'] < 0) {
                                         echo "<button class='btn btn-outline-danger btn-sm' onclick=\"openRefundModal('" . htmlspecialchars($id, ENT_QUOTES) . "', " . abs((float)$checkRes['balance_amount']) . ")\" title='Refund Overpayment'><i class='fa-solid fa-undo'></i></button>";
                                     }
                                     $checkInv->close();
                                     echo "</div></td>";
                                     echo "</tr>";

                                     // Modal only for pending rows
                                     if ($status === 'Pending') {
                                         // Fetch balance for the modal
                                         $fetch = $conn->prepare("SELECT balance_amount FROM invoice WHERE invoice_id = ?");
                                         $fetch->bind_param("s", $id);
                                         $fetch->execute();
                                         $inv_row = $fetch->get_result()->fetch_assoc();
                                         $balance = (float)($inv_row['balance_amount'] ?? 0);
                                         $fetch->close();
                                         $js_id = preg_replace('/[^a-zA-Z0-9]/', '', $id);
                                         ?>
                                         <div class="modal fade" id="statusModal<?= $js_id ?>" tabindex="-1"
                                             aria-labelledby="statusModalLabel<?= $js_id ?>" aria-hidden="true">
                                             <div class="modal-dialog">
                                                 <form method="POST" action="api_process_payment.php">
                                                     <div class="modal-content">
                                                         <div class="modal-header">
                                                             <h5 class="modal-title" id="statusModalLabel<?= $js_id ?>">Record Payment</h5>
                                                             <button type="button" class="btn-close" data-bs-dismiss="modal"
                                                                 aria-label="Close"></button>
                                                         </div>
                                                         <div class="modal-body text-start">
                                                             <input type="hidden" name="invoice_id" value="<?= $id ?>">
                                                             <input type="hidden" name="redirect" value="store_dashboard.php?page=payments">
                                                             
                                                             <div class="mb-3">
                                                                 <label class="form-label text-muted">Current Balance Due</label>
                                                                 <h4 class="text-primary">₹<?= number_format($balance, 2) ?></h4>
                                                             </div>
                                                             <div class="mb-3">
                                                                 <label class="form-label">Action</label>
                                                                 <select name="status" class="form-select" required onchange="this.value === 'Refund' ? document.getElementById('payFields<?= $js_id ?>').style.display='none' : document.getElementById('payFields<?= $js_id ?>').style.display='block'">
                                                                     <option value="Pay">Record Payment</option>
                                                                     <option value="Refund">Process Return/Refund</option>
                                                                 </select>
                                                             </div>
                                                             <div id="payFields<?= $js_id ?>">
                                                                 <div class="mb-3">
                                                                     <label class="form-label">Payment Amount</label>
                                                                     <input type="number" step="0.01" min="0.1" max="<?= $balance ?>" name="payment_amount" class="form-control"
                                                                         value="<?= $balance ?>" required>
                                                                 </div>
                                                                 <div class="mb-3">
                                                                     <label class="form-label">Payment Method</label>
                                                                     <select name="payment_method" class="form-select">
                                                                         <option value="Cash">Cash</option>
                                                                         <option value="Digital payment">Digital / UPI</option>
                                                                         <option value="Payment gateway">Card / Gateway</option>
                                                                     </select>
                                                                 </div>
                                                                 <div class="mb-3">
                                                                     <label class="form-label">Notes</label>
                                                                     <input type="text" name="payment_notes" class="form-control" placeholder="E.g. Partial BNPL payment">
                                                                 </div>
                                                             </div>
                                                         </div>
                                                         <div class="modal-footer">
                                                             <button type="submit" class="btn btn-primary">Process</button>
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
                             } else {
                                 echo "<tr><td colspan='8' class='text-center'>No transactions found</td></tr>";
                             }
                             ?>
                        </tbody>
                    </table>
                    <script>
                        // Export table data to CSV
                        function exportTableToCSV(filename = 'table-data.csv') {
                            const rows = document.querySelectorAll("#transaction tr");
                            let csv = [];

                            rows.forEach(row => {
                                let cols = Array.from(row.querySelectorAll("th, td"))
                                    .map(col => `"${col.innerText.trim()}"`);
                                csv.push(cols.join(","));
                            });

                            // Create a Blob from the CSV string
                            let csvFile = new Blob([csv.join("\n")], { type: "text/csv" });

                            // Create a temporary link to trigger download
                            let downloadLink = document.createElement("a");
                            downloadLink.download = filename;
                            downloadLink.href = window.URL.createObjectURL(csvFile);
                            downloadLink.style.display = "none";
                            document.body.appendChild(downloadLink);

                            downloadLink.click();
                            document.body.removeChild(downloadLink);
                        }
                    </script>
                </div>
            </div>
        </div>
    <?php elseif ($tab === 'analytics'): ?>
        <div class="row row-cols-1 row-cols-lg-2 g-4 mb-4">
            <div class="col">
                <div class="card card-border shadow-sm">
                    <div class="card-body p-4">
                        <h5 class="mb-3">Daily Revenue (Last 7 Days)</h5>
                        <div class="bg-light rounded py-5 text-center">
                            <canvas id="barChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card card-border shadow-sm">
                    <div class="card-body p-4">
                        <h5 class="mb-3">Payment Methods</h5>
                        <div class="bg-light rounded py-5 text-center"
                            style="position: relative; width: 100%; max-width: 300px; margin: 0 auto;">
                            <canvas id="pieChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php
        // Payment methods to track (exclude quotations)
        $methods = ['Digital payment', 'Cash', 'BNPL', 'Payment gateway'];
        $sales = array_fill_keys($methods, 0);
        $total_sales = 0;

        $query = "SELECT payment_method, SUM(grand_total) AS total_sales
            FROM invoice
            WHERE date >= CURDATE() - INTERVAL 6 DAY AND created_for = '$user_name' AND invoice_id NOT LIKE 'QT-%' AND invoice_id NOT LIKE 'QTWO-%'
            GROUP BY payment_method";
        $result = $conn->query($query);
        while ($row = $result->fetch_assoc()) {
            $method = $row['payment_method'];
            $amount = (float) $row['total_sales'];
            if (isset($sales[$method])) {
                $sales[$method] = $amount;
                $total_sales += $amount;
            }
        }
        $percentages = [];
        foreach ($sales as $method => $amount) {
            $percentages[$method] = $total_sales > 0 ? ($amount / $total_sales) * 100 : 0;
        }
        ?>


        <div class="card">
            <div class="alert-card p-2">
                <h5 class="mb-2">Payment Analytics</h5>

                <?php foreach ($sales as $method => $amount):
                    $percentage = $percentages[$method];
                    $class = strtolower(str_replace(' ', '-', $method)); // e.g., 'digital-payment'
                    ?>

                    <!-- Digital Payment -->
                    <div class="mb-2">
                        <div class="d-flex justify-content-between">
                            <span class="stock-label"><?= htmlspecialchars($method) ?></span>
                            <span class="stock-count"><?= number_format($percentage, 2) ?>%</span>
                        </div>
                        <div class="progress bg-light">
                            <div class="progress-bar bg-primary" style="width: <?= $percentage ?>%"></div>
                            <div class="progress-bar bg-warning" style="width: <?= 100 - $percentage ?>%"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php elseif ($tab === 'methods'): ?>
        <?php
        $method_cards = [
            'Digital payment' => ['icon' => 'fa-mobile-alt', 'bg' => 'bg-blue-subtle', 'text' => 'text-blue', 'border' => 'border-primary-hover', 'desc' => 'UPI / Digital payments'],
            'Cash' => ['icon' => 'fa-money-bill', 'bg' => 'bg-green-subtle', 'text' => 'text-green', 'border' => 'border-success-hover', 'desc' => 'Cash payments received'],
            'BNPL' => ['icon' => 'fa-clock', 'bg' => 'bg-warning-subtle', 'text' => 'text-warning', 'border' => 'border-warning-hover', 'desc' => 'Buy Now Pay Later (Credit)'],
            'Payment gateway' => ['icon' => 'fa-credit-card', 'bg' => 'bg-purple-subtle', 'text' => 'text-purple', 'border' => 'border-purple-hover', 'desc' => 'Card / Gateway payments'],
        ];
        ?>
        <div class="row row-cols-1 row-cols-md-2 row-cols-lg-4 g-4 mb-4">
            <?php foreach ($method_cards as $mName => $mInfo):
                $mKey = strtolower($mName);
                $mTotal = $method_totals[$mKey]['total'] ?? 0;
                $mCount = $method_totals[$mName]['count'] ?? ($method_totals[$mKey]['count'] ?? 0);
            ?>
            <div class="col">
                <a href="?page=payments&tab=transactions&method=<?= urlencode($mName) ?>" class="text-decoration-none">
                    <div class="card card-border shadow-sm border-2 <?= $mInfo['border'] ?>" style="cursor:pointer; transition: transform 0.2s;" onmouseover="this.style.transform='translateY(-4px)'" onmouseout="this.style.transform='none'">
                        <div class="card-body p-4 text-center">
                            <div class="d-flex align-items-center justify-content-center w-16 h-16 rounded-circle <?= $mInfo['bg'] ?> mb-3" style="margin:0 auto;">
                                <i class="fas <?= $mInfo['icon'] ?> fa-2x <?= $mInfo['text'] ?>"></i>
                            </div>
                            <h5 class="font-medium mb-1"><?= htmlspecialchars($mName) ?></h5>
                            <p class="text-sm text-muted mb-2"><?= $mInfo['desc'] ?></p>
                            <h4 class="fw-bold <?= $mInfo['text'] ?> mb-1">₹<?= number_format($mTotal, 2) ?></h4>
                            <span class="badge bg-light text-dark"><?= $mCount ?> transactions</span>
                        </div>
                        <div class="card-footer bg-transparent text-center border-top-0 pb-3">
                            <span class="btn btn-outline-primary btn-sm">View Transactions <i class="fas fa-arrow-right ms-1"></i></span>
                        </div>
                    </div>
                </a>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Quick Actions -->
    <div class="mb-4">
        <h2 class="h5 font-semibold mb-3">Quick Actions</h2>
        <div class="row row-cols-1 row-cols-sm-2 row-cols-md-4 g-4">
            <div class="col">
                <a href="store_dashboard.php?page=billing" class="text-decoration-none">
                    <div class="card card-border shadow-sm border-2 border-dashed border-primary-hover">
                        <div class="card-body p-4 text-center">
                            <i class="fas fa-plus fa-3x text-primary mb-3"></i>
                            <h5 class="font-medium">New Invoice</h5>
                            <p class="text-sm text-muted mt-1">Create a new invoice</p>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col">
                <a href="?page=payments&tab=transactions" class="text-decoration-none" onclick="setTimeout(()=>exportTableToCSV('payments_export.csv'),500)">
                    <div class="card card-border shadow-sm border-2 border-dashed border-primary-hover">
                        <div class="card-body p-4 text-center">
                            <i class="fas fa-download fa-3x text-success mb-3"></i>
                            <h5 class="font-medium">Download Payments</h5>
                            <p class="text-sm text-muted mt-1">Export all payments as CSV</p>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col">
                <a href="?page=payments&tab=transactions&method=BNPL" class="text-decoration-none">
                    <div class="card card-border shadow-sm border-2 border-dashed border-primary-hover">
                        <div class="card-body p-4 text-center">
                            <i class="fas fa-clock fa-3x text-warning mb-3"></i>
                            <h5 class="font-medium">Pending (BNPL)</h5>
                            <p class="text-sm text-muted mt-1">View pending BNPL payments</p>
                        </div>
                    </div>
                </a>
            </div>
            <div class="col">
                <a href="?page=payments&tab=analytics" class="text-decoration-none">
                    <div class="card card-border shadow-sm border-2 border-dashed border-primary-hover">
                        <div class="card-body p-4 text-center">
                            <i class="fas fa-chart-bar fa-3x text-info mb-3"></i>
                            <h5 class="font-medium">Analytics</h5>
                            <p class="text-sm text-muted mt-1">View payment analytics</p>
                        </div>
                    </div>
                </a>
            </div>
        </div>
    </div>

    <!-- Create Invoice form -->
    <div id="invoiceModal" class="modal">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content p-3">
                <div class="modal-header">
                    <button type="button" class="btn-close" onclick="closeInvoiceModal()"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Customer:</label>
                            <select class="form-select" id="customer" name="customer" required>
                                <option>Select customer</option>
                                <?php

                                // Fetch transactions from the database
                                $result = $conn->query("SELECT name FROM customer ORDER BY customer_Id DESC");

                                if ($result->num_rows > 0) {
                                    while ($row = $result->fetch_assoc()) {
                                        echo "<option>" . $row['name'] . "</option>";
                                    }
                                }
                                ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Payment Method:</label>
                            <select class="form-select" id="invoicePaymentMethod" name="invoicePaymentMethod" required>
                                <option>Select payment method</option>
                                <option>Digital payment</option>
                                <option>Cash</option>
                                <option>BNPL</option>
                                <option>Payment gateway</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Status:</label>
                            <select class="form-select" id="invoiceStatus" name="invoiceStatus" required>
                                <option>Select status</option>
                                <option>Completed</option>
                                <option>Pending</option>
                                <option>Refund</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label d-block">Document Type:</label>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="docType" value="withGST" checked
                                onchange="toggleGST()">
                            <label class="form-check-label">With GST</label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="docType" value="withoutGST"
                                onchange="toggleGST()">
                            <label class="form-check-label">Without GST</label>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Date:</label>
                            <input type="date" id="invoiceDate" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Due Date:</label>
                            <input type="date" id="dueDate" class="form-control">
                        </div>
                        <div class="col-md-4 gst-section">
                            <label class="form-label">Tax Rate:</label>
                            <select id="taxRate" class="form-select" onchange="updateTotals()">
                                <option value="5">GST 5%</option>
                                <option value="12">GST 12%</option>
                                <option value="18">GST 18%</option>
                                <option value="28">GST 28%</option>
                            </select>
                        </div>
                    </div>

                    <div class="table-responsive mb-3">
                        <table class="table table-bordered" id="itemTable">
                            <thead class="table-light">
                                <tr>
                                    <th>Item</th>
                                    <th>Description</th>
                                    <th>Qty</th>
                                    <th>Price (₹)</th>
                                    <th>Total (₹)</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                        <button class="btn btn-sm btn-outline-primary" onclick="addItem()">+ Add Item</button>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Notes:</label>
                        <textarea class="form-control" id="textarea" name="textarea"
                            placeholder="Additional notes, payment terms..." rows="3"></textarea>
                    </div>

                    <div class="text-end">
                        <p>Subtotal: ₹<span id="subtotal">0.00</span></p>
                        <p class="gst-section">GST (<span id="gstPercent">18</span>%): ₹<span id="gstAmount">0.00</span>
                        </p>
                        <h5>Total: ₹<span id="totalAmount">0.00</span></h5>
                    </div>
                </div>

                <div class="modal-footer">
                    <button class="btn btn-secondary" onclick="closeInvoiceModal()">Cancel</button>
                    <button class="btn btn-primary" onclick="collectInvoiceData()">Create Invoice</button>
                </div>
            </div>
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
    });
</script>



<!-- To get data for bar chart -->
<?php

// Get sales for the last 7 days
$query = "
SELECT 
DATE(date) as sale_date,
SUM(grand_total) as revenue 
FROM invoice 
WHERE date >= CURDATE() - INTERVAL 6 DAY AND (status = 'Completed' OR status = 'Paid') AND $user_filter AND invoice_id NOT LIKE 'QT-%' AND invoice_id NOT LIKE 'QTWO-%'
GROUP BY sale_date 
ORDER BY sale_date ASC";

$result = $conn->query($query);

$labels = [];
$revenue = [];

while ($row = $result->fetch_assoc()) {
    $date = date("d-M (D)", strtotime($row['sale_date'])); // e.g., 01-May (Wed)
    $labels[] = $date;
    $revenue[] = $row['revenue'];
}
?>

<?php

// Define category list (payment methods in your case)
$categories = ['Digital Payment', 'Cash', 'BNPL', 'Payment Gateway'];

// Initialize sales array with zeros
$sales = array_fill(0, count($categories), 0);

// Query to fetch sales by payment method for the last 6 days
$query = "
    SELECT LOWER(TRIM(payment_method)) AS pm, SUM(grand_total) AS total_sales 
    FROM invoice 
    WHERE date >= CURDATE() - INTERVAL 6 DAY AND $user_filter AND invoice_id NOT LIKE 'QT-%' AND invoice_id NOT LIKE 'QTWO-%'
    GROUP BY LOWER(TRIM(payment_method))";

$result = $conn->query($query);

// Map results to predefined categories (payment methods)
while ($row = $result->fetch_assoc()) {
    foreach ($categories as $index => $cat) {
        if (strtolower(trim($cat)) === $row['pm']) {
            $sales[$index] = $row['total_sales'];
            break;
        }
    }
}
?>


<script>
    // Bar Chart
    const barCtx = document.getElementById('barChart').getContext('2d');
    new Chart(barCtx, {
        type: 'bar',
        data: {
            labels: <?php echo json_encode($labels); ?>,
            datasets: [{
                label: 'Revenue',
                data: <?php echo json_encode($revenue); ?>,
                backgroundColor: '#0d6efd',
                borderColor: '#0d6efd',
                borderWidth: 1,
                borderRadius: 6,
                barThickness: 40
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: false }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        stepSize: 6500
                    }
                }
            }
        }
    });

    // Pie Chart
    const pieCtx = document.getElementById('pieChart').getContext('2d');
    new Chart(pieCtx, {
        type: 'pie',
        data: {
            labels: <?php echo json_encode($categories); ?>,
            datasets: [{
                data: <?php echo json_encode($sales); ?>,
                backgroundColor: [
                    '#0d6efd',
                    '#20c997',
                    '#ffc107',
                    '#fd7e14'
                ]
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: {
                        color: '#333',
                        font: { size: 14 }
                    }
                }
            }
        }
    });
</script>

<style>
    .w-120px {
        width: 120px;
    }

    .w-16 {
        width: 4rem;
    }

    .h-16 {
        height: 4rem;
    }

    .space-y-4>*+* {
        margin-top: 1rem;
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

    .bg-blue-subtle {
        background-color: #e7f1ff !important;
    }

    .text-blue {
        color: #0d6efd !important;
    }

    .bg-green-subtle {
        background-color: #d4edda !important;
    }

    .text-green {
        color: #155724 !important;
    }

    .bg-purple-subtle {
        background-color: #e2d9f3 !important;
    }

    .text-purple {
        color: #6f42c1 !important;
    }

    .bg-warning-subtle {
        background-color: #fff3cd !important;
    }

    .text-warning {
        color: #664d03 !important;
    }

    .bg-danger-subtle {
        background-color: #f8d7da !important;
    }

    .text-danger {
        color: #842029 !important;
    }

    .border-primary-hover:hover {
        border-color: #0d6efd !important;
        background-color: rgba(13, 110, 253, 0.05) !important;
    }

    .border-success-hover:hover {
        border-color: #198754 !important;
        background-color: rgba(25, 135, 84, 0.05) !important;
    }

    .border-purple-hover:hover {
        border-color: #6f42c1 !important;
        background-color: rgba(111, 66, 193, 0.05) !important;
    }

    .border-warning-hover:hover {
        border-color: #ffc107 !important;
        background-color: rgba(255, 193, 7, 0.05) !important;
    }
</style>


<script>

    let activeInvoiceButtonId = null;

    // To open form
    function openInvoiceModal(event) {
        activeInvoiceButtonId = event.target.id; // To store clicked button ID

        const modal = document.getElementById('invoiceModal');
        modal.style.display = 'block';
        modal.classList.add('show');

        if (document.querySelectorAll("#itemTable tbody tr").length === 0) {
            addItem();
        }

    }

    // To close form
    function closeInvoiceModal() {
        const modal = document.getElementById('invoiceModal');
        modal.style.display = 'none';
        modal.classList.remove('show');

        document.querySelector('#itemTable tbody').innerHTML = '';
        activeInvoiceButtonId = null;
        updateTotals();
    }

    let productsData = [];

    // For add item row
    function addItem() {
        const tbody = document.querySelector("#itemTable tbody");
        const tr = document.createElement("tr");
        tr.innerHTML = `
        <td>
            <select onchange="updateTotals()">
                <option value="">Select Product</option>
                <?php

                // Fetch transactions from the database
                $result = $conn->query("SELECT item_name FROM retail_invetory  WHERE inventory_of = '$user_name'");

                if ($result->num_rows > 0) {
                    while ($row = $result->fetch_assoc()) {
                        echo "<option>" . $row['item_name'] . "</option>";
                    }
                }
                ?>
            </select>
        </td>
        <td><input placeholder="Description"></td>
        <td><input type="number" value="1" min="1" oninput="updateTotals()"></td>
        <td><input type="number" value="0" step="0.01" oninput="updateTotals()" class="price"></td>
        <td class="itemTotal">₹0.00</td>
        <td><button class="btn btn-sm btn-outline-danger" onclick="removeItem(this)">Delete</button></td>
    `;
        tbody.appendChild(tr);
        updateTotals();
    }

    function setPriceAndUpdate(selectEl) {
        const selectedProduct = selectEl.value;
        const product = productsData.find(p => p.product_name === selectedProduct);
        if (product) {
            const priceInput = selectEl.closest('tr').querySelector('.price');
            priceInput.value = parseFloat(product.price).toFixed(2);
        }
        updateTotals();
    }

    // To remove item row
    function removeItem(btn) {
        btn.closest("tr").remove();
        updateTotals();
    }

    // For GST 
    function toggleGST() {
        const withGST = document.querySelector('input[name="docType"]:checked').value === 'withGST';
        document.querySelectorAll(".gst-section").forEach(el => {
            el.style.display = withGST ? 'block' : 'none';
        });
        updateTotals();
    }

    // For calculate total amount
    function updateTotals() {
        let subtotal = 0;
        document.querySelectorAll("#itemTable tbody tr").forEach(row => {
            const qty = parseFloat(row.children[2].querySelector('input').value || 0);
            const price = parseFloat(row.children[3].querySelector('input').value || 0);
            const total = qty * price;
            subtotal += total;
            row.children[4].innerText = "₹" + total.toFixed(2);
        });

        const taxRate = parseFloat(document.getElementById('taxRate')?.value || 0);
        const gstEnabled = document.querySelector('input[name="docType"]:checked').value === 'withGST';
        const gstAmount = gstEnabled ? (subtotal * taxRate / 100) : 0;

        document.getElementById('subtotal').innerText = subtotal.toFixed(2);
        document.getElementById('gstPercent').innerText = taxRate;
        document.getElementById('gstAmount').innerText = gstAmount.toFixed(2);
        document.getElementById('totalAmount').innerText = (subtotal + gstAmount).toFixed(2);
    }

    // Close form when clicking outside of it
    window.onclick = function (event) {
        const modal = document.getElementById('invoiceModal');
        if (event.target === modal) {
            closeInvoiceModal();
        }
    };

    function collectInvoiceData() {
        let item_names = [],
            descriptions = [],
            quantities = [],
            prices = [],
            totals = [];

        document.querySelectorAll("#itemTable tbody tr").forEach(row => {
            item_names.push(row.children[0].querySelector("select").value);
            descriptions.push(row.children[1].querySelector("input").value);
            let qty = row.children[2].querySelector("input").value;
            let price = row.children[3].querySelector("input").value;
            quantities.push(qty);
            prices.push(price);
            totals.push((qty * price).toFixed(2));
        });

        const selectedRadio = document.querySelector('input[name="docType"]:checked');
        if (!selectedRadio) {
            alert("Please select document type (With GST / Without GST)");
            return;
        }
        const document_type = selectedRadio.value;
        const gstEnabled = document_type === 'withGST';

        const data = {
            table: activeInvoiceButtonId,
            customer_name: document.getElementById("customer").value,
            payment_method: document.getElementById("invoicePaymentMethod").value,
            status: document.getElementById("invoiceStatus").value,
            document_type: gstEnabled ? "with GST" : "without GST",
            date: document.getElementById("invoiceDate").value,
            due_date: document.getElementById("dueDate").value,
            tax_rate: gstEnabled ? document.getElementById("taxRate").value : 0,
            notes: document.getElementById("textarea").value,
            subtotal: document.getElementById("subtotal").innerText,
            GST_amount: gstEnabled ? document.getElementById("gstAmount").innerText : 0,
            grand_total: document.getElementById("totalAmount").innerText,
            item_names: item_names.join(","),
            descriptions: descriptions.join(","),
            quantities: quantities.join(","),
            prices: prices.join(","),
            totals: totals.join(","),
            whatAction: "createInvoice",
        };

        fetch("billing.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/json"
            },
            body: JSON.stringify(data)
        })
            .then(res => res.text())
            .then(msg => {
                // alert(msg);
                // console.log(msg);
                activeInvoiceButtonId = null;
                location.reload();
            })
            .catch(err => alert("Error submitting invoice."));
    }
</script>

<div class="modal fade" id="editTransactionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="api_process_payment.php">
            <input type="hidden" name="action" value="update_payment">
            <input type="hidden" name="payment_id" id="edit_pay_id">
            <input type="hidden" name="invoice_id" id="edit_pay_inv_id">
            <input type="hidden" name="redirect" value="store_dashboard.php?page=payments">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Partial Payment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Payment Date</label>
                        <input type="date" name="payment_date" id="edit_pay_date" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Amount (₹)</label>
                        <input type="number" step="0.01" name="amount" id="edit_pay_amount" class="form-control" required>
                        <small class="text-muted">Warning: Changing amount updates invoice balance.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Method</label>
                        <select name="payment_method" id="edit_pay_method" class="form-select">
                            <option value="Cash">Cash</option>
                            <option value="Digital payment">Digital / UPI</option>
                            <option value="Advance">Use Advance Balance</option>
                            <option value="Payment gateway">Card / Gateway</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <input type="text" name="notes" id="edit_pay_notes" class="form-control">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
function editTransaction(row) {
    document.getElementById('edit_pay_id').value = row.id;
    document.getElementById('edit_pay_inv_id').value = row.invoice_id;
    document.getElementById('edit_pay_date').value = row.payment_date;
    document.getElementById('edit_pay_amount').value = row.amount;
    document.getElementById('edit_pay_method').value = row.payment_method;
    document.getElementById('edit_pay_notes').value = row.notes;
    
    var modal = new bootstrap.Modal(document.getElementById('editTransactionModal'));
    modal.show();
}

function openRefundModal(invId, amount) {
    document.getElementById('refund_invoice_id').value = invId;
    document.getElementById('refund_amount').value = amount;
    document.getElementById('refund_display_inv').innerText = invId;
    document.getElementById('refund_display_amount').innerText = amount.toFixed(2);
    
    var modal = new bootstrap.Modal(document.getElementById('refundModal'));
    modal.show();
}
</script>

<!-- Refund Modal -->
<div class="modal fade" id="refundModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="api_process_payment.php">
            <input type="hidden" name="action" value="RefundOverpayment">
            <input type="hidden" name="invoice_id" id="refund_invoice_id">
            <input type="hidden" name="redirect" value="store_dashboard.php?page=payments">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Refund Overpayment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>Refunding overpayment for Invoice #<strong id="refund_display_inv">--</strong></p>
                    <div class="alert alert-info">
                        Customer is owed: <strong>₹<span id="refund_display_amount">0.00</span></strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Refund Amount (₹)</label>
                        <input type="number" step="0.01" name="amount" id="refund_amount" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Refund Date</label>
                        <input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Method</label>
                        <select name="payment_method" class="form-select">
                            <option value="Cash">Cash</option>
                            <option value="Digital payment">Digital / UPI</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <input type="text" name="notes" class="form-control" placeholder="e.g. Overpayment refund">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-danger">Process Refund</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                </div>
            </div>
        </form>
    </div>
</div>
</body>
</html>