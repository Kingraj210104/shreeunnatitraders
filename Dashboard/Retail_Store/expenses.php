<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$user_name = $_SESSION['user_name'] ?? '';

// --- AUTOMATIC ID LOGIC ---
$get_last_v = mysqli_query($conn, "SELECT id FROM expenses ORDER BY expense_id DESC LIMIT 1");
if (mysqli_num_rows($get_last_v) > 0) {
    $last_row    = mysqli_fetch_assoc($get_last_v);
    $last_id_str = $last_row['id'];
    $parts       = explode('-', $last_id_str);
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
    $status       = "Paid";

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

    if (isset($_POST['expense_id']) && !empty($_POST['expense_id'])) {
        $e_id = (int)$_POST['expense_id'];
        $sql = "UPDATE expenses SET 
                date = '$v_date', category = '$category', description = '$description_str', unit = '$unit_str', 
                quantity = '$qty_str', price = '$price_str', addedBy = '$addedBy', amount = '$grand_total', 
                other_charges_json = '$other_charges_json', vendor = '$vendor', method = '$method', expense_note = '$expense_note'
                WHERE expense_id = $e_id";
    } else {
        $sql = "INSERT INTO expenses (id, date, category, description, unit, quantity, price, addedBy, amount, other_charges_json, vendor, status, method, expense_note)
                VALUES ('$v_id', '$v_date', '$category', '$description_str', '$unit_str', '$qty_str', '$price_str', '$addedBy', '$grand_total', '$other_charges_json', '$vendor', '$status', '$method', '$expense_note')";
    }

    if (mysqli_query($conn, $sql)) {
        echo "<script>alert('Success! Voucher $v_id Saved.'); window.location.href='store_dashboard.php?page=expenses';</script>";
        exit;
    } else {
        $error = mysqli_error($conn);
    }
}

/* -------- Filter + totals for Recent Expenses -------- */
$filter_added_by = $_GET['filter_added_by'] ?? '';
$filter_vendor   = $_GET['filter_vendor']   ?? '';
$filter_category = $_GET['filter_category'] ?? '';

// Distinct AddedBy for dropdown
$addedByList = [];
$abRes = mysqli_query($conn, "SELECT DISTINCT addedBy FROM expenses ORDER BY addedBy");
if ($abRes && mysqli_num_rows($abRes) > 0) {
    while ($rowAB = mysqli_fetch_assoc($abRes)) {
        if ($rowAB['addedBy'] !== '') {
            $addedByList[] = $rowAB['addedBy'];
        }
    }
}

// Distinct Vendor for dropdown
$vendorList = [];
$vRes = mysqli_query($conn, "SELECT DISTINCT vendor FROM expenses ORDER BY vendor");
if ($vRes && mysqli_num_rows($vRes) > 0) {
    while ($rowV = mysqli_fetch_assoc($vRes)) {
        if ($rowV['vendor'] !== '') {
            $vendorList[] = $rowV['vendor'];
        }
    }
}

// Distinct Categories for dropdown
$categoryList = [];
$catRes = mysqli_query($conn, "SELECT DISTINCT category FROM expenses ORDER BY category");
if ($catRes && mysqli_num_rows($catRes) > 0) {
    while ($rowCat = mysqli_fetch_assoc($catRes)) {
        if ($rowCat['category'] !== '') {
            $categoryList[] = $rowCat['category'];
        }
    }
}

// WHERE clause for filters
$where = "1=1";
if ($filter_added_by !== '') {
    $safeAdded = mysqli_real_escape_string($conn, $filter_added_by);
    $where .= " AND addedBy = '$safeAdded'";
}
if ($filter_vendor !== '') {
    $safeVendor = mysqli_real_escape_string($conn, $filter_vendor);
    $where .= " AND vendor = '$safeVendor'";
}
if ($filter_category !== '') {
    $safeCategory = mysqli_real_escape_string($conn, $filter_category);
    $where .= " AND category = '$safeCategory'";
}

// Filtered list (search is done client-side)
$res_exp = mysqli_query(
    $conn,
    "SELECT * FROM expenses WHERE $where ORDER BY expense_id DESC LIMIT 50"
);

