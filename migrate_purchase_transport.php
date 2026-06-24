<?php
include '_conn.php';
$sql = "ALTER TABLE purchase_history 
        ADD COLUMN vehicle_no VARCHAR(50) AFTER delivery_location, 
        ADD COLUMN bilty_no VARCHAR(50) AFTER vehicle_no";

if ($conn->query($sql)) {
    echo "Migration successful - added vehicle_no and bilty_no to purchase_history.\n";
} else {
    echo "Migration failed: " . $conn->error . "\n";
}
?>
