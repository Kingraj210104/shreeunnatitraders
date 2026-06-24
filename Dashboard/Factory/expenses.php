<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$user_name = $_SESSION['user_name'] ?? '';

if (empty($user_name)) {
    header("Location: ../../login.php");
    exit;
}

$user_name_escaped = mysqli_real_escape_string($conn, $user_name);

// --- AUTOMATIC ID LOGIC (Retail Format: EXP-YYYY-NNN) ---
$get_last_v = mysqli_query($conn, "SELECT id FROM factory_expenses WHERE created_for = '$user_name_escaped' ORDER BY created_at DESC LIMIT 1");
if (mysqli_num_rows($get_last_v) > 0) {
    $last_row    = mysqli_fetch_assoc($get_last_v);
    $last_id_str = $last_row['id'];
    $parts       = explode('-', $last_id_str);
    // Handle both old formats (EXP-001) and new (EXP-2026-001)
    $last_num    = (int) end($parts);
    $next_num    = $last_num + 1;
} else {
    $next_num = 1;
}
$new_voucher_id = "EXP-" . date('Y') . "-" . str_pad($next_num, 3, "0", STR_PAD_LEFT);

// --- SAVE EXPENSE LOGIC ---
if (isset($_POST['save_expense'])) {
    $v_id         = mysqli_real_escape_string($conn, $_POST['voucher_no'] ?? '');
    $v_date       = mysqli_real_escape_string($conn, $_POST['v_date'] ?? date('Y-m-d'));
    $category     = mysqli_real_escape_string($conn, $_POST['category'] ?? '');
    $addedBy      = mysqli_real_escape_string($conn, $_POST['emp_name'] ?? '');
    $vendor       = mysqli_real_escape_string($conn, $_POST['paid_by'] ?? '');
    $method       = mysqli_real_escape_string($conn, $_POST['pay_mode'] ?? '');
    $expense_note = mysqli_real_escape_string($conn, $_POST['expense_note'] ?? '');
    $status       = "Approved";

    // Multi-item arrays
    $item_descs = $_POST['item_desc'] ?? [];
    $units      = $_POST['unit']      ?? [];
    $qtys       = $_POST['qty']       ?? [];
    $prices     = $_POST['price']     ?? [];
    $row_totals = $_POST['row_total'] ?? [];

    $description_str = mysqli_real_escape_string($conn, implode(',', $item_descs));
    $unit_str        = mysqli_real_escape_string($conn, implode(',', $units));
    $qty_str         = mysqli_real_escape_string($conn, implode(',', $qtys));
    $price_str       = mysqli_real_escape_string($conn, implode(',', $prices));

    // Other charges
    $other_charges = [];
    $other_total   = 0.0;
    $oc_names      = $_POST['other_charge_name']   ?? [];
    $oc_amounts    = $_POST['other_charge_amount'] ?? [];

    foreach ($oc_amounts as $idx => $ocAmt) {
        $name = trim($oc_names[$idx] ?? '');
        $amt  = (float)$ocAmt;
        if ($amt <= 0 && $name === '') continue;
        $other_charges[] = ['name' => $name, 'amount' => $amt];
        $other_total += $amt;
    }

    $base_total = array_sum(array_map('floatval', $row_totals));
    $grand_total = $base_total + $other_total;

    $other_charges_json = mysqli_real_escape_string($conn, json_encode($other_charges, JSON_UNESCAPED_UNICODE));

    try {
        $conn->begin_transaction();

        if (isset($_POST['expense_id']) && !empty($_POST['expense_id'])) {
            $e_id = mysqli_real_escape_string($conn, $_POST['expense_id']);
            $sql = "UPDATE factory_expenses SET 
                    date = '$v_date', category = '$category', description = '$description_str', unit = '$unit_str', 
                    quantity = '$qty_str', price = '$price_str', addedBy = '$addedBy', amount = '$grand_total', 
                    other_charges_json = '$other_charges_json', senderName = '$vendor', Payment_Method = '$method', expense_note = '$expense_note'
                    WHERE id = '$e_id' AND created_for = '$user_name_escaped'";
        } else {
            $sql = "INSERT INTO factory_expenses (id, date, category, description, unit, quantity, price, addedBy, amount, other_charges_json, senderName, Status, Payment_Method, expense_note, created_for)
                    VALUES ('$v_id', '$v_date', '$category', '$description_str', '$unit_str', '$qty_str', '$price_str', '$addedBy', '$grand_total', '$other_charges_json', '$vendor', '$status', '$method', '$expense_note', '$user_name_escaped')";
        }

        if (mysqli_query($conn, $sql)) {
            $conn->commit();
            echo "<script>alert('Success! Factory Voucher $v_id Saved.'); window.location.href='factory_dashboard.php?page=expenses';</script>";
            exit;
        }
    } catch (Exception $e) {
        $conn->rollback();
        $error = "Transaction failed: " . $e->getMessage();
    }
}

