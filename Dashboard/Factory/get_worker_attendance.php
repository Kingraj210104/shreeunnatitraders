<?php
session_start();
include '../../_conn.php';

if (!isset($_SESSION['user_name'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$user_name = $_SESSION['user_name'];
$worker_id = $_GET['worker_id'] ?? '';
$month = $_GET['month'] ?? date('m');
$year = $_GET['year'] ?? date('Y');

if (empty($worker_id)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Worker ID missing']);
    exit;
}

$stmt = $conn->prepare("SELECT date, status FROM worker_attendance WHERE worker_id = ? AND MONTH(date) = ? AND YEAR(date) = ? AND created_for = ?");
$stmt->bind_param("siis", $worker_id, $month, $year, $user_name);
$stmt->execute();
$result = $stmt->get_result();

$attendance = [];
while ($row = $result->fetch_assoc()) {
    $attendance[$row['date']] = $row['status'];
}
$stmt->close();

header('Content-Type: application/json');
echo json_encode(['success' => true, 'attendance' => $attendance]);
exit;
