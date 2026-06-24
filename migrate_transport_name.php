<?php
include '_conn.php';
$sql = "ALTER TABLE purchase_history ADD COLUMN transport_name VARCHAR(255) AFTER bilty_no";
if ($conn->query($sql)) {
    echo "Migration successful: Added transport_name column.\n";
} else {
    echo "Migration failed or column already exists: " . $conn->error . "\n";
}
?>
