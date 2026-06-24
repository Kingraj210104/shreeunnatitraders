<?php
include '_conn.php';
$res = $conn->query("DESCRIBE transactions");
while($row = $res->fetch_assoc()) {
    echo "{$row['Field']} ({$row['Type']}) - {$row['Null']} - {$row['Key']}\n";
}
?>
