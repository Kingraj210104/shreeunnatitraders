<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

$customer_Id = $_GET['customer_Id'] ?? '';

if (empty($customer_Id)) {
    echo "<div class='alert alert-danger'>Customer ID is required.</div>";
    exit;
}

// 1. Fetch Customer Details
$stmt = $conn->prepare("SELECT * FROM customer WHERE customer_Id = ? AND created_for = ?");
$stmt->bind_param("ss", $customer_Id, $user_name);
$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();

if (!$customer) {
    echo "<div class='alert alert-danger'>Customer not found.</div>";
    exit;
}

$c_name = $customer['name'];

// 2. Fetch Transactions
$transactions = [];

// A. Invoices (Debits)
$inv_stmt = $conn->prepare("SELECT date, created_at, invoice_id as ref, grand_total as debit, 0 as credit, 'Invoice' as type, notes FROM invoice WHERE customer_name = ? AND created_for = ?");
$inv_stmt->bind_param("ss", $c_name, $user_name);
$inv_stmt->execute();
$res = $inv_stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $transactions[] = $row;
}

// B. Payments (Credits) - Join with invoice to filter by customer
$pay_stmt = $conn->prepare("
    SELECT p.payment_date as date, p.created_at, p.invoice_id as ref, 0 as debit, p.amount as credit, 'Payment' as type, p.notes 
    FROM invoice_payments p 
    JOIN invoice i ON p.invoice_id = i.invoice_id 
    WHERE i.customer_name = ? AND i.created_for = ?
");
$pay_stmt->bind_param("ss", $c_name, $user_name);
$pay_stmt->execute();
$res = $pay_stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $transactions[] = $row;
}

// C. Advances (Taken = Credit, Refunded = Debit)
$adv_stmt = $conn->prepare("SELECT date, created_at, 'ADV' as ref, (CASE WHEN type='Refunded' THEN amount ELSE 0 END) as debit, (CASE WHEN type='Taken' THEN amount ELSE 0 END) as credit, (CASE WHEN type='Taken' THEN 'Advance Taken' ELSE 'Advance Refund' END) as type, notes FROM customer_advances WHERE customer_name = ? AND created_for = ?");
$adv_stmt->bind_param("ss", $c_name, $user_name);
$adv_stmt->execute();
$res = $adv_stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $transactions[] = $row;
}

// 3. Sort chronologically by exact timestamp (to calculate running balance correctly)
usort($transactions, function($a, $b) {
    return strtotime($a['created_at']) - strtotime($b['created_at']);
});

// 4. Calculate Running Balances and Totals
$total_debit = 0;
$total_credit = 0;
$temp_bal = 0;
foreach ($transactions as &$t) {
    $total_debit += $t['debit'];
    $total_credit += $t['credit'];
    $temp_bal += ($t['debit'] - $t['credit']);
    $t['running_bal'] = $temp_bal;
}
unset($t);

// 5. Flip to Descending (Newest First)
$transactions = array_reverse($transactions);
$net_balance = $total_debit - $total_credit;

