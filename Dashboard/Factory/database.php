<?php
// Dashboard/Factory/database.php
// Real database functions for Factory Billing implementation

function get_factory_identity() {
    global $conn, $user_name;
    $factory_identity = $user_name;
    $stmt = $conn->prepare("SELECT factory_name FROM factory_general_settings WHERE created_by = ? LIMIT 1");
    $stmt->bind_param("s", $user_name);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $factory_identity = $row['factory_name'];
    }
    $stmt->close();
    return $factory_identity;
}

function get_billing_invoices() {
    global $conn, $user_name;
    $fi = get_factory_identity();
    $stmt = $conn->prepare("SELECT invoice_id as id, customer_name as customer, date, grand_total as amount, status, 'Wholesale' as type, payment_method as payment FROM factory_invoice WHERE (created_for = ? OR created_for = ?) ORDER BY date DESC");
    $stmt->bind_param("ss", $user_name, $fi);
    $stmt->execute();
    $res = $stmt->get_result();
    $data = [];
    while ($row = $res->fetch_assoc()) $data[] = $row;
    return $data;
}

function get_quotations() {
    global $conn, $user_name;
    $fi = get_factory_identity();
    $stmt = $conn->prepare("SELECT invoice_id as id, customer_name as customer, date, grand_total as amount, status FROM factory_quotation WHERE (created_for = ? OR created_for = ?) ORDER BY date DESC");
    $stmt->bind_param("ss", $user_name, $fi);
    $stmt->execute();
    $res = $stmt->get_result();
    $data = [];
    while ($row = $res->fetch_assoc()) $data[] = $row;
    return $data;
}

function get_credit_notes() {
    global $conn, $user_name;
    $fi = get_factory_identity();
    $stmt = $conn->prepare("SELECT sales_return_id as id, original_invoice_id as invoice_id, customer_name as customer, date, Grand_total as amount, notes as reason FROM factory_credit_note WHERE (created_for = ? OR created_for = ?) ORDER BY date DESC");
    $stmt->bind_param("ss", $user_name, $fi);
    $stmt->execute();
    $res = $stmt->get_result();
    $data = [];
    while ($row = $res->fetch_assoc()) $data[] = $row;
    return $data;
}

function get_sales_returns() {
    global $conn, $user_name;
    $fi = get_factory_identity();
    $stmt = $conn->prepare("SELECT sales_return_id as id, original_invoice_id as invoice_id, customer_name as customer, date, Grand_total as amount, notes as reason FROM factory_sales_return WHERE (created_for = ? OR created_for = ?) ORDER BY date DESC");
    $stmt->bind_param("ss", $user_name, $fi);
    $stmt->execute();
    $res = $stmt->get_result();
    $data = [];
    while ($row = $res->fetch_assoc()) $data[] = $row;
    return $data;
}

function get_transactions() {
    global $conn, $user_name;
    // For now, transactions might be shared or filtered by description containing factory invoice IDs
    // We'll fetch last 50 transactions related to this user
    $stmt = $conn->prepare("SELECT Transaction_Id as id, Description as customer, Date as date, Amount as amount, payment_method as method, Status as status, Description as orderId FROM transactions WHERE (created_by = ?) ORDER BY Date DESC LIMIT 50");
    $stmt->bind_param("s", $user_name);
    $stmt->execute();
    $res = $stmt->get_result();
    $data = [];
    while ($row = $res->fetch_assoc()) $data[] = $row;
    return $data;
}

function get_customers() {
    global $conn, $user_name;
    $fi = get_factory_identity();
    $stmt = $conn->prepare("SELECT customer_Id as id, name, type, contact as phone, contact, address, 'Active' as status FROM factory_customer WHERE (created_for = ? OR created_for = ?) ORDER BY name ASC");
    $stmt->bind_param("ss", $user_name, $fi);
    $stmt->execute();
    $res = $stmt->get_result();
    $data = [];
    while ($row = $res->fetch_assoc()) $data[] = $row;
    return $data;
}

function get_payment_methods() {
    return [
        ["value" => "UPI", "label" => "UPI / Digital"],
        ["value" => "Cash", "label" => "Cash"],
        ["value" => "Advance", "label" => "Advance"],
        ["value" => "BNPL", "label" => "Pay Later (BNPL)"],
        ["value" => "Bank Transfer", "label" => "Bank Transfer"]
    ];
}
?>
