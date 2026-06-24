<?php
include '_conn.php';
$tables = ['factory_invoice', 'factory_sales_return', 'factory_stock', 'factory_product'];
foreach ($tables as $t) {
    $res = $conn->query("SHOW TABLES LIKE '$t'");
    echo "$t: " . ($res->num_rows > 0 ? 'EXISTS' : 'NOT EXISTS') . "\n";
}
?>
