<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$user_name = $_SESSION['user_name'] ?? '';
if (empty($user_name)) {
    header("Location: ../../login.php");
    exit;
}
?>

<style>
    .payments-content {
        font-family: 'Inter', -apple-system, sans-serif;
        color: #2d3748;
    }
    .stat-card {
        background: #fff;
        border-radius: 16px;
        padding: 24px;
        border: none;
        box-shadow: 0 4px 12px rgba(0,0,0,0.03);
        transition: transform 0.2s;
    }
    .stat-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 8px 25px rgba(0,0,0,0.1);
        cursor: pointer;
    }
    .icon-box {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 24px;
        margin-bottom: 16px;
    }
    .income-icon { background: #e6fffa; color: #38b2ac; }
    .expense-icon { background: #fff5f5; color: #f56565; }
    .balance-icon { background: #ebf8ff; color: #4299e1; }
    
    .nav-tabs-custom {
        border-bottom: 2px solid #edf2f7;
    }
    .nav-tabs-custom .nav-link {
        border: none;
        color: #718096;
        font-weight: 500;
        padding: 12px 24px;
        position: relative;
    }
    .nav-tabs-custom .nav-link.active {
        color: #3182ce;
        background: none;
    }
    .nav-tabs-custom .nav-link.active::after {
        content: '';
        position: absolute;
        bottom: -2px;
        left: 0;
        right: 0;
        height: 2px;
        background: #3182ce;
    }
    .badge-income { background: #c6f6d5; color: #2f855a; }
    .badge-expense { background: #fed7d7; color: #9b2c2c; }
    .badge-return { background: #e0f2fe; color: #0369a1; }
    
    .ledger-table thead th {
        background: #f7fafc;
        color: #4a5568;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.75rem;
        letter-spacing: 0.05em;
    }
</style>

<div class="payments-content container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold mb-1">Payments & Factory Ledger</h2>
            <p class="text-muted">Consolidated dashboard for all factory financial transactions</p>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-primary" onclick="loadPaymentsData()">
                <i class="fas fa-sync-alt me-2"></i> Refresh Data
            </button>
        </div>
    </div>

    <!-- Summary Cards -->
    <div class="row g-4 mb-5">
        <div class="col-md-3">
            <div class="stat-card h-100 border-start border-4 border-success" onclick="showDetails('receivable')">
                <div class="icon-box income-icon">
                    <i class="fas fa-arrow-down"></i>
                </div>
                <h6 class="text-muted mb-1 text-uppercase small fw-bold">Amount Receivable (Lena h)</h6>
                <h3 class="fw-bold mb-0 text-success" id="stat_receivable">₹ 0.00</h3>
                <small class="text-muted mt-2 d-block">Unpaid Customer Invoices</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card h-100 border-start border-4 border-danger" onclick="showDetails('payable')">
                <div class="icon-box expense-icon">
                    <i class="fas fa-arrow-up"></i>
                </div>
                <h6 class="text-muted mb-1 text-uppercase small fw-bold">Amount Payable (Dena h)</h6>
                <h3 class="fw-bold mb-0 text-danger" id="stat_payable">₹ 0.00</h3>
                <small class="text-muted mt-2 d-block">Unpaid Purchase Bills</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card h-100" onclick="showDetails('inflow')">
                <div class="icon-box income-icon">
                    <i class="fas fa-cash-register"></i>
                </div>
                <h6 class="text-muted mb-1 text-uppercase small fw-bold">Total Cash Inflow</h6>
                <h3 class="fw-bold mb-0" id="stat_total_in">₹ 0.00</h3>
                <small class="text-success mt-2 d-block">All Billing Payments</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card h-100" onclick="showDetails('outflow')">
                <div class="icon-box expense-icon">
                    <i class="fas fa-receipt"></i>
                </div>
                <h6 class="text-muted mb-1 text-uppercase small fw-bold">Total Outflow</h6>
                <h3 class="fw-bold mb-0" id="stat_total_out">₹ 0.00</h3>
                <small class="text-danger mt-2 d-block">Raw Materials & Expenses</small>
            </div>
        </div>
    </div>

    <!-- Main View Tabs -->
    <ul class="nav nav-tabs nav-tabs-custom mb-4" id="paymentTabs">
        <li class="nav-item">
            <a class="nav-link active" data-bs-toggle="tab" href="#historyTab">
                <i class="fas fa-list-ul me-2"></i> Transaction History
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link" data-bs-toggle="tab" href="#ledgerTab">
                <i class="fas fa-book-open me-2"></i> Factory Ledger
            </a>
        </li>
    </ul>

    <div class="tab-content border-0 p-0">
        <!-- History Tab -->
        <div class="tab-pane fade show active" id="historyTab">
            <div class="card border-0 shadow-sm p-4">
                <div class="table-responsive">
                    <table class="table table-hover align-middle ledger-table" id="txnHistoryTable">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Type</th>
                                <th>Reference</th>
                                <th>Description</th>
                                <th>Method</th>
                                <th class="text-end">Amount</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Ledger Tab -->
        <div class="tab-pane fade" id="ledgerTab">
            <div class="card border-0 shadow-sm p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0">Running Balance Ledger</h5>
                    <div class="text-muted small">Showing all chronological movements</div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle ledger-table" id="ledgerViewTable">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Description</th>
                                <th class="text-end">Debit (-)</th>
                                <th class="text-end">Credit (+)</th>
                                <th class="text-end fw-bold">Balance</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Details Modal -->
<div class="modal fade" id="detailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="detailsModalLabel">Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div id="modalLoading" class="text-center py-5">
                    <div class="spinner-border text-primary"></div>
                    <p class="mt-2 text-muted">Fetching details...</p>
                </div>
                <div id="modalContent" style="display: none;">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle" id="detailsTable">
                            <thead>
                                <tr id="detailsTableHeader"></tr>
                            </thead>
                            <tbody id="detailsTableBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Vendor Bills Modal -->
<div class="modal fade" id="billsModal" tabindex="-1" aria-hidden="true" style="z-index: 1060;">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
            <div class="modal-header border-0 pb-0">
                <div class="d-flex align-items-center justify-content-between w-100 me-3">
                    <h5 class="modal-title fw-bold" id="billsModalLabel">Vendor Bills</h5>
                    <button id="downloadAllBillsBtn" class="btn btn-sm btn-danger shadow-sm">
                        <i class="fas fa-file-pdf me-1"></i> Download All (PDF)
                    </button>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div id="billsLoading" class="text-center py-5">
                    <div class="spinner-border text-primary"></div>
                    <p class="mt-2 text-muted">Fetching bills...</p>
                </div>
                <div id="billsContent" style="display: none;">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>Bill ID</th>
                                    <th>Date</th>
                                    <th class="text-end">Total</th>
                                    <th class="text-end">Paid</th>
                                    <th>Balance</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody id="billsTableBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- =========================
     MODAL: Pay Specific Bill
========================== -->
<div class="modal fade" id="payModal" tabindex="-1" aria-hidden="true" style="z-index: 1070;">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
            <div class="modal-header bg-light border-0">
                <h5 class="modal-title fw-bold">Pay Bill Balance: <span id="payInvIdTxt" class="text-primary"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="payInvId">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Due Amount (₹)</label>
                    <input type="number" id="payDueAmt" class="form-control bg-light fw-bold text-danger border-0" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Payment Amount (₹) *</label>
                    <input type="number" id="payAmt" class="form-control fw-bold text-success" step="0.01" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Date</label>
                    <input type="date" id="payDate" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Payment Method *</label>
                    <select id="payMethod" class="form-select" required>
                        <option value="Cash">Cash</option>
                        <option value="Digital payment">Digital payment</option>
                        <option value="Payment gateway">Payment gateway</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Notes</label>
                    <textarea id="payNotes" class="form-control" rows="2" placeholder="Optional notes..."></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary px-4" onclick="submitBalancePayment()">Record Payment</button>
            </div>
        </div>
    </div>
</div>

<!-- =========================
     MODAL: Pay General Vendor Dues
========================== -->
<div class="modal fade" id="payVendorModal" tabindex="-1" aria-hidden="true" style="z-index: 1070;">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
            <div class="modal-header bg-light border-0">
                <h5 class="modal-title fw-bold">Pay Vendor Dues: <span id="payVendorNameTxt" class="text-success"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="payVendorName">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Total Outstanding Dues (₹)</label>
                    <input type="number" id="payVendorDueAmt" class="form-control bg-light fw-bold text-danger border-0" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Payment Amount (₹) *</label>
                    <input type="number" id="payVendorAmt" class="form-control fw-bold text-success" step="0.01" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Date</label>
                    <input type="date" id="payVendorDate" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Payment Method *</label>
                    <select id="payVendorMethod" class="form-select" required>
                        <option value="Cash">Cash</option>
                        <option value="Digital payment">Digital payment</option>
                        <option value="Payment gateway">Payment gateway</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Notes</label>
                    <textarea id="payVendorNotes" class="form-control" rows="2" placeholder="Notes (will be applied to distributed bill payments)"></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success text-white px-4" onclick="submitVendorDuesPayment()">Record Payment</button>
            </div>
        </div>
    </div>
</div>

<script>
window.openPayModal = function(invId, dueAmt) {
    document.getElementById('payInvId').value = invId;
    document.getElementById('payInvIdTxt').innerText = invId;
    document.getElementById('payDueAmt').value = parseFloat(dueAmt).toFixed(2);
    document.getElementById('payAmt').value = parseFloat(dueAmt).toFixed(2);
    new bootstrap.Modal(document.getElementById('payModal')).show();
};

function submitBalancePayment() {
    const invId = document.getElementById('payInvId').value;
    const amount = document.getElementById('payAmt').value;
    const date = document.getElementById('payDate').value;
    const method = document.getElementById('payMethod').value;
    const notes = document.getElementById('payNotes').value;

    if (!amount || parseFloat(amount) <= 0) return showToast("Please enter a valid payment amount!", "warning");

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            whatAction: 'payBalance',
            invoice_id: invId,
            amount: amount,
            date: date,
            payment_method: method,
            notes: notes
        })
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            showToast("Payment recorded successfully!", "success");
            setTimeout(() => { window.location.reload(); }, 1500);
        } else {
            showToast("Error: " + res.message, "danger");
        }
    })
    .catch(err => {
        console.error(err);
        showToast("Failed to record payment: " + err.message, "danger");
    });
}

window.openPayVendorModal = function(vendorName, dueAmt) {
    document.getElementById('payVendorName').value = vendorName;
    document.getElementById('payVendorNameTxt').innerText = vendorName;
    document.getElementById('payVendorDueAmt').value = parseFloat(dueAmt).toFixed(2);
    document.getElementById('payVendorAmt').value = parseFloat(dueAmt).toFixed(2);
    new bootstrap.Modal(document.getElementById('payVendorModal')).show();
};

function submitVendorDuesPayment() {
    const vendorName = document.getElementById('payVendorName').value;
    const amount = document.getElementById('payVendorAmt').value;
    const date = document.getElementById('payVendorDate').value;
    const method = document.getElementById('payVendorMethod').value;
    const notes = document.getElementById('payVendorNotes').value;

    if (!amount || parseFloat(amount) <= 0) return showToast("Please enter a valid payment amount!", "warning");

    fetch('factory_dashboard.php?page=purchase_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            whatAction: 'payVendorDues',
            vendor_name: vendorName,
            amount: amount,
            date: date,
            payment_method: method,
            notes: notes
        })
    })
    .then(r => r.json())
    .then(res => {
        if(res.success) {
            showToast("General dues payment recorded successfully and distributed!", "success");
            setTimeout(() => { window.location.reload(); }, 1500);
        } else {
            showToast("Error: " + res.message, "danger");
        }
    })
    .catch(err => {
        console.error(err);
        showToast("Failed to record dues payment: " + err.message, "danger");
    });
}

