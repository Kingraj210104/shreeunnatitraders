<?php
// vendors.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'] ?? 'Store Manager';

// ================== HELPER FUNCTIONS ==================
function clean($input) {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

// ================== POST ACTIONS ==================
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {
    if ($_POST['whatAction'] === 'add_vendor') {
        $name    = clean($_POST['vendor_name']);
        $gstin   = clean($_POST['gstin']    ?? '');
        $phone   = clean($_POST['phone']    ?? '');
        $email   = clean($_POST['email']    ?? '');
        $address = clean($_POST['address']  ?? '');

        $stmt = $conn->prepare("INSERT INTO retail_vendors (vendor_name, gstin, phone, email, address, created_for) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssss", $name, $gstin, $phone, $email, $address, $user_name);
        
        if ($stmt->execute()) {
            $_SESSION['vendor_success'] = "Vendor '$name' added successfully!";
        } else {
            $_SESSION['vendor_error'] = "Error adding vendor: " . $stmt->error;
        }
        $stmt->close();
        echo "<script>window.location.href='store_dashboard.php?page=vendors';</script>";
        exit;
    }

    if ($_POST['whatAction'] === 'edit_vendor') {
        $id      = (int)$_POST['vendor_id'];
        $name    = clean($_POST['vendor_name']);
        $gstin   = clean($_POST['gstin']    ?? '');
        $phone   = clean($_POST['phone']    ?? '');
        $email   = clean($_POST['email']    ?? '');
        $address = clean($_POST['address']  ?? '');

        $stmt = $conn->prepare("UPDATE retail_vendors SET vendor_name=?, gstin=?, phone=?, email=?, address=? WHERE id=? AND created_for=?");
        $stmt->bind_param("sssssis", $name, $gstin, $phone, $email, $address, $id, $user_name);
        
        if ($stmt->execute()) {
            $_SESSION['vendor_success'] = "Vendor updated successfully!";
        } else {
            $_SESSION['vendor_error'] = "Error updating vendor: " . $stmt->error;
        }
        $stmt->close();
        echo "<script>window.location.href='store_dashboard.php?page=vendors';</script>";
        exit;
    }

    if ($_POST['whatAction'] === 'delete_vendor') {
        $id = (int)$_POST['vendor_id'];
        
        $stmt = $conn->prepare("DELETE FROM retail_vendors WHERE id=? AND created_for=?");
        $stmt->bind_param("is", $id, $user_name);
        
        if ($stmt->execute()) {
            $_SESSION['vendor_success'] = "Vendor deleted successfully!";
        } else {
            $_SESSION['vendor_error'] = "Error deleting vendor: " . $stmt->error;
        }
        $stmt->close();
        echo "<script>window.location.href='store_dashboard.php?page=vendors';</script>";
        exit;
    }
}

// ================== DATA FETCH ==================
$vendors = [];
$res = $conn->query("SELECT * FROM retail_vendors WHERE created_for = '$user_name' ORDER BY vendor_name ASC");
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $vendors[] = $row;
    }
}
?>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="fw-bold"><i class="fas fa-truck-field text-primary me-2"></i> Vendor Management</h1>
            <p class="text-muted">Manage your suppliers and vendors details</p>
        </div>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addVendorModal">
            <i class="fas fa-plus me-1"></i> Add New Vendor
        </button>
    </div>

    <!-- Notifications -->
    <?php if (isset($_SESSION['vendor_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= $_SESSION['vendor_success'] ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['vendor_success']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['vendor_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= $_SESSION['vendor_error'] ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['vendor_error']); ?>
    <?php endif; ?>

    <!-- Vendors Table -->
    <div class="card card-border shadow-sm">
        <div class="card-body p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="mb-0">Vendor List</h5>
                <div class="input-group" style="width: 300px;">
                    <span class="input-group-text bg-light border-end-0"><i class="fas fa-search"></i></span>
                    <input type="text" id="vendorSearch" class="form-control border-start-0" placeholder="Search vendors...">
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle border" id="vendorTable">
                    <thead class="table-light">
                        <tr>
                            <th>Name</th>
                            <th>GSTIN</th>
                            <th>Phone</th>
                            <th>Email</th>
                            <th>Address</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($vendors)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No vendors found. Add your first vendor to get started!</td></tr>
                        <?php else: ?>
                            <?php foreach ($vendors as $v): ?>
                                <tr>
                                    <td class="fw-bold text-primary"><?= htmlspecialchars($v['vendor_name']) ?></td>
                                    <td><code class="text-secondary"><?= htmlspecialchars($v['gstin'] ?: '—') ?></code></td>
                                    <td><?= htmlspecialchars($v['phone'] ?: '—') ?></td>
                                    <td><?= htmlspecialchars($v['email'] ?: '—') ?></td>
                                    <td><small class="text-muted"><?= htmlspecialchars($v['address'] ?: '—') ?></small></td>
                                    <td class="text-center">
                                        <div class="btn-group">
                                            <button class="btn btn-outline-primary btn-sm" title="Edit Vendor" 
                                                    onclick='editVendor(<?= json_encode($v) ?>)'>
                                                <i class="fas fa-edit"></i>
                                            </button>
                                            <button class="btn btn-outline-danger btn-sm" title="Delete Vendor"
                                                    onclick="deleteVendor(<?= $v['id'] ?>, '<?= addslashes($v['vendor_name']) ?>')">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- ================== MODALS ================== -->

<!-- Add Vendor Modal -->
<div class="modal fade" id="addVendorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="store_dashboard.php?page=vendors" method="POST">
                <input type="hidden" name="whatAction" value="add_vendor">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Vendor</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Vendor Name <span class="text-danger">*</span></label>
                        <input type="text" name="vendor_name" class="form-control" required placeholder="e.g. Havells India Ltd.">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">GSTIN</label>
                        <input type="text" name="gstin" class="form-control" placeholder="15-digit GST Number">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Phone Number</label>
                        <input type="text" name="phone" class="form-control" placeholder="Contact number">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Email Address</label>
                        <input type="email" name="email" class="form-control" placeholder="email@example.com">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Address</label>
                        <textarea name="address" class="form-control" rows="3" placeholder="Full business address"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Vendor</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Vendor Modal -->
<div class="modal fade" id="editVendorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="store_dashboard.php?page=vendors" method="POST">
                <input type="hidden" name="whatAction" value="edit_vendor">
                <input type="hidden" name="vendor_id" id="edit_vendor_id">
                <div class="modal-header bg-light">
                    <h5 class="modal-title">Edit Vendor Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Vendor Name <span class="text-danger">*</span></label>
                        <input type="text" name="vendor_name" id="edit_vendor_name" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">GSTIN</label>
                        <input type="text" name="gstin" id="edit_gstin" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Phone Number</label>
                        <input type="text" name="phone" id="edit_phone" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Email Address</label>
                        <input type="email" name="email" id="edit_email" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Address</label>
                        <textarea name="address" id="edit_address" class="form-control" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Update Vendor</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Delete Vendor Form (Hidden) -->
<form id="deleteVendorForm" action="store_dashboard.php?page=vendors" method="POST">
    <input type="hidden" name="whatAction" value="delete_vendor">
    <input type="hidden" name="vendor_id" id="delete_vendor_id">
</form>

<script>
function editVendor(data) {
    document.getElementById('edit_vendor_id').value = data.id;
    document.getElementById('edit_vendor_name').value = data.vendor_name;
    document.getElementById('edit_gstin').value = data.gstin || '';
    document.getElementById('edit_phone').value = data.phone || '';
    document.getElementById('edit_email').value = data.email || '';
    document.getElementById('edit_address').value = data.address || '';
    
    const modal = new bootstrap.Modal(document.getElementById('editVendorModal'));
    modal.show();
}

function deleteVendor(id, name) {
    if (confirm("Are you sure you want to delete vendor '" + name + "'? This will only remove their profile from the list.")) {
        document.getElementById('delete_vendor_id').value = id;
        document.getElementById('delete_vendorForm').submit();
    }
}

// Live search for vendors
document.getElementById('vendorSearch').addEventListener('input', function() {
    const q = this.value.toLowerCase();
    const rows = document.querySelectorAll('#vendorTable tbody tr');
    rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(q) ? '' : 'none';
    });
});
</script>

<style>
.card-border { border: 1px solid #e1e5ef; border-radius: 12px; }
.badge.bg-green-subtle { background-color: #d1e7dd; color: #0f5132; }
</style>
