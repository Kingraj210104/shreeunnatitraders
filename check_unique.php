<?php
include 'd:/public_html/_conn.php';
echo "--- retail_invetory ---\n";
$res = $conn->query("DESCRIBE retail_invetory");
while($row = $res->fetch_assoc()){ print_r($row); }
echo "\n--- quotation ---\n";
$res = $conn->query("DESCRIBE quotation");
while($row = $res->fetch_assoc()){ print_r($row); }
?>