// --- DELETE EXPENSE LOGIC ---
if (isset($_POST['delete_id'])) {
    $d_id = mysqli_real_escape_string($conn, $_POST['delete_id']);
    try {
        $conn->begin_transaction();
        $sql = "DELETE FROM factory_expenses WHERE id = '$d_id' AND created_for = '$user_name_escaped'";
        if (mysqli_query($conn, $sql)) {
            $conn->commit();
            echo "<script>alert('Voucher $d_id Deleted.'); window.location.href='factory_dashboard.php?page=expenses';</script>";
            exit;
        }
    } catch (Exception $e) {
        $conn->rollback();
        echo "<script>alert('Error deleting voucher: " . addslashes($e->getMessage()) . "'); window.location.href='factory_dashboard.php?page=expenses';</script>";
        exit;
    }
}

/* -------- Filter + totals for Recent Expenses -------- */
$filter_category = $_GET['filter_category'] ?? '';
$filter_vendor   = $_GET['filter_sender']   ?? '';

// Distinct Categories for dropdown
$catList = [];
$catRes = mysqli_query($conn, "SELECT DISTINCT category FROM factory_expenses WHERE created_for = '$user_name_escaped' ORDER BY category");
while ($rowC = mysqli_fetch_assoc($catRes)) { $catList[] = $rowC['category']; }

// Distinct Senders/Vendors for dropdown (senderName maps to paid_from in factory)
$vendorList = [];
$vRes = mysqli_query($conn, "SELECT DISTINCT senderName FROM factory_expenses WHERE created_for = '$user_name_escaped' ORDER BY senderName");
while ($rowV = mysqli_fetch_assoc($vRes)) { if ($rowV['senderName']) $vendorList[] = $rowV['senderName']; }

$where = "created_for = '$user_name_escaped'";
if ($filter_category !== '') {
    $where .= " AND category = '" . mysqli_real_escape_string($conn, $filter_category) . "'";
}
if ($filter_vendor !== '') {
    $where .= " AND senderName = '" . mysqli_real_escape_string($conn, $filter_vendor) . "'";
}

$res_exp = mysqli_query($conn, "SELECT * FROM factory_expenses WHERE $where ORDER BY created_at DESC LIMIT 50");

$total_sql = mysqli_query($conn, "SELECT SUM(amount) AS total_amt FROM factory_expenses WHERE $where");
$total_row = mysqli_fetch_assoc($total_sql);
$filtered_sum = (float)($total_row['total_amt'] ?? 0);
?>

<style>
    .main-content {
        transition: all 0.3s ease;
        font-family: 'Inter', sans-serif;
        color: #333;
    }
    .expense-card {
        background: #fff;
        border-radius: 12px;
        box-shadow: 0 5px 20px rgba(0,0,0,0.05);
        padding: 25px;
        border: none;
    }
    .section-header {
        font-size: 0.9rem;
        font-weight: 600;
        color: #0d6efd;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        border-bottom: 2px solid #e7f3ff;
        padding-bottom: 8px;
        margin-bottom: 20px;
    }
    .table thead th {
        background-color: #0d6efd;
        color: white;
        font-weight: 500;
        border: none;
        text-align: center;
    }
    .form-control:focus, .form-select:focus {
        border-color: #0d6efd;
        box-shadow: 0 0 0 0.2rem rgba(13, 110, 253, 0.1);
    }
    .summary-box {
        background: #f8f9fa;
        border-radius: 10px;
        padding: 20px;
        border: 1px solid #dee2e6;
        text-align: right;
    }
    .status-badge {
        padding: 5px 12px;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 500;
        background: #d1e7dd;
        color: #0f5132;
    }
    .filter-section {
        background: #f8f9fa;
        border-radius: 8px;
        padding: 15px;
        margin-bottom: 20px;
    }
