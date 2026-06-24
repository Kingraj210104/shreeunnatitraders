<?php
ini_set('display_errors', 0);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$user_name = $_SESSION['user_name'];
if (!$user_name) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// Smart Identity Lookup
$factory_identity = $user_name;
$identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$identity_stmt->bind_param("s", $user_name);
$identity_stmt->execute();
$identity_res = $identity_stmt->get_result();
if ($iRow = $identity_res->fetch_assoc()) {
    $factory_identity = $iRow['factory_name'];
}
$identity_stmt->close();

$action = $_GET['action'] ?? '';

if ($action === 'get_ledger') {
    $search = $_GET['search'] ?? '';
    $startDate = $_GET['startDate'] ?? '';
    $endDate = $_GET['endDate'] ?? '';

    // Unified Query for Income and Expenses
    // We treat factory_invoice_payments as "Income" (+)
    // We treat factory_expenses as "Expense" (-)
    $sql = "
        SELECT 
            'Income' COLLATE utf8mb4_general_ci as type,
            CAST(ip.id AS CHAR) COLLATE utf8mb4_general_ci as txn_id,
            ip.invoice_id COLLATE utf8mb4_general_ci as reference,
            ip.amount as amount,
            ip.payment_date as txn_date,
            ip.payment_method COLLATE utf8mb4_general_ci as payment_method,
            ip.notes COLLATE utf8mb4_general_ci as description
        FROM factory_invoice_payments ip
        JOIN factory_invoice fi ON ip.invoice_id = fi.invoice_id
        WHERE fi.created_for = ? OR fi.created_for = ?

        UNION ALL

        SELECT 
            'Expense' COLLATE utf8mb4_general_ci as type,
            e.id COLLATE utf8mb4_general_ci as txn_id,
            e.id COLLATE utf8mb4_general_ci as reference,
            e.amount as amount,
            e.date as txn_date,
            e.Payment_Method COLLATE utf8mb4_general_ci as payment_method,
            e.description COLLATE utf8mb4_general_ci as description
        FROM factory_expenses e
        WHERE e.created_for = ? OR e.created_for = ?

        UNION ALL

        SELECT 
            'Purchase Return' COLLATE utf8mb4_general_ci as type,
            pr.purchase_return_id COLLATE utf8mb4_general_ci as txn_id,
            pr.purchase_return_id COLLATE utf8mb4_general_ci as reference,
            pr.Grand_total as amount,
            pr.date as txn_date,
            pr.payment_method COLLATE utf8mb4_general_ci as payment_method,
            CONCAT('Return of ', pr.item, ' to ', pr.customer_name) COLLATE utf8mb4_general_ci as description
        FROM factory_purchase_return pr
        WHERE pr.created_for = ? OR pr.created_for = ?
    ";

    $params = [$user_name, $factory_identity, $user_name, $factory_identity, $user_name, $factory_identity];
    $types = "ssssss";

    if ($startDate) {
        $sql = "SELECT * FROM ($sql) as combined WHERE txn_date >= ?";
        $params[] = $startDate;
        $types .= "s";
    } else {
        $sql = "SELECT * FROM ($sql) as combined";
    }

    if ($endDate) {
        $sql .= " AND txn_date <= ?";
        $params[] = $endDate;
        $types .= "s";
    }

    $sql .= " ORDER BY txn_date ASC, txn_id ASC";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();

    $transactions = [];
    $runningBalance = 0;
    $totalIn = 0;
    $totalOut = 0;

    while ($row = $result->fetch_assoc()) {
        $amt = (float)$row['amount'];
        if ($row['type'] === 'Income' || $row['type'] === 'Purchase Return') {
            $runningBalance += $amt;
            $totalIn += $amt;
        } else {
            $runningBalance -= $amt;
            $totalOut += $amt;
        }
        $row['running_balance'] = $runningBalance;
        $transactions[] = $row;
    }

    // Reverse for latest first in the History table, but keep forward for Ledger if needed
    // Actually, UI usually wants latest first for history.
    $history = array_reverse($transactions);

    // Calculate Receivables (Lena h)
    $stmt_rec = $conn->prepare("SELECT SUM(balance_amount) as total FROM factory_invoice WHERE created_for = ? OR created_for = ?");
    $stmt_rec->bind_param("ss", $user_name, $factory_identity);
    $stmt_rec->execute();
    $receivable = (float)$stmt_rec->get_result()->fetch_assoc()['total'];

    // Calculate Payables (Dena h)
    $stmt_pay = $conn->prepare("SELECT SUM(balance_amount) as total FROM factory_purchase_records WHERE created_for = ? OR created_for = ?");
    $stmt_pay->bind_param("ss", $user_name, $factory_identity);
    $stmt_pay->execute();
    $payable = (float)$stmt_pay->get_result()->fetch_assoc()['total'];

    echo json_encode([
        'success' => true,
        'summary' => [
            'totalIn' => $totalIn,
            'totalOut' => $totalOut,
            'balance' => $totalIn - $totalOut,
            'receivable' => $receivable,
            'payable' => $payable
        ],
        'transactions' => $transactions, // Forward chronological for Ledger
        'history' => $history // Reverse for History view
    ]);
    exit;
}

if ($action === 'get_receivables_list') {
    $stmt = $conn->prepare("SELECT customer_name, SUM(grand_total) as total_amount, SUM(paid_amount) as paid, SUM(balance_amount) as balance FROM factory_invoice WHERE (created_for = ? OR created_for = ?) AND balance_amount > 0 GROUP BY customer_name ORDER BY balance DESC");
    $stmt->bind_param("ss", $user_name, $factory_identity);
    $stmt->execute();
    $result = $stmt->get_result();
    $list = [];
    while ($row = $result->fetch_assoc()) {
        $list[] = $row;
    }
    echo json_encode(['success' => true, 'data' => $list]);
    exit;
}

if ($action === 'get_payables_list') {
    $stmt = $conn->prepare("SELECT customer_name as vendor_name, SUM(grand_total) as total_amount, SUM(paid_amount) as paid, SUM(balance_amount) as balance FROM factory_purchase_records WHERE (created_for = ? OR created_for = ?) AND balance_amount > 0 GROUP BY customer_name ORDER BY balance DESC");
    $stmt->bind_param("ss", $user_name, $factory_identity);
    $stmt->execute();
    $result = $stmt->get_result();
    $list = [];
    while ($row = $result->fetch_assoc()) {
        $list[] = $row;
    }
    echo json_encode(['success' => true, 'data' => $list]);
    exit;
}

if ($action === 'get_vendor_bills') {
    $vendorName = $_GET['vendor_name'] ?? '';
    if (empty($vendorName)) {
        echo json_encode(['success' => false, 'message' => 'Vendor name required']);
        exit;
    }
    $stmt = $conn->prepare("SELECT invoice_id, date, grand_total, paid_amount, balance_amount, status FROM factory_purchase_records WHERE (created_for = ? OR created_for = ?) AND customer_name = ? ORDER BY date DESC");
    $stmt->bind_param("sss", $user_name, $factory_identity, $vendorName);
    $stmt->execute();
    $result = $stmt->get_result();
    $list = [];
    while ($row = $result->fetch_assoc()) {
        $balance = (float)$row['balance_amount'];
        $row['status'] = ($balance <= 0.01) ? 'Completed' : 'Pending';
        $list[] = $row;
    }
    echo json_encode(['success' => true, 'data' => $list]);
    exit;
}


