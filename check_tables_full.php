<?php
include 'd:/public_html/_conn.php';

function checkTable($conn, $tableName, $idColumn) {
    echo "--- $tableName ($idColumn) ---\n";
    
    // Check duplicates
    $res = $conn->query("SELECT $idColumn, COUNT(*) as count FROM $tableName GROUP BY $idColumn HAVING count > 1");
    if ($res->num_rows > 0) {
        echo "Duplicates found in $tableName:\n";
        while($row = $res->fetch_assoc()) {
            print_r($row);
        }
    } else {
        echo "No duplicates found in $tableName for $idColumn.\n";
    }
    
    // Check Schema
    $res = $conn->query("DESCRIBE $tableName");
    while($row = $res->fetch_assoc()){ print_r($row); }
    echo "\n";
}

checkTable($conn, 'retail_invetory', 'id');
checkTable($conn, 'quotation', 'invoice_id');
?>