</style>

<div class="main-content">
    <div class="container-fluid">

        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h2 class="fw-bold mb-1">
                    <i class="fas fa-file-invoice-dollar text-primary me-2"></i> Factory Expense Voucher
                </h2>
                <p class="text-muted">Manage and record factory expenditures with multi-item tracking</p>
            </div>
        </div>

        <?php if (isset($error)): ?>
            <div class="alert alert-danger"><?php echo $error; ?></div>
        <?php endif; ?>

        <!-- Expense Voucher Form -->
        <form method="POST" action="factory_dashboard.php?page=expenses" id="expenseForm">
            <input type="hidden" name="expense_id" id="form_expense_id">
            <div class="expense-card mb-5">
                <div class="section-header">Voucher Basic Details</div>
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Voucher ID</label>
                        <input type="text" name="voucher_no" value="<?php echo $new_voucher_id; ?>" class="form-control bg-light" readonly>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Date</label>
                        <input type="date" name="v_date" value="<?php echo date('Y-m-d'); ?>" class="form-control">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Category</label>
                        <input type="text" name="category" list="category_list" class="form-control" placeholder="Select or Type">
                        <datalist id="category_list">
                            <option value="Raw Material Maintenance">
                            <option value="Machine Repair">
                            <option value="Factory Utilities">
                            <option value="Labour Wages">
                            <option value="Transport & Fuel">
                            <option value="Packaging Material">
                            <option value="Miscellaneous">
                        </datalist>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Payment Method</label>
                        <select name="pay_mode" class="form-select">
                            <option>Cash</option>
                            <option>Bank Transfer</option>
                            <option>Digital payment</option>
                            <option>Cheque</option>
                        </select>
                    </div>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">Added By (Staff/Supervisor)</label>
                        <input type="text" name="emp_name" class="form-control" placeholder="Enter name" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">Paid From / Sender</label>
                        <input type="text" name="paid_by" list="paid_from_list" class="form-control" placeholder="Select or Type">
                        <datalist id="paid_from_list">
                            <option value="Factory Cash">
                            <option value="Petty Cash (Factory)">
                            <option value="Company Bank A/C">
                            <option value="Director Personal">
                        </datalist>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="form-label small fw-bold text-primary">Expense Purpose / General Note</label>
                    <input type="text" name="expense_note" id="expense_note" class="form-control form-control-lg border-primary-subtle" placeholder="e.g. Purchase of spare parts for Production Line A">
                </div>

                <div class="section-header d-flex justify-content-between align-items-center">
                    <span>Expenditure Items</span>
                    <button type="button" class="btn btn-primary btn-sm" onclick="addExpenseRow()">
                        <i class="fas fa-plus me-1"></i> Add New Item
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-bordered" id="expenseItemsTable">
                        <thead>
                        <tr>
                            <th style="width: 40%;">Description / Item Name</th>
                            <th>Unit</th>
                            <th>Qty</th>
                            <th>Unit Price</th>
                            <th style="width: 150px;">Total Amount</th>
                            <th style="width: 50px;"></th>
                        </tr>
                        </thead>
                        <tbody>
                            <!-- Rows added dynamically via JS -->
                        </tbody>
                    </table>
                </div>

                <!-- Other Charges -->
                <div class="section-header">Additional Charges (Optional)</div>
                <div id="otherChargesContainer" class="mb-3"></div>
                <button type="button" class="btn btn-outline-primary btn-sm mb-3" onclick="addOtherChargeRow()">
                    <i class="fas fa-plus me-1"></i> Add Other Charge
                </button>

                <div class="row mt-4">
                    <div class="col-md-7">
                        <p class="text-muted small fst-italic">
                            Note: All expenditures must be backed by valid invoices or receipts for factory audits.
                        </p>
                    </div>
                    <div class="col-md-5">
                        <div class="summary-box">
                            <div class="mb-2 d-flex justify-content-between">
                                <span>Base Amount:</span>
                                <span>₹ <span id="base_display">0.00</span></span>
                            </div>
                            <div class="mb-2 d-flex justify-content-between">
                                <span>Other Charges:</span>
                                <span>₹ <span id="other_display">0.00</span></span>
                            </div>
                            <hr>
                            <h4 class="mb-0 fw-bold text-primary">
                                Grand Total: ₹ <span id="grand_display">0.00</span>
                            </h4>
                            <input type="hidden" name="grand_total_hidden" id="grand_total_hidden" value="0">
                        </div>
                        <button type="submit" name="save_expense"
                                class="btn btn-primary w-100 btn-lg mt-3 shadow">
                            <i class="fas fa-save me-2"></i> Save Expense Voucher
                        </button>
                        <button type="button" class="btn btn-outline-secondary w-100 mt-2 shadow-sm" onclick="resetExpenseForm()">
                            <i class="fas fa-redo me-2"></i> Reset Form
                        </button>
                    </div>
                </div>
            </div>
        </form>

        <!-- Recent Expenses -->
        <div class="expense-card">
            <div class="section-header">Recent 50 Factory Expense Entries</div>

            <div class="filter-section">
                <form method="GET" class="row g-2 align-items-end" id="filterForm">
                    <input type="hidden" name="page" value="expenses">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Live Search:</label>
                        <input type="text" id="tableSearch" class="form-control form-control-sm" placeholder="Search ID, Name, Purpose...">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Category:</label>
                        <select name="filter_category" onchange="this.form.submit()" class="form-select form-select-sm">
                            <option value="">All</option>
                            <?php foreach ($catList as $c): ?>
                                <option value="<?= htmlspecialchars($c) ?>" <?= ($filter_category === $c) ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Paid From:</label>
                        <select name="filter_sender" onchange="this.form.submit()" class="form-select form-select-sm">
                            <option value="">All</option>
                            <?php foreach ($vendorList as $v): ?>
                                <option value="<?= htmlspecialchars($v) ?>" <?= ($filter_vendor === $v) ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-1">
                        <a href="factory_dashboard.php?page=expenses" class="btn btn-sm btn-outline-secondary flex-grow-1">
                            <i class="fas fa-redo me-1"></i> Reset Filters
                        </a>
                    </div>
                </form>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                    <tr class="table-primary">
                        <th>ID</th>
                        <th>Date</th>
                        <th>Category</th>
                        <th>Added By</th>
                        <th>Paid From</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Status</th>
                        <th style="width: 120px;">Actions</th>
                    </tr>
                    </thead>
                    <tbody id="expensesTableBody">
                    <?php
                    if ($res_exp && mysqli_num_rows($res_exp) > 0) {
                        while ($r = mysqli_fetch_assoc($res_exp)) {
                            echo "<tr>
                                    <td class='fw-bold'>{$r['id']}</td>
                                    <td>" . date('d M Y', strtotime($r['date'])) . "</td>
                                    <td><span class='badge bg-light text-primary border'>{$r['category']}</span></td>
                                    <td>{$r['addedBy']}</td>
                                    <td>{$r['senderName']}</td>
                                    <td class='fw-bold text-primary'>₹ " . number_format($r['amount'], 2) . "</td>
                                    <td><i class='fas fa-wallet me-1 small opacity-50'></i> {$r['Payment_Method']}</td>
                                    <td><span class='badge bg-success-subtle text-success border border-success-subtle px-3'>{$r['Status']}</span></td>
                                    <td>
                                        <div class='d-flex gap-1'>
                                            <a href='view-expense.php?id={$r['id']}' target='_blank' class='btn btn-sm btn-outline-info' title='Print Voucher'>
                                                <i class='fas fa-print'></i>
                                            </a>
                                            <button class='btn btn-sm btn-outline-primary' onclick='editExpense(" . htmlspecialchars(json_encode($r), ENT_QUOTES, 'UTF-8') . ")'>
                                                <i class='fas fa-edit'></i>
                                            </button>
                                            <form method='POST' onsubmit='return confirm(\"Are you sure?\")' style='display:inline;'>
                                                <input type='hidden' name='delete_id' value='{$r['id']}'>
                                                <button type='submit' class='btn btn-sm btn-outline-danger'><i class='fas fa-trash'></i></button>
                                            </form>
                                        </div>
                                    </td>
                                 </tr>";
                        }
                    } else {
                        echo "<tr><td colspan='9' class='text-center text-muted py-4'>No factory expenses found.</td></tr>";
                    }
                    ?>
                    </tbody>
                    <tfoot>
                    <tr class="table-light">
                        <th colspan="5" class="text-end text-muted">Grand Total (filtered):</th>
                        <th class="fw-bold text-primary" id="clientFilteredTotal">₹ <?= number_format($filtered_sum, 2) ?></th>
                        <th colspan="3"></th>
                    </tr>
                    </tfoot>
                </table>
            </div>
        </div>

    </div>
