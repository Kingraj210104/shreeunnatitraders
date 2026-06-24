<?php
include 'd:/public_html/_conn.php';

function checkAndApplyUnique($conn, $tableName, $columnName) {
    echo "--- Checking $tableName.$columnName ---\n";
    
    // Check for duplicates
    $res = $conn->query("SELECT $columnName, COUNT(*) as count FROM $tableName GROUP BY $columnName HAVING count > 1");
    if ($res && $res->num_rows > 0) {
        echo "Duplicates found. Cannot apply UNIQUE constraint automatically.\n";
        while($row = $res->fetch_assoc()) {
            print_r($row);
        }
    } else {
        echo "No duplicates found. Attempting to apply UNIQUE constraint...\n";
        // Check if index already exists
        $idxRes = $conn->query("SHOW INDEX FROM $tableName WHERE Column_name = '$columnName' AND Non_unique = 0");
        if ($idxRes && $idxRes->num_rows > 0) {
            echo "A unique index already exists on $columnName.\n";
        } else {
            if ($conn->query("ALTER TABLE $tableName ADD UNIQUE ($columnName)")) {
                echo "Successfully added UNIQUE constraint to $tableName.$columnName.\n";
            } else {
                echo "Failed to add UNIQUE constraint: " . $conn->error . "\n";
            }
        }
    }
    echo "\n";
}

checkAndApplyUnique($conn, 'retail_invetory', 'id');
checkAndApplyUnique($conn, 'quotation', 'invoice_id');
?>