document.addEventListener('DOMContentLoaded', () => {
    loadPaymentsData();
});

function loadPaymentsData() {
    const historyBody = document.querySelector('#txnHistoryTable tbody');
    const ledgerBody = document.querySelector('#ledgerViewTable tbody');
    
    historyBody.innerHTML = '<tr><td colspan="6" class="text-center p-5"><div class="spinner-border text-primary"></div></td></tr>';
    ledgerBody.innerHTML = '<tr><td colspan="5" class="text-center p-5"><div class="spinner-border text-primary"></div></td></tr>';

    fetch('payments_api.php?action=get_ledger')
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                // Stats
                document.getElementById('stat_total_in').innerText = '₹ ' + data.summary.totalIn.toLocaleString('en-IN', {minimumFractionDigits: 2});
                document.getElementById('stat_total_out').innerText = '₹ ' + data.summary.totalOut.toLocaleString('en-IN', {minimumFractionDigits: 2});
                document.getElementById('stat_receivable').innerText = '₹ ' + data.summary.receivable.toLocaleString('en-IN', {minimumFractionDigits: 2});
                document.getElementById('stat_payable').innerText = '₹ ' + data.summary.payable.toLocaleString('en-IN', {minimumFractionDigits: 2});
                
                // History Table (Latest first)
                historyBody.innerHTML = '';
                data.history.forEach(t => {
                    const badge = t.type === 'Income' ? 'badge-income' : (t.type === 'Purchase Return' ? 'badge-return' : 'badge-expense');
                    const isPlus = t.type === 'Income' || t.type === 'Purchase Return';
                    const row = `
                        <tr>
                            <td>${t.txn_date}</td>
                            <td><span class="badge ${badge} px-3">${t.type}</span></td>
                            <td class="small fw-bold">${t.reference}</td>
                            <td class="small">${t.description || '-'}</td>
                            <td><span class="text-muted small">${t.payment_method}</span></td>
                            <td class="text-end fw-bold ${isPlus ? 'text-success' : 'text-danger'}">
                                ${isPlus ? '+' : '-'} ₹${parseFloat(t.amount).toFixed(2)}
                            </td>
                        </tr>
                    `;
                    historyBody.insertAdjacentHTML('beforeend', row);
                });

                // Ledger Table (Chronological)
                ledgerBody.innerHTML = '';
                data.transactions.forEach(t => {
                    const isCredit = t.type === 'Income' || t.type === 'Purchase Return';
                    const debit = !isCredit ? `₹${parseFloat(t.amount).toFixed(2)}` : '';
                    const credit = isCredit ? `₹${parseFloat(t.amount).toFixed(2)}` : '';
                    const row = `
                        <tr>
                            <td>${t.txn_date}</td>
                            <td class="small">
                                <span class="fw-bold">${t.reference}</span><br>
                                <span class="text-muted">${t.description || '-'}</span>
                            </td>
                            <td class="text-end text-danger">${debit}</td>
                            <td class="text-end text-success">${credit}</td>
                            <td class="text-end fw-bold">₹${t.running_balance.toFixed(2)}</td>
                        </tr>
                    `;
                    ledgerBody.insertAdjacentHTML('beforeend', row);
                });

            } else {
                showToast('Error fetching financial data: ' + data.message, 'danger');
            }
        });
}