</div>

<script>
function addExpenseRow(data = {}) {
    const tbody = document.querySelector('#expenseItemsTable tbody');
    const row = document.createElement('tr');
    row.innerHTML = `
        <td>
            <input type="text" name="item_desc[]" class="form-control" value="${data.desc || ''}" placeholder="Item name/Description" required>
        </td>
        <td>
            <select name="unit[]" class="form-select">
                <option value="PCS" ${data.unit==='PCS'?'selected':''}>PCS</option>
                <option value="KG" ${data.unit==='KG'?'selected':''}>KG</option>
                <option value="Meter" ${data.unit==='Meter'?'selected':''}>Meter</option>
                <option value="Box" ${data.unit==='Box'?'selected':''}>Box</option>
                <option value="Litre" ${data.unit==='Litre'?'selected':''}>Litre</option>
                <option value="Misc" ${data.unit==='Misc'?'selected':''}>Misc</option>
            </select>
        </td>
        <td>
            <input type="number" name="qty[]" value="${data.qty || 1}" class="form-control text-center" oninput="updateAllTotals()">
        </td>
        <td>
            <input type="number" name="price[]" step="0.01" value="${data.price || ''}" class="form-control text-end" placeholder="0.00" oninput="updateAllTotals()" required>
        </td>
        <td>
            <input type="number" name="row_total[]" class="form-control text-end bg-light" value="${(data.qty*data.price).toFixed(2) || '0.00'}" readonly>
        </td>
        <td>
            <button type="button" class="btn btn-outline-danger btn-sm" onclick="this.closest('tr').remove(); updateAllTotals();">
                <i class="fas fa-trash"></i>
            </button>
        </td>
    `;
    tbody.appendChild(row);
    updateAllTotals();
}

