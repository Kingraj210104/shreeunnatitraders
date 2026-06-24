<?php
include '_conn.php';
function showColumns($table) {
    global $conn;
    echo "\nColumns for $table:\n";
    $result = $conn->query("SHOW COLUMNS FROM $table");
    if ($result) {
        while($row = $result->fetch_assoc()) {
            print_r($row);
        }
    } else {
        echo "Error or table not found.\n";
    }
}
showColumns('suppliers');
showColumns('factory_vendors');
showColumns('vendor_business_profiles');
?>
