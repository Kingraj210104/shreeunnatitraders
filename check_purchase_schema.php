<?php
include '_conn.php';
$res = $conn->query("DESCRIBE purchase_history");
while($row = $res->fetch_assoc()) {
    echo "{$row['Field']} ({$row['Type']})\n";
}
?>
