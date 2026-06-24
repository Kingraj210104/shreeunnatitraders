<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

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
// We fetch the factory name from settings to ensure we match records tagged with the factory name vs the username.
$factory_identity = $user_name; // Default to username
$identity_stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
$identity_stmt->bind_param("s", $user_name);
$identity_stmt->execute();
$identity_res = $identity_stmt->get_result();
if ($iRow = $identity_res->fetch_assoc()) {
    $factory_identity = $iRow['factory_name'];
}
$identity_stmt->close();
// -----------------------------

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $data = json_decode(file_get_contents("php://input"), true);
    
    if ($data) {
        header('Content-Type: application/json');
        $whatAction = $data['whatAction'] ?? '';

        // Common variables for both product and stock actions
        $productName = $data['productName'] ?? '';
        $category = $data['category'] ?? '';
        
        if ($whatAction === 'add_product') {
            // Fetch latest product ID (Global uniqueness)
            $result = $conn->query("SELECT id FROM factory_product ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $newNum = 1;
            if ($result && $row = $result->fetch_assoc()) {
                $lastId = $row['id'];
                $numPart = preg_replace('/[^0-9]/', '', $lastId);
                $newNum = (int)$numPart + 1;
            }
            $newProductId = 'PR-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

            $rawMaterials = $data['rawMaterials'] ?? [];
            $totalRawCost = floatval($data['totalRawCost'] ?? 0);
            $labourCharge = floatval($data['labourCharge'] ?? 0);
            $rentCharge = floatval($data['rentCharge'] ?? 0);
            $electricityCharge = floatval($data['electricityCharge'] ?? 0);
            $otherCost = floatval($data['otherCost'] ?? 0);
            $otherChargesJson = json_encode($data['otherCharges'] ?? []) ?: '[]';
            $totalProductCost = floatval($data['totalProductCost'] ?? 0);
            $mrpOfProduct = floatval($data['mrpOfProduct'] ?? 0);
            $salePrice = floatval($data['salePrice'] ?? 0);
            $profitLoss = floatval($data['profitLoss'] ?? 0);

            $default_unit = $conn->real_escape_string($data['default_unit'] ?? 'PCS');
            $default_pack_size = intval($data['default_pack_size'] ?? 1);

            // Encode rawMaterials array as JSON string
            $rawMaterialsJson = json_encode($rawMaterials) ?: '[]';

            // Insert into factory_product table
            $insertSql = "INSERT INTO factory_product 
            (id, productName, category, raw_materials, raw_material_total_cost, labour_charge, rent_charge, electricity_charge, other_charges_json, transport_charge, other_cost, product_total_cost, mrp, selling_price, profitLoss, created_by, created_for, default_unit, default_pack_size, gst_rate) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

            try {
                $stmt = $conn->prepare($insertSql);
                if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
                
                $gst_rate = floatval($data['gst_rate'] ?? 0);
                $stmt->bind_param(
                    "ssssddddsdddddsssid",
                    $newProductId, $productName, $category, $rawMaterialsJson,
                    $totalRawCost, $labourCharge, $rentCharge, $electricityCharge, $otherChargesJson,
                    $otherCost, $totalProductCost,
                    $mrpOfProduct, $salePrice, $profitLoss, $user_name, $factory_identity,
                    $default_unit, $default_pack_size, $gst_rate
                );

                if ($stmt->execute()) {
                    echo json_encode(["status" => "success", "message" => "Product added: $newProductId"]);
                } else {
                    error_log("Add Product Execute Failed: " . $stmt->error);
                    echo json_encode(["status" => "error", "message" => "Execute failed: " . $stmt->error]);
                }
                $stmt->close();
            } catch (Exception $e) {
                echo json_encode(["status" => "error", "message" => "App Error: " . $e->getMessage()]);
            }
            exit;

        } else if ($whatAction === 'edit_product') {
            $product_id = $conn->real_escape_string($data['product_id']);
            $productName = $conn->real_escape_string($data['productName']);
            $category = $conn->real_escape_string($data['category']);
            $rawMaterialsJson = json_encode($data['rawMaterials']);
            $totalRawCost = floatval($data['totalRawCost']);
            $labourCharge = floatval($data['labourCharge'] ?? 0);
            $rentCharge = floatval($data['rentCharge'] ?? 0);
            $electricityCharge = floatval($data['electricityCharge'] ?? 0);
            $otherChargesJson = json_encode($data['otherCharges'] ?? []) ?: '[]';
            $otherCost = floatval($data['otherCost']);
            $totalProductCost = floatval($data['totalProductCost']);
            $mrp = floatval($data['mrp']);
            $selling_price = floatval($data['salePrice']);
            $gst_rate = floatval($data['gst_rate'] ?? 0);
            $profitLoss = floatval($data['profitLoss']);
            $default_unit = $conn->real_escape_string($data['default_unit'] ?? 'PCS');
            $default_pack_size = intval($data['default_pack_size'] ?? 1);

            $updateSql = "UPDATE factory_product SET 
                productName = ?, 
                category = ?, 
                raw_materials = ?, 
                raw_material_total_cost = ?, 
                labour_charge = ?, 
                rent_charge = ?, 
                electricity_charge = ?, 
                other_charges_json = ?,
                transport_charge = 0, 
                other_cost = ?, 
                product_total_cost = ?, 
                mrp = ?, 
                selling_price = ?, 
                gst_rate = ?, 
                profitLoss = ?, 
                default_unit = ?, 
                default_pack_size = ? 
                WHERE id = ? AND (created_for = ? OR created_for = ?)";
                
            $stmt = $conn->prepare($updateSql);
            $stmt->bind_param("sssddddsddddddsisss", 
                $productName, $category, $rawMaterialsJson, 
                $totalRawCost, $labourCharge, $rentCharge, $electricityCharge, $otherChargesJson,
                $otherCost, $totalProductCost, 
                $mrp, $selling_price, $gst_rate, $profitLoss, 
                $default_unit, $default_pack_size, 
                $product_id, $user_name, $factory_identity
            );

            if ($stmt->execute()) {
                echo json_encode(["status" => "success", "message" => "Product updated successfully!"]);
            } else {
                echo json_encode(["status" => "error", "message" => "Error updating product: " . $stmt->error]);
            }
            $stmt->close();
            exit;
        } else if ($whatAction === 'add_stock') {
            try {
                $conn->begin_transaction();
                $quantity = floatval($data['quantity'] ?? 0);
                $value = floatval($data['saleValueTotal'] ?? 0);
                $status = $conn->real_escape_string($data['status'] ?? 'In Stock');
                $pack_unit = $data['pack_unit'] ?? 'PCS';
                $units_per_pack = intval($data['units_per_pack'] ?? 1);
                $record_date = date('Y-m-d');

                // Check if an existing record with matching name, identity, and units already exists to sum up
                $checkStmt = $conn->prepare("SELECT stock_id, quantity, value, created_for FROM factory_stock WHERE LOWER(TRIM(item_name)) = LOWER(TRIM(?)) AND (created_for = ? OR created_for = ?) AND LOWER(TRIM(pack_unit)) = LOWER(TRIM(?)) AND units_per_pack = ? AND LOWER(status) = 'in stock' LIMIT 1");
                $checkStmt->bind_param("ssssi", $productName, $user_name, $factory_identity, $pack_unit, $units_per_pack);
                $checkStmt->execute();
                $matchRow = $checkStmt->get_result()->fetch_assoc();
                $checkStmt->close();

                if ($matchRow) {
                    // CONSOLIDATION: Update existing record
                    $targetStockId = $matchRow['stock_id'];
                    $newTotalQty = (float) $matchRow['quantity'] + $quantity;
                    $newTotalValue = (float) $matchRow['value'] + $value;

                    $updateSql = "UPDATE factory_stock SET quantity = ?, value = ?, record_date = CURDATE() WHERE stock_id = ?";
                    $stmt = $conn->prepare($updateSql);
                    $stmt->bind_param("ddi", $newTotalQty, $newTotalValue, $targetStockId);
                } else {
                    // NEW RECORD: Standard Insert
                    $result = $conn->query("SELECT stock_id FROM factory_stock ORDER BY stock_id DESC LIMIT 1 FOR UPDATE");
                    $newStockId = ($result && $row = $result->fetch_assoc()) ? intval($row['stock_id']) + 1 : 1;

                    $insertSql = "INSERT INTO factory_stock (stock_id, item_name, category, quantity, value, status, record_date, created_for, created_by, pack_unit, units_per_pack) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $stmt = $conn->prepare($insertSql);
                    $stmt->bind_param("issddsssssi", $newStockId, $productName, $category, $quantity, $value, $status, $record_date, $factory_identity, $user_name, $pack_unit, $units_per_pack);
                }

                if ($stmt->execute()) {
                    // 1. Get product's raw materials from factory_product table
                    $productSql = "SELECT raw_materials FROM factory_product WHERE productName = ? AND (created_for = ? OR created_for = ?)";
                    $productStmt = $conn->prepare($productSql);
                    $productStmt->bind_param("sss", $productName, $user_name, $factory_identity);
                    $productStmt->execute();
                    $productResult = $productStmt->get_result();

                    if ($productResult && $productRow = $productResult->fetch_assoc()) {
                        $rawMaterialsArr = json_decode($productRow['raw_materials'], true);
                        if (is_array($rawMaterialsArr)) {
                            // First Pass: Check Availability
                            foreach ($rawMaterialsArr as $rm) {
                                $rawMaterialId = $rm['id'] ?? $rm['rmId'] ?? '';
                                $usedQtyPerUnit = floatval($rm['quantity'] ?? 0);
                                $totalUsedQty = $usedQtyPerUnit * $quantity * $units_per_pack;

                                if (!empty($rawMaterialId)) {
                                    $checkRM = $conn->prepare("SELECT quantity, material FROM factory_raw_material WHERE id = ? AND (created_for = ? OR created_for = ?)");
                                    $checkRM->bind_param("sss", $rawMaterialId, $user_name, $factory_identity);
                                    $checkRM->execute();
                                    $rmData = $checkRM->get_result()->fetch_assoc();
                                    $checkRM->close();

                                    if (!$rmData || (float)$rmData['quantity'] < $totalUsedQty) {
                                        $rmName = $rmData['material'] ?? $rawMaterialId;
                                        throw new Exception("Insufficient stock for raw material: $rmName. Required: $totalUsedQty, Available: " . ($rmData['quantity'] ?? 0));
                                    }
                                }
                            }

                            // Second Pass: Deduct
                            foreach ($rawMaterialsArr as $rm) {
                                $rawMaterialId = $rm['id'] ?? $rm['rmId'] ?? '';
                                $usedQtyPerUnit = floatval($rm['quantity'] ?? 0);
                                $totalUsedQty = $usedQtyPerUnit * $quantity * $units_per_pack;

                                if (!empty($rawMaterialId)) {
                                    $updateSql = "UPDATE factory_raw_material SET quantity = quantity - ? WHERE id = ? AND (created_for = ? OR created_for = ?)";
                                    $updateStmt = $conn->prepare($updateSql);
                                    $updateStmt->bind_param("dsss", $totalUsedQty, $rawMaterialId, $user_name, $factory_identity);
                                    $updateStmt->execute();
                                    $updateStmt->close();
                                }
                            }
                        }
                    }
                    $productStmt->close();
                    $conn->commit();
                    echo json_encode(["status" => "success", "message" => "Stock entry added successfully!"]);
                } else {
                    echo json_encode(["status" => "error", "message" => "SQL Error [Stock]: " . $stmt->error]);
                }
                $stmt->close();
            } catch (Exception $e) {
                if (isset($conn)) $conn->rollback();
                echo json_encode(["status" => "error", "message" => "App Error [Stock]: " . $e->getMessage()]);
            }
            exit;
        } else if ($whatAction === 'edit_stock') {
            try {
                $stock_id = intval($data['stock_id'] ?? 0);
                $newProductName = $data['productName'] ?? '';
                $newCategory = $data['category'] ?? '';
                $newQty = floatval($data['quantity'] ?? 0);
                $newValue = floatval($data['saleValueTotal'] ?? 0);
                $newStatus = $conn->real_escape_string($data['status'] ?? 'In Stock');
                $newPackUnit = $data['pack_unit'] ?? 'PCS';
                $newUnitsPerPack = intval($data['units_per_pack'] ?? 1);

                $conn->begin_transaction();

                // 1. Fetch Current (Old) Record for undo logic
                $fetchOld = $conn->prepare("SELECT * FROM factory_stock WHERE stock_id = ? FOR UPDATE");
                $fetchOld->bind_param("i", $stock_id);
                $fetchOld->execute();
                $oldRecord = $fetchOld->get_result()->fetch_assoc();
                $fetchOld->close();

                if (!$oldRecord) throw new Exception("Stock record not found.");

                // 2. UNDO Original Raw Material Consumption
                $oldProduct = $oldRecord['item_name'];
                $oldQty = floatval($oldRecord['quantity']);
                $oldUnitsPerPack = intval($oldRecord['units_per_pack'] ?: 1);

                $prodStmt = $conn->prepare("SELECT raw_materials FROM factory_product WHERE productName = ? AND (created_for = ? OR created_for = ?)");
                $prodStmt->bind_param("sss", $oldProduct, $user_name, $factory_identity);
                $prodStmt->execute();
                $oldProdMeta = $prodStmt->get_result()->fetch_assoc();
                if ($oldProdMeta) {
                    $oldRM = json_decode($oldProdMeta['raw_materials'], true);
                    if (is_array($oldRM)) {
                        foreach ($oldRM as $rm) {
                            $rmId = $rm['id'] ?? $rm['rmId'] ?? '';
                            $usedPerUnit = floatval($rm['quantity'] ?? 0);
                            $totalToReturn = $usedPerUnit * $oldQty * $oldUnitsPerPack;
                            if ($rmId) {
                                $backStmt = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity + ? WHERE id = ? AND (created_for = ? OR created_for = ?)");
                                $backStmt->bind_param("dsss", $totalToReturn, $rmId, $user_name, $factory_identity);
                                $backStmt->execute();
                                $backStmt->close();
                            }
                        }
                    }
                }
                $prodStmt->close();

                // 3. Update Stock Record
                $updateStmt = $conn->prepare("UPDATE factory_stock SET item_name = ?, category = ?, quantity = ?, value = ?, status = ?, pack_unit = ?, units_per_pack = ? WHERE stock_id = ?");
                $updateStmt->bind_param("ssddssii", $newProductName, $newCategory, $newQty, $newValue, $newStatus, $newPackUnit, $newUnitsPerPack, $stock_id);
                if (!$updateStmt->execute()) throw new Exception("Update failed: " . $updateStmt->error);
                $updateStmt->close();

                // 4. APPLY New Raw Material Consumption
                $prodStmt = $conn->prepare("SELECT raw_materials FROM factory_product WHERE productName = ? AND (created_for = ? OR created_for = ?)");
                $prodStmt->bind_param("sss", $newProductName, $user_name, $factory_identity);
                $prodStmt->execute();
                $newProdMeta = $prodStmt->get_result()->fetch_assoc();
                if ($newProdMeta) {
                    $newRM = json_decode($newProdMeta['raw_materials'], true);
                    if (is_array($newRM)) {
                        // First Pass: Check Availability
                        foreach ($newRM as $rm) {
                            $rmId = $rm['id'] ?? $rm['rmId'] ?? '';
                            $usedPerUnit = floatval($rm['quantity'] ?? 0);
                            $totalToDeduct = $usedPerUnit * $newQty * $newUnitsPerPack;
                            if ($rmId) {
                                $checkNewRM = $conn->prepare("SELECT quantity, material FROM factory_raw_material WHERE id = ? AND (created_for = ? OR created_for = ?)");
                                $checkNewRM->bind_param("sss", $rmId, $user_name, $factory_identity);
                                $checkNewRM->execute();
                                $rmData = $checkNewRM->get_result()->fetch_assoc();
                                $checkNewRM->close();

                                if (!$rmData || (float)$rmData['quantity'] < $totalToDeduct) {
                                    $rmName = $rmData['material'] ?? $rmId;
                                    throw new Exception("Insufficient stock for raw material: $rmName. Required: $totalToDeduct, Available: " . ($rmData['quantity'] ?? 0));
                                }
                            }
                        }

                        // Second Pass: Deduct
                        foreach ($newRM as $rm) {
                            $rmId = $rm['id'] ?? $rm['rmId'] ?? '';
                            $usedPerUnit = floatval($rm['quantity'] ?? 0);
                            $totalToDeduct = $usedPerUnit * $newQty * $newUnitsPerPack;
                            if ($rmId) {
                                $deductStmt = $conn->prepare("UPDATE factory_raw_material SET quantity = quantity - ? WHERE id = ? AND (created_for = ? OR created_for = ?)");
                                $deductStmt->bind_param("dsss", $totalToDeduct, $rmId, $user_name, $factory_identity);
                                $deductStmt->execute();
                                $deductStmt->close();
                            }
                        }
                    }
                }
                $prodStmt->close();

                $conn->commit();
                echo json_encode(["status" => "success", "message" => "Stock record updated and inventory synchronized."]);
            } catch (Exception $e) {
                if (isset($conn)) $conn->rollback();
                echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            }
            exit;
      }
    }
}


