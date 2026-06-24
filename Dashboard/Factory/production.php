<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!isset($_SESSION['user_name'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(401);
        echo "Error: Unauthorized access (Session expired)";
    } else {
        header("Location: ../../login.php");
    }
    exit;
}

include '../../_conn.php';
$user_name = $_SESSION['user_name'];
$hasDeletePermission = isset($hasDeletePermission) ? $hasDeletePermission : false;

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

// --- HELPER FUNCTIONS FOR PRODUCTION LOGIC ---
function handleMaterialDeduction($conn, $id, $user_name, $factory_identity) {
    // 1. Fetch Production details
    $stmt = $conn->prepare("SELECT product, quantity, units_per_pack, materials_log FROM factory_production WHERE id = ?");
    $stmt->bind_param("s", $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $prodRun = ($res) ? $res->fetch_assoc() : null;
    $stmt->close();
    
    if (!$prodRun) return "not_found";

    // 2. Fetch Product Recipe (Raw Materials) - Using TRIM to ensure better matching
    $stmt = $conn->prepare("SELECT raw_materials FROM factory_product WHERE TRIM(productName) = TRIM(?) AND (created_for = ? OR created_for = ?)");
    $stmt->bind_param("sss", $prodRun['product'], $user_name, $factory_identity);
    $stmt->execute();
    $res = $stmt->get_result();
    $recipeData = ($res) ? $res->fetch_assoc() : null;
    $stmt->close();

    if ($recipeData && !empty($recipeData['raw_materials'])) {
        $recipe = json_decode($recipeData['raw_materials'], true);
        if (!$recipe) return "invalid_recipe";

        $materials_log = json_decode($prodRun['materials_log'] ?: '[]', true);
        $isFullyFulfilled = true;
        $totalUnitsToProduce = intval($prodRun['quantity']) * max(1, intval($prodRun['units_per_pack']));

        $conn->begin_transaction();
        try {
            foreach ($recipe as $rm) {
                $rmId = $rm['rmId'] ?? $rm['id'];
                $name = $rm['material'] ?? $rm['name'];
                $unitReq = floatval($rm['quantity'] ?? 0);
                $totalRequired = $unitReq * $totalUnitsToProduce;
                
                $deductedSoFar = 0;
                $logIndex = -1;
                foreach ($materials_log as $idx => $log) {
                    if ($log['rmId'] == $rmId) {
                        $deductedSoFar = floatval($log['deducted']);
                        $logIndex = $idx;
                        break;
                    }
                }
                
                $remainingToDeduct = $totalRequired - $deductedSoFar;
                if ($remainingToDeduct > 0) {
                    $stmt = $conn->prepare("SELECT quantity FROM factory_raw_material WHERE id = ?");
                    $stmt->bind_param("s", $rmId);
                    $stmt->execute();
                    $sRes = $stmt->get_result();
                    $sRow = ($sRes) ? $sRes->fetch_assoc() : null;
                    $stock = ($sRow) ? floatval($sRow['quantity'] ?? 0) : 0;
                    $stmt->close();
                    
                    $take = min($stock, $remainingToDeduct);
                    if ($take > 0) {
                        $stmt = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity - ? WHERE id = ?");
                        $stmt->bind_param("ds", $take, $rmId);
                        $stmt->execute();
                        $stmt->close();
                        $deductedSoFar += $take;
                    }
                }
                if ($deductedSoFar < $totalRequired) $isFullyFulfilled = false;
                
                $logEntry = ['rmId' => $rmId, 'name' => $name, 'required' => $totalRequired, 'deducted' => $deductedSoFar];
                if ($logIndex > -1) $materials_log[$logIndex] = $logEntry;
                else $materials_log[] = $logEntry;
            }
            
            $finalStatus = $isFullyFulfilled ? 'Processing' : 'Waiting for Materials';
            $logJson = json_encode($materials_log);
            $stmt = $conn->prepare("UPDATE factory_production SET status = ?, materials_log = ? WHERE id = ?");
            $stmt->bind_param("sss", $finalStatus, $logJson, $id);
            $stmt->execute();
            $stmt->close();
            $conn->commit();
            return $isFullyFulfilled ? true : 'waiting';
        } catch (mysqli_sql_exception $e) {
            if ($conn->connect_errno === 0) $conn->rollback();
            $err = "Production Start DB Error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine();
            error_log($err);
            file_put_contents('D:/public_html/_prod_error.log', $err . "\n", FILE_APPEND);
            return "db_error";
        } catch (Exception $e) {
            if ($conn->connect_errno === 0) $conn->rollback();
            $err = "Production Start General Error: " . $e->getMessage();
            error_log($err);
            file_put_contents('D:/public_html/_prod_error.log', $err . "\n", FILE_APPEND);
            return "db_error";
        }
    }
    return "no_recipe";
}

function handleProductionCompletion($conn, $id, $user_name, $factory_identity) {
    $stmt = $conn->prepare("SELECT product, quantity, unit, pack_unit, units_per_pack, status FROM factory_production WHERE id = ?");
    $stmt->bind_param("s", $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $prodRun = ($res) ? $res->fetch_assoc() : null;
    $stmt->close();
    
    if ($prodRun && $prodRun['status'] !== 'Completed') {
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("UPDATE factory_production SET status = 'Completed' WHERE id = ?");
            $stmt->bind_param("s", $id);
            $stmt->execute();
            $stmt->close();
            
            $stmt = $conn->prepare("SELECT category, product_total_cost FROM factory_product WHERE TRIM(productName) = TRIM(?)");
            $stmt->bind_param("s", $prodRun['product']);
            $stmt->execute();
            $pRes = $stmt->get_result();
            $pMeta = ($pRes) ? $pRes->fetch_assoc() : null;
            $stmt->close();
            
            // Define missing variables for stock transfer
            $cat = $pMeta['category'] ?? 'Finished Goods';
            $unitCost = floatval($pMeta['product_total_cost'] ?? 0);
            $val = $unitCost * floatval($prodRun['quantity']);
            $today = date('Y-m-d');
            
            // Check for existing stock to consolidate
            $checkStmt = $conn->prepare("SELECT stock_id, quantity, value, created_for FROM factory_stock WHERE LOWER(TRIM(item_name)) = LOWER(TRIM(?)) AND (created_for = ? OR created_for = ?) AND LOWER(TRIM(pack_unit)) = LOWER(TRIM(?)) AND units_per_pack = ? AND LOWER(status) = 'in stock' LIMIT 1");
            $checkStmt->bind_param("ssssi", $prodRun['product'], $user_name, $factory_identity, $prodRun['pack_unit'], $prodRun['units_per_pack']);
            $checkStmt->execute();
            $matchRow = $checkStmt->get_result()->fetch_assoc();
            $checkStmt->close();

            // DIAGNOSTIC LOGGING (To be checked in _prod_error.log if it still fails)
            if (!$matchRow) {
                $diag = "Consolidation Failed for ID {$id}: Name='{$prodRun['product']}', User='{$user_name}', Factory='{$factory_identity}', Unit='{$prodRun['pack_unit']}', Size={$prodRun['units_per_pack']}";
                file_put_contents('D:/public_html/_prod_error.log', date('[Y-m-d H:i:s] ') . $diag . "\n", FILE_APPEND);
            }


            if ($matchRow) {
                // CONSOLIDATION: Update existing record
                $targetStockId = $matchRow['stock_id'];
                $newTotalQty = (float) $matchRow['quantity'] + $prodRun['quantity'];
                $newTotalValue = (float) $matchRow['value'] + $val;

                $updateSql = "UPDATE factory_stock SET quantity = ?, value = ?, record_date = CURDATE() WHERE stock_id = ?";
                $stmt = $conn->prepare($updateSql);
                $stmt->bind_param("ddi", $newTotalQty, $newTotalValue, $targetStockId);
            } else {
                // NEW RECORD: Standard Insert
                $result = $conn->query("SELECT stock_id FROM factory_stock ORDER BY stock_id DESC LIMIT 1 FOR UPDATE");
                $newStockId = ($result && $row = $result->fetch_assoc()) ? intval($row['stock_id']) + 1 : 1;

                $stmt = $conn->prepare("INSERT INTO factory_stock (stock_id, item_name, category, quantity, value, status, record_date, created_for, created_by, pack_unit, units_per_pack) 
                                      VALUES (?, ?, ?, ?, ?, 'In Stock', ?, ?, ?, ?, ?)");
                $stmt->bind_param("issddssssi", $newStockId, $prodRun['product'], $cat, $prodRun['quantity'], $val, $today, $factory_identity, $user_name, $prodRun['pack_unit'], $prodRun['units_per_pack']);
            }
            $stmt->execute();
            $stmt->close();
            
            $conn->commit();
            return true;
        } catch (mysqli_sql_exception $e) {
            if ($conn->connect_errno === 0) $conn->rollback();
            $err = "Production Completion DB Error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine();
            error_log($err);
            file_put_contents('D:/public_html/_prod_error.log', $err . "\n", FILE_APPEND);
            return "db_error";
        } catch (Exception $e) {
            if ($conn->connect_errno === 0) $conn->rollback();
            $err = "Production Completion General Error: " . $e->getMessage();
            error_log($err);
            file_put_contents('D:/public_html/_prod_error.log', $err . "\n", FILE_APPEND);
            return "db_error";
        }
    }
    return "already_completed_or_not_found";
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {


    if ($_POST['whatAction'] === 'addProduction') {

        $product = $_POST['productInput'];
        $quantity = $_POST['quantityInput'];
        $unit = $_POST['unit'];
        $start_date = $_POST['startDateInput'];
        $end_date = $_POST['endDateInput'];
        $Status = $_POST['statusInput'];


        // Generate Expense ID
        $result = $conn->query("SELECT id FROM factory_production ORDER BY CAST(SUBSTRING(id, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");

        if ($result && $row = $result->fetch_assoc()) {
            $lastId = $row['id']; // e.g. TRX-005
            $num = (int) substr($lastId, 4);   // get "005" → 5
            $newNum = $num + 1;
        } else {
            $newNum = 1;
        }

        $newProductionId = 'PRD-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);
        
        $pack_unit = $_POST['unit'] ?? 'PCS';
        $units_per_pack = intval($_POST['units_per_pack'] ?? 1);

        $stmt = $conn->prepare("INSERT INTO factory_production 
                (id, product, quantity, unit, pack_unit, units_per_pack, start_date, end_date, status, created_for) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $stmt->bind_param("ssississss", $newProductionId, $product, $quantity, $pack_unit, $pack_unit, $units_per_pack, $start_date, $end_date, $Status, $factory_identity);
        $stmt->execute();
        $stmt->close();
        $conn->commit();

        // 🟢 Automated Status Trigger on Add
        if ($Status === 'Processing') {
            handleMaterialDeduction($conn, $newProductionId, $user_name, $factory_identity);
        } elseif ($Status === 'Completed') {
            // Deduct materials first if not already done, then complete
            handleMaterialDeduction($conn, $newProductionId, $user_name, $factory_identity);
            handleProductionCompletion($conn, $newProductionId, $user_name, $factory_identity);
        }

        @header("Location: factory_dashboard.php?page=production&success=added");
        exit;

    } else if ($_POST['whatAction'] === 'startProduction') {
        $id = $_POST['tracking_id'];
        $result = handleMaterialDeduction($conn, $id, $user_name, $factory_identity);
        if ($result === true) {
            @header("Location: factory_dashboard.php?page=production&success=started");
        } else if ($result === 'waiting') {
            @header("Location: factory_dashboard.php?page=production&warning=waiting");
        } else {
            // Look up the product_id from factory_product for direct edit link
            $prodLookup = $conn->prepare("SELECT fp.id as product_id FROM factory_production fprod JOIN factory_product fp ON TRIM(fprod.product) = TRIM(fp.productName) AND (fp.created_for = ? OR fp.created_for = ?) WHERE fprod.id = ? LIMIT 1");
            $prodLookup->bind_param("sss", $user_name, $factory_identity, $id);
            $prodLookup->execute();
            $prodIdRow = $prodLookup->get_result()->fetch_assoc();
            $prodLookup->close();
            $productIdParam = $prodIdRow ? '&product_id=' . urlencode($prodIdRow['product_id']) : '';
            @header("Location: factory_dashboard.php?page=production&error=" . $result . "&tracking_id=" . urlencode($id) . $productIdParam);
        }
        exit;

    } else if ($_POST['whatAction'] === 'completeProduction') {
        $id = $_POST['tracking_id'];
        $result = handleProductionCompletion($conn, $id, $user_name, $factory_identity);
        if ($result === true) {
            @header("Location: factory_dashboard.php?page=production&success=completed");
        } else {
            @header("Location: factory_dashboard.php?page=production&error=" . $result);
        }
        exit;
    } else if ($_POST['whatAction'] === 'editProduction') {
        $id = $_POST['tracking_id'];
        $quantity = $_POST['quantityInput'];
        $num_units_per_pack = intval($_POST['units_per_pack'] ?? 1);
        $end_date = $_POST['endDateInput'];
        $new_status = $_POST['status'];

        $stmt = $conn->prepare("UPDATE factory_production SET quantity = ?, units_per_pack = ?, end_date = ? WHERE id = ? AND (created_for = ? OR created_for = ?)");
        $stmt->bind_param("iissss", $quantity, $num_units_per_pack, $end_date, $id, $user_name, $factory_identity);
        $stmt->execute();
        $stmt->close();

        // Intelligent Status Handling
        if ($new_status === 'Processing') {
            handleMaterialDeduction($conn, $id, $user_name, $factory_identity);
        } elseif ($new_status === 'Completed') {
            handleProductionCompletion($conn, $id, $user_name, $factory_identity);
        } else {
            $stmt = $conn->prepare("UPDATE factory_production SET status = ? WHERE id = ?");
            $stmt->bind_param("ss", $new_status, $id);
            $stmt->execute();
            $stmt->close();
        }

        @header("Location: factory_dashboard.php?page=production&success=updated");
        exit;

    }
}

?>

<h1>Production Management</h1>
<p>Monitor and manage factory production lines</p>

<?php
// Check if user has Delete permission
$hasDeletePermission = false;
$permissionSql = "SELECT Permission FROM user_management WHERE User_Name = ?";
$stmt = $conn->prepare($permissionSql);
$stmt->bind_param("s", $user_name);
$stmt->execute();
$permissionResult = $stmt->get_result();
if ($permissionResult->num_rows > 0) {
    $permissionRow = $permissionResult->fetch_assoc();
    $permissions = json_decode($permissionRow['Permission'], true);
    $hasDeletePermission = in_array('Delete', $permissions);
}
$stmt->close();
?>


    <div class="card shadow-sm p-4 mt-4">
        <!-- Feedback Alerts -->
        <?php if (isset($_GET['success'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bi bi-check-circle-fill me-2"></i>
                <?php 
                    if ($_GET['success'] == 'started') echo "Production started! Raw materials have been deducted.";
                    elseif ($_GET['success'] == 'completed') echo "Production finalized! Units added to stock.";
                    elseif ($_GET['success'] == 'added') echo "New production run scheduled successfully.";
                    elseif ($_GET['success'] == 'updated') echo "Production details updated.";
                    else echo "Action completed successfully.";
                ?>
                <button type="button" class="btn-close" data-bs-alert="alert" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['warning'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <?php 
                    if ($_GET['warning'] == 'waiting') echo "Materials partially refilled, but raw materials are still insufficient to start production.";
                    else echo htmlspecialchars($_GET['warning']);
                ?>
                <button type="button" class="btn-close" data-bs-alert="alert" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <strong>Action Failed: </strong>
                <?php 
                    if ($_GET['error'] == 'no_recipe') echo "This product has no recipe defined in 'Add Product'. Please define raw materials first.";
                    elseif ($_GET['error'] == 'db_error') echo "Database transaction failed. Please check error logs.";
                    elseif ($_GET['error'] == 'not_found') echo "Production record not found.";
                    elseif ($_GET['error'] == 'invalid_recipe') {
                        $pid = isset($_GET['product_id']) ? htmlspecialchars($_GET['product_id']) : '';
                        echo "Please configure raw materials in the product to start the production. ";
                        if ($pid) {
                            echo "<a href='factory_dashboard.php?page=inventory&action=edit&product_id=" . urlencode($pid) . "' class='btn btn-primary btn-sm ms-2'><i class='bi bi-gear-fill me-1'></i>Configure Raw Materials</a>";
                        } else {
                            echo "<a href='factory_dashboard.php?page=inventory' class='btn btn-primary btn-sm ms-2'><i class='bi bi-gear-fill me-1'></i>Go to Inventory</a>";
                        }
                    }
                    else echo "Something went wrong. Please try again.";
                ?>
                <button type="button" class="btn-close" data-bs-alert="alert" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h2 class="fw-bold">Production Schedule</h2>
                <p class="text-muted">Upcoming and in-progress production runs</p>
            </div>
            <div>
                <!-- Schedule Button -->
                <button class="btn btn-outline-secondary me-2" data-bs-toggle="modal" data-bs-target="#scheduleModal">
                    <i class="bi bi-calendar-event"></i> Schedule
                </button>
            </div>
        </div>

    <div class="table-responsive">
        <table id="productionTable" class="table align-middle table-hover table-bordered">
            <thead class="table-light">
                <tr class="text-muted">
                    <th>ID</th>
                    <th>Product</th>
                    <th>Quantity</th>
                    <th>Requirements</th>
                    <th>Start Date</th>
                    <th>End Date</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php

                // Fetch transactions from the database
                $stmt = $conn->prepare("SELECT * FROM factory_production WHERE created_for = ? OR created_for = ? ORDER BY id DESC");
                $stmt->bind_param("ss", $user_name, $factory_identity);
                $stmt->execute();
                $result = $stmt->get_result();
                $modalsHtml = '';

                if ($result->num_rows > 0) {
                    while ($row = $result->fetch_assoc()) {
                        $status = htmlspecialchars($row['status']);
                        $id = htmlspecialchars($row['id']);

                        echo "<tr>";
                        echo "<td>" . $id . "</td>";
                        echo "<td>" . htmlspecialchars($row['product']) . "</td>";
                        
                        $pack_unit = htmlspecialchars($row['pack_unit'] ?: 'PCS');
                        $ups = intval($row['units_per_pack'] ?: 1);
                        echo "<td>" . htmlspecialchars($row['quantity']) . " " . $pack_unit . " <br><small class='text-muted'>(" . ($row['quantity'] * $ups) . " Units)</small></td>";
                        
                        // Requirements Breakdown Link
                        $reqModalId = "reqModal" . preg_replace('/[^a-zA-Z0-9]/', '', $id);
                        $logs = json_decode($row['materials_log'] ?: '[]', true);
                        if (!empty($logs)) {
                            echo "<td><a href='#' data-bs-toggle='modal' data-bs-target='#$reqModalId' class='text-decoration-none'>
                                <i class='bi bi-info-circle'></i> View
                            </a></td>";
                        } else {
                            echo "<td><span class='text-muted'>No Data</span></td>";
                        }

                        echo "<td>" . date('d-M-Y', strtotime($row['start_date'])) . "</td>";
                        echo "<td>" . date('d-M-Y', strtotime($row['end_date'])) . "</td>";
                        
                        // Enhanced Status Pill
                        $badgeClass = 'bg-secondary';
                        if ($status === 'Pending') $badgeClass = 'bg-warning text-dark';
                        elseif ($status === 'Processing') $badgeClass = 'bg-info text-dark';
                        elseif ($status === 'Waiting for Materials') $badgeClass = 'bg-danger';
                        elseif ($status === 'Completed') $badgeClass = 'bg-success';
                        elseif ($status === 'Configure Raw Material') $badgeClass = 'bg-dark text-white';
                        
                        echo "<td><span class='badge $badgeClass'>$status</span>";
                        if ($status === 'Waiting for Materials') {
                            $logs = json_decode($row['materials_log'] ?: '[]', true);
                            $totalR = count($logs);
                            $doneR = 0;
                            foreach($logs as $l) if ($l['deducted'] >= $l['required']) $doneR++;
                            echo "<br><small class='text-muted'>$doneR/$totalR Ready</small>";
                        }
                        echo "</td>";
                        echo '<td> <div class="d-flex flex-wrap gap-1">';
                        
                        // Strategic Actions
                        if ($status === 'Pending' || $status === 'Waiting for Materials' || $status === 'Configure Raw Material') {
                            echo '<form method="POST" action="production.php" style="display:inline;">
                                    <input type="hidden" name="tracking_id" value="' . $id . '">
                                    <button type="submit" name="whatAction" value="startProduction" class="btn btn-success btn-sm">
                                        <i class="bi bi-play-fill"></i> ' . ($status === 'Configure Raw Material' ? 'Start' : ($status === 'Pending' ? 'Start' : 'Refill')) . '
                                    </button>
                                  </form>';
                        }

                        if ($status === 'Processing') {
                            echo '<form method="POST" action="production.php" style="display:inline;">
                                    <input type="hidden" name="tracking_id" value="' . $id . '">
                                    <button type="submit" name="whatAction" value="completeProduction" class="btn btn-primary btn-sm">
                                        <i class="bi bi-check-all"></i> Complete
                                    </button>
                                  </form>';
                        }

                        // Edit Modal Button
                        if ($status !== 'Completed') {
                            echo '<button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#statusModal' . $id . '">
                                <i class="fa-regular fa-pen-to-square"></i>
                            </button>';
                        }

                        // Delete Button (only if hasDeletePermission)
                        if ($hasDeletePermission) {
                            echo '<form method="post" action="" onsubmit="return confirm(&quot;Are you sure you want to delete this production item?&quot;);">
                                    <input type="hidden" name="production_id" value="' . $id . '">
                                    <button type="submit" name="deleteProduction" class="btn btn-danger btn-sm">
                                        <i class="fa-solid fa-trash"></i> Delete
                                    </button>
                                  </form>';
                        }
                        
                        echo '</div> </td>';
                        echo '</tr>';

                        // Accumulate Modals for updating status
                            $modalsHtml .= '
                            <div class="modal fade" id="statusModal' . $id . '" tabindex="-1" aria-labelledby="statusModalLabel' . $id . '" aria-hidden="true">
                                <div class="modal-dialog">
                                    <form method="POST" action="production.php">
                                        <div class="modal-content">
                                            <div class="modal-header">
                                                <h5 class="modal-title" id="statusModalLabel' . $id . '">Edit Production Schedule</h5>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>
                                            <div class="modal-body">
                                                <input type="hidden" name="tracking_id" value="' . $id . '">
                                                <div class="mb-3">
                                                    <label class="form-label">Product Name</label>
                                                    <input type="text" class="form-control" value="' . htmlspecialchars($row['product']) . '" readonly>
                                                </div>
                                                <div class="mb-3">
                                                    <label class="form-label">Quantity (Packs)</label>
                                                    <input type="number" class="form-control" name="quantityInput" value="' . htmlspecialchars($row['quantity']) . '" required>
                                                </div>
                                                <div class="mb-3">
                                                    <label class="form-label">Units per Pack (Conversion)</label>
                                                    <input type="number" class="form-control" name="units_per_pack" value="' . htmlspecialchars($row['units_per_pack'] ?: 1) . '" required>
                                                    <small class="text-muted">e.g. 12 for a dozen/peti</small>
                                                </div>
                                                <div class="mb-3">
                                                    <label class="form-label">End Date</label>
                                                    <input type="date" class="form-control" name="endDateInput" value="' . htmlspecialchars($row['end_date']) . '" required>
                                                </div>
                                                <div class="mb-3">
                                                    <label class="form-label">Status</label>
                                                    <select class="form-select" name="status" required>
                                                        <option value="Pending" ' . ($status === "Pending" ? "selected" : "") . '>Pending</option>
                                                        <option value="Processing" ' . ($status === "Processing" ? "selected" : "") . '>Processing</option>
                                                        <option value="Completed" ' . ($status === "Completed" ? "selected" : "") . '>Completed</option>
                                                        <option value="Configure Raw Material" ' . ($status === "Configure Raw Material" ? "selected" : "") . '>Configure Raw Material</option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="modal-footer">
                                                <button type="submit" class="btn btn-primary" name="whatAction" value="editProduction">Save Changes</button>
                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            </div>';

                        // Requirement Progress Modal
                        if (!empty($logs)) {
                            $modalsHtml .= '
                            <div class="modal fade" id="' . $reqModalId . '" tabindex="-1" aria-hidden="true">
                                <div class="modal-dialog modal-lg">
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <h5 class="modal-title">Material Requirements: ' . htmlspecialchars($row['product']) . ' (' . $id . ')</h5>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                        </div>
                                        <div class="modal-body">
                                            <table class="table table-sm table-bordered">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Material</th>
                                                        <th>Required</th>
                                                        <th>Deducted</th>
                                                        <th>Pending</th>
                                                        <th>Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody>';
                            foreach ($logs as $l) {
                                $pending = floatval($l['required'] ?? 0) - floatval($l['deducted'] ?? 0);
                                $statusIcon = $pending <= 0 ? '<i class="bi bi-check-circle-fill text-success"></i> Ready' : '<i class="bi bi-exclamation-triangle-fill text-danger"></i> Missing';
                                $modalsHtml .= '
                                                    <tr>
                                                        <td>' . htmlspecialchars($l['name'] ?? 'Unknown') . '</td>
                                                        <td>' . number_format($l['required'] ?? 0, 2) . '</td>
                                                        <td>' . number_format($l['deducted'] ?? 0, 2) . '</td>
                                                        <td class="' . ($pending > 0 ? 'text-danger fw-bold' : 'text-success') . '">' . number_format($pending, 2) . '</td>
                                                        <td>' . $statusIcon . '</td>
                                                    </tr>';
                            }
                            $modalsHtml .= '
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>';
                        }
                    }
                } else {
                    // DataTables automatically handles empty tables with "No data available in table", so we don't output a colspan row.
                }
                $stmt->close();
                ?>
            </tbody>
        </table>
    </div>
</div>

<?php echo $modalsHtml; ?>

<?php
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteProduction']) && $hasDeletePermission) {
        $production_id = $conn->real_escape_string($_POST['production_id']);

        // Prepare and execute delete query
        $deleteSql = "DELETE FROM factory_production WHERE id = ? AND (created_for = ? OR created_for = ?)";
        $stmt = $conn->prepare($deleteSql);
        $stmt->bind_param("sss", $production_id, $user_name, $factory_identity);

        if ($stmt->execute()) {
            echo "<script>alert('Production item deleted successfully!'); window.location.href=window.location.href;</script>";
        } else {
            echo "<script>alert('Error deleting production: " . $conn->error . "');</script>";
        }

        $stmt->close();
    }
    ?>

<div class="modal fade" id="scheduleModal" tabindex="-1" aria-labelledby="scheduleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="production.php" method="POST">
                <div class="modal-header">
                    <h5 class="modal-title" id="scheduleModalLabel">Add Production Schedule</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body">

                    <div class="mb-3">
                        <label for="productInput" class="form-label">Product *</label>
                        <select class="form-select" id="productInput" name="productInput" required>
                            <option value="">-- Select Product --</option>
                            <?php
                            $stmt = $conn->prepare("SELECT productName, default_unit, default_pack_size FROM factory_product WHERE created_for = ? OR created_for = ? ORDER BY productName");
                            $stmt->bind_param("ss", $user_name, $factory_identity);
                            $stmt->execute();
                            $prod_query = $stmt->get_result();
                            if ($prod_query) {
                                while ($pRow = $prod_query->fetch_assoc()) {
                                    echo '<option value="' . htmlspecialchars($pRow['productName']) . '" 
                                          data-unit="' . htmlspecialchars($pRow['default_unit'] ?: 'PCS') . '" 
                                          data-pack-size="' . htmlspecialchars($pRow['default_pack_size'] ?: 1) . '">' 
                                          . htmlspecialchars($pRow['productName']) . '</option>';
                                }
                            }
                            $stmt->close();
                            ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="quantityInput" class="form-label">Quantity (Bulk Packs) *</label>
                        <input type="number" class="form-control" id="quantityInput" name="quantityInput" placeholder="e.g. 10" required>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="unit" class="form-label">Pack Unit (Peti/Box) *</label>
                            <input type="text" class="form-control" id="unit" name="unit" placeholder="e.g. Peti" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="units_per_pack" class="form-label">Units per Pack *</label>
                            <input type="number" class="form-control" id="units_per_pack" name="units_per_pack" value="1" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="startDateInput" class="form-label">Start Date</label>
                        <input type="date" class="form-control" id="startDateInput" name="startDateInput" required>
                    </div>
                    <div class="mb-3">
                        <label for="endDateInput" class="form-label">End Date</label>
                        <input type="date" class="form-control" id="endDateInput" name="endDateInput" required>
                    </div>
                    <div class="mb-3">
                        <label for="statusInput" class="form-label">Status</label>
                        <select class="form-select" id="statusInput" name="statusInput" required>
                            <option selected disabled value="">Choose...</option>
                            <option value="Pending">Pending</option>
                            <option value="Processing">Processing</option>
                            <option value="Completed">Completed</option>
                            <option value="Configure Raw Material">Configure Raw Material</option>
                        </select>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" name="whatAction"
                            value="addProduction">Save</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
<!-- DataTables Dependencies -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

<script>
    $(document).ready(function() {
        $('#productionTable').DataTable({
            "pageLength": 10,
            "responsive": true,
            "order": [[ 0, "desc" ]]
        });

        // Prevent double form submissions
        $('form').on('submit', function() {
            const $form = $(this);
            const $buttons = $form.find('button[type="submit"], input[type="submit"]');
            const clickedBtn = document.activeElement;
            if (clickedBtn && clickedBtn.name) {
                $form.append($('<input>', {
                    type: 'hidden',
                    name: clickedBtn.name,
                    value: clickedBtn.value
                }));
            }
            setTimeout(function() {
                $buttons.prop('disabled', true);
            }, 50);
        });

        // Auto-fill Product Details
        $('#productInput').on('change', function() {
            const selectedOption = $(this).find('option:selected');
            const unit = selectedOption.data('unit');
            const packSize = selectedOption.data('pack-size');

            // if (unit) $('#unit').val(unit); // Stop auto-filling pack unit (it's the name for package)
            if (packSize) $('#units_per_pack').val(packSize);
        });

        // Set Default Dates to Today
        const today = new Date().toISOString().split('T')[0];
        $('#startDateInput').val(today);
        $('#endDateInput').val(today);
    });
</script>