// Filtered grand total
$total_sql = mysqli_query(
    $conn,
    "SELECT SUM(amount) AS total_amt FROM expenses WHERE $where"
);
$total_row    = $total_sql ? mysqli_fetch_assoc($total_sql) : ['total_amt' => 0];
$filtered_sum = (float)($total_row['total_amt'] ?? 0);
?>

<style>
    .main-content {
        transition: all 0.3s ease;
        font-family: 'Inter', sans-serif;
        color: #333;
    }
    @media (max-width: 768px) {
        .main-content { margin-left: 0; padding: 15px; }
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
        color: #dc3545;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        border-bottom: 2px solid #f8d7da;
        padding-bottom: 8px;
        margin-bottom: 20px;
    }
    .table thead th {
        background-color: #dc3545;
        color: white;
        font-weight: 500;
        border: none;
        text-align: center;
    }
    .form-control:focus, .form-select:focus {
        border-color: #dc3545;
        box-shadow: 0 0 0 0.2rem rgba(220, 53, 69, 0.1);
    }
    .summary-box {
        background: #fff5f5;
        border-radius: 10px;
        padding: 20px;
        border: 1px solid #feb2b2;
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
                    <i class="fas fa-receipt text-danger me-2"></i> Expense Voucher
                </h2>
                <p class="text-muted">Record and manage business expenditures</p>
            </div>
        </div>

        <?php if (isset($error)): ?>
            <div class="alert alert-danger"><?php echo $error; ?></div>
        <?php endif; ?>

        <!-- Expense Voucher Form -->
        <form method="POST" action="store_dashboard.php?page=expenses" id="expenseForm">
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
                        <select name="category" class="form-select">
                            <option>Utilities</option>
                            <option>Office Rent</option>
                            <option>Salary</option>
                            <option>Marketing</option>
                            <option>Repair & Maintenance</option>
                            <option>Transport</option>
                            <option>Miscellaneous</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Payment Method</label>
                        <select name="pay_mode" class="form-select">
                            <option>Cash</option>
                            <option>UPI / QR Code</option>
                            <option>Net Banking</option>
                            <option>Cheque</option>
                        </select>
                    </div>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">Added By (Employee/Manager)</label>
                        <input type="text" name="emp_name" class="form-control" placeholder="Enter name" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">Paid From / Vendor</label>
                        <select name="paid_by" class="form-select">
                            <option>Shop Cash</option>
                            <option>Owner Account</option>
                            <option>Sunil Tiwari</option>
                            <option>Pramod Sharma</option>
                        </select>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="form-label small fw-bold text-danger">Expense Purpose / Note</label>
                    <input type="text" name="expense_note" id="expense_note" class="form-control form-control-lg border-danger-subtle" placeholder="e.g. Monthly Office Maintenance or Repairing of Machines">
                </div>

                <div class="section-header d-flex justify-content-between align-items-center">
                    <span>Expenditure Items</span>
                    <button type="button" class="btn btn-danger btn-sm" onclick="addExpenseRow()">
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
                <div class="section-header">Other Charges (Optional)</div>
                <div id="otherChargesContainer" class="mb-3"></div>
                <button type="button" class="btn btn-outline-danger btn-sm mb-3" onclick="addOtherChargeRow()">
                    <i class="fas fa-plus me-1"></i> Add Other Charge
                </button>

                <div class="row mt-4">
                    <div class="col-md-7">
                        <p class="text-muted small fst-italic">
                            Note: Ensure all physical bills are attached with the voucher for audit purposes.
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
                            <h4 class="mb-0 fw-bold text-danger">
                                Grand Total: ₹ <span id="grand_display">0.00</span>
                            </h4>
                            <input type="hidden" name="grand_total_hidden" id="grand_total_hidden" value="0">
                        </div>
                        <button type="submit" name="save_expense"
                                class="btn btn-danger w-100 btn-lg mt-3 shadow">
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
            <div class="section-header">Recent 50 Expense Entries</div>

            <!-- Filter & Search Section -->
            <div class="filter-section">
                <form method="GET" class="row g-2 align-items-end" id="filterForm">
                    <input type="hidden" name="page" value="expenses">

                    <!-- Live Search Box (No Submit) -->
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Search:</label>
                        <input type="text" id="tableSearch"
                               class="form-control form-control-sm"
                               placeholder="Search by ID, Category, Name..."
                               autocomplete="off">
                    </div>

                    <!-- Paid From Filter (No Auto-Submit) -->
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Paid From:</label>
                        <select name="filter_vendor" onchange="this.form.submit()" class="form-select form-select-sm" id="filterVendor">
                            <option value="">All</option>
                            <?php foreach ($vendorList as $vName): ?>
                                <option value="<?php echo htmlspecialchars($vName); ?>"
                                    <?php echo ($filter_vendor === $vName) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($vName); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Category Filter -->
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Category:</label>
                        <select name="filter_category" onchange="this.form.submit()" class="form-select form-select-sm" id="filterCategory">
                            <option value="">All</option>
                            <?php foreach ($categoryList as $catName): ?>
                                <option value="<?php echo htmlspecialchars($catName); ?>"
                                    <?php echo ($filter_category === $catName) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($catName); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Buttons -->
                    <div class="col-md-3 d-flex gap-1">
                        <a href="store_dashboard.php?page=expenses" class="btn btn-sm btn-outline-secondary">
                            <i class="fas fa-redo me-1"></i> Reset
                        </a>
                    </div>
                </form>
            </div>

            <!-- Table -->
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                    <tr class="table-dark">
                        <th>ID</th>
                        <th>Date</th>
                        <th>Category</th>
                        <th>Added By</th>
                        <th>Paid From</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                    </thead>
                    <tbody id="expensesTableBody">
                    <?php
                    if ($res_exp && mysqli_num_rows($res_exp) > 0) {
                        while ($r = mysqli_fetch_assoc($res_exp)) {
                            echo "<tr>
                                    <td class='fw-bold'>{$r['id']}</td>
                                    <td>" . date('d M Y', strtotime($r['date'])) . "</td>
                                    <td><span class='badge bg-light text-dark border'>{$r['category']}</span></td>
                                    <td>{$r['addedBy']}</td>
                                    <td>{$r['vendor']}</td>
                                    <td class='fw-bold text-danger'>₹ " . number_format($r['amount'], 2) . "</td>
                                    <td><i class='fas fa-wallet me-1 small opacity-50'></i> {$r['method']}</td>
                                    <td><span class='status-badge'>{$r['status']}</span></td>
                                    <td>
                                        <div class='d-flex gap-1'>
                                            <a href='view-expense.php?id=" . urlencode($r['id']) . "' target='_blank' class='btn btn-sm btn-outline-primary'><i class='fas fa-eye'></i></a>
                                            <a href='view-expense.php?id=" . urlencode($r['id']) . "&download=1' class='btn btn-sm btn-outline-success'><i class='fas fa-download'></i></a>
                                            <button class='btn btn-sm btn-outline-warning' onclick='editExpense(" . json_encode($r) . ")'><i class='fas fa-edit'></i></button>
                                        </div>
                                    </td>
                                 </tr>";
                        }
                    } else {
                        echo "<tr><td colspan='8' class='text-center text-muted py-4'>No expenses found.</td></tr>";
                    }
                    ?>
                    </tbody>
                    <tfoot>
                    <tr class="table-light">
                        <th colspan="5" class="text-end">Grand Total (filtered):</th>
                        <th class="fw-bold text-danger" id="clientFilteredTotal">
                            ₹ <?php echo number_format($filtered_sum, 2); ?>
                        </th>
                        <th colspan="2"></th>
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
            <input type="text" name="item_desc[]" class="form-control" value="${data.desc || ''}" placeholder="Item name" required>
        </td>
        <td>
            <select name="unit[]" class="form-select">
                <option value="PCS" ${data.unit==='PCS'?'selected':''}>PCS</option>
                <option value="KG" ${data.unit==='KG'?'selected':''}>KG</option>
                <option value="BOX" ${data.unit==='BOX'?'selected':''}>BOX</option>
                <option value="SET" ${data.unit==='SET'?'selected':''}>SET</option>
                <option value="Litre" ${data.unit==='Litre'?'selected':''}>Litre</option>
                <option value="Meter" ${data.unit==='Meter'?'selected':''}>Meter</option>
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
        <input type="text" name="other_charge_name[]" value="${data.name || ''}" class="form-control form-control-sm" placeholder="Charge name">
        <input type="number" step="0.01" name="other_charge_amount[]" value="${data.amount || ''}" class="form-control form-control-sm text-end" placeholder="0.00" oninput="updateAllTotals()">
        <button type="button" class="btn btn-sm btn-outline-danger" onclick="this.parentElement.remove(); updateAllTotals();">
            <i class="fas fa-times"></i>
        </button>
    `;
    container.appendChild(row);
}

// Live Search Filter (Client-Side Only)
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
                // column index 5 = Amount
                const amtCell = row.cells[5];
                if (amtCell) {
                    const text = amtCell.innerText.replace(/[^\d.]/g, '');
                    const val  = parseFloat(text) || 0;
                    total += val;
                }
            } else {
                row.style.display = 'none';
            }
        }

        // Update footer grand total for client-side filtered rows
        const footerCell = document.getElementById('clientFilteredTotal');
        if (footerCell) {
            footerCell.innerText = '₹ ' + total.toLocaleString('en-IN', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        }
    });
}

// Initialize
addExpenseRow(); // Default row
setupLiveSearch();

function editExpense(r) {
    document.getElementById('form_expense_id').value = r.expense_id;
    document.getElementsByName('voucher_no')[0].value = r.id;
    document.getElementsByName('v_date')[0].value = r.date;
    document.getElementsByName('category')[0].value = r.category;
    document.getElementsByName('pay_mode')[0].value = r.method;
    document.getElementsByName('emp_name')[0].value = r.addedBy;
    document.getElementsByName('paid_by')[0].value = r.vendor;
    document.getElementById('expense_note').value = r.expense_note || '';

    // Load Items
    const tbody = document.querySelector('#expenseItemsTable tbody');
    tbody.innerHTML = '';
    const descs = (r.description || '').split(',');
    const units = (r.unit || '').split(',');
    const qtys  = (r.quantity || '').split(',');
    const prices = (r.price || '').split(',');

    descs.forEach((d, i) => {
        addExpenseRow({
            desc: d,
            unit: units[i] || 'PCS',
            qty: qtys[i] || 1,
            price: prices[i] || 0
        });
    });

    // Load other charges
    const container = document.getElementById('otherChargesContainer');
    container.innerHTML = '';
    const other = JSON.parse(r.other_charges_json || '[]');
    other.forEach(oc => addOtherChargeRow(oc));

    updateAllTotals();
    
    const btn = document.querySelector('button[name="save_expense"]');
    btn.innerHTML = '<i class="fas fa-sync me-2"></i> Update Expense Voucher';
    btn.classList.remove('btn-danger'); btn.classList.add('btn-warning');
    
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetExpenseForm() {
    const nextId = "<?= $new_voucher_id ?>";
    document.getElementById('form_expense_id').value = '';
    document.getElementsByName('voucher_no')[0].value = nextId;
    document.getElementsByName('v_date')[0].value = "<?= date('Y-m-d') ?>";
    document.getElementsByName('category')[0].selectedIndex = 0;
    document.getElementsByName('pay_mode')[0].selectedIndex = 0;
    document.getElementsByName('emp_name')[0].value = '';
    document.getElementsByName('paid_by')[0].selectedIndex = 0;
    document.getElementById('expense_note').value = '';
    
    document.querySelector('#expenseItemsTable tbody').innerHTML = '';
    addExpenseRow();
    
    document.getElementById('otherChargesContainer').innerHTML = '';
    
    const btn = document.querySelector('button[name="save_expense"]');
    btn.innerHTML = '<i class="fas fa-save me-2"></i> Save Expense Voucher';
    btn.classList.remove('btn-warning'); btn.classList.add('btn-danger');
    
    updateAllTotals();
}
</script>
