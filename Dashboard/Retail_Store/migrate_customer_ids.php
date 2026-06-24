<?php
include '../../_conn.php';

echo "Starting Migration of Customer IDs...\n";

$tables = ['invoice', 'quotation'];

foreach ($tables as $table) {
    echo "Processing table: $table\n";
    $count = 0;
    
    // Fetch all records with NULL or empty customer_Id
    $res = $conn->query("SELECT DISTINCT customer_name FROM $table WHERE customer_Id IS NULL OR customer_Id = ''");
    
    while ($row = $res->fetch_assoc()) {
        $name = $row['customer_name'];
        
        // Find a matching customer ID (picking the most recent one for safety)
        $c_stmt = $conn->prepare("SELECT customer_Id FROM customer WHERE name = ? ORDER BY customer_Id DESC LIMIT 1");
        $c_stmt->bind_param("s", $name);
        $c_stmt->execute();
        $c_res = $c_stmt->get_result()->fetch_assoc();
        
        if ($c_res) {
            $cid = $c_res['customer_Id'];
            $upd = $conn->prepare("UPDATE $table SET customer_Id = ? WHERE customer_name = ? AND (customer_Id IS NULL OR customer_Id = '')");
            $upd->bind_param("ss", $cid, $name);
            $upd->execute();
            $curr_count = $conn->affected_rows;
            $count += $curr_count;
            echo "Linked '$name' to ID: $cid ($curr_count records updated)\n";
        } else {
            echo "WARNING: No customer found for name '$name'. Skipping.\n";
        }
    }
    echo "Completed $table. Total updated: $count\n\n";
}

echo "Migration Finished.";
?>