function showDetails(type) {
    const modal = new bootstrap.Modal(document.getElementById('detailsModal'));
    const title = document.getElementById('detailsModalLabel');
    const header = document.getElementById('detailsTableHeader');
    const body = document.getElementById('detailsTableBody');
    const loading = document.getElementById('modalLoading');
    const content = document.getElementById('modalContent');

    loading.style.display = 'block';
    content.style.display = 'none';
    body.innerHTML = '';
    header.innerHTML = '';

    modal.show();

    let endpoint = '';
    if (type === 'receivable') {
        title.innerText = 'Receivables Details (Lena h)';
        header.innerHTML = '<th>Customer Name</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end fw-bold">Balance</th>';
        endpoint = 'payments_api.php?action=get_receivables_list';
    } else if (type === 'payable') {
        title.innerText = 'Payables Details (Dena h)';
        header.innerHTML = '<th>Vendor Name</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end fw-bold">Balance</th>';
        endpoint = 'payments_api.php?action=get_payables_list';
    } else if (type === 'inflow') {
        title.innerText = 'Cash Inflow Details';
        header.innerHTML = '<th>Date</th><th>Reference</th><th>Method</th><th class="text-end">Amount</th>';
        // Reuse historical data if already loaded, or fetch
        renderTransactions('Income', body, loading, content);
        return;
    } else if (type === 'outflow') {
        title.innerText = 'Outflow Details';
        header.innerHTML = '<th>Date</th><th>Reference</th><th>Method</th><th class="text-end">Amount</th>';
        renderTransactions('Expense', body, loading, content);
        return;
    }

    fetch(endpoint)
        .then(res => res.json())
        .then(data => {
            loading.style.display = 'none';
            content.style.display = 'block';
            if (data.success && data.data) {
                data.data.forEach(item => {
                    const name = item.customer_name || item.vendor_name;
                    const payVendorBtn = (type === 'payable' && parseFloat(item.balance) > 0.01)
                        ? ` <button class="btn btn-xs btn-success text-white py-0 px-1 ms-1" style="font-size: 0.7rem;" onclick="openPayVendorModal('${name.replace(/'/g, "\\'")}', ${item.balance})" title="Pay Dues"><i class="fas fa-money-bill-wave"></i> Pay Dues</button>`
                        : '';
                    const nameCell = type === 'payable' 
                        ? `<a href="javascript:void(0)" class="text-decoration-none fw-bold" onclick="viewVendorBills('${name.replace(/'/g, "\\'")}')">${name}</a>${payVendorBtn}`
                        : `<span class="fw-bold">${name}</span>`;
                    
                    const row = `
                        <tr>
                            <td>${nameCell}</td>
                            <td class="text-end text-muted small">₹${parseFloat(item.total_amount).toLocaleString()}</td>
                            <td class="text-end text-muted small">₹${parseFloat(item.paid).toLocaleString()}</td>
                            <td class="text-end fw-bold text-primary">₹${parseFloat(item.balance).toLocaleString()}</td>
                        </tr>
                    `;
                    body.insertAdjacentHTML('beforeend', row);
                });
            }
        });
}

