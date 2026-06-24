<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
$user_name = $_SESSION['user_name'];

// --- SMART IDENTITY LOOKUP ---
$factory_identity = $user_name;
$identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$identity_stmt->bind_param("s", $user_name);
$identity_stmt->execute();
$identity_res = $identity_stmt->get_result();
if ($iRow = $identity_res->fetch_assoc()) {
    $factory_identity = $iRow['factory_name'];
}
$identity_stmt->close();
// -----------------------------

// ----- AJAX HANDLER FOR EDIT FETCHING -----
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    ob_start();
    $data = json_decode(file_get_contents("php://input"), true);
    if (($data['whatAction'] ?? '') === 'getMaterial') {
        $id = $data['id'] ?? '';
        $stmt = $conn->prepare("SELECT * FROM factory_raw_material WHERE id = ? AND (created_for = ? OR created_for = ?)");
        $stmt->bind_param("sss", $id, $user_name, $factory_identity);
        $stmt->execute();
        $res = $stmt->get_result();
        $material = $res->fetch_assoc();
        $stmt->close();
        
        ob_end_clean();
        header('Content-Type: application/json');
        if ($material) echo json_encode(['success' => true, 'material' => $material]);
        else echo json_encode(['success' => false, 'message' => 'Material not found']);
        exit;
    }
}

// ----- POST HANDLER FOR UPDATE -----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'editMaterial') {
    $id = $conn->real_escape_string($_POST['id']);
    $material = $conn->real_escape_string($_POST['material']);
    $category = $conn->real_escape_string($_POST['category']);
    $reorder_point = (int)$_POST['reorder_point'];
    $unit = $conn->real_escape_string($_POST['unit']);
    
    $sql = "UPDATE factory_raw_material SET material=?, category=?, reorder_point=?, unit=? WHERE id=? AND (created_for=? OR created_for=?)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ssissss", $material, $category, $reorder_point, $unit, $id, $user_name, $factory_identity);
    $stmt->execute();
    echo "<script>window.location.href='factory_dashboard.php?page=raw_materials';</script>";
    exit;
}

// ----- POST HANDLER FOR NEW ITEM (addItem) -----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['whatAction']) && $_POST['whatAction'] === 'addItem') {
    try {
        $conn->begin_transaction();
        
        $materialName = $_POST['materialName'] ?? '';
        $category = ($_POST['category'] === 'Other') ? ($_POST['customCategory'] ?? 'Other') : ($_POST['category'] ?? '');
        $createdBy = ($_POST['createdBy'] === 'Other') ? ($_POST['customCreatedBy'] ?? 'Other') : ($_POST['createdBy'] ?? $user_name);
        $description = $_POST['description'] ?? '';
        $unit = ($_POST['unit'] === 'Other') ? ($_POST['customUnit'] ?? 'Other') : ($_POST['unit'] ?? 'PCS');
        $quantity = floatval($_POST['materialquantity'] ?? 0);
        $cost = floatval($_POST['cost'] ?? 0);
        $amount = floatval($_POST['amount'] ?? ($quantity * $cost));
        $status = $_POST['Status'] ?? 'In stock';
        $primary_supplier = $_POST['materialprimarysupplier'] ?? 'Unknown';
        $reorder_point = intval($_POST['materialReorder'] ?? 0);
        $mobileNumber = $_POST['number'] ?? '';
        
        // 1. Generate unique RM ID
        $result = $conn->query("SELECT id FROM factory_raw_material ORDER BY CAST(SUBSTRING(id, 4) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
        if ($result && $row = $result->fetch_assoc()) {
            $lastId = $row['id'];
            $num = (int) substr($lastId, 3);
            $newNum = $num + 1;
        } else {
            $newNum = 1;
        }
        $newRMId = 'RM-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);
        
        // 2. Insert into factory_raw_material
        $sql = "INSERT INTO factory_raw_material (id, material, category, quantity, cost, amount, unit, Status, primary_supplier, reorder_point, created_for, number) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("sssdddsssiss", $newRMId, $materialName, $category, $quantity, $cost, $amount, $unit, $status, $primary_supplier, $reorder_point, $factory_identity, $mobileNumber);
        $stmt->execute();
        $stmt->close();
        
        $conn->commit();
        echo "<script>alert('Material added successfully!'); window.location.href='factory_dashboard.php?page=raw_materials';</script>";
        exit;
    } catch (Exception $e) {
        $conn->rollback();
        echo "<script>alert('Error adding material: " . addslashes($e->getMessage()) . "'); window.location.href='factory_dashboard.php?page=raw_materials';</script>";
        exit;
    }
}

// Fetch stats
$stmt = $conn->prepare("SELECT SUM(amount) as val FROM factory_raw_material WHERE (created_for=? OR created_for=?)");
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$total_value = $stmt->get_result()->fetch_assoc()['val'] ?? 0;
$stmt->close();

$stmt = $conn->prepare("SELECT COUNT(*) as c FROM factory_raw_material WHERE quantity <= reorder_point AND (created_for=? OR created_for=?)");
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$low_stock = $stmt->get_result()->fetch_assoc()['c'] ?? 0;
$stmt->close();

$stmt = $conn->prepare("SELECT COUNT(DISTINCT primary_supplier) as c FROM factory_raw_material WHERE (created_for=? OR created_for=?)");
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$active_suppliers = $stmt->get_result()->fetch_assoc()['c'] ?? 0;
$stmt->close();

?>