$stmt = $conn->prepare("SELECT COUNT(*) as count FROM retail_store_stock_request WHERE status='Ordered' AND (request_to = ? OR request_to = ?)");
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$pending_orders = $stmt->get_result()->fetch_assoc()['count'];
$stmt->close();

// Get current and previous month for percentage calculations
$currentMonth = date('Y-m');
$previousMonth = date('Y-m', strtotime('-1 month'));

// Get total stock value (current month)
$totalValueSql = "SELECT SUM(s.quantity * COALESCE(s.units_per_pack, 1) * COALESCE(p.selling_price, 0)) AS total_value 
                  FROM factory_stock s
                  LEFT JOIN factory_product p ON s.item_name = p.productName AND s.created_for = p.created_for
                  WHERE (s.created_for = ? OR s.created_for = ?) AND DATE_FORMAT(s.record_date, '%Y-%m') COLLATE utf8mb4_general_ci = ?";
$stmt = $conn->prepare($totalValueSql);
$stmt->bind_param("sss", $user_name, $factory_identity, $currentMonth);
$stmt->execute();
$totalValueResult = $stmt->get_result();
$totalValue = 0;
if ($totalValueResult->num_rows > 0) {
    $row = $totalValueResult->fetch_assoc();
    $totalValue = $row['total_value'] ?? 0;
}
$stmt->close();

// Get total stock value (previous month) for percentage change
$prevTotalValueSql = "SELECT SUM(s.quantity * COALESCE(s.units_per_pack, 1) * COALESCE(p.selling_price, 0)) AS total_value 
                      FROM factory_stock s
                      LEFT JOIN factory_product p ON s.item_name = p.productName AND s.created_for = p.created_for
                      WHERE (s.created_for = ? OR s.created_for = ?) AND DATE_FORMAT(s.record_date, '%Y-%m') COLLATE utf8mb4_general_ci = ?";
$stmt = $conn->prepare($prevTotalValueSql);
$stmt->bind_param("sss", $user_name, $factory_identity, $previousMonth);
$stmt->execute();
$prevTotalValueResult = $stmt->get_result();
$prevTotalValue = 0;
if ($prevTotalValueResult->num_rows > 0) {
    $row = $prevTotalValueResult->fetch_assoc();
    $prevTotalValue = $row['total_value'] ?? 0;
}
$stmt->close();
$totalValuePercent = ($prevTotalValue > 0) ? (($totalValue - $prevTotalValue) / $prevTotalValue * 100) : 0;

// Get stock value by category
$categoryValueSql = "SELECT s.category, SUM(s.quantity * COALESCE(s.units_per_pack, 1) * COALESCE(p.selling_price, 0)) AS category_value 
                     FROM factory_stock s
                     LEFT JOIN factory_product p ON s.item_name = p.productName AND s.created_for = p.created_for
                     WHERE (s.created_for = ? OR s.created_for = ?) 
                     GROUP BY s.category";
$stmt = $conn->prepare($categoryValueSql);
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$categoryValueResult = $stmt->get_result();
$categoryValues = [];
if ($categoryValueResult->num_rows > 0) {
    while ($row = $categoryValueResult->fetch_assoc()) {
        $categoryValues[$row['category']] = $row['category_value'];
    }
}
$stmt->close();

// Get low stock items (current month)
$lowStockSql = "SELECT COUNT(*) AS low_stock_count FROM factory_stock WHERE (created_for = ? OR created_for = ?) AND status = 'Low Stock'";
$stmt = $conn->prepare($lowStockSql);
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$lowStockResult = $stmt->get_result();
$lowStockCount = 0;
if ($lowStockResult->num_rows > 0) {
    $row = $lowStockResult->fetch_assoc();
    $lowStockCount = $row['low_stock_count'];
}
$stmt->close();

// Get low stock items (previous month) for percentage change
$prevLowStockSql = "SELECT COUNT(*) AS low_stock_count FROM factory_stock WHERE (created_for = ? OR created_for = ?) AND status = 'Low Stock' AND
DATE_FORMAT(record_date, '%Y-%m') COLLATE utf8mb4_general_ci = ?";
$stmt = $conn->prepare($prevLowStockSql);
$stmt->bind_param("sss", $user_name, $factory_identity, $previousMonth);
$stmt->execute();
$prevLowStockResult = $stmt->get_result();
$prevLowStockCount = 0;
if ($prevLowStockResult->num_rows > 0) {
    $row = $prevLowStockResult->fetch_assoc();
    $prevLowStockCount = $row['low_stock_count'];
}
$stmt->close();
$lowStockPercent = ($prevLowStockCount > 0) ? (($lowStockCount - $prevLowStockCount) / $prevLowStockCount * 100) : 0;

// Get monthly production (current month)
$monthlyProductionSql = "SELECT SUM(quantity) AS total_quantity FROM factory_stock WHERE (created_for = ? OR created_for = ?) AND DATE_FORMAT(record_date,
'%Y-%m') COLLATE utf8mb4_general_ci = ?";
$stmt = $conn->prepare($monthlyProductionSql);
$stmt->bind_param("sss", $user_name, $factory_identity, $currentMonth);
$stmt->execute();
$monthlyProductionResult = $stmt->get_result();
$monthlyProduction = 0;
if ($monthlyProductionResult->num_rows > 0) {
    $row = $monthlyProductionResult->fetch_assoc();
    $monthlyProduction = $row['total_quantity'] ?? 0;
}
$stmt->close();

// Get monthly production (previous month) for percentage change
$prevMonthlyProductionSql = "SELECT SUM(quantity) AS total_quantity FROM factory_stock WHERE (created_for = ? OR created_for = ?) AND DATE_FORMAT(record_date,
'%Y-%m') COLLATE utf8mb4_general_ci = ?";
$stmt = $conn->prepare($prevMonthlyProductionSql);
$stmt->bind_param("sss", $user_name, $factory_identity, $previousMonth);
$stmt->execute();
$prevMonthlyProductionResult = $stmt->get_result();
$prevMonthlyProduction = 0;
if ($prevMonthlyProductionResult->num_rows > 0) {
    $row = $prevMonthlyProductionResult->fetch_assoc();
    $prevMonthlyProduction = $row['total_quantity'] ?? 0;
}
$stmt->close();
$monthlyProductionPercent = ($prevMonthlyProduction > 0) ? (($monthlyProduction - $prevMonthlyProduction) /
    $prevMonthlyProduction * 100) : 0;

// Get stock value trend (last 6 months)
$trendSql = "SELECT DATE_FORMAT(s.record_date, '%Y-%m') AS month_year, 
                    SUM(s.quantity * COALESCE(s.units_per_pack, 1) * COALESCE(p.selling_price, 0)) AS total_value
             FROM factory_stock s
             LEFT JOIN factory_product p ON s.item_name = p.productName AND s.created_for = p.created_for
             WHERE (s.created_for = ? OR s.created_for = ?) AND s.record_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
             GROUP BY DATE_FORMAT(s.record_date, '%Y-%m')
             ORDER BY DATE_FORMAT(s.record_date, '%Y-%m') ASC";
$stmt = $conn->prepare($trendSql);
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$trendResult = $stmt->get_result();
$trendLabels = [];
$trendData = [];
$months = [];
while ($row = $trendResult->fetch_assoc()) {
    $monthYear = $row['month_year'];
    $months[$monthYear] = $row['total_value'];
}
$stmt->close();

// Generate labels and data for the last 6 months
for ($i = 5; $i >= 0; $i--) {
    $month = date('Y-m', strtotime("-$i months"));
    $monthName = date('M', strtotime("-$i months"));
    $trendLabels[] = $monthName;
    $trendData[] = isset($months[$month]) ? $months[$month] : 0;
}

// Get item names for Add Stock form dropdown
$itemSql = "SELECT DISTINCT item_name FROM factory_stock WHERE (created_for = ? OR created_for = ?) ORDER BY item_name";
$stmt = $conn->prepare($itemSql);
$stmt->bind_param("ss", $user_name, $factory_identity);
$stmt->execute();
$itemResult = $stmt->get_result();
$items = [];
if ($itemResult->num_rows > 0) {
    while ($row = $itemResult->fetch_assoc()) {
        $items[] = $row['item_name'];
    }
}
$stmt->close();

// Get categories for Add Stock form dropdown
$categorySql = "SELECT DISTINCT category FROM factory_stock WHERE created_for = ? ORDER BY category";
$stmt = $conn->prepare($categorySql);
$stmt->bind_param("s", $user_name);
$stmt->execute();
$categoryResult = $stmt->get_result();
$categories = [];
if ($categoryResult->num_rows > 0) {
    while ($row = $categoryResult->fetch_assoc()) {
        $categories[] = $row['category'];
    }
}
$stmt->close();

// Get stock items for Stock Transfer form dropdown
$stockSql = "SELECT stock_id, item_name FROM factory_stock WHERE created_for = ? ORDER BY item_name";
$stmt = $conn->prepare($stockSql);
$stmt->bind_param("s", $user_name);
$stmt->execute();
$stockResult = $stmt->get_result();
$stocks = [];
if ($stockResult->num_rows > 0) {
    while ($row = $stockResult->fetch_assoc()) {
        $stocks[] = $row;
    }
}
$stmt->close();

// Static list of transfer locations (can be made dynamic with a table)
$transferLocations = ['Warehouse A', 'Warehouse B', 'Factory', 'Distribution Center'];
?>
<!-- csv downlodable report -->
<?php
if (isset($_GET['export']) && $_GET['export'] === '1') {
    $start_date = $_GET['start_date'];
    $end_date = $_GET['end_date'];

    // Check if dates are set and valid
    if (empty($start_date) || empty($end_date)) {
        die('Please select both start and end dates.');
    }

    // Check if dates are in valid format (YYYY-MM-DD)
    if (!preg_match("/\d{4}-\d{2}-\d{2}/", $start_date) || !preg_match("/\d{4}-\d{2}-\d{2}/", $end_date)) {
        die('Invalid date format. Please use YYYY-MM-DD.');
    }

    // Set the headers to force download
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment;filename="stock_report.csv"');

    // Clean output buffer to ensure the CSV is not corrupted by previous output or warnings
    if (ob_get_length()) ob_clean();

    // Open PHP output stream (for CSV file creation)
    $output = fopen('php://output', 'w');

    // Add CSV headers
    fputcsv($output, ['Stock ID', 'Item Name', 'Category', 'Total Pieces', 'Total Value', 'Status', 'Pack Unit', 'Units per Pack'], ",", "\"", "\\");

    // SQL query to filter stock records by the selected date range
    $query = "SELECT * FROM factory_stock WHERE record_date BETWEEN ? AND ?";

    // Prepare and execute the query
    $stmt = $conn->prepare($query);
    $stmt->bind_param('ss', $start_date, $end_date);
    $stmt->execute();

    $result = $stmt->get_result();

    // Output the result rows as CSV
    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            $row['stock_id'],
            $row['item_name'],
            $row['category'],
            $row['quantity'],
            $row['value'],
            $row['status'],
            $row['pack_unit'],
            $row['units_per_pack']
        ], ",", "\"", "\\");
    }

    // Close the output stream
    fclose($output);
    exit;  // Stop further script execution
}
?>




<style>
        .cards {
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            cursor: pointer;
            height: 100%;
        }

        .cards:hover {
            transform: translateY(-5px) scale(1.02);
            box-shadow: 0 0.75rem 1.5rem rgba(0, 0, 0, 0.1);
        }

        .card-border {
            border-radius: 0.5rem;
            border-top: none;
            border-right: none;
            border-bottom: none;
        }

        .chart-container {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            justify-content: center;
        }

        .chart-box {
            background: white;
            padding: 20px;
            border-radius: 12px;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.05);
            width: 100%;
            max-width: 600px;
            flex: 1 1 300px;
        }

        h3 {
            margin-bottom: 15px;
        }

        canvas {
            width: 100% !important;
            height: auto !important;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
        }

        th,
        td {
            padding: 10px;
            border: 1px solid #ddd;
            text-align: left;
        }

        /* .table-container {
            max-height: 300px;
            overflow-y: auto;
        } */
        #rawMaterialSuggestions {
            z-index: 2;
        }

        .table-container {
            margin-top: 60px;
            /* Dropdown की height से ज्यादा */
        }

        @media (max-width: 768px) {
            .table-container {
                margin-top: 80px;
            }
        }

        select {
            cursor: pointer;
        }
        .modal{
            width: 100%;
        }
        
    </style>