function renderTransactions(filterType, body, loading, content) {
    // We can fetch the ledger data again or just filter from a global variable if we saved it
    // For simplicity, let's just fetch everything again or filter from the existing history if we make it global
    // Let's just fetch to ensure fresh data
    fetch('payments_api.php?action=get_ledger')
        .then(res => res.json())
        .then(data => {
            loading.style.display = 'none';
            content.style.display = 'block';
            if (data.success) {
                const filtered = data.transactions.filter(t => {
                    if (filterType === 'Income') {
                        return t.type === 'Income' || t.type === 'Purchase Return';
                    }
                    return t.type === filterType;
                });
                // Sort by date desc
                filtered.sort((a, b) => new Date(b.txn_date) - new Date(a.txn_date));
                filtered.forEach(t => {
                    const isPlus = t.type === 'Income' || t.type === 'Purchase Return';
                    const row = `
                        <tr>
                            <td>${t.txn_date}</td>
                            <td>
                                <span class="fw-bold">${t.reference}</span><br>
                                <span class="text-muted small">${t.description || '-'}</span>
                            </td>
                            <td><span class="badge bg-light text-dark">${t.payment_method}</span></td>
                            <td class="text-end fw-bold ${isPlus ? 'text-success' : 'text-danger'}">
                                ₹${parseFloat(t.amount).toLocaleString()}
                            </td>
                        </tr>
                    `;
                    body.insertAdjacentHTML('beforeend', row);
                });
            }
        });
}

