<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['whatAction'])) {
    if ($_POST['whatAction'] === 'saveVendor') {
        $v_name = $conn->real_escape_string($_POST['vendor_name']);
        $v_gst = $conn->real_escape_string($_POST['vendor_gstin'] ?? '');
        $v_contact = $conn->real_escape_string($_POST['vendor_contact'] ?? '');
        $v_phone = $conn->real_escape_string($_POST['vendor_phone'] ?? '');
        $v_email = $conn->real_escape_string($_POST['vendor_email'] ?? '');
        $v_address = $conn->real_escape_string($_POST['vendor_address'] ?? '');

        // Generate a new vendor ID
        $stmtId = $conn->prepare("SELECT vendor_id FROM factory_vendors WHERE created_for = ? ORDER BY CAST(SUBSTRING(vendor_id, 4) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
        $stmtId->bind_param("s", $user_name);
        $stmtId->execute();
        $resultId = $stmtId->get_result();

        if ($resultId && $row = $resultId->fetch_assoc()) {
            $lastId = $row['vendor_id'];
            $num = (int) substr($lastId, 3);
            $newNum = $num + 1;
        } else {
            $newNum = 1;
        }
        $stmtId->close();

        $newVendorId = 'VN-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

        $stmt = $conn->prepare("INSERT INTO factory_vendors (vendor_id, vendor_name, contact_person, phone, email, address, gstin, created_for) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssssss", $newVendorId, $v_name, $v_contact, $v_phone, $v_email, $v_address, $v_gst, $user_name);
        $stmt->execute();
        $stmt->close();
        
        header("Location: factory_dashboard.php?page=vendors");
        exit;
    } else if ($_POST['whatAction'] === 'editVendor') {
        $v_id = $_POST['id'];
        $v_name = $conn->real_escape_string($_POST['vendor_name']);
        $v_gst = $conn->real_escape_string($_POST['vendor_gstin'] ?? '');
        $v_contact = $conn->real_escape_string($_POST['vendor_contact'] ?? '');
        $v_phone = $conn->real_escape_string($_POST['vendor_phone'] ?? '');
        $v_email = $conn->real_escape_string($_POST['vendor_email'] ?? '');
        $v_address = $conn->real_escape_string($_POST['vendor_address'] ?? '');

        $stmt = $conn->prepare("UPDATE factory_vendors SET vendor_name = ?, contact_person = ?, phone = ?, email = ?, address = ?, gstin = ? WHERE vendor_id = ? AND created_for = ?");
        $stmt->bind_param("ssssssss", $v_name, $v_contact, $v_phone, $v_email, $v_address, $v_gst, $v_id, $user_name);
        $stmt->execute();
        $stmt->close();
        header("Location: factory_dashboard.php?page=vendors");
        exit;
    }
}
?>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">

<div class="container-fluid mt-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="h4 mb-0 text-dark"><i class="fas fa-users text-primary"></i> Vendors & Suppliers Master</h2>
        <button class="btn btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#vendorModal">
            <i class="fas fa-user-plus"></i> Add New Vendor
        </button>
    </div>

    <!-- Vendors Tab -->
    <div class="card shadow-sm border-0">
        <div class="card-body">
            <h5 class="card-title mb-3">Our Registered Vendors</h5>
            <div class="table-responsive">
                <table class="table table-hover align-middle" id="vendorsTable">
                    <thead>
                        <tr>
                            <th>Vendor ID</th>
                            <th>Vendor Name</th>
                            <th>GSTIN</th>
                            <th>Contact</th>
                            <th>Address</th>
                            <th>Total Paid</th>
                            <th>Pending Dues</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $stmt = $conn->prepare("
                            SELECT v.*, 
                                   COALESCE((SELECT SUM(paid_amount) FROM factory_purchase_records r WHERE r.customer_name COLLATE utf8mb4_general_ci = v.vendor_name COLLATE utf8mb4_general_ci AND r.created_for = ?), 0) AS total_paid,
                                   COALESCE((SELECT SUM(balance_amount) FROM factory_purchase_records r WHERE r.customer_name COLLATE utf8mb4_general_ci = v.vendor_name COLLATE utf8mb4_general_ci AND r.created_for = ?), 0) AS pending_balance
                            FROM factory_vendors v 
                            WHERE v.created_for = ? 
                            ORDER BY v.created_at DESC
                        ");
                        $stmt->bind_param("sss", $user_name, $user_name, $user_name);
                        $stmt->execute();
                        $vnd = $stmt->get_result();
                        $modalsHtml = "";
                        if ($vnd && $vnd->num_rows > 0) {
                            while ($v = $vnd->fetch_assoc()) {
                                $vId = $v['vendor_id'];
                                $total_paid = (float)$v['total_paid'];
                                $pending_balance = (float)$v['pending_balance'];
                                $due_color = $pending_balance > 0 ? 'text-danger fw-bold' : 'text-success';

                                echo "<tr>";
                                echo "<td>" . $vId . "</td>";
                                echo "<td><span class='fw-bold text-primary'>" . htmlspecialchars($v['vendor_name']) . "</span></td>";
                                echo "<td>" . htmlspecialchars($v['gstin'] ?: 'N/A') . "</td>";
                                echo "<td>" . htmlspecialchars($v['contact_person'] ?: 'N/A') . " (" . htmlspecialchars($v['phone'] ?: 'N/A') . ")</td>";
                                echo "<td>" . htmlspecialchars($v['address'] ?: 'N/A') . "</td>";
                                echo "<td>₹ " . number_format($total_paid, 2) . "</td>";
                                echo "<td class='{$due_color}'>₹ " . number_format($pending_balance, 2) . "</td>";
                                $pay_dues_btn = "";
                                if ($pending_balance > 0.01) {
                                    $pay_dues_btn = "
                                        <button class='btn btn-sm btn-success text-white' onclick=\"openPayVendorModal('" . addslashes($v['vendor_name']) . "', {$pending_balance})\">
                                            <i class='fas fa-money-bill-wave'></i> Pay Dues
                                        </button>
                                    ";
                                }

                                echo "<td>
                                        <div class='btn-group'>
                                            <button class='btn btn-sm btn-outline-primary' data-bs-toggle='modal' data-bs-target='#editVendorModal" . $vId . "'>
                                                <i class='fas fa-edit'></i> Edit
                                            </button>
                                            <button class='btn btn-sm btn-outline-success' onclick=\"viewVendorBills('" . addslashes($v['vendor_name']) . "')\">
                                                <i class='fas fa-file-invoice-dollar'></i> View Bills
                                            </button>
                                            {$pay_dues_btn}
                                        </div>
                                      </td>";
                                echo "</tr>";
                                
                                $modalsHtml .= '
                                <div class="modal fade" id="editVendorModal' . $vId . '" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog">
                                        <div class="modal-content text-start">
                                            <form method="POST" action="factory_dashboard.php?page=vendors">
                                                <div class="modal-header">
                                                    <h5 class="modal-title">Edit Vendor: ' . htmlspecialchars($v['vendor_name']) . '</h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body">
                                                    <input type="hidden" name="id" value="' . $vId . '">
                                                    <div class="mb-3">
                                                        <label class="form-label">Vendor Name *</label>
                                                        <input type="text" name="vendor_name" class="form-control" value="' . htmlspecialchars($v['vendor_name']) . '" required>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label">GSTIN</label>
                                                        <input type="text" name="vendor_gstin" class="form-control text-uppercase" value="' . htmlspecialchars($v['gstin']) . '" maxlength="15">
                                                    </div>
                                                    <div class="row">
                                                        <div class="col-md-6 mb-3">
                                                            <label class="form-label">Contact Person</label>
                                                            <input type="text" name="vendor_contact" class="form-control" value="' . htmlspecialchars($v['contact_person']) . '">
                                                        </div>
                                                        <div class="col-md-6 mb-3">
                                                            <label class="form-label">Phone</label>
                                                            <input type="text" name="vendor_phone" class="form-control" value="' . htmlspecialchars($v['phone']) . '">
                                                        </div>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label">Email</label>
                                                        <input type="email" name="vendor_email" class="form-control" value="' . htmlspecialchars($v['email']) . '">
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label">Address</label>
                                                        <textarea name="vendor_address" class="form-control" rows="2">' . htmlspecialchars($v['address']) . '</textarea>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                                    <button type="submit" name="whatAction" value="editVendor" class="btn btn-primary">Save Changes</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>';
                            }
                        }
                        $stmt->close();
                        ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php echo $modalsHtml; ?>

<!-- =========================
     MODAL: Add Vendor
========================== -->
<div class="modal fade" id="vendorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content text-start">
            <form method="POST" action="factory_dashboard.php?page=vendors">
                <div class="modal-header">
                    <h5 class="modal-title">Create New Vendor</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Vendor Name *</label>
                        <input type="text" name="vendor_name" class="form-control" required placeholder="Company or Individual Name">
                    </div>
                    <div class="mb-3">
                        <label class="h6 mb-2">Registration</label>
                        <input type="text" name="vendor_gstin" class="form-control text-uppercase" maxlength="15" placeholder="GSTIN (Optional)">
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Contact Person</label>
                            <input type="text" name="vendor_contact" class="form-control" placeholder="Contact Name">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Phone</label>
                            <input type="text" name="vendor_phone" class="form-control" placeholder="Phone Number">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Email</label>
                        <input type="email" name="vendor_email" class="form-control" placeholder="Email Address">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Address</label>
                        <textarea name="vendor_address" class="form-control" rows="2" placeholder="Full Address"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" name="whatAction" value="saveVendor" class="btn btn-primary">Save Vendor</button>
                </div>
            </form>
        </div>
    </div>
</div>
</div>

<!-- Vendor Bills Modal -->
<div class="modal fade" id="billsModal" tabindex="-1" aria-hidden="true">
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

$(document).ready(function() {
    if ($.fn.DataTable.isDataTable('#vendorsTable')) {
        $('#vendorsTable').DataTable().destroy();
    }
    $('#vendorsTable').DataTable({
        "pageLength": 10,
        "responsive": true,
        "order": [[0, "desc"]]
    });
});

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
    // We can either open view-purchase.php and trigger download or create a hidden iframe
    const win = window.open('view-purchase.php?id=' + invoiceId, '_blank');
    win.onload = function() {
        if(win.downloadPDF) {
            win.downloadPDF();
            // Optional: win.close(); 
        }
    };
}
</script>
