<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'add_customer' || $action === 'edit_customer') {
        $customer_name = $_POST['customer_name'];
        $contact_person = $_POST['contact_person'];
        $contact_number = $_POST['contact_number'];
        $address = $_POST['address'];
        $email = $_POST['email'];
        $type = $_POST['type'];

        if ($action === 'add_customer') {
            $stmt = $conn->prepare("INSERT INTO factory_customers (customer_name, contact_person, contact_number, address, email, type, created_for) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sssssss", $customer_name, $contact_person, $contact_number, $address, $email, $type, $user_name);
        } else {
            $id = $_POST['id'];
            $stmt = $conn->prepare("UPDATE factory_customers SET customer_name=?, contact_person=?, contact_number=?, address=?, email=?, type=? WHERE id=? AND created_for=?");
            $stmt->bind_param("ssssssis", $customer_name, $contact_person, $contact_number, $address, $email, $type, $id, $user_name);
        }

        if ($stmt->execute()) {
            $_SESSION['success_msg'] = ($action === 'add_customer' ? "Customer added successfully." : "Customer updated successfully.");
        } else {
            $_SESSION['error_msg'] = "Error: " . $stmt->error;
        }
        $stmt->close();
        header("Location: factory_dashboard.php?page=customers");
        exit;
    }

    if ($action === 'delete_customer') {
        $id = $_POST['id'];
        $stmt = $conn->prepare("DELETE FROM factory_customers WHERE id=? AND created_for=?");
        $stmt->bind_param("is", $id, $user_name);
        if ($stmt->execute()) {
            $_SESSION['success_msg'] = "Customer deleted successfully.";
        } else {
            $_SESSION['error_msg'] = "Error: " . $stmt->error;
        }
        $stmt->close();
        header("Location: factory_dashboard.php?page=customers");
        exit;
    }
}

// Fetch Customers
$customers = [];
$stmt = $conn->prepare("SELECT * FROM factory_customers WHERE created_for = ? ORDER BY created_at DESC");
$stmt->bind_param("s", $user_name);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $customers[] = $row;
}
$stmt->close();

// Stats
$total_customers = count($customers);
$stores_count = 0;
$distributors_count = 0;
foreach ($customers as $c) {
    if ($c['type'] === 'Store') $stores_count++;
    if ($c['type'] === 'Distributor') $distributors_count++;
}
?>