function viewVendorBills(vendorName) {
    const modal = new bootstrap.Modal(document.getElementById('billsModal'));
    const title = document.getElementById('billsModalLabel');
    const body = document.getElementById('billsTableBody');
    const loading = document.getElementById('billsLoading');
    const content = document.getElementById('billsContent');

    title.innerText = 'Bills for: ' + vendorName;
    loading.style.display = 'block';
    content.style.display = 'none';
    body.innerHTML = '';

    modal.show();

    document.getElementById('downloadAllBillsBtn').onclick = function() {
        window.open('download_vendor_bills.php?vendor_name=' + encodeURIComponent(vendorName), '_blank');
    };

    fetch('payments_api.php?action=get_vendor_bills&vendor_name=' + encodeURIComponent(vendorName))
        .then(res => res.json())
        .then(data => {
            loading.style.display = 'none';
            content.style.display = 'block';
            if (data.success && data.data) {
                if (data.data.length === 0) {
                    body.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-muted">No bills found for this vendor</td></tr>';
                    return;
                }
                data.data.forEach(bill => {
                    const status = (parseFloat(bill.balance_amount) <= 0.01) ? 'Completed' : 'Pending';
                    const statusBadge = status === 'Completed' ? 'bg-success' : 'bg-warning text-dark';
                    const payBtn = (parseFloat(bill.balance_amount) > 0.01) 
                        ? `<button class="btn btn-sm btn-outline-success" onclick="openPayModal('${bill.invoice_id}', ${bill.balance_amount})" title="Pay Bill"><i class="fas fa-money-bill-wave"></i> Pay</button>` 
                        : '';
                    const row = `
                        <tr>
                            <td class="fw-bold">${bill.invoice_id}</td>
                            <td class="small">${bill.date}</td>
                            <td class="text-end">₹${parseFloat(bill.grand_total).toLocaleString()}</td>
                            <td class="text-end">₹${parseFloat(bill.paid_amount).toLocaleString()}</td>
                            <td class="text-end fw-bold text-danger">₹${parseFloat(bill.balance_amount).toLocaleString()}</td>
                            <td><span class="badge ${statusBadge}">${status}</span></td>
                            <td>
                                <div class="btn-group">
                                    <a href="view-purchase.php?id=${bill.invoice_id}" target="_blank" class="btn btn-sm btn-outline-primary" title="View Bill">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                    <button class="btn btn-sm btn-outline-danger" onclick="downloadSingleBill('${bill.invoice_id}')" title="Download PDF">
                                        <i class="fas fa-download"></i>
                                    </button>
                                    ${payBtn}
                                </div>
                            </td>
                        </tr>
                    `;
                    body.insertAdjacentHTML('beforeend', row);
                });
            }
        });
}

function downloadSingleBill(invoiceId) {
    const win = window.open('view-purchase.php?id=' + invoiceId, '_blank');
    win.onload = function() {
        if(win.downloadPDF) {
            win.downloadPDF();
        }
    };
}
</script>