<script src="https://cdn.tailwindcss.com"></script>
<div class="inventory-container">
    <h1>Factory Stock Dashboard</h1>
    <p>Monitor and manage production inventory</p>

    <!-- Stats Overview -->
    <div class="row g-4 mb-5">
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm overflow-hidden h-100" style="background: linear-gradient(135deg, #6366f1 0%, #4f46e5 100%); border-radius: 16px;">
                <div class="card-body p-4 position-relative">
                    <div class="position-absolute opacity-10 end-0 bottom-0 mb-n3 me-n3">
                        <i class="fas fa-wallet fa-6x text-white"></i>
                    </div>
                    <div class="d-flex align-items-center mb-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-2 me-3">
                            <i class="fas fa-indian-rupee-sign text-white fa-lg"></i>
                        </div>
                        <span class="text-white text-opacity-75 fw-medium">Total Stock Value</span>
                    </div>
                    <h2 class="text-white fw-bold mb-1">₹<?php echo number_format($totalValue, 2); ?></h2>
                    <div class="badge bg-white bg-opacity-25 text-white">
                        <i class="fas <?php echo $totalValuePercent >= 0 ? 'fa-arrow-trend-up' : 'fa-arrow-trend-down'; ?> me-1"></i>
                        <?php echo number_format($totalValuePercent, 1) . '% vs last month'; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm overflow-hidden h-100" style="background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); border-radius: 16px;">
                <div class="card-body p-4 position-relative">
                    <div class="position-absolute opacity-10 end-0 bottom-0 mb-n3 me-n3">
                        <i class="fas fa-triangle-exclamation fa-6x text-white"></i>
                    </div>
                    <div class="d-flex align-items-center mb-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-2 me-3">
                            <i class="fas fa-boxes-stacked text-white fa-lg"></i>
                        </div>
                        <span class="text-white text-opacity-75 fw-medium">Low Stock Alert</span>
                    </div>
                    <h2 class="text-white fw-bold mb-1"><?php echo $lowStockCount; ?></h2>
                    <div class="badge bg-white bg-opacity-25 text-white">
                        <?php echo ($lowStockCount - $prevLowStockCount) . ' units vs last month'; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm overflow-hidden h-100" style="background: linear-gradient(135deg, #10b981 0%, #059669 100%); border-radius: 16px;">
                <div class="card-body p-4 position-relative">
                    <div class="position-absolute opacity-10 end-0 bottom-0 mb-n3 me-n3">
                        <i class="fas fa-industry fa-6x text-white"></i>
                    </div>
                    <div class="d-flex align-items-center mb-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-2 me-3">
                            <i class="fas fa-chart-line text-white fa-lg"></i>
                        </div>
                        <span class="text-white text-opacity-75 fw-medium">Monthly Production</span>
                    </div>
                    <h2 class="text-white fw-bold mb-1"><?php echo number_format($monthlyProduction); ?></h2>
                    <div class="badge bg-white bg-opacity-25 text-white">
                        <i class="fas <?php echo $monthlyProductionPercent >= 0 ? 'fa-arrow-trend-up' : 'fa-arrow-trend-down'; ?> me-1"></i>
                        <?php echo number_format($monthlyProductionPercent, 1) . '% units'; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6">
            <div class="card border-0 shadow-sm overflow-hidden h-100" style="background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%); border-radius: 16px;">
                <div class="card-body p-4 position-relative">
                    <div class="position-absolute opacity-10 end-0 bottom-0 mb-n3 me-n3">
                        <i class="fas fa-clipboard-list fa-6x text-white"></i>
                    </div>
                    <div class="d-flex align-items-center mb-3">
                        <div class="bg-white bg-opacity-25 rounded-circle p-2 me-3">
                            <i class="fas fa-cubes text-white fa-lg"></i>
                        </div>
                        <span class="text-white text-opacity-75 fw-medium">Total Items Count</span>
                    </div>
                    <?php
                    $stmt = $conn->prepare("SELECT SUM(quantity) as total_quantity FROM factory_stock WHERE (created_for = ? OR created_for = ?)");
                    $stmt->bind_param("ss", $user_name, $factory_identity);
                    $stmt->execute();
                    $stock_count_result = $stmt->get_result();
                    $stock_count = $stock_count_result->fetch_assoc()['total_quantity'] ?? 0;
                    $stmt->close();
                    ?>
                    <h2 class="text-white fw-bold mb-1"><?php echo number_format($stock_count); ?></h2>
                    <div class="badge bg-white bg-opacity-25 text-white">Available in pieces</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Actions Area -->
    <div class="card border-0 shadow-sm mb-5" style="border-radius: 20px; background: rgba(255, 255, 255, 0.7); backdrop-filter: blur(10px);">
        <div class="card-body p-4">
            <div class="row align-items-center g-4">
                <div class="col-lg-4">
                    <h4 class="fw-bold mb-3">Quick Actions</h4>
                    <div class="d-grid gap-3">
                        <button type="button" class="btn btn-primary btn-lg shadow-sm" style="border-radius: 12px; padding: 15px;" data-bs-toggle="modal" data-bs-target="#addStock">
                            <i class="fas fa-plus-circle me-2"></i> Add New Stock Entry
                        </button>
                        <button type="button" class="btn btn-outline-dark btn-lg" style="border-radius: 12px; padding: 15px;" data-bs-toggle="modal" data-bs-target="#addProduct">
                            <i class="fas fa-box-open me-2"></i> Register New Product
                        </button>
                    </div>
                </div>
                <div class="col-lg-1 d-none d-lg-block text-center text-muted">
                    <div class="vr h-100"></div>
                </div>
                <div class="col-lg-7">
                    <h4 class="fw-bold mb-3">Export Inventory Report</h4>
                    <form method="get" action="inventory.php" class="row g-3">
                        <input type="hidden" name="export" value="1" />
                        <div class="col-md-5">
                            <label class="form-label small text-muted text-uppercase fw-bold">Start Date</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="far fa-calendar-alt"></i></span>
                                <input type="date" name="start_date" id="start_date" class="form-control bg-light border-0" required>
                            </div>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small text-muted text-uppercase fw-bold">End Date</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="far fa-calendar-alt"></i></span>
                                <input type="date" name="end_date" id="end_date" class="form-control bg-light border-0" required>
                            </div>
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <button type="submit" class="btn btn-success w-100 py-2 shadow-sm" style="border-radius: 10px;">
                                <i class="fas fa-download"></i>
                            </button>
                        </div>
                    </form>
                    <p class="text-muted small mt-2"><i class="fas fa-info-circle me-1"></i> Generates a detailed CSV report with packing details and unit counts.</p>
                </div>
            </div>
        </div>
    </div>
    </div>

    <?php
    // Get raw materials for Add Stock form dropdown
    $rawMaterialSql = "SELECT id, material, category, cost FROM factory_raw_material WHERE created_for = ?";
    $stmt = $conn->prepare($rawMaterialSql);
    $stmt->bind_param("s", $user_name);
    $stmt->execute();
    $rawMaterialResult = $stmt->get_result();
    $rawMaterials = [];
    if ($rawMaterialResult->num_rows > 0) {
        while ($row = $rawMaterialResult->fetch_assoc()) {
            $displayName = $row['material'];
            if (!empty($row['category'])) {
                $displayName .= ' (' . $row['category'] . ')';
            }
            $rawMaterials[] = [
                'id' => $row['id'],
                'material' => $displayName,
                'cost' => $row['cost']
            ];
        }
    }
    $stmt->close();
    // Convert to JSON for JavaScript
    $rawMaterialsJson = json_encode($rawMaterials) ?: '[]';
    ?>

    <div class="modal fade" id="addProduct" tabindex="-1" aria-labelledby="addProductLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl">
            <div class="modal-content">
                <form class="bg-white shadow-md rounded-lg p-6 max-w-screen w-full grid grid-cols-1 gap-6" id="productForm"
                    novalidate>
                    <h1 class="text-2xl font-bold mb-4 border-b pb-2">Add Product Form</h1>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-center">
                        <label for="productName" class="col-span-full md:col-span-1 font-semibold">Product Name</label>
                        <input type="text" id="productName" name="productName" required
                            class="col-span-full md:col-span-2 border border-gray-300 rounded px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-600" />
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-center">
                        <label for="category" class="col-span-full md:col-span-1 font-semibold">Category</label>
                        <input type="text" id="category" name="category" required
                            class="col-span-full md:col-span-2 border border-gray-300 rounded px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-600" />
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div class="flex flex-col">
                            <label for="default_unit" class="font-semibold mb-1">Base Unit (e.g. PCS, LTR, KG)</label>
                            <input type="text" id="default_unit" name="default_unit" placeholder="e.g. PCS"
                                class="border border-gray-300 rounded px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-600" />
                        </div>
                        <div class="flex flex-col">
                            <label for="default_pack_size" class="font-semibold mb-1">Units per Box/Peti (e.g. 12)</label>
                            <input type="number" id="default_pack_size" name="default_pack_size" value="1"
                                class="border border-gray-300 rounded px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-600" />
                        </div>
                    </div>

                    <div class="mt-6 font-semibold">Choose Raw Material</div>

                    <div class="flex mt-2 mb-4 position-relative" style="position:relative;">
                        <input type="search" id="searchBar" placeholder="Search raw material..."
                            class="flex-grow border border-gray-300 rounded-l px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-600"
                            aria-label="Search raw material" autocomplete="off" />
                        <div id="rawMaterialSuggestions"
                            class="border border-gray-300 rounded bg-white shadow position-absolute"
                            style="max-height:180px; overflow-y:auto; width:100%; left:0; top:100%; display:none;">
                        </div>
                        <button type="button" onclick="addRawMaterial()"
                            class="bg-blue-600 text-white px-4 rounded-r font-semibold hover:bg-blue-700 transition"
                            aria-label="Add selected raw material">
                            Add
                        </button>
                    </div>

                    <!-- Raw Materials Table -->
                    <div id="suggestionGap" style="margin-top: 60px; display: none;"></div>
                    <div class="table-container border border-gray-300 rounded overflow-x-auto mb-4" role="region"
                        aria-labelledby="tableTitle" tabindex="0">
                        <table class="min-w-full divide-y divide-gray-200" aria-describedby="tableTitle">
                            <caption id="tableTitle" class="sr-only">Selected raw materials table</caption>
                            <thead class="bg-gray-100 sticky top-0 z-10">
                                <tr>
                                    <th scope="col" class="px-3 py-2 text-left text-xs font-medium text-gray-700">ID
                                    </th>
                                    <th scope="col" class="px-3 py-2 text-left text-xs font-medium text-gray-700">Raw
                                        Material</th>
                                    <th scope="col" class="px-3 py-2 text-left text-xs font-medium text-gray-700">
                                        Quantity</th>
                                    <th scope="col" class="px-3 py-2 text-left text-xs font-medium text-gray-700">Cost
                                    </th>
                                    <th scope="col" class="px-3 py-2 text-left text-xs font-medium text-gray-700">Total
                                    </th>
                                    <th scope="col" class="px-3 py-2 text-center text-xs font-medium text-gray-700">
                                        Remove</th>
                                </tr>
                            </thead>
                            <tbody id="rawMaterialRows" class="divide-y divide-gray-200 bg-white"></tbody>
                        </table>
                    </div>

                    <!-- Costs Section -->
                    <div class="grid grid-cols-1 md:grid-cols-6 gap-3 md:gap-4 text-gray-800">
                        <label class="col-span-full md:col-span-4 font-semibold md:text-right py-2">Total Cost Of Raw Material</label>
                        <input type="number" id="totalRawCost" readonly value="0"
                            class="col-span-full md:col-span-2 border border-gray-300 rounded px-3 py-2 bg-gray-100"
                            aria-readonly="true" />

                        <label class="col-span-full md:col-span-4 font-semibold md:text-right py-2">Labour Charges</label>
                        <input type="number" id="labourCharge" value="0" min="0" step="0.01"
                            class="col-span-full md:col-span-2 border border-gray-300 rounded px-3 py-2" />

                        <label class="col-span-full md:col-span-4 font-semibold md:text-right py-2">Rent Charges</label>
                        <input type="number" id="rentCharge" value="0" min="0" step="0.01"
                            class="col-span-full md:col-span-2 border border-gray-300 rounded px-3 py-2" />

                        <label class="col-span-full md:col-span-4 font-semibold md:text-right py-2">Electricity Charges</label>
                        <input type="number" id="electricityCharge" value="0" min="0" step="0.01"
                            class="col-span-full md:col-span-2 border border-gray-300 rounded px-3 py-2" />

                        <!-- Dynamic Other Charges -->
                        <div class="col-span-full">
                            <div class="flex items-center justify-between mb-2">
                                <span class="font-semibold text-gray-700">Other Charges</span>
                                <button type="button" onclick="addOtherChargeRow()" class="bg-blue-500 hover:bg-blue-600 text-white text-xs px-3 py-1 rounded transition">
                                    <i class="fas fa-plus me-1"></i> Add Charge
                                </button>
                            </div>
                            <div id="otherChargesContainer"></div>
                        </div>

                        <label class="col-span-full md:col-span-4 font-semibold md:text-right py-2 text-blue-700">Total Cost Of Product</label>
                        <input type="number" id="totalProductCost" readonly value="0"
                            class="col-span-full md:col-span-2 border border-gray-300 rounded px-3 py-2 bg-gray-100 font-bold"
                            aria-readonly="true" />
                    </div>

                    <!-- MRP AND Sale Price -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-6 gap-4 text-gray-800 mt-6">
                        <div class="col-span-full sm:col-span-1 md:col-span-2">
                             <label class="font-semibold block py-2">MRP Of Product</label>
                             <input type="number" id="mrpOfProduct" value="0" min="0" step="0.01"
                                class="w-full border border-gray-300 rounded px-3 py-2" />
                        </div>

                        <div class="col-span-full sm:col-span-1 md:col-span-2">
                             <label class="font-semibold block py-2">Sale Price</label>
                             <input type="number" id="salePrice" value="0" min="0" step="0.01"
                                class="w-full border border-gray-300 rounded px-3 py-2" />
                        </div>

                        <div class="col-span-full sm:col-span-1 md:col-span-2">
                             <label class="font-semibold block py-2">GST Rate (%)</label>
                             <input type="number" id="gstRate" value="0" min="0" step="0.01"
                                class="w-full border border-gray-300 rounded px-3 py-2" />
                        </div>
                    </div>

                    <!-- Profit/Loss -->
                    <div class="grid grid-cols-1 md:grid-cols-6 gap-4 text-gray-800 mt-6">
                        <div class="col-span-full md:col-span-2">
                            <label class="font-semibold block py-2">Profit &amp; Loss</label>
                            <input type="number" id="profitLoss" readonly value="0"
                                class="w-full border border-gray-300 rounded px-3 py-2 bg-gray-100"
                                aria-readonly="true" />
                        </div>
                    </div>

                    <button type="submit"
                        class="bg-green-600 hover:bg-green-700 text-white font-semibold py-3 rounded mt-6 transition"
                        aria-label="Submit product form" name="addProduct">
                        Submit Product
                    </button>
                </form>

                <script>
                    const rawMaterials = <?php 
                        $stmt = $conn->prepare("SELECT id, material, cost, category FROM factory_raw_material WHERE created_for = ? OR created_for = ? ORDER BY material");
                        $stmt->bind_param("ss", $user_name, $factory_identity);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        $raw_mats = [];
                        while ($row = $result->fetch_assoc()) {
                            $raw_mats[] = [
                                'id' => $row['id'],
                                'material' => $row['material'],
                                'cost' => (float)$row['cost'],
                                'category' => $row['category']
                            ];
                        }
                        $stmt->close();
                        echo json_encode($raw_mats);
                    ?>;

                    const rawMaterialRows = document.getElementById("rawMaterialRows");
                    const searchBar = document.getElementById("searchBar");
                    const totalRawCostInput = document.getElementById("totalRawCost");
                    const labourChargeInput = document.getElementById("labourCharge");
                    const rentChargeInput = document.getElementById("rentCharge");
                    const electricityChargeInput = document.getElementById("electricityCharge");
                    const totalProductCostInput = document.getElementById("totalProductCost");
                    const mrpInput = document.getElementById("mrpOfProduct");
                    const salePriceInput = document.getElementById("salePrice");
                    const profitLossInput = document.getElementById("profitLoss");

                    // Dynamic Other Charges
                    let otherChargesList = [];
                    function addOtherChargeRow(name = '', amount = 0) {
                        const idx = otherChargesList.length;
                        otherChargesList.push({ name: name, amount: amount });
                        renderOtherCharges();
                    }
                    function renderOtherCharges() {
                        const container = document.getElementById('otherChargesContainer');
                        container.innerHTML = '';
                        otherChargesList.forEach((oc, idx) => {
                            const div = document.createElement('div');
                            div.className = 'flex gap-2 items-center mb-2';
                            div.innerHTML = `
                                <input type="text" value="${oc.name}" placeholder="Charge Name" data-idx="${idx}" data-field="name"
                                    class="flex-grow border border-gray-300 rounded px-3 py-1.5 text-sm" />
                                <input type="number" value="${oc.amount}" placeholder="Amount" step="0.01" min="0" data-idx="${idx}" data-field="amount"
                                    class="w-32 border border-gray-300 rounded px-3 py-1.5 text-sm" />
                                <button type="button" data-idx="${idx}" class="text-red-500 hover:text-red-700 font-bold text-lg px-2">&times;</button>
                            `;
                            container.appendChild(div);
                        });
                        // Add event listeners
                        container.querySelectorAll('input').forEach(inp => {
                            inp.addEventListener('input', (e) => {
                                const i = e.target.dataset.idx;
                                const f = e.target.dataset.field;
                                if (f === 'amount') {
                                    otherChargesList[i].amount = parseFloat(e.target.value) || 0;
                                } else {
                                    otherChargesList[i].name = e.target.value;
                                }
                                calculateTotals();
                            });
                        });
                        container.querySelectorAll('button').forEach(btn => {
                            btn.addEventListener('click', (e) => {
                                otherChargesList.splice(e.target.dataset.idx, 1);
                                renderOtherCharges();
                                calculateTotals();
                            });
                        });
                        calculateTotals();
                    }
                    function getOtherChargesTotal() {
                        return otherChargesList.reduce((sum, oc) => sum + (parseFloat(oc.amount) || 0), 0);
                    }

                    let selectedRawMaterials = [];

                    function filterRawMaterials() {
                        const query = searchBar.value.trim().toLowerCase();
                        let filtered = rawMaterials.filter((rm) =>
                            rm.material.toLowerCase().includes(query)
                        );
                        if (filtered.length === 1) {
                            searchBar.value = filtered[0].material;
                        }
                    }

                    let selectedMaterialId = null;

                    function addRawMaterial() {
                        let mat = null;
                        
                        // If a specific ID was selected from the dropdown, use that
                        if (selectedMaterialId) {
                            mat = rawMaterials.find(rm => rm.id == selectedMaterialId);
                            selectedMaterialId = null;
                        } else {
                            // Fallback: search by name (picks first match)
                            const query = searchBar.value.trim();
                            if (!query) return;
                            mat = rawMaterials.find(
                                (rm) => rm.material.toLowerCase() === query.toLowerCase()
                            );
                        }
                        
                        if (!mat) {
                            alert("Raw Material not found in list.");
                            return;
                        }
                        // Avoid duplicates by unique ID
                        if (
                            selectedRawMaterials.some(
                                (rm) => rm.id === mat.id
                            )
                        ) {
                            alert("This exact raw material entry is already added. Select the one with a different price/unit if needed.");
                            return;
                        }

                        // Add default quantity 1 and calculate total
                        selectedRawMaterials.push({
                            id: mat.id,
                            material: mat.material,
                            quantity: 1,
                            cost: mat.cost,
                            total: mat.cost * 1,
                        });
                        searchBar.value = "";
                        renderRawMaterials();
                    }

                    // Suggestion list 
                    const rawMaterialSuggestions = document.getElementById("rawMaterialSuggestions");
                    const suggestionGap = document.getElementById("suggestionGap");

                    // Show all suggestions on focus/click
                    searchBar.addEventListener("focus", function () {
                        showSuggestions();
                    });

                    // Also show suggestions on click (for mobile)
                    searchBar.addEventListener("click", function () {
                        showSuggestions();
                    });

                    // On input, filter suggestions
                    searchBar.addEventListener("input", showSuggestions);

                    function showSuggestions() {
                        const query = searchBar.value.trim().toLowerCase();
                        let filtered;
                        if (!query) {
                            // If no query, show all raw materials
                            filtered = rawMaterials;
                        } else {
                            filtered = rawMaterials.filter(rm =>
                                rm.material.toLowerCase().includes(query)
                            );
                        }
                        if (filtered.length === 0) {
                            rawMaterialSuggestions.innerHTML = "<div class='px-3 py-2 text-muted'>No match found</div>";
                            rawMaterialSuggestions.style.display = "block";
                            suggestionGap.style.display = "block";
                            return;
                        }
                        // Sort by match position and alphabetically
                        if (query) {
                            filtered.sort((a, b) => {
                                const posA = a.material.toLowerCase().indexOf(query);
                                const posB = b.material.toLowerCase().indexOf(query);
                                if (posA === posB) {
                                    return a.material.localeCompare(b.material);
                                }
                                return posA - posB;
                            });
                        }
                        // Render suggestions with price info and unique ID
                        rawMaterialSuggestions.innerHTML = filtered.map(rm =>
                            `<div class="px-3 py-2 suggestion-item" style="cursor:pointer;" data-material="${rm.material}" data-id="${rm.id}">
                                <strong>${rm.material}</strong>
                                <small class="text-muted ms-2">₹${parseFloat(rm.cost).toFixed(2)} / ${rm.category || 'N/A'}</small>
                            </div>`
                        ).join("");
                        rawMaterialSuggestions.style.display = "block";
                        suggestionGap.style.display = "block";
                    }

                    // On click, fill searchBar with name and store the ID
                    rawMaterialSuggestions.addEventListener("mousedown", function (e) {
                        // Use mousedown instead of click for better UX
                        const item = e.target.closest(".suggestion-item");
                        if (item) {
                            searchBar.value = item.dataset.material;
                            selectedMaterialId = item.dataset.id;
                            rawMaterialSuggestions.innerHTML = "";
                            rawMaterialSuggestions.style.display = "none";
                            searchBar.focus();
                        }
                    });

                    // Hide suggestions on blur
                    searchBar.addEventListener("blur", function () {
                        setTimeout(() => {
                            rawMaterialSuggestions.style.display = "none";
                            suggestionGap.style.display = "none";
                        }, 200);
                    });

                    // Hide gap when suggestion list is hidden (also after selection)
                    rawMaterialSuggestions.addEventListener("mousedown", function (e) {
                        const item = e.target.closest(".suggestion-item");
                        if (item) {
                            searchBar.value = item.dataset.material;
                            selectedMaterialId = item.dataset.id;
                            rawMaterialSuggestions.innerHTML = "";
                            rawMaterialSuggestions.style.display = "none";
                            suggestionGap.style.display = "none";
                            searchBar.focus();
                            // Optionally, you can auto-add the material here:
                            addRawMaterial();
                        }
                    });

                    function renderRawMaterials() {
                        const activeEl = document.activeElement;
                        const activeIdx = activeEl ? activeEl.dataset.idx : null;
                        const activeField = activeEl ? activeEl.dataset.field : null;

                        rawMaterialRows.innerHTML = "";
                        selectedRawMaterials.forEach((rm, idx) => {
                            const tr = document.createElement("tr");
                            tr.classList.add("hover:bg-gray-50");

                            tr.innerHTML = `
                                <td class="px-3 py-2 align-top whitespace-nowrap">${rm.id}</td>
                                <td class="px-3 py-2 align-top whitespace-normal">${rm.material}</td>
                                <td class="px-3 py-2 align-top">
                                    <input type="number" min="0" step="1" value="${rm.quantity}" data-idx="${idx}" data-field="quantity"
                                        class="w-20 border border-gray-300 rounded px-2 py-1" aria-label="Quantity for ${rm.material}" />
                                </td>
                                <td class="px-3 py-2 align-top">
                                    <input type="number" min="0" step="0.01" value="${rm.cost}" data-idx="${idx}" data-field="cost"
                                        class="w-24 border border-gray-300 rounded px-2 py-1" aria-label="Cost per unit for ${rm.material}" />
                                </td>
                                <td class="px-3 py-2 align-top">${rm.total.toFixed(2)}</td>
                                <td class="px-3 py-2 align-top text-center">
                                    <button type="button" data-idx="${idx}" aria-label="Remove ${rm.material}"
                                        class="text-red-600 hover:text-red-900 font-bold">×</button>
                                </td>
                            `;

                            rawMaterialRows.appendChild(tr);
                        });

                        attachRowEventListeners();
                        calculateTotals();

                        // Restore Focus
                        if (activeIdx !== null && activeField !== null) {
                            const newFocus = rawMaterialRows.querySelector(`input[data-idx="${activeIdx}"][data-field="${activeField}"]`);
                            if (newFocus) {
                                newFocus.focus();
                                // Move cursor to end
                                const val = newFocus.value;
                                newFocus.value = "";
                                newFocus.value = val;
                            }
                        }
                    }

                    function attachRowEventListeners() {
                        // Quantity and Cost input listeners
                        rawMaterialRows.querySelectorAll("input").forEach((input) => {
                            input.addEventListener("input", (e) => {
                                const idx = e.target.dataset.idx;
                                const field = e.target.dataset.field;
                                if (!idx || !field) return;
                                let val = parseFloat(e.target.value);
                                if (isNaN(val) || val < 0) val = 0;
                                selectedRawMaterials[idx][field] = val;

                                // Recalculate total for row
                                selectedRawMaterials[idx].total =
                                    selectedRawMaterials[idx].quantity * selectedRawMaterials[idx].cost;

                                renderRawMaterials();
                            });
                        });

                        // Remove button listeners
                        rawMaterialRows.querySelectorAll("button").forEach((btn) => {
                            btn.addEventListener("click", (e) => {
                                const idx = e.target.dataset.idx;
                                if (idx !== undefined) {
                                    selectedRawMaterials.splice(idx, 1);
                                    renderRawMaterials();
                                }
                            });
                        });
                    }

                    function calculateTotals() {
                        // Sum raw materials total
                        const rawCost = selectedRawMaterials.reduce(
                            (acc, cur) => acc + cur.total,
                            0
                        );

                        totalRawCostInput.value = rawCost.toFixed(2);

                        const labourCharge = parseFloat(labourChargeInput.value) || 0;
                        const rentCharge = parseFloat(rentChargeInput.value) || 0;
                        const electricityCharge = parseFloat(electricityChargeInput.value) || 0;
                        const otherCost = getOtherChargesTotal();
                        const totalProductCost = rawCost + labourCharge + rentCharge + electricityCharge + otherCost;
                        totalProductCostInput.value = totalProductCost.toFixed(2);

                        const mrp = parseFloat(mrpInput.value) || 0;
                        const salePrice = parseFloat(salePriceInput.value) || 0;

                        // Profit & Loss = Sale Price - Total Product Cost
                        const profitLoss = salePrice - totalProductCost;
                        profitLossInput.value = profitLoss.toFixed(2);
                    }

                    labourChargeInput.addEventListener("input", calculateTotals);
                    rentChargeInput.addEventListener("input", calculateTotals);
                    electricityChargeInput.addEventListener("input", calculateTotals);
                    mrpInput.addEventListener("input", calculateTotals);
                    salePriceInput.addEventListener("input", calculateTotals);

                    // Prevent form submission and just alert the details for now
                    document.getElementById("productForm").addEventListener("submit", (e) => {
                        e.preventDefault();
                        const submitBtn = e.target.querySelector('button[type="submit"]');
                        if (submitBtn) submitBtn.disabled = true;

                        const formData = {
                            productName: e.target.productName.value.trim(),
                            category: e.target.category.value.trim(),
                            rawMaterials: selectedRawMaterials,
                            totalRawCost: parseFloat(totalRawCostInput.value),
                            labourCharge: parseFloat(labourChargeInput.value) || 0,
                            rentCharge: parseFloat(rentChargeInput.value) || 0,
                            electricityCharge: parseFloat(electricityChargeInput.value) || 0,
                            otherCharges: otherChargesList,
                            otherCost: getOtherChargesTotal(),
                            totalProductCost: parseFloat(totalProductCostInput.value),
                            mrpOfProduct: parseFloat(mrpInput.value),
                            salePrice: parseFloat(salePriceInput.value),
                            gst_rate: parseFloat(document.getElementById("gstRate").value || 0),
                            profitLoss: parseFloat(profitLossInput.value),
                            default_unit: e.target.default_unit.value.trim() || "PCS",
                            default_pack_size: parseInt(e.target.default_pack_size.value) || 1,
                            whatAction: "add_product",
                        };

                        // Simple validation for product name and category
                        if (!formData.productName) {
                            alert("Please enter Product Name");
                            if (submitBtn) submitBtn.disabled = false;
                            return;
                        }
                        if (!formData.category) {
                            alert("Please enter Category");
                            if (submitBtn) submitBtn.disabled = false;
                            return;
                        }

                        if (formData.rawMaterials.length === 0) {
                            alert("Please add at least one raw material");
                            if (submitBtn) submitBtn.disabled = false;
                            return;
                        }

                        fetch("inventory.php", {
                            method: "POST",
                            headers: { "Content-Type": "application/json" },
                            body: JSON.stringify(formData)
                        })
                        .then(res => res.json())
                        .then(data => {
                            if (data.status === "success") {
                                alert(data.message);
                                location.reload();
                            } else {
                                alert("Error: " + data.message);
                                if (submitBtn) submitBtn.disabled = false;
                            }
                        })
                        .catch(err => {
                            console.error(err);
                            alert("Critical Error: Could not connect to server or response is invalid.");
                            if (submitBtn) submitBtn.disabled = false;
                        });
                    });

                    // Initial render empty
                    renderRawMaterials();
                </script>
            </div>
        </div>
    </div>

    <?php
    // Get names for Add expense form dropdown
    $addedbySql = "SELECT DISTINCT addedBy FROM factory_expenses ORDER BY addedBy";
    $addedbyResult = $conn->query($addedbySql);
    $added = [];
    if ($addedbyResult->num_rows > 0) {
        while ($row = $addedbyResult->fetch_assoc()) {
            $added[] = $row['addedBy'];
        }
    }
    ?>

    <!-- Add Stock Form -->
    <div class="modal fade" id="addStock" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content border-0 shadow" style="border-radius: 20px;">
                <div class="modal-header border-0 pb-0 pe-4 pt-4">
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="stockForm" class="p-4 pt-0" novalidate>
                    <div class="text-center mb-4">
                        <div class="bg-primary bg-opacity-10 rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width: 60px; height: 60px;">
                            <i class="fas fa-boxes-stacked text-primary fa-2x"></i>
                        </div>
                        <h2 class="fw-bold">Add Stock Entry</h2>
                        <p class="text-muted">Record new inventory production</p>
                    </div>

                    <div class="row g-4">
                        <!-- Product Selection -->
                        <div class="col-md-6">
                            <div class="form-floating mb-3">
                                <select id="productSelect" class="form-select border-0 bg-light" style="border-radius: 12px;" required>
                                    <option value="" disabled selected>Select a product</option>
                                    <?php
                                    $stmt = $conn->prepare("SELECT * FROM factory_product WHERE (created_for = ? OR created_for = ?)");
                                    $stmt->bind_param("ss", $user_name, $factory_identity);
                                    $stmt->execute();
                                    $result = $stmt->get_result();
                                    if ($result->num_rows > 0) {
                                        while ($row = $result->fetch_assoc()) {
                                            $productName = $row['productName'];
                                            $category = $row['category'];
                                            $manufacturing = $row['product_total_cost'];

                                            // Fetch latest stock and value
                                            $stockSql = "SELECT quantity as prevstock, value as prevvalue 
                                                FROM factory_stock 
                                                WHERE item_name = ? AND (created_for = ? OR created_for = ?) 
                                                ORDER BY record_date DESC, stock_id DESC LIMIT 1";
                                            $innerStmt = $conn->prepare($stockSql);
                                            $innerStmt->bind_param("sss", $productName, $user_name, $factory_identity);
                                            $innerStmt->execute();
                                            $stockRow = $innerStmt->get_result()->fetch_assoc();
                                            $prevstock = $stockRow['prevstock'] ?? 0;
                                            $prevvalue = $stockRow['prevvalue'] ?? 0;
                                            $innerStmt->close();

                                            $rawCost = $row['raw_material_total_cost'];
                                            $totalCost = $row['product_total_cost'];

                                            echo '<option value="' . htmlspecialchars($productName) . '" 
                                                data-category="' . htmlspecialchars($category) . '" 
                                                data-manufacturing="' . htmlspecialchars($manufacturing) . '" 
                                                data-prevstock="' . htmlspecialchars($prevstock) . '" 
                                                data-prevvalue="' . htmlspecialchars($prevvalue) . '"
                                                data-unit="' . htmlspecialchars($row['default_unit'] ?: 'PCS') . '"
                                                data-pack-size="' . htmlspecialchars($row['default_pack_size'] ?: 1) . '"
                                                data-selling-price="' . htmlspecialchars($row['selling_price'] ?? 0) . '"
                                                data-gst="' . htmlspecialchars($row['gst_rate'] ?? 0) . '">'
                                                . htmlspecialchars($productName) . ' [Raw: ₹' . number_format($rawCost, 2) . ' | Total: ₹' . number_format($totalCost, 2) . ']</option>';
                                        }
                                    }
                                    $stmt->close();
                                    ?>
                                </select>
                                <label for="productSelect">Select Product</label>
                            </div>
                        </div>

                        <!-- Quantity and Packing -->
                        <div class="col-md-6">
                            <div class="form-floating mb-3">
                                <input type="number" id="quantityInput" class="form-control border-0 bg-light font-bold text-primary" style="border-radius: 12px; font-size: 1.2rem;" placeholder="Qty" min="0" required>
                                <label for="quantityInput">Quantity (In Peti/Packs)</label>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-floating mb-3">
                                <input type="text" id="pack_unit" class="form-control border-0 bg-light" style="border-radius: 12px;" placeholder="Box/Bundle" required>
                                <label for="pack_unit">Packing Unit</label>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-floating mb-3">
                                <input type="number" id="units_per_pack" class="form-control border-0 bg-light" style="border-radius: 12px;" placeholder="Size" min="1" required>
                                <label for="units_per_pack">Units per Pack</label>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-floating mb-3">
                                <input type="number" id="totalStock" class="form-control border-0 bg-primary bg-opacity-10 text-primary fw-bold" style="border-radius: 12px;" placeholder="Total" readonly>
                                <label for="totalStock">Quantity (In Units)</label>
                            </div>
                        </div>

                        <!-- Costs & Values -->
                        <div class="col-md-12">
                            <hr class="my-2 border-light">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <div class="form-floating">
                                        <input type="number" step="any" id="saleValueTotal" class="form-control border-0 bg-light" style="border-radius: 12px;" value="0" required>
                                        <label>Total Sale Value (₹)</label>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-floating">
                                        <input type="number" step="any" id="totalManufacturingCost" class="form-control border-0 bg-light" style="border-radius: 12px;" value="0" required>
                                        <label>Production Cost (₹)</label>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-floating">
                                        <select class="form-select border-0 bg-light" id="Status" style="border-radius: 12px;" required>
                                            <option value="In stock">In stock</option>
                                            <option value="Low stock">Low stock</option>
                                            <option value="Out of stock">Out of stock</option>
                                        </select>
                                        <label>Stock Status</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Hidden / Auto Fill Background data -->
                        <div class="col-12 d-none">
                            <input type="text" id="Category">
                            <input type="number" id="manufacturingCostPiece">
                            <input type="number" id="previousStock">
                            <input type="number" id="previousStockValue">
                            <input type="number" id="totalStockValue">
                            <input type="number" id="saleValuePiece">
                            <input type="number" id="avgPreviousSale">
                            <input type="number" id="avgCurrentSale">
                            <input type="number" id="avgNewSale">
                        </div>
                    </div>

                    <div class="mt-5 mb-2">
                        <button type="submit" class="btn btn-primary w-100 py-3 shadow-sm border-0" style="border-radius: 15px; background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);" name="addStock">
                            <i class="fas fa-check-circle me-2"></i> Submit Stock to Inventory
                        </button>
                    </div>
                </form>

                <script>
                    const inventoryProductSelect = document.getElementById('productSelect');
                    const inventoryQtyInput = document.getElementById('quantityInput');
                    const inventoryPackUnitInput = document.getElementById('pack_unit');
                    const inventoryUnitsPerPackInput = document.getElementById('units_per_pack');
                    const inventoryTotalPiecesInput = document.getElementById('totalStock'); 
                    
                    const inventoryCategoryInput = document.getElementById('Category');
                    const inventoryStatusInput = document.getElementById('Status');
                    const inventorySaleValueTotal = document.getElementById('saleValueTotal');
                    const inventoryTotalManufacturingCost = document.getElementById('totalManufacturingCost');
                    const inventoryManufacturingCostPiece = document.getElementById('manufacturingCostPiece');
                    const inventoryPreviousStock = document.getElementById('previousStock');
                    const inventoryPreviousStockValue = document.getElementById('previousStockValue');
                    const inventoryTotalStockValue = document.getElementById('totalStockValue');

                    function resetAutoFillFields() {
                        inventoryCategoryInput.value = '';
                        inventoryStatusInput.value = 'In stock';
                        inventoryPreviousStock.value = 0;
                        inventoryPreviousStockValue.value = 0;
                        inventoryManufacturingCostPiece.value = 0;
                        inventoryTotalPiecesInput.value = 0;
                        inventoryTotalStockValue.value = 0;
                        inventoryPackUnitInput.value = '';
                        inventoryUnitsPerPackInput.value = 1;
                    }

                    function fillProductAutoFillValues() {
                        if (!inventoryProductSelect.value) {
                            resetAutoFillFields();
                            return;
                        }
                        const selectedOption = inventoryProductSelect.options[inventoryProductSelect.selectedIndex];
                        inventoryCategoryInput.value = selectedOption.getAttribute('data-category') || '';
                        inventoryManufacturingCostPiece.value = selectedOption.getAttribute('data-manufacturing') || 0;
                        inventoryPreviousStock.value = selectedOption.getAttribute('data-prevstock') || 0;
                        inventoryPreviousStockValue.value = selectedOption.getAttribute('data-prevvalue') || 0;
                        inventoryPackUnitInput.value = selectedOption.getAttribute('data-unit') || 'PCS';
                        inventoryUnitsPerPackInput.value = selectedOption.getAttribute('data-pack-size') || 1;
                        
                        // Store selling price for calculation
                        const sellingPrice = selectedOption.getAttribute('data-selling-price') || 0;
                        const qty = parseFloat(inventoryQtyInput.value) || 0;
                        const unitsPerPack = parseInt(inventoryUnitsPerPackInput.value) || 1;
                        inventorySaleValueTotal.value = (sellingPrice * qty * unitsPerPack).toFixed(2);

                        calculateAutoFields();
                    }

                    function calculateAutoFields() {
                        const qty = parseFloat(inventoryQtyInput.value) || 0;
                        const unitsPerPack = parseInt(inventoryUnitsPerPackInput.value) || 1;
                        const manufacturingCostUnit = parseFloat(inventoryManufacturingCostPiece.value) || 0;
                        
                        // Total pieces = quantity * units per pack
                        const totalPieces = qty * unitsPerPack;
                        inventoryTotalPiecesInput.value = totalPieces;

                        // Total manufacturing cost = cost per unit * total pieces
                        inventoryTotalManufacturingCost.value = (manufacturingCostUnit * totalPieces).toFixed(2);
                        
                        // Total value (sale)
                        const selectedOption = inventoryProductSelect.options[inventoryProductSelect.selectedIndex];
                        if (selectedOption && inventoryProductSelect.value) {
                            const sellingPrice = parseFloat(selectedOption.getAttribute('data-selling-price')) || 0;
                            inventorySaleValueTotal.value = (sellingPrice * totalPieces).toFixed(2);
                        }

                        const prevStockVal = parseFloat(inventoryPreviousStockValue.value) || 0;
                        const saleAmount = parseFloat(inventorySaleValueTotal.value) || 0;
                        inventoryTotalStockValue.value = (prevStockVal + saleAmount).toFixed(2);
                    }

                    inventoryProductSelect.addEventListener('change', fillProductAutoFillValues);
                    inventoryQtyInput.addEventListener('input', calculateAutoFields);
                    inventoryUnitsPerPackInput.addEventListener('input', calculateAutoFields);
                    inventorySaleValueTotal.addEventListener('input', calculateAutoFields);

                    document.getElementById("stockForm").addEventListener("submit", function (e) {
                        e.preventDefault();
                        const submitBtn = e.target.querySelector('button[type="submit"]');
                        if (submitBtn) submitBtn.disabled = true;

                        const formData = {
                            productName: inventoryProductSelect.value,
                            category: inventoryCategoryInput.value,
                            quantity: parseFloat(inventoryQtyInput.value), // Bulk Quantity (Packs/Peti)
                            saleValueTotal: parseFloat(inventorySaleValueTotal.value),
                            totalStock: parseFloat(inventoryTotalPiecesInput.value), // Total pieces
                            totalStockValue: parseFloat(inventoryTotalStockValue.value),
                            status: inventoryStatusInput.value,
                            pack_unit: inventoryPackUnitInput.value,
                            units_per_pack: parseInt(inventoryUnitsPerPackInput.value),
                            whatAction: "add_stock"
                        };

                        fetch("inventory.php", {
                            method: "POST",
                            headers: { "Content-Type": "application/json" },
                            body: JSON.stringify(formData)
                        })
                        .then(res => res.json())
                        .then(data => {
                            if (data.status === "success") {
                                alert(data.message);
                                location.reload();
                            } else {
                                alert("Error: " + data.message);
                                if (submitBtn) submitBtn.disabled = false;
                            }
                        })
                        .catch(err => {
                            console.error(err);
                            alert("Submission failed.");
                            if (submitBtn) submitBtn.disabled = false;
                        });
                    });
                </script>
            </div>
        </div>
    </div>


    <!-- Form Processing -->
    <?php
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['addStockSubmit'])) {
        // Prioritize custom inputs if provided
        $item_name = !empty($_POST['customItemName']) ? $conn->real_escape_string($_POST['customItemName']) : $conn->real_escape_string($_POST['itemName']);
        $category = !empty($_POST['customCategory']) ? $conn->real_escape_string($_POST['customCategory']) : $conn->real_escape_string($_POST['category']);
        $quantity = intval($_POST['quantity']);
        $value = floatval($_POST['value']);
        $record_date = date('Y-m-d');
        $status = $conn->real_escape_string($_POST['Status']);

        // Validate inputs
        if (empty($item_name) || empty($category)) {
            echo "<script>alert('Please select or enter an item name and category.');</script>";
        } else {

        $stmt = $conn->prepare("SELECT stock_id FROM factory_stock WHERE created_for = ? ORDER BY stock_id DESC LIMIT 1 FOR UPDATE");
        $stmt->bind_param("s", $user_name);
        $stmt->execute();
        $resultId = $stmt->get_result();
        $newStockId = ($resultId && $rowId = $resultId->fetch_assoc()) ? intval($rowId['stock_id']) + 1 : 1;
        $stmt->close();

        $insertSql = "INSERT INTO factory_stock (stock_id, item_name, category, quantity, value, status, record_date, created_by, created_for) 
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmtInsert = $conn->prepare($insertSql);
        $stmtInsert->bind_param("issddssss", $newStockId, $item_name, $category, $quantity, $value, $status, $record_date, $user_name, $user_name);
        if ($stmtInsert->execute()) {

                $conn->commit();
                $stmtInsert->close();

                echo "<script>alert('Stock added successfully!'); window.location.href=window.location.href;</script>";
            } else {
                echo "<script>alert('Error adding stock: " . $conn->error . "');</script>";
            }
        }
    }
    ?>

    <!-- Charts -->
    <div class="chart-container">
        <div class="chart-box">
            <h3>Stock Value by Category</h3>
            <div style="position: relative; width: 100%; max-width: 300px; margin: 0 auto;">
                <canvas id="pieChart"></canvas>
            </div>
        </div>
        <div class="chart-box">
            <h3>Stock Value Trend (Last 6 Months)</h3>
            <canvas id="lineChart"></canvas>
        </div>
    </div>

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
        $hasDeletePermission = is_array($permissions) && in_array('Delete', $permissions);
    }
    $stmt->close();
    ?>

    <!-- Stock Table -->

    <div class="col-md-12 card p-3 shadow-sm my-4 table-responsive">
        <div id="inventoryStockSection">
            <div class="container-fluid d-flex justify-content-between align-items-center">
                <div class="justify-content-start">
                    <h1>Current Stock</h1>
                </div>
                <div class="justify-content-end">
                    <a href="factory_dashboard.php?page=inventory&view=<?php echo isset($_GET['view']) && $_GET['view'] === 'all' ? 'none' : 'all'; ?>"
                        class="btn btn-outline-primary">
                        <?php echo isset($_GET['view']) && $_GET['view'] === 'all' ? 'Show Less' : 'View All'; ?>
                    </a>
                </div>
            </div>

            <table id="stockTableSync" class="table table-bordered table-hover align-middle">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Record Date</th>
                        <th>Item Name</th>
                        <th>Category</th>
                        <th>Quantity (Bulk)</th>
                        <th>Total Units</th>
                        <th>Total Sale Value</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    // Adjust SQL query to limit to 5 or show all
                    $limit = (isset($_GET['view']) && $_GET['view'] === 'all') ? 999999 : 5;
                    $sql = "SELECT s.*, p.selling_price, p.default_unit 
                            FROM factory_stock s
                            LEFT JOIN factory_product p ON s.item_name = p.productName AND s.created_for = p.created_for
                            WHERE (s.created_for = ? OR s.created_for = ?) 
                            ORDER BY s.stock_id DESC LIMIT ?";
                    $stmt = $conn->prepare($sql);
                    $stmt->bind_param("ssi", $user_name, $factory_identity, $limit);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    $stockModalsHtml = '';
                    $grandTotalValue = 0;

                    if ($result->num_rows > 0) {
                        while ($row = $result->fetch_assoc()) {
                            $status = htmlspecialchars($row['status']);
                            $id = htmlspecialchars($row['stock_id']);

                            $unitsPerPack = intval($row['units_per_pack'] ?: 1);
                            $totalUnits = intval($row['quantity']) * $unitsPerPack;
                            $unitPrice = floatval($row['selling_price'] ?? 0);
                            $rowValue = $totalUnits * $unitPrice;
                            $grandTotalValue += $rowValue;

                            echo "<tr>
                                <td>" . htmlspecialchars($row['stock_id']) . "</td>
                                <td>" . htmlspecialchars($row['record_date']) . "</td>
                                <td>" . htmlspecialchars($row['item_name']) . "</td>
                                <td>" . htmlspecialchars($row['category']) . "</td>
                                <td>" . htmlspecialchars($row['quantity']) . " " . htmlspecialchars($row['pack_unit'] ?: 'PCS') . "</td>
                                <td>" . $totalUnits . " " . htmlspecialchars($row['default_unit'] ?: 'PCS') . "</td>
                                <td>₹" . number_format($rowValue, 2) . "</td>";
                            echo "<td>";
                            $statusLower = strtolower($status);
                            if ($statusLower == 'in stock') {
                                echo '<span class="badge rounded-pill" style="background-color: #198754; color: white; padding: 8px 16px;">In Stock</span>';
                            } elseif ($statusLower == 'low stock') {
                                echo '<span class="badge rounded-pill" style="background-color: #ffc107; color: white; padding: 8px 16px;">Low Stock</span>';
                            } elseif ($statusLower == 'out of stock') {
                                echo '<span class="badge rounded-pill" style="background-color: #dc3545; color: white; padding: 8px 16px;">Out of Stock</span>';
                            } else {
                                echo '<span class="badge rounded-pill bg-secondary" style="padding: 8px 16px;">' . $status . '</span>';
                            }
                            echo "</td>";
                            
                            echo '<td><div class="d-flex gap-2">';
                            
                            $stockJson = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
                            echo '<button type="button" class="btn btn-outline-primary btn-sm" onclick=\'openEditStockModal(' . $stockJson . ')\'>
                                <i class="fa-regular fa-pen-to-square"></i> Edit
                            </button>';

                            if ($hasDeletePermission) {
                                echo "<form method='post' action='' onsubmit='return confirm(\"Are you sure you want to delete this stock item?\");'>
                                        <input type='hidden' name='stock_id' value='" . htmlspecialchars($row['stock_id']) . "'>
                                        <button type='submit' name='deleteStock' class='btn btn-danger btn-sm'>
                                            <i class='fa-solid fa-trash'></i> Delete
                                        </button>
                                      </form>";
                            }
                            echo "</div></td>";
                            echo "</tr>";


                        }
                    }
                    $stmt->close();
                    ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Product Table -->

    <div class="col-md-12 card p-3 shadow-sm my-4 table-responsive">
        <div id="inventoryProductSection">
            <div class="container-fluid d-flex justify-content-between align-items-center">
                <div class="justify-content-start">
                    <h1>Product Table</h1>
                </div>
            </div>

            <table id="productTableSync" class="table table-bordered table-hover align-middle">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Product Name</th>
                        <th>Category</th>
                        <th>Raw Material</th>
                        <th>Total Raw Cost</th>
                        <th>Labour</th>
                        <th>Rent</th>
                        <th>Elec.</th>
                        <th>Other</th>
                        <th>Total Cost</th>
                        <th>MRP</th>
                        <th>Sales</th>
                        <th>GST %</th>
                        <th>Profit/Loss</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $sql = "SELECT * FROM factory_product WHERE (created_for = ? OR created_for = ?) ORDER BY id DESC";
                    $stmt = $conn->prepare($sql);
                    $stmt->bind_param("ss", $user_name, $factory_identity);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    $productModalsHtml = '';

                    if ($result->num_rows > 0) {
                        while ($row = $result->fetch_assoc()) {
                            $id = htmlspecialchars($row['id']);
                            echo "<tr>";
                            echo "<td>" . $id . "</td>";
                            echo "<td>" . htmlspecialchars($row['productName']) . "</td>";
                            echo "<td>" . htmlspecialchars($row['category']) . "</td>";
                            // Raw Materials (nested table)
                            $rawMaterialsArr = json_decode($row['raw_materials'], true);
                            echo "<td>";
                            if (is_array($rawMaterialsArr) && count($rawMaterialsArr) > 0) {
                                echo "<table class='table table-sm mb-0'>";
                                echo "<tr><th>ID</th><th>Material</th><th>Qty</th><th>Cost</th><th>Total</th></tr>";
                                foreach ($rawMaterialsArr as $rm) {
                                    echo "<tr>
                                    <td>" . htmlspecialchars($rm['id']) . "</td>
                                    <td>" . htmlspecialchars($rm['material']) . "</td>
                                    <td>" . htmlspecialchars($rm['quantity']) . "</td>
                                    <td>₹" . htmlspecialchars($rm['cost']) . "</td>
                                    <td>₹" . htmlspecialchars($rm['total']) . "</td>
                                </tr>";
                                }
                                echo "</table>";
                            } else {
                                echo "-";
                            }
                            echo "</td>";

                            echo "<td>₹" . number_format($row['raw_material_total_cost'], 2) . "</td>";
                            echo "<td>₹" . number_format($row['labour_charge'] ?? 0, 2) . "</td>";
                            echo "<td>₹" . number_format($row['rent_charge'] ?? 0, 2) . "</td>";
                            echo "<td>₹" . number_format($row['electricity_charge'] ?? 0, 2) . "</td>";
                            echo "<td>₹" . number_format($row['other_cost'], 2) . "</td>";
                            echo "<td>₹" . number_format($row['product_total_cost'], 2) . "</td>";
                            echo "<td>₹" . number_format($row['mrp'], 2) . "</td>";
                            echo "<td>₹" . number_format($row['selling_price'], 2) . "</td>";
                            echo "<td>" . number_format($row['gst_rate'] ?? 0, 2) . "%</td>";
                            echo "<td>₹" . number_format($row['profitLoss'], 2) . "</td>";

                            echo '<td><div class="d-flex gap-2">';
                            
                            // Edit Product Button
                            $productJson = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
                            echo '<button type="button" class="btn btn-outline-primary btn-sm" onclick=\'openEditProductModal(' . $productJson . ')\'>
                                <i class="fa-regular fa-pen-to-square"></i> Edit
                            </button>';

                            if ($hasDeletePermission) {
                                echo "<form method='post' action='' onsubmit='return confirm(\"Are you sure you want to delete this product?\");'>
                                    <input type='hidden' name='product_id' value='" . htmlspecialchars($row['id']) . "'>
                                    <button type='submit' name='deleteProduct' class='btn btn-danger btn-sm'>
                                        <i class='fa-solid fa-trash'></i> Delete
                                    </button>
                                </form>";
                            }
                            echo "</div></td>";
                            echo "</tr>";

                        }
                    }
                    $stmt->close();
                    ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Universal Edit Product Modal -->
    <div class="modal fade" id="universalEditProductModal" tabindex="-1" aria-hidden="true" style="z-index: 1060;">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fa-solid fa-pen-to-square me-2"></i>Edit Product Details</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <form id="editProductForm">
                        <input type="hidden" id="editProductId">
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label font-semibold">Product Name</label>
                                <input type="text" id="editProductName" class="form-control" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label font-semibold">Category</label>
                                <input type="text" id="editCategory" class="form-control" required>
                            </div>
                            <div class="col-md-2 mb-3">
                                <label class="form-label font-semibold">Base Unit (e.g. PCS)</label>
                                <input type="text" id="editDefaultUnit" class="form-control" placeholder="e.g. PCS">
                            </div>
                            <div class="col-md-2 mb-3">
                                <label class="form-label font-semibold">Units/Box (e.g. 12)</label>
                                <input type="number" id="editDefaultPackSize" class="form-control" value="1">
                            </div>
                        </div>

                        <div class="mt-4 border-t pt-4">
                            <h6 class="font-bold mb-3">Raw Materials & Composition</h6>
                            <div class="flex mb-3 position-relative">
                                <input type="search" id="editSearchBar" placeholder="Search raw material to add..."
                                    class="flex-grow border border-gray-300 rounded-l px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-600" />
                                <div id="editRawMaterialSuggestions"
                                    class="border border-gray-300 rounded bg-white shadow position-absolute"
                                    style="max-height:180px; overflow-y:auto; width:100%; left:0; top:100%; display:none; z-index: 2000;">
                                </div>
                                <button type="button" onclick="editAddRawMaterial()"
                                    class="bg-blue-600 text-white px-4 rounded-r font-semibold hover:bg-blue-700 transition">
                                    Add
                                </button>
                            </div>
                            <div id="editSuggestionGap" style="margin-top: 60px; display: none;"></div>

                            <div class="table-responsive border border-gray-300 rounded mb-4">
                                <table class="table table-bordered table-sm mb-0">
                                    <thead class="bg-light">
                                        <tr>
                                            <th>ID</th>
                                            <th>Material</th>
                                            <th style="width: 120px;">Quantity</th>
                                            <th style="width: 120px;">Cost (₹)</th>
                                            <th>Total (₹)</th>
                                            <th class="text-center">Remove</th>
                                        </tr>
                                    </thead>
                                    <tbody id="editRawMaterialRows"></tbody>
                                </table>
                            </div>
                        </div>

                        <div class="row mt-4">
                            <div class="col-md-6">
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-semibold text-end">Total Raw Cost:</label>
                                    <div class="col-sm-5"><input type="number" id="editTotalRawCost" class="form-control bg-gray-100" readonly></div>
                                </div>
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-semibold text-end">Labour Charge:</label>
                                    <div class="col-sm-5"><input type="number" id="editLabourCharge" class="form-control" step="0.01"></div>
                                </div>
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-semibold text-end">Rent Charge:</label>
                                    <div class="col-sm-5"><input type="number" id="editRentCharge" class="form-control" step="0.01"></div>
                                </div>
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-semibold text-end">Electricity Charge:</label>
                                    <div class="col-sm-5"><input type="number" id="editElectricityCharge" class="form-control" step="0.01"></div>
                                </div>
                                <div id="editOtherChargesWrapper" class="mb-3 border rounded p-2 bg-light">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <small class="fw-bold">Other Charges Breakdown</small>
                                        <button type="button" onclick="addEditOtherChargeRow()" class="btn btn-sm btn-primary py-0 px-2">+ Add</button>
                                    </div>
                                    <div id="editOtherChargesContainer"></div>
                                </div>
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-bold text-end text-primary">Total Product Cost:</label>
                                    <div class="col-sm-5"><input type="number" id="editTotalProductCost" class="form-control bg-blue-50 font-bold border-primary" readonly></div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-semibold text-end">MRP:</label>
                                    <div class="col-sm-5"><input type="number" id="editMrp" class="form-control" step="0.01"></div>
                                </div>
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-semibold text-end">Sale Price:</label>
                                    <div class="col-sm-5"><input type="number" id="editSalePrice" class="form-control" step="0.01"></div>
                                </div>
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-semibold text-end">GST Rate (%):</label>
                                    <div class="col-sm-5"><input type="number" id="editGstRate" class="form-control" step="0.01"></div>
                                </div>
                                <div class="row mb-2">
                                    <label class="col-sm-7 col-form-label font-bold text-end">Profit/Loss:</label>
                                    <div class="col-sm-5"><input type="number" id="editProfitLoss" class="form-control bg-gray-100 font-bold" readonly></div>
                                </div>
                            </div>
                        </div>

                        <div class="text-end mt-4">
                            <button type="button" class="btn btn-secondary me-2" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary px-4">Update Product</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Universal Edit Stock Modal -->
    <div class="modal fade" id="universalEditStockModal" tabindex="-1" aria-hidden="true" style="z-index: 1060;">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content border-0 shadow" style="border-radius: 20px;">
                <div class="modal-header border-0 pb-0 pe-4 pt-4">
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="editStockForm" class="p-4 pt-0">
                    <input type="hidden" id="editStockId">
                    <div class="text-center mb-4">
                        <div class="bg-primary bg-opacity-10 rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width: 60px; height: 60px;">
                            <i class="fas fa-boxes-stacked text-primary fa-2x"></i>
                        </div>
                        <h2 class="fw-bold">Edit Stock Entry</h2>
                        <p class="text-muted">Modify existing inventory production record</p>
                    </div>

                    <div class="row g-4">
                        <div class="col-md-6">
                            <div class="form-floating mb-3">
                                <select id="editStockProductSelect" class="form-select border-0 bg-light" style="border-radius: 12px;" required>
                                    <option value="" disabled selected>Select a product</option>
                                    <?php
                                    $stmt = $conn->prepare("SELECT * FROM factory_product WHERE (created_for = ? OR created_for = ?)");
                                    $stmt->bind_param("ss", $user_name, $factory_identity);
                                    $stmt->execute();
                                    $result = $stmt->get_result();
                                    if ($result->num_rows > 0) {
                                        while ($row = $result->fetch_assoc()) {
                                            $rawCost = $row['raw_material_total_cost'];
                                            $totalCost = $row['product_total_cost'];
                                            echo '<option value="' . htmlspecialchars($row['productName']) . '" 
                                                data-category="' . htmlspecialchars($row['category']) . '" 
                                                data-manufacturing="' . htmlspecialchars($row['product_total_cost']) . '" 
                                                data-unit="' . htmlspecialchars($row['default_unit'] ?: 'PCS') . '"
                                                data-pack-size="' . htmlspecialchars($row['default_pack_size'] ?: 1) . '"
                                                data-selling-price="' . htmlspecialchars($row['selling_price'] ?? 0) . '">'
                                                . htmlspecialchars($row['productName']) . ' [Raw: ₹' . number_format($rawCost, 2) . ' | Total: ₹' . number_format($totalCost, 2) . ']</option>';
                                        }
                                    }
                                    $stmt->close();
                                    ?>
                                </select>
                                <label>Select Product</label>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-floating mb-3">
                                <input type="number" id="editStockQtyInput" class="form-control border-0 bg-light font-bold text-primary" style="border-radius: 12px; font-size: 1.2rem;" placeholder="Qty" min="0" required>
                                <label>Quantity (In Peti/Packs)</label>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-floating mb-3">
                                <input type="text" id="editStockPackUnit" class="form-control border-0 bg-light" style="border-radius: 12px;" placeholder="Box/Bundle" required>
                                <label>Packing Unit</label>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-floating mb-3">
                                <input type="number" id="editStockUnitsPerPack" class="form-control border-0 bg-light" style="border-radius: 12px;" placeholder="Size" min="1" required>
                                <label>Units per Pack</label>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-floating mb-3">
                                <input type="number" id="editStockTotalPieces" class="form-control border-0 bg-primary bg-opacity-10 text-primary fw-bold" style="border-radius: 12px;" placeholder="Total" readonly>
                                <label>Quantity (In Units)</label>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <div class="form-floating">
                                        <input type="number" step="any" id="editStockSaleValueTotal" class="form-control border-0 bg-light" style="border-radius: 12px;" value="0" required>
                                        <label>Total Sale Value (₹)</label>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-floating">
                                        <input type="text" id="editStockCategory" class="form-control border-0 bg-light" style="border-radius: 12px;" required>
                                        <label>Category</label>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-floating">
                                        <select class="form-select border-0 bg-light" id="editStockStatus" style="border-radius: 12px;" required>
                                            <option value="In stock">In stock</option>
                                            <option value="Low stock">Low stock</option>
                                            <option value="Out of stock">Out of stock</option>
                                        </select>
                                        <label>Stock Status</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mt-5 mb-2">
                        <button type="submit" class="btn btn-primary w-100 py-3 shadow-sm border-0" style="border-radius: 15px; background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);">
                            <i class="fas fa-check-circle me-2"></i> Update Stock Entry
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Output accumulated Modals right before handler scripts -->

    <?php if(!empty($stockModalsHtml)) echo $stockModalsHtml; ?>
    <?php if(!empty($productModalsHtml)) echo $productModalsHtml; ?>

    <?php
    // Edit Stock Handler
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['editStock'])) {
        $stock_id = $conn->real_escape_string($_POST['stock_id']);
        $category = $conn->real_escape_string($_POST['category']);
        $status = $conn->real_escape_string($_POST['status']);

        $updateSql = "UPDATE factory_stock SET category = ?, status = ? WHERE stock_id = ? AND (created_for = ? OR created_for = ?)";
        $stmt = $conn->prepare($updateSql);
        $stmt->bind_param("sssss", $category, $status, $stock_id, $user_name, $factory_identity);
        if ($stmt->execute()) {
            echo "<script>alert('Stock item updated successfully!'); window.location.href=window.location.href;</script>";
        } else {
            echo "<script>alert('Error updating stock: " . $conn->error . "');</script>";
        }
        $stmt->close();
    }

    // Delete Product Handler
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteProduct']) && $hasDeletePermission) {
        $product_id = $conn->real_escape_string($_POST['product_id']);

        // Prepare and execute delete query
        $deleteSql = "DELETE FROM factory_product WHERE id = ? AND (created_for = ? OR created_for = ?)";
        $stmt = $conn->prepare($deleteSql);
        $stmt->bind_param("sss", $product_id, $user_name, $factory_identity);

        if ($stmt->execute()) {
            echo "<script>alert('Product deleted successfully!'); window.location.href=window.location.href;</script>";
        } else {
            echo "<script>alert('Error deleting product: " . $conn->error . "');</script>";
        }

        $stmt->close();
    }
    ?>

    <!-- Check low stock -->
    <?php
    $low_stock_items = [];

    // $query = $conn->prepare("SELECT item_name, quantity, status FROM factory_stock WHERE created_for = '$user_name' AND status IN ('Low Stock', 'Out of Stock')");
    $query = $conn->prepare("SELECT fs.item_name, fs.quantity, fs.status
        FROM factory_stock fs
        JOIN (
            SELECT item_name, MAX(CONCAT(record_date, LPAD(stock_id, 10, '0'))) AS latest_key
            FROM factory_stock
            WHERE status IN ('Low Stock', 'Out of Stock')
            AND created_by = ?
            GROUP BY item_name
        ) latest
            ON CONCAT(fs.record_date, LPAD(fs.stock_id, 10, '0')) = latest.latest_key
        WHERE fs.status IN ('Low Stock', 'Out of Stock')
        AND fs.created_for = ?");
    $query->bind_param("ss", $user_name, $user_name);
    $query->execute();
    $result = $query->get_result();

    while ($row = $result->fetch_assoc()) {

        if ($row['status'] === 'Out of Stock') {
            $level = 'Critical';
        } else {
            $level = 'Low';
        }

        $low_stock_items[] = [
            'item' => $row['item_name'],
            'stock' => $row['quantity'], // e.g. '5 rolls'
            'level' => $level
        ];
    }

    $query->close();
    ?>

    <?php
            if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteStock']) && $hasDeletePermission) {
                $stock_id = $conn->real_escape_string($_POST['stock_id']);
                $productName = $conn->real_escape_string($_POST['item_name']);
                $quantity = floatval($_POST['quantity']);

                // Prepare and execute delete query
                $deleteSql = "DELETE FROM factory_stock WHERE stock_id = ? AND created_for = ?";
                $stmt = $conn->prepare($deleteSql);
                $stmt->bind_param("ss", $stock_id, $user_name);

                if ($stmt->execute()) {
                    // 1. Get product's raw materials from factory_product table
                    $productSql = "SELECT raw_materials FROM factory_product WHERE productName = ? AND created_for = ?";
                    $productStmt = $conn->prepare($productSql);
                    $productStmt->bind_param("ss", $productName, $user_name);
                    $productStmt->execute();
                    $productResult = $productStmt->get_result();

                    if ($productResult && $productRow = $productResult->fetch_assoc()) {
                        $rawMaterialsArr = json_decode($productRow['raw_materials'], true);

                        // 2. Subtract quantity for each raw material
                        if (is_array($rawMaterialsArr)) {
                            foreach ($rawMaterialsArr as $rm) {
                                $rawMaterialId = $rm['id'];
                                $usedQtyPerProduct = floatval($rm['quantity']);
                                $totalUsedQty = intval($usedQtyPerProduct * $quantity);

                                // Update factory_raw_material table: subtract usedQty from quantity
                                $updateSql = "UPDATE factory_raw_material SET quantity = quantity + ? WHERE id = ? AND created_for = ?";
                                $updateStmt = $conn->prepare($updateSql);
                                $updateStmt->bind_param("iss", $totalUsedQty, $rawMaterialId, $user_name);
                                $updateStmt->execute();
                                $updateStmt->close();
                            }
                        }
                    }
                    $productStmt->close();

                    echo "<script>alert('Stock item deleted successfully!'); window.location.href=window.location.href;</script>";
                } else {
                    echo "<script>alert('Error deleting stock: " . $conn->error . "');</script>";
                }

                $stmt->close();
            }
            ?>

    <!-- New Section: Low Stock and Supply Trends -->
    <div class="row g-4 mt-4">
        <!-- Low Stock Alert Section -->
        <div class="col-md-6">
            <div class="card p-3">
                <h5 class="fw-bold text-warning"><i class="bi bi-exclamation-circle"></i> Low Stock Alert</h5>
                <div class="space-y-4">
                    <?php foreach ($low_stock_items as $item): ?>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <span class="font-medium"><?php echo htmlspecialchars($item['item']); ?></span>
                            <span
                                class="<?php echo $item['level'] === 'Critical' ? 'text-danger' : 'text-warning'; ?> font-medium">
                                <?php echo htmlspecialchars($item['level']); ?>
                                (<?php echo htmlspecialchars($item['stock']); ?> left)
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Check popular products -->
        <?php
        $popular_products = [];
        $item_sales = [];

        $startOfMonth = date('Y-m-01');
        $endOfMonth = date('Y-m-t');

        $query = $conn->prepare("
        SELECT item_name, quantity 
        FROM invoice
        WHERE created_for = ? 
        AND date BETWEEN ? AND ?
    ");
        $query->bind_param("sss", $user_name, $startOfMonth, $endOfMonth);
        $query->execute();
        $result = $query->get_result();

        while ($row = $result->fetch_assoc()) {
            $items = explode(",", $row['item_name']);
            $quantities = explode(",", $row['quantity']);

            foreach ($items as $index => $item) {
                $item = trim($item);
                $qty = isset($quantities[$index]) ? (int) trim($quantities[$index]) : 0;

                if (!isset($item_sales[$item])) {
                    $item_sales[$item] = 0;
                }
                $item_sales[$item] += $qty;
            }
        }
        $query->close();

        // Sort by sold quantity in descending order
        arsort($item_sales);

        // Take top 5 items
        $top_items = array_slice($item_sales, 0, 5, true);

        foreach ($top_items as $item => $qty) {
            // Calculate percentage based on max 1000 units
            $percentage = min(100, round(($qty / 1000) * 100));
            $popular_products[] = [
                'item' => $item,
                'quantity' => $qty,
                'percentage' => $percentage
            ];
        }

        ?>

        <!-- Supply Trends Card -->
        <div class="col-md-6">
            <div class="card p-3">
                <h5 class="fw-bold text-primary"><i class="bi bi-graph-up"></i> Supply Trends</h5>
                <p class="text-muted mb-4">Monthly procurement of top 5 raw materials</p>

                <div class="space-y-3">
                    <?php foreach ($popular_products as $product): ?>
                        <div>
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="text-sm font-medium"><?php echo htmlspecialchars($product['item']); ?></span>
                                <span
                                    class="text-sm text-muted"><?php echo htmlspecialchars($product['quantity']); ?></span>
                            </div>
                            <div class="progress bg-light h-2">
                                <div class="progress-bar bg-primary"
                                    style="width: <?php echo htmlspecialchars($product['percentage']); ?>%"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

    </div>



    <script>
        // Toggle visibility of custom input fields
        function toggleItemInput() {
            var select = document.getElementById('itemName');
            var input = document.getElementById('customItemName');
            input.style.display = select.value === 'Other' ? 'block' : 'none';
            if (select.value !== 'Other') {
                input.value = ''; // Clear custom input when not "Other"
            }
        }

        function toggleCategoryInput() {
            var select = document.getElementById('category');
            var input = document.getElementById('customCategory');
            input.style.display = select.value === 'Other' ? 'block' : 'none';
            if (select.value !== 'Other') {
                input.value = ''; // Clear custom input when not "Other"
            }
        }

        function toggleTransferInput() {
            var select = document.getElementById('transfer_to');
            var input = document.getElementById('customTransferTo');
            input.style.display = select.value === 'Other' ? 'block' : 'none';
            if (select.value !== 'Other') {
                input.value = ''; // Clear custom input when not "Other"
            }
        }

        // Pie Chart Data
        var categoryLabels = <?php echo json_encode(array_keys($categoryValues)) ?: '[]'; ?>;
        var categoryData = <?php echo json_encode(array_values($categoryValues)) ?: '[]'; ?>;

        // Pie Chart
        const pieCtx = document.getElementById('pieChart').getContext('2d');
        new Chart(pieCtx, {
            type: 'pie',
            data: {
                labels: categoryLabels,
                datasets: [{
                    data: categoryData,
                    backgroundColor: [
                        '#0d6efd', '#20c997', '#ffc107', '#fd7e14',
                        '#6f42c1', '#6610f2', '#198754', '#d63384'
                    ]
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            color: '#333',
                            font: {
                                size: 14
                            }
                        }
                    }
                }
            }
        });

        // Line Chart Data
        var trendLabels = <?php echo json_encode($trendLabels) ?: '[]'; ?>;
        var trendData = <?php echo json_encode($trendData) ?: '[]'; ?>;

        // Line Chart
        const lineCtx = document.getElementById('lineChart').getContext('2d');
        new Chart(lineCtx, {
            type: 'line',
            data: {
                labels: trendLabels,
                datasets: [{
                    label: 'Stock Value',
                    data: trendData,
                    fill: false,
                    borderColor: '#0d6efd',
                    backgroundColor: '#0d6efd',
                    tension: 0.3,
                    pointRadius: 5,
                    pointHoverRadius: 6
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: {
                        display: false
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            stepSize: 250000,
                            callback: function (value) {
                                return '₹' + value.toLocaleString();
                            }
                        }
                    }
                }
            }
        });
    </script>
    <!-- DataTables Dependencies -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

    <script>
        $(document).ready(function() {
            $('#stockTableSync').DataTable({
                "pageLength": 10,
                "responsive": true,
                "order": []
            });
            $('#productTableSync').DataTable({
                "pageLength": 10,
                "responsive": true,
                "order": []
            });
        });

        // --- UNIVERSAL EDIT MODAL LOGIC ---
        let selectedEditRawMaterials = [];
        let selectedEditMaterialId = null;
        let editOtherChargesList = [];

        function openEditProductModal(product) {
            // Set basic fields
            document.getElementById('editProductId').value = product.id;
            document.getElementById('editProductName').value = product.productName;
            document.getElementById('editCategory').value = product.category;
            document.getElementById('editDefaultUnit').value = product.default_unit || 'PCS';
            document.getElementById('editDefaultPackSize').value = product.default_pack_size || 1;
            
            document.getElementById('editLabourCharge').value = product.labour_charge || 0;
            document.getElementById('editRentCharge').value = product.rent_charge || 0;
            document.getElementById('editElectricityCharge').value = product.electricity_charge || 0;
            document.getElementById('editMrp').value = product.mrp || 0;
            document.getElementById('editSalePrice').value = product.selling_price || 0;
            document.getElementById('editGstRate').value = product.gst_rate || 0;

            // Load Other Charges Breakdown
            try {
                editOtherChargesList = typeof product.other_charges_json === 'string' 
                    ? JSON.parse(product.other_charges_json) 
                    : (product.other_charges_json || []);
            } catch (e) {
                editOtherChargesList = [];
                if (parseFloat(product.other_cost) > 0) {
                    editOtherChargesList.push({ name: 'Other Charges', amount: parseFloat(product.other_cost) });
                }
            }
            renderEditOtherCharges();

            // Load Raw Materials
            try {
                selectedEditRawMaterials = typeof product.raw_materials === 'string' 
                    ? JSON.parse(product.raw_materials) 
                    : (product.raw_materials || []);
            } catch (e) {
                console.error("Error parsing raw materials:", e);
                selectedEditRawMaterials = [];
            }

            renderEditRawMaterials();
            
            // Show Modal
            const modalEl = document.getElementById('universalEditProductModal');
            const editModal = new bootstrap.Modal(modalEl);
            editModal.show();
        }

        function addEditOtherChargeRow(name = '', amount = 0) {
            editOtherChargesList.push({ name: name, amount: amount });
            renderEditOtherCharges();
        }

        function renderEditOtherCharges() {
            const container = document.getElementById('editOtherChargesContainer');
            container.innerHTML = '';
            editOtherChargesList.forEach((oc, idx) => {
                const div = document.createElement('div');
                div.className = 'd-flex gap-2 mb-2 align-items-center';
                div.innerHTML = `
                    <input type="text" value="${oc.name}" placeholder="Name" class="form-control form-control-sm" style="flex:2" oninput="updateEditOC(${idx}, 'name', this.value)">
                    <input type="number" value="${oc.amount}" placeholder="₹" class="form-control form-control-sm" style="flex:1" oninput="updateEditOC(${idx}, 'amount', this.value)">
                    <button type="button" class="btn btn-sm btn-link text-danger p-0 fw-bold" onclick="removeEditOC(${idx})">×</button>
                `;
                container.appendChild(div);
            });
            calculateEditTotals();
        }
        window.updateEditOC = (i, f, v) => {
            if (f === 'amount') editOtherChargesList[i].amount = parseFloat(v) || 0;
            else editOtherChargesList[i].name = v;
            calculateEditTotals();
        };
        window.removeEditOC = (i) => { editOtherChargesList.splice(i, 1); renderEditOtherCharges(); };

        const editSearchBar = document.getElementById('editSearchBar');
        const editRawMaterialSuggestions = document.getElementById('editRawMaterialSuggestions');
        const editSuggestionGap = document.getElementById('editSuggestionGap');

        if (editSearchBar) {
            editSearchBar.addEventListener('focus', () => showEditSuggestions());
            editSearchBar.addEventListener('input', () => showEditSuggestions());
            editSearchBar.addEventListener('blur', () => {
                setTimeout(() => {
                    editRawMaterialSuggestions.style.display = 'none';
                    editSuggestionGap.style.display = 'none';
                }, 200);
            });
        }

        function showEditSuggestions() {
            const query = editSearchBar.value.trim().toLowerCase();
            const filtered = query ? rawMaterials.filter(rm => rm.material.toLowerCase().includes(query)) : rawMaterials;
            
            if (filtered.length === 0) {
                editRawMaterialSuggestions.innerHTML = "<div class='px-3 py-2 text-muted'>No match found</div>";
            } else {
                editRawMaterialSuggestions.innerHTML = filtered.map(rm => 
                    `<div class="px-3 py-2 suggestion-item" style="cursor:pointer;" data-material="${rm.material}" data-id="${rm.id}">
                        <strong>${rm.material}</strong>
                        <small class="text-muted ms-2">₹${parseFloat(rm.cost).toFixed(2)}</small>
                    </div>`
                ).join("");
            }
            editRawMaterialSuggestions.style.display = 'block';
            editSuggestionGap.style.display = 'block';
        }

        if (editRawMaterialSuggestions) {
            editRawMaterialSuggestions.addEventListener('mousedown', (e) => {
                const item = e.target.closest('.suggestion-item');
                if (item) {
                    editSearchBar.value = item.dataset.material;
                    selectedEditMaterialId = item.dataset.id;
                    editRawMaterialSuggestions.style.display = 'none';
                    editSuggestionGap.style.display = 'none';
                    editAddRawMaterial();
                }
            });
        }

        function editAddRawMaterial() {
            let mat = null;
            if (selectedEditMaterialId) {
                mat = rawMaterials.find(rm => rm.id == selectedEditMaterialId);
                selectedEditMaterialId = null;
            } else {
                const query = editSearchBar.value.trim();
                if (!query) return;
                mat = rawMaterials.find(rm => rm.material.toLowerCase() === query.toLowerCase());
            }

            if (!mat) { alert("Raw Material not found!"); return; }
            if (selectedEditRawMaterials.some(rm => String(rm.id) === String(mat.id))) { alert("Already added!"); return; }

            selectedEditRawMaterials.push({ 
                id: mat.id, 
                material: mat.material, 
                quantity: 1, 
                cost: parseFloat(mat.cost), 
                total: parseFloat(mat.cost) 
            });
            editSearchBar.value = "";
            renderEditRawMaterials();
        }

        function renderEditRawMaterials() {
            const activeEl = document.activeElement;
            const activeIdx = activeEl ? activeEl.dataset.idx : null;
            const activeField = activeEl ? activeEl.dataset.field : null;

            const tbody = document.getElementById('editRawMaterialRows');
            if(!tbody) return;
            tbody.innerHTML = selectedEditRawMaterials.map((rm, idx) => `
                <tr>
                    <td>${rm.id}</td>
                    <td>${rm.material}</td>
                    <td><input type="number" step="0.01" value="${rm.quantity}" data-idx="${idx}" data-field="quantity" class="form-control form-control-sm" oninput="updateEditRM(${idx}, 'quantity', this.value)"></td>
                    <td><input type="number" step="0.01" value="${rm.cost}" data-idx="${idx}" data-field="cost" class="form-control form-control-sm" oninput="updateEditRM(${idx}, 'cost', this.value)"></td>
                    <td>${parseFloat(rm.total || 0).toFixed(2)}</td>
                    <td class="text-center"><button type="button" class="btn btn-link text-danger p-0" onclick="removeEditRM(${idx})" style="text-decoration:none; font-size:1.2rem;">×</button></td>
                </tr>
            `).join("");
            calculateEditTotals();

            // Restore Focus
            if (activeIdx !== null && activeField !== null) {
                const newFocus = tbody.querySelector(`input[data-idx="${activeIdx}"][data-field="${activeField}"]`);
                if (newFocus) {
                    newFocus.focus();
                    const val = newFocus.value;
                    newFocus.value = "";
                    newFocus.value = val;
                }
            }
        }

        window.updateEditRM = function(idx, field, val) {
            let numVal = parseFloat(val);
            if (isNaN(numVal)) numVal = 0;
            selectedEditRawMaterials[idx][field] = numVal;
            selectedEditRawMaterials[idx].total = selectedEditRawMaterials[idx].quantity * selectedEditRawMaterials[idx].cost;
            renderEditRawMaterials();
        };

        window.removeEditRM = function(idx) {
            selectedEditRawMaterials.splice(idx, 1);
            renderEditRawMaterials();
        };

        function calculateEditTotals() {
            const rawCost = selectedEditRawMaterials.reduce((acc, cur) => acc + (parseFloat(cur.total) || 0), 0);
            document.getElementById('editTotalRawCost').value = rawCost.toFixed(2);
            
            const labour = parseFloat(document.getElementById('editLabourCharge').value) || 0;
            const rent = parseFloat(document.getElementById('editRentCharge').value) || 0;
            const electricity = parseFloat(document.getElementById('editElectricityCharge').value) || 0;
            const other = editOtherChargesList.reduce((sum, oc) => sum + (parseFloat(oc.amount) || 0), 0);

            const totalCost = rawCost + labour + rent + electricity + other;
            document.getElementById('editTotalProductCost').value = totalCost.toFixed(2);

            const sale = parseFloat(document.getElementById('editSalePrice').value) || 0;
            document.getElementById('editProfitLoss').value = (sale - totalCost).toFixed(2);
        }

        ['editLabourCharge', 'editRentCharge', 'editElectricityCharge', 'editMrp', 'editSalePrice'].forEach(id => {
            const el = document.getElementById(id);
            if(el) el.addEventListener('input', calculateEditTotals);
        });

        const editForm = document.getElementById('editProductForm');
        if (editForm) {
            editForm.addEventListener('submit', (e) => {
                e.preventDefault();
                const submitBtn = e.target.querySelector('button[type="submit"]');
                if (submitBtn) submitBtn.disabled = true;

                const formData = {
                    whatAction: 'edit_product',
                    product_id: document.getElementById('editProductId').value,
                    productName: document.getElementById('editProductName').value,
                    category: document.getElementById('editCategory').value,
                    default_unit: document.getElementById('editDefaultUnit').value,
                    default_pack_size: document.getElementById('editDefaultPackSize').value,
                    rawMaterials: selectedEditRawMaterials,
                    totalRawCost: parseFloat(document.getElementById('editTotalRawCost').value),
                    labourCharge: parseFloat(document.getElementById('editLabourCharge').value) || 0,
                    rentCharge: parseFloat(document.getElementById('editRentCharge').value) || 0,
                    electricityCharge: parseFloat(document.getElementById('editElectricityCharge').value) || 0,
                    otherCharges: editOtherChargesList,
                    otherCost: editOtherChargesList.reduce((sum, oc) => sum + (parseFloat(oc.amount) || 0), 0),
                    transportCharge: 0,
                    totalProductCost: parseFloat(document.getElementById('editTotalProductCost').value),
                    mrp: parseFloat(document.getElementById('editMrp').value),
                    salePrice: parseFloat(document.getElementById('editSalePrice').value),
                    gst_rate: parseFloat(document.getElementById('editGstRate').value),
                    profitLoss: parseFloat(document.getElementById('editProfitLoss').value)
                };

                fetch('inventory.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(formData)
                })
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'success') { 
                        alert(data.message); 
                        location.reload(); 
                    } else { 
                        alert('Error: ' + data.message); 
                        if (submitBtn) submitBtn.disabled = false;
                    }
                })
                .catch(err => { 
                    console.error(err); 
                    alert('Update failed.'); 
                    if (submitBtn) submitBtn.disabled = false;
                });
            });
        }

        // --- STOCK EDIT MODAL LOGIC ---
        const editStockModalEl = document.getElementById('universalEditStockModal');
        const editStockForm = document.getElementById('editStockForm');
        
        const editStockIdInput = document.getElementById('editStockId');
        const editStockProductSelect = document.getElementById('editStockProductSelect');
        const editStockQtyInput = document.getElementById('editStockQtyInput');
        const editStockPackUnit = document.getElementById('editStockPackUnit');
        const editStockUnitsPerPack = document.getElementById('editStockUnitsPerPack');
        const editStockTotalPieces = document.getElementById('editStockTotalPieces');
        const editStockSaleValueTotal = document.getElementById('editStockSaleValueTotal');
        const editStockCategoryInput = document.getElementById('editStockCategory');
        const editStockStatusInput = document.getElementById('editStockStatus');

        function openEditStockModal(stock) {
            editStockIdInput.value = stock.stock_id;
            editStockProductSelect.value = stock.item_name;
            // IMPORTANT: 'quantity' in DB is bulk quantity (P packs)
            editStockQtyInput.value = stock.quantity;
            editStockPackUnit.value = stock.pack_unit || 'PCS';
            editStockUnitsPerPack.value = stock.units_per_pack || 1;
            editStockSaleValueTotal.value = stock.value || 0;
            editStockCategoryInput.value = stock.category;
            editStockStatusInput.value = stock.status;

            calculateEditStockAutoFields();

            const modal = new bootstrap.Modal(editStockModalEl);
            modal.show();
        }

        function calculateEditStockAutoFields() {
            const qty = parseFloat(editStockQtyInput.value) || 0;
            const unitsPerPack = parseInt(editStockUnitsPerPack.value) || 1;
            const totalPieces = qty * unitsPerPack;
            editStockTotalPieces.value = totalPieces;

            // Optional: Recalculate sale value based on product's selling price if product changes
            const selectedOption = editStockProductSelect.options[editStockProductSelect.selectedIndex];
            if (selectedOption && editStockProductSelect.value) {
                const sellingPrice = parseFloat(selectedOption.getAttribute('data-selling-price')) || 0;
                // Only auto-fill sale value if it's currently 0 or product just changed (logic choice)
                // For now, let's just make it possible to auto-calculate
                if (sellingPrice > 0) {
                     editStockSaleValueTotal.value = (sellingPrice * totalPieces).toFixed(2);
                }
            }
        }

        editStockProductSelect.addEventListener('change', () => {
            const selectedOption = editStockProductSelect.options[editStockProductSelect.selectedIndex];
            if (selectedOption) {
                editStockCategoryInput.value = selectedOption.getAttribute('data-category') || '';
                editStockPackUnit.value = selectedOption.getAttribute('data-unit') || 'PCS';
                editStockUnitsPerPack.value = selectedOption.getAttribute('data-pack-size') || 1;
            }
            calculateEditStockAutoFields();
        });

        editStockQtyInput.addEventListener('input', calculateEditStockAutoFields);
        editStockUnitsPerPack.addEventListener('input', calculateEditStockAutoFields);

        editStockForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const submitBtn = e.target.querySelector('button[type="submit"]');
            if (submitBtn) submitBtn.disabled = true;

            const formData = {
                whatAction: 'edit_stock',
                stock_id: editStockIdInput.value,
                productName: editStockProductSelect.value,
                category: editStockCategoryInput.value,
                quantity: parseFloat(editStockQtyInput.value), // bulk
                total_units: parseFloat(editStockTotalPieces.value),
                saleValueTotal: parseFloat(editStockSaleValueTotal.value),
                status: editStockStatusInput.value,
                pack_unit: editStockPackUnit.value,
                units_per_pack: parseInt(editStockUnitsPerPack.value)
            };

            fetch('inventory.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(formData)
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    alert(data.message);
                    location.reload();
                } else {
                    alert('Error: ' + data.message);
                    if (submitBtn) submitBtn.disabled = false;
                }
            })
            .catch(err => {
                console.error(err);
                alert('Update failed.');
                if (submitBtn) submitBtn.disabled = false;
            });
        });

        // Auto-trigger modals from dashboard quick actions
        window.addEventListener('DOMContentLoaded', function() {
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('trigger') === 'addProduct') {
                const addProductModal = new bootstrap.Modal(document.getElementById('addProduct'));
                addProductModal.show();
            } else if (urlParams.get('trigger') === 'addStock') {
                const addStockModal = new bootstrap.Modal(document.getElementById('addStock'));
                addStockModal.show();
            }

            // Auto-open Edit Product modal when redirected with action=edit&product_id=
            if (urlParams.get('action') === 'edit' && urlParams.get('product_id')) {
                const targetProductId = urlParams.get('product_id');
                <?php
                // Fetch product data for auto-edit if params are present
                if (isset($_GET['action']) && $_GET['action'] === 'edit' && !empty($_GET['product_id'])) {
                    $editPid = $conn->real_escape_string($_GET['product_id']);
                    $editStmt = $conn->prepare("SELECT * FROM factory_product WHERE id = ? AND (created_for = ? OR created_for = ?) LIMIT 1");
                    $editStmt->bind_param("sss", $editPid, $user_name, $factory_identity);
                    $editStmt->execute();
                    $editProductData = $editStmt->get_result()->fetch_assoc();
                    $editStmt->close();
                    if ($editProductData) {
                        echo "const autoEditProduct = " . json_encode($editProductData) . ";\n";
                        echo "                setTimeout(function() { openEditProductModal(autoEditProduct); }, 500);\n";
                    }
                }
                ?>
            }

            // Prevent double form submissions for standard forms
            if (typeof jQuery !== 'undefined') {
                jQuery('form').on('submit', function() {
                    const $form = jQuery(this);
                    if ($form.attr('id') === 'productForm' || $form.attr('id') === 'stockForm' || $form.attr('id') === 'editProductForm' || $form.attr('id') === 'editStockForm') {
                        // These are handled by AJAX, so we don't block standard submits here
                        return;
                    }
                    const $buttons = $form.find('button[type="submit"], input[type="submit"]');
                    const clickedBtn = document.activeElement;
                    if (clickedBtn && clickedBtn.name) {
                        $form.append(jQuery('<input>', {
                            type: 'hidden',
                            name: clickedBtn.name,
                            value: clickedBtn.value
                        }));
                    }
                    setTimeout(function() {
                        $buttons.prop('disabled', true);
                    }, 50);
                });
            }
        });
    </script>
</div> <!-- end inventory-container -->