<div class="container-fluid py-4">
    <!-- Header Section -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold mb-1">Customer Management</h2>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="?page=dashboard">Dashboard</a></li>
                    <li class="breadcrumb-item active">Customers</li>
                </ol>
            </nav>
        </div>
        <button class="btn btn-primary d-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#addCustomerModal">
            <i class="fas fa-plus"></i> Add New Customer
        </button>
    </div>

    <!-- Alert Messages -->
    <?php if (isset($_SESSION['success_msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="fas fa-check-circle me-2"></i> <?= $_SESSION['success_msg']; unset($_SESSION['success_msg']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['error_msg'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-exclamation-triangle me-2"></i> <?= $_SESSION['error_msg']; unset($_SESSION['error_msg']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Summary Cards -->
    <div class="row g-4 mb-4">
        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100 overflow-hidden" style="border-radius: 12px; border-left: 5px solid #0d6efd !important;">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center">
                        <div class="flex-shrink-0 bg-primary bg-opacity-10 p-3 rounded-3 text-primary">
                            <i class="fas fa-users-viewfinder fa-2x"></i>
                        </div>
                        <div class="ms-4">
                            <h6 class="text-muted fw-bold mb-1">Total Customers</h6>
                            <h3 class="fw-bold mb-0"><?= $total_customers ?></h3>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100 overflow-hidden" style="border-radius: 12px; border-left: 5px solid #198754 !important;">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center">
                        <div class="flex-shrink-0 bg-success bg-opacity-10 p-3 rounded-3 text-success">
                            <i class="fas fa-store fa-2x"></i>
                        </div>
                        <div class="ms-4">
                            <h6 class="text-muted fw-bold mb-1">Retail Stores</h6>
                            <h3 class="fw-bold mb-0"><?= $stores_count ?></h3>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm h-100 overflow-hidden" style="border-radius: 12px; border-left: 5px solid #fd7e14 !important;">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center">
                        <div class="flex-shrink-0 bg-warning bg-opacity-10 p-3 rounded-3 text-warning">
                            <i class="fas fa-truck-ramp-box fa-2x"></i>
                        </div>
                        <div class="ms-4">
                            <h6 class="text-muted fw-bold mb-1">Distributors</h6>
                            <h3 class="fw-bold mb-0"><?= $distributors_count ?></h3>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Customers Table -->
    <div class="card border-0 shadow-sm mb-4" style="border-radius: 12px;">
        <div class="card-body p-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle custom-datatable" id="customersTable" style="width:100%">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-3 border-0 rounded-start">Name</th>
                            <th class="border-0">Contact Person</th>
                            <th class="border-0">Contact Number</th>
                            <th class="border-0">Type</th>
                            <th class="border-0">Location</th>
                            <th class="text-center border-0 rounded-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($customers as $customer): ?>
                            <tr>
                                <td class="ps-3 fw-bold"><?= htmlspecialchars($customer['customer_name']) ?></td>
                                <td><?= htmlspecialchars($customer['contact_person'] ?? 'N/A') ?></td>
                                <td><?= htmlspecialchars($customer['contact_number'] ?? 'N/A') ?></td>
                                <td>
                                    <?php
                                    $type = $customer['type'];
                                    $badgeClass = 'bg-secondary';
                                    if ($type === 'Store') $badgeClass = 'bg-info text-dark';
                                    if ($type === 'Distributor') $badgeClass = 'bg-warning text-dark';
                                    if ($type === 'Direct') $badgeClass = 'bg-success';
                                    ?>
                                    <span class="badge <?= $badgeClass ?> rounded-pill px-3 py-2"><?= $type ?></span>
                                </td>
                                <td><?= htmlspecialchars($customer['address'] ?? 'N/A') ?></td>
                                <td class="text-center">
                                    <div class="btn-group shadow-sm rounded">
                                        <button class="btn btn-outline-light text-primary btn-sm edit-customer-btn" 
                                            data-id="<?= $customer['id'] ?>"
                                            data-name="<?= htmlspecialchars($customer['customer_name']) ?>"
                                            data-person="<?= htmlspecialchars($customer['contact_person'] ?? '') ?>"
                                            data-number="<?= htmlspecialchars($customer['contact_number'] ?? '') ?>"
                                            data-email="<?= htmlspecialchars($customer['email'] ?? '') ?>"
                                            data-address="<?= htmlspecialchars($customer['address'] ?? '') ?>"
                                            data-type="<?= $customer['type'] ?>"
                                            data-bs-toggle="modal" data-bs-target="#editCustomerModal">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <button class="btn btn-outline-light text-danger btn-sm" onclick="confirmDelete(<?= $customer['id'] ?>)">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Add Customer Modal -->
<div class="modal fade" id="addCustomerModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form method="POST">
            <input type="hidden" name="action" value="add_customer">
            <div class="modal-content border-0 shadow" style="border-radius: 12px;">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold">Add New Customer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Customer / Shop Name</label>
                            <input type="text" name="customer_name" class="form-control" placeholder="e.g., Shree Unnati Store" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Contact Person</label>
                            <input type="text" name="contact_person" class="form-control" placeholder="Full Name">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Contact Number</label>
                            <input type="text" name="contact_number" class="form-control" placeholder="Phone Number">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Email Address</label>
                            <input type="email" name="email" class="form-control" placeholder="email@example.com">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Type</label>
                            <select name="type" class="form-select" required>
                                <option value="Store">Store</option>
                                <option value="Distributor">Distributor</option>
                                <option value="Direct">Direct</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                             <label class="form-label fw-semibold">Location / Address</label>
                             <input type="text" name="address" class="form-control" placeholder="City, State">
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary px-4">Create Customer</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Edit Customer Modal -->
<div class="modal fade" id="editCustomerModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form method="POST">
            <input type="hidden" name="action" value="edit_customer">
            <input type="hidden" name="id" id="edit_id">
            <div class="modal-content border-0 shadow" style="border-radius: 12px;">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold">Edit Customer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Customer / Shop Name</label>
                            <input type="text" name="customer_name" id="edit_name" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Contact Person</label>
                            <input type="text" name="contact_person" id="edit_person" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Contact Number</label>
                            <input type="text" name="contact_number" id="edit_number" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Email Address</label>
                            <input type="email" name="email" id="edit_email" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Type</label>
                            <select name="type" id="edit_type" class="form-select" required>
                                <option value="Store">Store</option>
                                <option value="Distributor">Distributor</option>
                                <option value="Direct">Direct</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                             <label class="form-label fw-semibold">Location / Address</label>
                             <input type="text" name="address" id="edit_address" class="form-control">
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary px-4">Update Details</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Modal (Native) -->
<script>
function confirmDelete(id) {
    if (confirm("Are you sure you want to delete this customer? This action cannot be undone.")) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.innerHTML = `<input type="hidden" name="action" value="delete_customer"><input type="hidden" name="id" value="${id}">`;
        document.body.appendChild(form);
        form.submit();
    }
}

document.addEventListener("DOMContentLoaded", function() {
    // Populate Edit Modal
    const editBtns = document.querySelectorAll('.edit-customer-btn');
    editBtns.forEach(btn => {
        btn.addEventListener('click', function() {
            document.getElementById('edit_id').value = this.dataset.id;
            document.getElementById('edit_name').value = this.dataset.name;
            document.getElementById('edit_person').value = this.dataset.person;
            document.getElementById('edit_number').value = this.dataset.number;
            document.getElementById('edit_email').value = this.dataset.email;
            document.getElementById('edit_address').value = this.dataset.address;
            document.getElementById('edit_type').value = this.dataset.type;
        });
    });

    // Initialize DataTables
    if ($.fn.DataTable) {
        $('#customersTable').DataTable({
            responsive: true,
            order: [[0, 'asc']],
            pageLength: 10,
            language: {
                search: "",
                searchPlaceholder: "Search customers..."
            }
        });
    }
});
</script>

<style>
/* Modern DataTables Styling Integration */
.dataTables_wrapper .dataTables_filter {
    margin-bottom: 1.5rem;
}
.dataTables_wrapper .dataTables_filter input {
    border-radius: 8px;
    padding: 8px 15px;
    border: 1px solid #dee2e6;
    width: 250px;
}
.dataTables_wrapper .dataTables_length select {
    border-radius: 8px;
    padding: 5px 10px;
    border: 1px solid #dee2e6;
}
#customersTable thead th {
    font-size: 0.85rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #495057;
}
.btn-outline-light:hover {
    background-color: #f8f9fa;
}
</style>