<div class="container-fluid py-4">

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h1 class="h3"><i class="fas fa-boxes text-success"></i> Raw Materials Master</h1>
            <p class="text-muted">Manage your inventory limits, categories, and properties of raw materials.</p>
        </div>
        <div>
            <a href="factory_dashboard.php?page=purchase_bill" class="btn btn-primary"><i class="fas fa-plus"></i> Receive New Stock (Purchase Bill)</a>
        </div>
    </div>

    <!-- KPI Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card shadow-sm border-0 border-start border-success border-4 h-100">
                <div class="card-body">
                    <h6 class="text-muted">Total Stock Value</h6>
                    <h3 class="mb-0">₹ <?php echo number_format($total_value, 2); ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card shadow-sm border-0 border-start border-danger border-4 h-100">
                <div class="card-body">
                    <h6 class="text-muted">Low Stock Items Alerts</h6>
                    <h3 class="mb-0 text-danger"><?php echo $low_stock; ?> Items</h3>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card shadow-sm border-0 border-start border-info border-4 h-100">
                <div class="card-body">
                    <h6 class="text-muted">Active Master Materials</h6>
                    <h3 class="mb-0"><?php
                        $stmt = $conn->prepare("SELECT COUNT(*) as c FROM factory_raw_material WHERE (created_for=? OR created_for=?)");
                        $stmt->bind_param("ss", $user_name, $factory_identity);
                        $stmt->execute();
                        $cnt = $stmt->get_result()->fetch_assoc()['c'];
                        echo $cnt;
                        $stmt->close();
                    ?> Records</h3>
                </div>
            </div>
        </div>
    </div>

    <!-- Materials Table -->
    <div class="card shadow-sm border-0">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Material ID</th>
                            <th>Material Name</th>
                            <th>Category</th>
                            <th>Available Qty</th>
                            <th>Reorder Point</th>
                            <th>Unit</th>
                            <th>Avg Cost</th>
                            <th>Total Value</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $stmt = $conn->prepare("SELECT * FROM factory_raw_material WHERE (created_for = ? OR created_for = ?) ORDER BY material");
                        $stmt->bind_param("ss", $user_name, $factory_identity);
                        $stmt->execute();
                        $rms = $stmt->get_result();
                        if ($rms && $rms->num_rows > 0) {
                            while ($r = $rms->fetch_assoc()) {
                                $badge = 'bg-success';
                                $statusTxt = 'In Stock';
                                if ($r['quantity'] <= $r['reorder_point']) {
                                    $badge = 'bg-danger';
                                    $statusTxt = 'Low Stock';
                                }
                                if ($r['quantity'] <= 0) {
                                    $badge = 'bg-dark';
                                    $statusTxt = 'Out Of Stock';
                                }
                                
                                echo "<tr>";
                                echo "<td><span class='fw-bold text-secondary'>" . htmlspecialchars($r['id']) . "</span></td>";
                                echo "<td class='fw-bold'>" . htmlspecialchars($r['material']) . "</td>";
                                echo "<td>" . htmlspecialchars($r['category']) . "</td>";
                                echo "<td><span class='fw-bold fs-5'>" . htmlspecialchars($r['quantity']) . "</span></td>";
                                echo "<td>" . htmlspecialchars($r['reorder_point']) . "</td>";
                                echo "<td>" . htmlspecialchars($r['unit']) . "</td>";
                                echo "<td>₹ " . number_format($r['cost'], 2) . "</td>";
                                echo "<td>₹ " . number_format($r['amount'], 2) . "</td>";
                                echo "<td><span class='badge $badge'>$statusTxt</span></td>";
                                echo "<td><button class='btn btn-sm btn-outline-primary' onclick='editMaterial(\"{$r['id']}\")'><i class='fas fa-edit'></i> Edit</button></td>";
                                echo "</tr>";
                            }
                        } else {
                            echo "<tr><td colspan='10' class='text-center py-4'>No raw materials found. Purchase some materials to see stock!</td></tr>";
                        }
                        $stmt->close();
                        ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- =========================
     MODAL: Edit Material
========================== -->
<div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="factory_dashboard.php?page=raw_materials">
                <div class="modal-header bg-light">
                    <h5 class="modal-title">Edit Material Properties</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="action" value="editMaterial">
                    <input type="hidden" name="id" id="edit_id">
                    
                    <div class="mb-3">
                        <label class="form-label text-muted">Material Name</label>
                        <input type="text" name="material" id="edit_material" class="form-control fw-bold" required>
                        <small class="text-danger">Changing this will update it globally.</small>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted">Category / Type</label>
                        <input type="text" name="category" id="edit_category" class="form-control" required>
                    </div>
                    
                    <div class="row">
                        <div class="col-6 mb-3">
                            <label class="form-label text-muted">Unit (e.g. KG, Pcs, Ltr)</label>
                            <input type="text" name="unit" id="edit_unit" class="form-control" required>
                        </div>
                        <div class="col-6 mb-3">
                            <label class="form-label text-muted">Reorder Alert Point</label>
                            <input type="number" name="reorder_point" id="edit_reorder" class="form-control text-danger fw-bold" required>
                        </div>
                    </div>
                    
                    <div class="alert alert-info py-2 px-3 mt-2 mb-0">
                        <i class="fas fa-info-circle"></i> To update stock quantities and cost, generate a <strong>New Purchase Bill</strong> in the Procurement module.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>


<script>
function editMaterial(id) {
    fetch('factory_dashboard.php?page=raw_materials', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ whatAction: 'getMaterial', id: id })
    })
    .then(r => r.json())
    .then(data => {
        if(data.success) {
            document.getElementById('edit_id').value = data.material.id;
            document.getElementById('edit_material').value = data.material.material;
            document.getElementById('edit_category').value = data.material.category;
            document.getElementById('edit_unit').value = data.material.unit;
            document.getElementById('edit_reorder').value = data.material.reorder_point;
            
            new bootstrap.Modal(document.getElementById('editModal')).show();
        } else {
            alert('Material details could not be loaded.');
        }
    })
    .catch(err => console.error(err));
}
</script>


