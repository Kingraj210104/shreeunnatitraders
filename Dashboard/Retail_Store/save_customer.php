<?php
session_start();
include "../../_conn.php";

function clean($input) {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

if (isset($_POST['whatAction'])) {

    // Required fields
    $name = clean($_POST['customer_name'] ?? '');
    $type = clean($_POST['type'] ?? '');

    // Optional fields
    $father_name = isset($_POST['father_name'])   ? clean($_POST['father_name'])   : '';
    $village     = isset($_POST['village'])       ? clean($_POST['village'])       : '';
    $address     = isset($_POST['address'])       ? clean($_POST['address'])       : '';
    $contact     = isset($_POST['customer_phone'])? clean($_POST['customer_phone']): '';

    // Simple required validation
    if ($name === '' || $type === '') {
        // You can change this to a nicer error handling if you want
        echo "Customer Name and Type are required.";
        exit;
    }

    $current_date = date("Y-m-d");
    $created_by   = $_SESSION['user_name'];
    $created_for  = $_SESSION['user_name'];

    // Generate next customer ID
    $result = $conn->query(
        "SELECT customer_Id FROM customer
         ORDER BY CAST(SUBSTRING(customer_Id, 6) AS UNSIGNED) DESC
         LIMIT 1 FOR UPDATE"
    );

    if ($result && $row = $result->fetch_assoc()) {
        $newNum = (int)substr($row['customer_Id'], 5) + 1;
    } else {
        $newNum = 1;
    }

    $newCustomerId = 'CUST-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

    $stmt = $conn->prepare(
        "INSERT INTO customer
            (customer_Id, name, father_name, village, address, type, contact, date, created_by, created_for)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        die("Prepare failed: " . $conn->error);
    }

    $stmt->bind_param(
        "ssssssssss",
        $newCustomerId,
        $name,
        $father_name,
        $village,
        $address,
        $type,
        $contact,
        $current_date,
        $created_by,
        $created_for
    );

    if ($stmt->execute()) {
        $stmt->close();
        $conn->close();
        header("Location: store_dashboard.php?page=billing");
        exit();
    } else {
        echo "Error: " . $stmt->error;
    }
}
?>