function updateAllTotals() {
    let baseTotal = 0;
    document.querySelectorAll('#expenseItemsTable tbody tr').forEach(row => {
        const qty = parseFloat(row.querySelector('input[name="qty[]"]').value) || 0;
        const price = parseFloat(row.querySelector('input[name="price[]"]').value) || 0;
        const rowTotal = qty * price;
        row.querySelector('input[name="row_total[]"]').value = rowTotal.toFixed(2);
        baseTotal += rowTotal;
    });

    let otherTotal = 0;
    document.querySelectorAll('input[name="other_charge_amount[]"]').forEach(inp => {
        otherTotal += parseFloat(inp.value) || 0;
    });

    const grandTotal = baseTotal + otherTotal;
    document.getElementById('base_display').innerText = baseTotal.toLocaleString('en-IN', {minimumFractionDigits:2});
    document.getElementById('other_display').innerText = otherTotal.toLocaleString('en-IN', {minimumFractionDigits:2});
    document.getElementById('grand_display').innerText = grandTotal.toLocaleString('en-IN', {minimumFractionDigits:2});
    document.getElementById('grand_total_hidden').value = grandTotal.toFixed(2);
}

function addOtherChargeRow(data = {}) {
    const container = document.getElementById('otherChargesContainer');
    const row = document.createElement('div');
    row.className = 'd-flex mb-2 gap-2 align-items-center';
    row.innerHTML = `
        <input type="text" name="other_charge_name[]" value="${data.name || ''}" class="form-control form-control-sm w-50" placeholder="Charge description">
        <input type="number" step="0.01" name="other_charge_amount[]" value="${data.amount || ''}" class="form-control form-control-sm text-end" placeholder="0.00" oninput="updateAllTotals()">
        <button type="button" class="btn btn-sm btn-outline-danger" onclick="this.parentElement.remove(); updateAllTotals();">
            <i class="fas fa-times"></i>
        </button>
    `;
    container.appendChild(row);
}

