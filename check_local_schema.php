<?php
include 'd:/public_html/_conn.php';
echo "--- local factory_stock schema ---\n";
$res = $conn->query("DESCRIBE factory_stock");
if ($res) {
    while($row = $res->fetch_assoc()){
        printf("| %-15s | %-15s | %-4s | %-4s | %-7s | %-7s |\n", 
            $row['Field'], $row['Type'], $row['Null'], $row['Key'], $row['Default'] ?? 'NULL', $row['Extra']);
    }
} else {
    echo "Error: " . $conn->error;
}
?>