?>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="mb-0"><i class="fas fa-file-invoice-dollar text-primary me-2"></i> Customer Settlement</h1>
            <p class="text-muted">Financial ledger for <?= htmlspecialchars($c_name) ?></p>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-outline-primary" onclick="window.print()">
                <i class="fas fa-print me-1"></i> Print Ledger
            </button>
            <a href="store_dashboard.php?page=customers" class="btn btn-secondary">
                <i class="fas fa-arrow-left me-1"></i> Back to Customers
            </a>
        </div>
    </div>

    <!-- Customer Info Card -->
    <div class="card card-border shadow-sm mb-4">
        <div class="card-body p-4">
            <div class="row">
                <div class="col-md-4">
                    <h6 class="text-xs text-muted text-uppercase mb-2">Customer Details</h6>
                    <h5 class="mb-1"><?= htmlspecialchars($c_name) ?></h5>
                    <p class="text-sm text-muted mb-0">ID: <?= htmlspecialchars($customer_Id) ?></p>
                    <p class="text-sm text-muted mb-0">Type: <?= htmlspecialchars($customer['type']) ?></p>
                </div>
                <div class="col-md-4">
                    <h6 class="text-xs text-muted text-uppercase mb-2">Contact Information</h6>
                    <p class="text-sm mb-1"><i class="fas fa-phone me-2 text-primary"></i> <?= htmlspecialchars($customer['contact']) ?></p>
                    <p class="text-sm mb-0"><i class="fas fa-map-marker-alt me-2 text-primary"></i> <?= htmlspecialchars($customer['address'] ?: 'No address provided') ?></p>
                </div>
                <div class="col-md-4 text-md-end">
                    <h6 class="text-xs text-muted text-uppercase mb-2">Statement Date</h6>
                    <h5 class="mb-0"><?= date('d M, Y') ?></h5>
                </div>
            </div>
        </div>
    </div>

    <!-- Summary Widgets -->
    <div class="row g-4 mb-4">
        <div class="col-md-4">
            <div class="card shadow-sm border-0 bg-primary text-white h-100">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="opacity-75 mb-2">Total Invoiced (Debit)</h6>
                            <h3 class="fw-bold mb-0">₹<?= number_format($total_debit, 2) ?></h3>
                        </div>
                        <i class="fas fa-arrow-up fa-2x opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card shadow-sm border-0 bg-success text-white h-100">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="opacity-75 mb-2">Total Received (Credit)</h6>
                            <h3 class="fw-bold mb-0">₹<?= number_format($total_credit, 2) ?></h3>
                        </div>
                        <i class="fas fa-arrow-down fa-2x opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card shadow-sm border-0 <?= $net_balance > 0 ? 'bg-danger' : 'bg-info' ?> text-white h-100">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="opacity-75 mb-2"><?= $net_balance >= 0 ? 'Current Due' : 'Surplus (Advance)' ?></h6>
                            <h3 class="fw-bold mb-0">₹<?= number_format(abs($net_balance), 2) ?></h3>
                        </div>
                        <i class="fas <?= $net_balance >= 0 ? 'fa-exclamation-circle' : 'fa-check-circle' ?> fa-2x opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Ledger Table -->
    <div class="card card-border shadow-sm">
        <div class="card-body p-4">
            <h5 class="mb-4">Chronological Transaction History</h5>
            <div class="table-responsive">
                <table class="table table-hover table-striped mb-0" id="ledgerTable">
                    <thead class="bg-light">
                        <tr>
                            <th class="py-3">Date</th>
                            <th class="py-3">Transaction Type</th>
                            <th class="py-3">Reference #</th>
                            <th class="py-3 text-end">Debit (₹)</th>
                            <th class="py-3 text-end">Credit (₹)</th>
                            <th class="py-3 text-end">Running Balance (₹)</th>
                            <th class="py-3">Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($transactions)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-5 text-muted">No transactions found for this customer.</td>
                            </tr>
                        <?php else: 
                            foreach($transactions as $t): 
                                $cur_bal = $t['running_bal'];
                                $type_class = '';
                                if ($t['type'] === 'Invoice') $type_class = 'text-primary';
                                elseif ($t['type'] === 'Payment') $type_class = 'text-success';
                                elseif (strpos($t['type'], 'Advance') !== false) $type_class = 'text-info';
                        ?>
                            <tr>
                                <td><?= date('d-M-Y', strtotime($t['date'])) ?></td>
                                <td class="fw-medium <?= $type_class ?>"><?= htmlspecialchars($t['type']) ?></td>
                                <td>
                                    <?php if ($t['ref'] !== 'ADV'): ?>
                                        <a href="#" onclick="viewInvoiceDetails('<?= $t['ref'] ?>')" class="text-decoration-none">
                                            <?= htmlspecialchars($t['ref']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">ADV-TRX</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-bold"><?= $t['debit'] > 0 ? number_format($t['debit'], 2) : '—' ?></td>
                                <td class="text-end fw-bold text-success"><?= $t['credit'] > 0 ? number_format($t['credit'], 2) : '—' ?></td>
                                <td class="text-end fw-bold <?= $cur_bal > 0 ? 'text-danger' : 'text-success' ?>">
                                    ₹<?= number_format(abs($cur_bal), 2) ?> <?= $cur_bal > 0 ? '(Dr)' : '(Cr)' ?>
                                </td>
                                <td><small class="text-muted"><?= htmlspecialchars($t['notes'] ?: '—') ?></small></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                    <tfoot class="bg-light fw-bold border-top-2">
                        <tr>
                            <td colspan="3" class="text-end py-3">Total Statement Period:</td>
                            <td class="text-end py-3">₹<?= number_format($total_debit, 2) ?></td>
                            <td class="text-end py-3 text-success">₹<?= number_format($total_credit, 2) ?></td>
                            <td class="text-end py-3 <?= $net_balance > 0 ? 'text-danger' : 'text-success' ?>">
                                ₹<?= number_format(abs($net_balance), 2) ?> <?= $net_balance >= 0 ? 'Net Due' : 'Advance' ?>
                            </td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</div>

<style>
    @media print {
        .main-content { padding: 0 !important; margin: 0 !important; }
        .btn, .sidebar, .navbar { display: none !important; }
        .card { border: none !important; box-shadow: none !important; }
        .shadow-sm { box-shadow: none !important; }
        .bg-primary, .bg-success, .bg-danger, .bg-info {
            background-color: transparent !important;
            color: black !important;
            border: 1px solid #ddd !important;
        }
        .text-white { color: black !important; }
        .card-body { padding: 0 !important; }
    }
</style>

<script>
function viewInvoiceDetails(invId) {
    // Reuse existing modal logic from store_dashboard if available
    fetch('store_dashboard.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ invoice_id: invId })
    })
    .then(res => res.text())
    .then(html => {
        const contentEl = document.getElementById('invoiceContent');
        if (contentEl) {
            contentEl.innerHTML = html;
            new bootstrap.Modal(document.getElementById('invoiceModal')).show();
        }
    });
}
</script>
