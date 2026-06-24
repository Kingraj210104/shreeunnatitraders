<?php
include '_conn.php';
$result = $conn->query("SHOW COLUMNS FROM purchase_history");
while($row = $result->fetch_assoc()) {
    print_r($row);
}
?>
