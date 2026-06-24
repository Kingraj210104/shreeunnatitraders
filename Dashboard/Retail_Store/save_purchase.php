<?php
session_start();
include '../../_conn.php';

// Only process POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: inventory_purchase.php');
    exit;
}

/* ---------- 1. Retrieve and sanitize input ---------- */
$s_name    = $_POST['s_name']            ?? '';
$s_gst     = $_POST['s_gst']             ?? '';
$s_address = $_POST['s_address']         ?? '';
$s_phone   = $_POST['s_phone']           ?? '';
$bill_no   = $_POST['bill_no']           ?? '';
$bill_date = $_POST['bill_date']         ?? '';
$gst_type  = $_POST['gst_type']          ?? 'without';
$t_charge  = (float)($_POST['t_charge']  ?? 0);
$final_gt  = (float)($_POST['final_grand_total'] ?? 0);
$user_name = $_SESSION['user_name']      ?? '';
$booking_location  = $_POST['booking_location']  ?? '';
$delivery_location = $_POST['delivery_location'] ?? '';

// Items – build array and JSON only if at least one item name exists
$items      = [];
$items_json = '[]';

if (!empty($_POST['item_name'])) {
    $count = count($_POST['item_name']);
    for ($i = 0; $i < $count; $i++) {
        $items[] = [
            'name'  => trim($_POST['item_name'][$i] ?? ''),
            'unit'  => trim($_POST['unit'][$i]      ?? ''),
            'qty'   => (float)($_POST['qty'][$i]    ?? 0),
            'price' => (float)($_POST['price'][$i]  ?? 0),
            'total' => (float)($_POST['total'][$i]  ?? 0),
        ];
    }
    $items_json = json_encode($items, JSON_UNESCAPED_UNICODE);
}

/* ---------- 2. Begin transaction ---------- */
$conn->begin_transaction();

try {

    /* ---- 2a. Insert into purchase_history ---- */
    $sql  = "INSERT INTO purchase_history 
             (s_name, s_gst, s_address, s_phone, bill_no, bill_date, grand_total, items_json, booking_location, delivery_location, created_for) 
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception("Prepare failed [purchase_history]: " . $conn->error);

    $stmt->bind_param('ssssssdssss', $s_name, $s_gst, $s_address, $s_phone, $bill_no, $bill_date, $final_gt, $items_json, $booking_location, $delivery_location, $user_name);
    if (!$stmt->execute()) throw new Exception("Insert failed [purchase_history]: " . $stmt->error);
    $stmt->close();

    /* ---- 2b. For each item: check retail_invetory, insert or update stock ---- */
    foreach ($items as $item) {
        $item_name = $item['name'];
        $qty       = $item['qty'];
        $unit      = $item['unit'];

        // Skip rows with no name or zero quantity
        if ($item_name === '' || $qty <= 0) continue;

        // Check if this item already exists for this store
        $checkStmt = $conn->prepare(
            "SELECT Id, stock FROM retail_invetory 
             WHERE item_name = ? AND inventory_of = ? 
             LIMIT 1"
        );
        if (!$checkStmt) throw new Exception("Prepare failed [check inventory] for item '$item_name': " . $conn->error);

        $checkStmt->bind_param('ss', $item_name, $user_name);
        $checkStmt->execute();
        $existing = $checkStmt->get_result()->fetch_assoc();
        $checkStmt->close();

        if ($existing) {
            /* ---- Item exists → add incoming quantity to current stock ---- */
            $updateStmt = $conn->prepare(
                "UPDATE retail_invetory 
                 SET stock = stock + ?, last_updated = NOW() 
                 WHERE Id = ?"
            );
            if (!$updateStmt) throw new Exception("Prepare failed [update inventory] for item '$item_name': " . $conn->error);

            $updateStmt->bind_param('di', $qty, $existing['Id']);
            if (!$updateStmt->execute()) throw new Exception("Update failed [inventory] for item '$item_name': " . $updateStmt->error);
            $updateStmt->close();

        } else {
            /* ---- Item does NOT exist → insert a new inventory row ---- */
            $default_reorder  = 10;
            $default_category = 'General';

            $insertStmt = $conn->prepare(
                "INSERT INTO retail_invetory 
                 (item_name, unit, stock, reorder_point, category, inventory_of, last_updated) 
                 VALUES (?, ?, ?, ?, ?, ?, NOW())"
            );
            if (!$insertStmt) throw new Exception("Prepare failed [insert inventory] for item '$item_name': " . $conn->error);

            $insertStmt->bind_param('ssdiis',
                $item_name,
                $unit,
                $qty,
                $default_reorder,
                $default_category,
                $user_name
            );
            if (!$insertStmt->execute()) throw new Exception("Insert failed [inventory] for item '$item_name': " . $insertStmt->error);
            $insertStmt->close();
        }
    }

    /* ---- 2c. All good – commit ---- */
    $conn->commit();

    $referer = $_SERVER['HTTP_REFERER'] ?? 'purchase_billing.php';
    echo "<script>
            alert('Bill saved successfully! Total: ₹" . number_format($final_gt, 2) . "');
            window.location.href = '" . addslashes($referer) . "';
          </script>";

} catch (Exception $e) {

    $conn->rollback();
    error_log("save_purchase error: " . $e->getMessage());
    echo "<script>
            alert('Error saving bill: " . addslashes($e->getMessage()) . "');
            history.back();
          </script>";

} finally {
    $conn->close();
}
?>