function setupLiveSearch() {
    const searchInput = document.getElementById('tableSearch');
    const tbody       = document.getElementById('expensesTableBody');
    if (!searchInput || !tbody) return;

    searchInput.addEventListener('keyup', function () {
        const q = this.value.toLowerCase().trim();
        const rows = tbody.getElementsByTagName('tr');
        let total = 0;

        for (let i = 0; i < rows.length; i++) {
            const row = rows[i];
            const cellsText = row.innerText.toLowerCase();
            if (q === '' || cellsText.indexOf(q) !== -1) {
                row.style.display = '';
                const amtCell = row.cells[5];
                if (amtCell) {
                    const text = amtCell.innerText.replace(/[^\d.]/g, '');
                    total += parseFloat(text) || 0;
                }
            } else {
                row.style.display = 'none';
            }
        }
        document.getElementById('clientFilteredTotal').innerText = '₹ ' + total.toLocaleString('en-IN', {minimumFractionDigits: 2});
    });
}

function editExpense(r) {
    document.getElementById('form_expense_id').value = r.id;
    document.getElementsByName('voucher_no')[0].value = r.id;
    document.getElementsByName('v_date')[0].value = r.date;
    document.getElementsByName('category')[0].value = r.category;
    document.getElementsByName('pay_mode')[0].value = r.Payment_Method;
    document.getElementsByName('emp_name')[0].value = r.addedBy;
    document.getElementsByName('paid_by')[0].value = r.senderName;
    document.getElementById('expense_note').value = r.expense_note || '';

    const tbody = document.querySelector('#expenseItemsTable tbody');
    tbody.innerHTML = '';
    const descs  = (r.description || '').split(',');
    const units  = (r.unit || '').split(',');
    const qtys   = (r.quantity || '').split(',');
    const prices = (r.price || '').split(',');

    descs.forEach((d, i) => {
        if(d.trim() !== "") {
            addExpenseRow({
                desc: d,
                unit: units[i] || 'PCS',
                qty: parseFloat(qtys[i]) || 1,
                price: parseFloat(prices[i]) || 0
            });
        }
    });
    if(tbody.children.length === 0) addExpenseRow();

    const container = document.getElementById('otherChargesContainer');
    container.innerHTML = '';
    const other = JSON.parse(r.other_charges_json || '[]');
    other.forEach(oc => addOtherChargeRow(oc));

    updateAllTotals();
    const btn = document.querySelector('button[name="save_expense"]');
    btn.innerHTML = '<i class="fas fa-sync me-2"></i> Update Voucher';
    btn.classList.remove('btn-primary'); btn.classList.add('btn-warning');
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetExpenseForm() {
    window.location.href = 'factory_dashboard.php?page=expenses';
}

addExpenseRow();
setupLiveSearch();

// --- AUTO-FILTER FROM URL ---
document.addEventListener('DOMContentLoaded', function() {
    const urlParams = new URLSearchParams(window.location.search);
    const searchQuery = urlParams.get('search');
    if (searchQuery) {
        const searchInput = document.getElementById('tableSearch');
        if (searchInput) {
            searchInput.value = searchQuery;
            searchInput.dispatchEvent(new Event('keyup'));
            searchInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }
});
</script>