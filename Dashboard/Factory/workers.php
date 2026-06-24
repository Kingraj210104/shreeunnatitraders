<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$user_name = $_SESSION['user_name'];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['whatAction'])) {

    if ($_POST['whatAction'] === 'addWorker') {
        try {
            $conn->begin_transaction();
            $name = $_POST['workerName'];
            $department = $_POST['department'];
            $role = $_POST['role'];
            $shift = isset($_POST['shift']) && !empty($_POST['shift']) ? $_POST['shift'] : 'Morning';
            $per_day_salary = !empty($_POST['per_day_salary']) ? $_POST['per_day_salary'] : 0;

            // Generate a new worker ID
            $stmt = $conn->prepare("SELECT id FROM factory_workers WHERE created_for = ? ORDER BY CAST(SUBSTRING(id, 5) AS UNSIGNED) DESC LIMIT 1 FOR UPDATE");
            $stmt->bind_param("s", $user_name);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result && $row = $result->fetch_assoc()) {
                $lastId = $row['id'];
                $num = (int) substr($lastId, 4);
                $newNum = $num + 1;
            } else {
                $newNum = 1;
            }
            $stmt->close();

            $newWorkerId = 'WR-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);

            $stmt = $conn->prepare("INSERT INTO factory_workers 
                    (id, name, department, role, shift, per_day_salary, created_for) 
                    VALUES (?, ?, ?, ?, ?, ?, ?)");

            $stmt->bind_param("sssssds", $newWorkerId, $name, $department, $role, $shift, $per_day_salary, $user_name);
            $stmt->execute();

            $conn->commit();
            $stmt->close();

            @header("Location: factory_dashboard.php?page=workers");
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            echo "<script>alert('Error adding worker: " . addslashes($e->getMessage()) . "'); window.location.href='factory_dashboard.php?page=workers';</script>";
            exit;
        }
    }

    if ($_POST['whatAction'] === 'editWorker') {
        try {
            $conn->begin_transaction();
            $id = $_POST['worker_id'];
            $name = $_POST['workerName'];
            $department = $_POST['department'];
            $role = $_POST['role'];
            $shift = $_POST['shift'];
            $per_day_salary = $_POST['per_day_salary'];

            $stmt = $conn->prepare("UPDATE factory_workers SET name=?, department=?, role=?, shift=?, per_day_salary=? WHERE id=? AND created_for=?");
            $stmt->bind_param("ssssdss", $name, $department, $role, $shift, $per_day_salary, $id, $user_name);
            
            if ($stmt->execute()) {
                $conn->commit();
                $stmt->close();
                @header("Location: factory_dashboard.php?page=workers&update=success");
            } else {
                throw new Exception($conn->error);
            }
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            echo "<script>alert('Error updating worker: " . addslashes($e->getMessage()) . "'); window.location.href='factory_dashboard.php?page=workers';</script>";
            exit;
        }
    }

    if ($_POST['whatAction'] === 'saveAttendance') {
        try {
            $conn->begin_transaction();
            $date = $_POST['attendance_date'];
            $attendance = $_POST['attendance']; // Array of worker_id => status

            // Prepare statements once
            $check = $conn->prepare("SELECT id FROM worker_attendance WHERE worker_id = ? AND date = ?");
            $upd = $conn->prepare("UPDATE worker_attendance SET status = ? WHERE worker_id = ? AND date = ?");
            $ins = $conn->prepare("INSERT INTO worker_attendance (worker_id, date, status, created_for) VALUES (?, ?, ?, ?)");

            foreach ($attendance as $worker_id => $status) {
                $check->bind_param("ss", $worker_id, $date);
                $check->execute();
                if ($check->get_result()->num_rows > 0) {
                    $upd->bind_param("sss", $status, $worker_id, $date);
                    $upd->execute();
                } else {
                    $ins->bind_param("ssss", $worker_id, $date, $status, $user_name);
                    $ins->execute();
                }
            }
            $conn->commit();
            $check->close();
            $upd->close();
            $ins->close();
            @header("Location: factory_dashboard.php?page=workers&attendance_saved=1");
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            echo "<script>alert('Error saving attendance: " . addslashes($e->getMessage()) . "'); window.location.href='factory_dashboard.php?page=workers';</script>";
            exit;
        }
    }

    if ($_POST['whatAction'] === 'paySalary') {
        try {
            $conn->begin_transaction();
            $worker_id = $_POST['worker_id'];
            $amount = $_POST['amount'];
            $date = $_POST['payment_date'];
            $method = $_POST['method'];
            $notes = $_POST['notes'];
            $paid_from = $_POST['paid_from'] ?? $user_name;

            // 1. Generate Expense ID (Standardized: EXP-YYYY-NNN)
            $year = date('Y');
            $stmt = $conn->prepare("SELECT id FROM factory_expenses WHERE created_for = ? AND id LIKE ? ORDER BY created_at DESC LIMIT 1 FOR UPDATE");
            $like_pattern = "EXP-$year-%";
            $stmt->bind_param("ss", $user_name, $like_pattern);
            $stmt->execute();
            $result = $stmt->get_result();
            $newNum = ($result && $row = $result->fetch_assoc()) ? (int)end(explode('-', $row['id'])) + 1 : 1;
            $expense_id = 'EXP-' . $year . '-' . str_pad($newNum, 3, '0', STR_PAD_LEFT);
            $stmt->close();

            // 2. Insert into worker_salary_payments
            $stmt = $conn->prepare("INSERT INTO worker_salary_payments (worker_id, amount, payment_date, method, notes, created_for, expense_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sdsssss", $worker_id, $amount, $date, $method, $notes, $user_name, $expense_id);
            $stmt->execute();

            // 3. Insert into factory_expenses (Align with new format)
            $desc = "Salary payment to worker " . $worker_id;
            $cat = "Salary";
            $status = "Approved";
            $addedBy = $user_name;
            $unit = "Session";
            $qty = "1";
            $empty_json = '[]';
            $stmt2 = $conn->prepare("INSERT INTO factory_expenses (id, description, category, addedBy, amount, date, Payment_Method, Status, created_for, unit, quantity, price, other_charges_json, expense_note, senderName) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt2->bind_param("ssssdssssssdsss", $expense_id, $desc, $cat, $addedBy, $amount, $date, $method, $status, $user_name, $unit, $qty, $amount, $empty_json, $notes, $paid_from);
            $stmt2->execute();
            $stmt2->close();

            $conn->commit();
            @header("Location: factory_dashboard.php?page=workers&paid=1");
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            echo "<script>alert('Error processing salary payment: " . addslashes($e->getMessage()) . "'); window.location.href='factory_dashboard.php?page=workers';</script>";
            exit;
        }
    }
}

?>

<style>
    .attendance-calendar-grid {
        display: grid;
        grid-template-columns: repeat(7, 1fr);
        gap: 5px;
        margin-top: 15px;
    }
    .calendar-day {
        min-height: 80px;
        border: 1px solid #e0e0e0;
        padding: 5px;
        background: #fff;
        border-radius: 4px;
        font-size: 0.85rem;
        transition: transform 0.2s;
    }
    .calendar-day:hover {
        transform: scale(1.02);
        box-shadow: 0 2px 5px rgba(0,0,0,0.1);
    }
    .calendar-day-header {
        font-weight: bold;
        text-align: center;
        background: #f8f9fa;
        padding: 5px;
        border: 1px solid #e0e0e0;
        border-radius: 4px;
        color: #6c757d;
        text-transform: uppercase;
        font-size: 0.75rem;
    }
    .day-num {
        font-weight: bold;
        margin-bottom: 3px;
        display: block;
    }
    .att-marker {
        font-size: 0.7rem;
        padding: 2px 4px;
        border-radius: 3px;
        color: #fff;
        display: block;
        margin-top: 2px;
        text-align: center;
    }
    .att-present { background-color: #198754; }
    .att-absent { background-color: #dc3545; }
    .att-half { background-color: #ffc107; color: #000; }
    .calendar-empty { background-color: #f1f1f1; }
    .calendar-today { border: 2px solid #0d6efd !important; }
    .worker-table-container {
        max-height: 500px;
        overflow-y: auto;
    }
</style>

<h2>Workers Management</h2>
<p>Manage factory workers, shifts, and attendance</p>

<!-- Search and Add User Row -->
<div class="container-fluid d-flex justify-content-between align-items-center mb-3">
    <!-- search bar -->
    <div class="d-flex w-75">
        <div class="input-group w-100 me-2">
            <span class="input-group-text bg-light border-end-0"><i class="fas fa-search"></i></span>
            <input type="text" class="form-control border-start-0" id="searchInput" placeholder="Search..." />
        </div>
    </div>

    <!-- Button -->
    <div class="d-flex gap-2">
        <!-- Attendance Button -->
        <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#attendanceModal">
            Attendance
        </button>
        <!-- Salary Button -->
        <button class="btn btn-outline-success" type="button" data-bs-toggle="modal" data-bs-target="#salaryModal">
            Salaries
        </button>
    </div>
</div>

<!-- Attendance Modal -->
<div class="modal fade" id="attendanceModal" tabindex="-1" aria-labelledby="attendanceModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Mark Attendance - <?= date('d M Y') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form action="workers.php" method="POST">
                    <input type="hidden" name="attendance_date" value="<?= date('Y-m-d') ?>">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Worker</th>
                                <th>Shift</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $stmt = $conn->prepare("SELECT * FROM factory_workers WHERE created_for = ? ORDER BY name ASC");
                            $stmt->bind_param("s", $user_name);
                            $stmt->execute();
                            $all_workers = $stmt->get_result();
                            
                            $today = date('Y-m-d');
                            $att_stmt = $conn->prepare("SELECT status FROM worker_attendance WHERE worker_id = ? AND date = ?");

                            while ($w = $all_workers->fetch_assoc()) {
                                $wid = $w['id'];
                                // Check today's attendance
                                $att_stmt->bind_param("ss", $wid, $today);
                                $att_stmt->execute();
                                $att_res = $att_stmt->get_result();
                                $current_status = ($att_res && $r = $att_res->fetch_assoc()) ? $r['status'] : '';
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($w['name']) ?> (<?= $wid ?>)</td>
                                    <td><?= htmlspecialchars($w['shift']) ?></td>
                                    <td>
                                        <div class="btn-group btn-group-sm" role="group">
                                            <input type="radio" class="btn-check" name="attendance[<?= $wid ?>]" id="pres_<?= $wid ?>" value="Present" <?= $current_status == 'Present' ? 'checked' : '' ?> required>
                                            <label class="btn btn-outline-success" for="pres_<?= $wid ?>">P</label>

                                            <input type="radio" class="btn-check" name="attendance[<?= $wid ?>]" id="half_<?= $wid ?>" value="Half Day" <?= $current_status == 'Half Day' ? 'checked' : '' ?>>
                                            <label class="btn btn-outline-warning" for="half_<?= $wid ?>">H</label>

                                            <input type="radio" class="btn-check" name="attendance[<?= $wid ?>]" id="abs_<?= $wid ?>" value="Absent" <?= $current_status == 'Absent' ? 'checked' : '' ?>>
                                            <label class="btn btn-outline-danger" for="abs_<?= $wid ?>">A</label>
                                        </div>
                                    </td>
                                </tr>
                            <?php } 
                            $att_stmt->close();
                            $stmt->close();
                            ?>
                        </tbody>
                    </table>
                    <button type="submit" name="whatAction" value="saveAttendance" class="btn btn-primary w-100 mt-3">Save Attendance</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Salary Modal -->
<div class="modal fade" id="salaryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Worker Salaries (<?= date('F Y') ?>)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead>
                            <tr class="bg-light">
                                <th>Worker</th>
                                <th>Per Day</th>
                                <th>Present</th>
                                <th>Half Days</th>
                                <th>Absent</th>
                                <th>Calculated Salary</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $month_start = date('Y-m-01');
                            $month_end = date('Y-m-t');
                            
                            // Re-fetch workers for salary modal
                            $stmt = $conn->prepare("SELECT * FROM factory_workers WHERE created_for = ? ORDER BY name ASC");
                            $stmt->bind_param("s", $user_name);
                            $stmt->execute();
                            $all_workers = $stmt->get_result();
                            
                            // Prepare counts and paid check statements
                            $p_stmt = $conn->prepare("SELECT COUNT(*) as c FROM worker_attendance WHERE worker_id=? AND date BETWEEN ? AND ? AND status='Present'");
                            $h_stmt = $conn->prepare("SELECT COUNT(*) as c FROM worker_attendance WHERE worker_id=? AND date BETWEEN ? AND ? AND status='Half Day'");
                            $a_stmt = $conn->prepare("SELECT COUNT(*) as c FROM worker_attendance WHERE worker_id=? AND date BETWEEN ? AND ? AND status='Absent'");
                            $paid_stmt = $conn->prepare("SELECT SUM(amount) as total, MAX(expense_id) as last_exp FROM worker_salary_payments WHERE worker_id=? AND payment_date BETWEEN ? AND ?");

                            while ($w = $all_workers->fetch_assoc()) {
                                $wid = $w['id'];
                                $rate = (float)$w['per_day_salary'];
                                
                                // Counts
                                $p_stmt->bind_param("sss", $wid, $month_start, $month_end);
                                $p_stmt->execute();
                                $p_count = $p_stmt->get_result()->fetch_assoc()['c'];
                                
                                $h_stmt->bind_param("sss", $wid, $month_start, $month_end);
                                $h_stmt->execute();
                                $h_count = $h_stmt->get_result()->fetch_assoc()['c'];
                                
                                $a_stmt->bind_param("sss", $wid, $month_start, $month_end);
                                $a_stmt->execute();
                                $a_count = $a_stmt->get_result()->fetch_assoc()['c'];
                                
                                $total_days = $p_count + ($h_count * 0.5);
                                $salary = $total_days * $rate;
                                
                                // Check if already paid this month
                                $paid_stmt->bind_param("sss", $wid, $month_start, $month_end);
                                $paid_stmt->execute();
                                $paid_row = $paid_stmt->get_result()->fetch_assoc();
                                $paid_check = $paid_row['total'];
                                $e_id_check = $paid_row['last_exp'];
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($w['name']) ?></td>
                                    <td>₹<?= number_format($rate, 2) ?></td>
                                    <td class="text-success fw-bold"><?= $p_count ?></td>
                                    <td class="text-warning fw-bold"><?= $h_count ?></td>
                                    <td class="text-danger fw-bold"><?= $a_count ?></td>
                                    <td class="fw-bold">₹<?= number_format($salary, 2) ?> 
                                        <?php if($paid_check > 0) echo "<br><small class='text-success'>Paid: ₹".number_format($paid_check,2)."</small>"; ?>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-primary" onclick="openPayModal('<?= $wid ?>', '<?= $salary - $paid_check ?>')">Pay</button>
                                        <?php if ($paid_check > 0 && !empty($e_id_check)): ?>
                                            <button class="btn btn-sm btn-outline-secondary" onclick="manageWorkerPayments('<?= $wid ?>')" title="Payment History">
                                                <i class="fas fa-history"></i>
                                            </button>
                                            <a href="factory_dashboard.php?page=expenses&search=<?= htmlspecialchars($e_id_check) ?>" class="btn btn-sm btn-outline-info ms-1" title="View Expense Voucher">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Pay Modal -->
<div class="modal fade" id="payModal" tabindex="-1" aria-hidden="true" style="z-index: 1060;">
    <div class="modal-dialog">
        <div class="modal-content shadow-lg">
            <form action="workers.php" method="POST">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title">Record Salary Payment</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="worker_id" id="pay_worker_id">
                    <div class="mb-3">
                        <label class="form-label">Amount (Calculated Balance)</label>
                        <input type="number" step="0.01" class="form-control" name="amount" id="pay_amount" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Date</label>
                        <input type="date" class="form-control" name="payment_date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Method</label>
                        <select class="form-select" name="method" required>
                            <option value="Cash">Cash</option>
                            <option value="Digital payment">Digital payment</option>
                            <option value="Payment gateway">Payment gateway</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Paid From (Business/Account)</label>
                        <input type="text" class="form-control" name="paid_from" value="<?= htmlspecialchars($user_name) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Notes</label>
                        <textarea class="form-control" name="notes" rows="2" placeholder="e.g. March 2024 Salary"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="whatAction" value="paySalary" class="btn btn-primary">Confirm Payment</button>
                </div>
            </form>
        </div>
    </div>
</div>
        <!-- Add Worker Button -->
        <button class="btn btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#addWorkerModal">
            Add Worker
        </button>
    </div>
</div>


<!-- Modal Structure -->
<div class="modal fade" id="addWorkerModal" tabindex="-1" aria-labelledby="addWorkerModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="workers.php" method="POST">
                <!-- Modal Header -->
                <div class="modal-header">
                    <h5 class="modal-title" id="addWorkerModalLabel">Add Worker</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <!-- Modal Body -->
                <div class="modal-body">
                    <!-- Form to add worker -->
                    <div class="mb-3">
                        <label for="workerName" class="form-label">Worker Name</label>
                        <input type="text" class="form-control" id="workerName" name="workerName" required>
                    </div>
                    <div class="mb-3">
                        <label for="department" class="form-label">Department</label>
                        <input type="text" class="form-control" id="department" name="department" required>
                    </div>
                    <div class="mb-3">
                        <label for="role" class="form-label">Role</label>
                        <input type="text" class="form-control" id="role" name="role" required>
                    </div>
                    <div class="mb-3">
                        <label for="per_day_salary" class="form-label">Per Day Salary (₹)</label>
                        <input type="number" step="0.01" class="form-control" id="per_day_salary" name="per_day_salary" required>
                    </div>
                    <button type="submit" class="btn btn-success" name="whatAction" value="addWorker">Add Worker</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php

$stmtCount = $conn->prepare("SELECT COUNT(*) as count FROM factory_workers WHERE created_for = ?");
$stmtCount->bind_param("s", $user_name);
$stmtCount->execute();
$worker = $stmtCount->get_result()->fetch_assoc()['count'];
$stmtCount->close();
?>

<!-- Cards -->
<!-- <div class="row">
    <div class="col-md-3 col-sm-6 mb-4">
        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #0d6efd;">
            <div class="card-body">
                <h6 class="text-muted">Total Workers</h6>
                <h3 class="fw-bold"><?= $worker ?></h3>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-sm-6 mb-4">
        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #198754;">
            <div class="card-body">
                <h6 class="text-muted">Present Today</h6>
                <h3 class="fw-bold">42</h3> 
            </div>
        </div>
    </div>
    <div class="col-md-3 col-sm-6 mb-4">
        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #ffc107;">
            <div class="card-body">
                <h6 class="text-muted">Absent</h6>
                <h3 class="fw-bold">6</h3>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-sm-6 mb-4">
        <div class="card stat-card cards card-border shadow-sm" style="border-left: 5px solid #6f42c1;">
            <div class="card-body">
                <h6 class="text-muted">Attendance Rate</h6>
                <h3 class="fw-bold">87.5%</h3>
            </div>
        </div>
    </div>
</div> -->

<!-- Production Lines Status -->
<div class="card mb-4">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center">
            <div class="justify-content-start">
                <h5 class="mb-0">Attendance Management</h5>
            </div>
            <!-- Shift Schedule Button (will open the modal) -->
            <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#shiftModal">
                <i class="fa-solid fa-calendar-week"></i> Shift Schedule
            </button>

            <!-- Shift Schedule Modal -->
            <div class="modal fade" id="shiftModal" tabindex="-1" aria-labelledby="shiftModalLabel" aria-hidden="true">
                <div class="modal-dialog">
                    <div class="modal-content">

                        <div class="modal-header">
                            <h5 class="modal-title" id="shiftModalLabel">Select Shift Schedule</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>

                        <div class="modal-body">
                            <form id="shiftForm">
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="shift" id="morning"
                                        value="Morning Shift (08:00 AM - 04:00 PM)">
                                    <label class="form-check-label" for="morning">Morning Shift (08:00 AM - 04:00
                                        PM)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="shift" id="evening"
                                        value="Evening Shift (04:00 PM - 12:00 AM)">
                                    <label class="form-check-label" for="evening">Evening Shift (04:00 PM - 12:00
                                        AM)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="shift" id="night"
                                        value="Night Shift (12:00 AM - 08:00 AM)">
                                    <label class="form-check-label" for="night">Night Shift (12:00 AM - 08:00
                                        AM)</label>
                                </div>
                            </form>
                        </div>

                        <div class="modal-footer">
                            <button class="btn btn-primary" onclick="submitShift()">Confirm Schedule</button>
                        </div>

                    </div>
                </div>
            </div>
        </div>
        <div class="d-flex justify-content-between align-items-center border rounded my-3 p-3"
            style="background-color: #e7f3ff;">
            <div class="me-3 justify-content-start align-items-start d-flex gap-2">
                <div class="text-primary fs-4 px-3 py-2">
                    <i class="fa-regular fa-clock"></i>
                </div>
                <div>
                    <h6 class="mb-1 fw-bold text-primary">Attendance Tracker Overview</h6>
                    <small class="text-muted">Manage daily attendance and monthly salaries</small>
                </div>
            </div>
            <div class="d-flex justify-content-end">
                <button class="btn btn-outline-dark btn-sm me-2" data-bs-toggle="modal" data-bs-target="#attendanceModal">Mark Attendance</button>
                <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#salaryModal">Salary Dashboard</button>
            </div>
        </div>
    </div>
</div>
    </div>
</div>

<?php
// Check if user has Delete permission
$hasDeletePermission = false;
$permissionSql = "SELECT Permission FROM user_management WHERE User_Name = ?";
$stmt = $conn->prepare($permissionSql);
$stmt->bind_param("s", $user_name);
$stmt->execute();
$permissionResult = $stmt->get_result();
if ($permissionResult->num_rows > 0) {
    $permissionRow = $permissionResult->fetch_assoc();
    $permissions = json_decode($permissionRow['Permission'], true);
    $hasDeletePermission = in_array('Delete', $permissions);
}
$stmt->close();
?>

<!-- Table -->
<div class="col-md-12 card p-3 shadow-sm my-4">
    <div class="worker-table-container">
    <div id="workers">
        <h1>Workers Directory</h1>
        <p>Complete list of factory workers with status and details</p>
        <table class="table table-bordered table-hover" id="supplyTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Worker Name</th>
                    <th>Department</th>
                    <th>Role</th>
                    <th>Shift</th>
                    <!-- <th>Status</th>
                    <th>Attendance</th> -->
                    <?php if ($hasDeletePermission): ?>
                            <th>Action</th>
                        <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php

                // Fetch transactions from the database
                $stmtFetch = $conn->prepare("SELECT * FROM factory_workers WHERE created_for = ? ORDER BY id DESC");
                $stmtFetch->bind_param("s", $user_name);
                $stmtFetch->execute();
                $result = $stmtFetch->get_result();

                if ($result->num_rows > 0) {
                    while ($row = $result->fetch_assoc()) {
                        echo "<tr>";
                        echo "<td>" . htmlspecialchars($row['id']) . "</td>";
                        echo "<td>" . htmlspecialchars($row['name']) . "</td>";
                        echo "<td>" . htmlspecialchars($row['department']) . "</td>";
                        echo "<td>" . htmlspecialchars($row['role']) . "</td>";
                        echo "<td>" . htmlspecialchars($row['shift']) . "</td>";
                        if (true) { // Show actions for all, or refine based on permission
                                echo "<td>
                                    <div class='d-flex gap-2'>
                                        <button class='btn btn-sm btn-outline-primary' onclick='openEditModal(" . htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8') . ")'>
                                            <i class='fa-solid fa-pen'></i>
                                        </button>
                                        <form method='post' action='' onsubmit='return confirm(\"Are you sure you want to delete this worker?\");'>
                                            <input type='hidden' name='worker_id' value='" . htmlspecialchars($row['id']) . "'>
                                            <button type='submit' name='deleteWorker' class='btn btn-danger btn-sm'>
                                                <i class='fa-solid fa-trash'></i>
                                            </button>
                                        </form>
                                    </div>
                                  </td>";
                            }
                            echo "</tr>";
                    }
                } else {
                    echo "<tr><td colspan='" . ($hasDeletePermission ? 6 : 5) . "' class='text-center'>No transactions found</td></tr>";
                }
                $stmtFetch->close();
                ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<!-- =========================
     ATTENDANCE CALENDAR
========================== -->
<div class="card shadow-sm border-0 mb-4 mt-4">
    <div class="card-header bg-white py-3">
        <div class="row align-items-center">
            <div class="col-md-4">
                <h5 class="mb-0"><i class="fas fa-calendar-alt text-primary"></i> Attendance Calendar</h5>
            </div>
            <div class="col-md-8">
                <div class="d-flex gap-2 justify-content-end align-items-center">
                    <select id="calWorker" class="form-select w-auto">
                        <option value="">-- Select Worker --</option>
                        <?php
                        $ws = $conn->prepare("SELECT id, name FROM factory_workers WHERE created_for = ? ORDER BY name");
                        $ws->bind_param("s", $user_name);
                        $ws->execute();
                        $wrks = $ws->get_result();
                        while($w = $wrks->fetch_assoc()) {
                            echo "<option value='".htmlspecialchars($w['id'])."'>".htmlspecialchars($w['name'])."</option>";
                        }
                        $ws->close();
                        ?>
                    </select>
                    <select id="calMonth" class="form-select w-auto">
                        <?php for($m=1; $m<=12; $m++): ?>
                            <option value="<?= $m ?>" <?= ($m == date('n')) ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                        <?php endfor; ?>
                    </select>
                    <select id="calYear" class="form-select w-auto">
                        <?php for($y=date('Y')-1; $y<=date('Y')+1; $y++): ?>
                            <option value="<?= $y ?>" <?= ($y == date('Y')) ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                    <button class="btn btn-primary" onclick="refreshCalendar()">View</button>
                </div>
            </div>
        </div>
    </div>
    <div class="card-body">
        <div id="calendarDisplay">
            <div class="text-center py-5 text-muted">
                <i class="fas fa-user-clock fs-1 mb-3"></i>
                <p>Select a worker to view their monthly attendance history.</p>
            </div>
        </div>
    </div>
</div>
<?php
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['deleteWorker']) && $hasDeletePermission) {
        $worker_id = $conn->real_escape_string($_POST['worker_id']);

        // Prepare and execute delete query
        $deleteSql = "DELETE FROM factory_workers WHERE id = ? AND created_for = ?";
        $stmt = $conn->prepare($deleteSql);
        $stmt->bind_param("ss", $worker_id, $user_name);

        if ($stmt->execute()) {
            echo "<script>alert('Worker deleted successfully!'); window.location.href=window.location.href;</script>";
        } else {
            echo "<script>alert('Error deleting worker: " . $conn->error . "');</script>";
        }

        $stmt->close();
    }
    ?>

<!-- Worker Details Modal -->
<div class="modal fade" id="workerDetailsModal" tabindex="-1" aria-labelledby="workerDetailsModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">

            <div class="modal-header">
                <h5 class="modal-title" id="workerDetailsModalLabel">Worker Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body">
                <ul class="list-group">
                    <li class="list-group-item"><strong>ID:</strong> <span id="modalId"></span></li>
                    <li class="list-group-item"><strong>Name:</strong> <span id="modalName"></span></li>
                    <li class="list-group-item"><strong>Department:</strong> <span id="modalDepartment"></span></li>
                    <li class="list-group-item"><strong>Role:</strong> <span id="modalRole"></span></li>
                    <li class="list-group-item"><strong>Shift:</strong> <span id="modalShift"></span></li>
                    <li class="list-group-item"><strong>Status:</strong> <span id="modalStatus"></span></li>
                    <li class="list-group-item"><strong>Attendance:</strong> <span id="modalAttendance"></span></li>
                </ul>
            </div>

        </div>
    </div>
</div>

<!-- Edit Worker Modal -->
<div class="modal fade" id="editWorkerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content text-start">
            <form action="workers.php" method="POST">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Worker Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="worker_id" id="edit_worker_id">
                    <div class="mb-3">
                        <label class="form-label">Worker Name</label>
                        <input type="text" class="form-control" name="workerName" id="edit_worker_name" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Department</label>
                        <input type="text" class="form-control" name="department" id="edit_department" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Role</label>
                        <input type="text" class="form-control" name="role" id="edit_role" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Shift</label>
                        <select class="form-select" name="shift" id="edit_shift" required>
                            <option value="Morning">Morning</option>
                            <option value="Evening">Evening</option>
                            <option value="Night">Night</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Per Day Salary (₹)</label>
                        <input type="number" step="0.01" class="form-control" name="per_day_salary" id="edit_per_day_salary" required>
                    </div>
                    <button type="submit" class="btn btn-primary" name="whatAction" value="editWorker">Update Worker</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    function openEditModal(worker) {
        document.getElementById('edit_worker_id').value = worker.id;
        document.getElementById('edit_worker_name').value = worker.name;
        document.getElementById('edit_department').value = worker.department;
        document.getElementById('edit_role').value = worker.role;
        document.getElementById('edit_shift').value = worker.shift;
        document.getElementById('edit_per_day_salary').value = worker.per_day_salary;
        new bootstrap.Modal(document.getElementById('editWorkerModal')).show();
    }

    function openPayModal(wid, bal) {
        document.getElementById('pay_worker_id').value = wid;
        document.getElementById('pay_amount').value = bal > 0 ? bal : 0;
        new bootstrap.Modal(document.getElementById('payModal')).show();
    }

    // Search Functionality
    document.getElementById('searchInput').addEventListener('input', function () {
        const searchText = this.value.toLowerCase();
        const rows = document.querySelectorAll('#supplyTable tbody tr');

        rows.forEach(row => {
            const cells = row.getElementsByTagName('td');
            let match = false;
            for (let i = 0; i < cells.length; i++) {
                if (cells[i].textContent.toLowerCase().includes(searchText)) {
                    match = true;
                    break;
                }
            }
            row.style.display = match ? '' : 'none';
        });
    });
    // Attendance Calendar Logic
    function refreshCalendar() {
        const wid = document.getElementById('calWorker').value;
        const month = document.getElementById('calMonth').value;
        const year = document.getElementById('calYear').value;

        if (!wid) {
            alert("Please select a worker first.");
            return;
        }

        const container = document.getElementById('calendarDisplay');
        container.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-primary" role="status"></div><p class="mt-2">Loading attendance data...</p></div>';

        fetch(`get_worker_attendance.php?worker_id=${wid}&month=${month}&year=${year}`)
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    renderCalendar(data.attendance, parseInt(month), parseInt(year));
                } else {
                    container.innerHTML = `<div class="alert alert-danger">${data.message}</div>`;
                }
            })
            .catch(err => {
                console.error(err);
                container.innerHTML = `<div class="alert alert-danger">Error loading data.</div>`;
            });
    }

    function renderCalendar(attData, month, year) {
        const container = document.getElementById('calendarDisplay');
        const daysInMonth = new Date(year, month, 0).getDate();
        const firstDay = new Date(year, month - 1, 1).getDay(); // 0 (Sun) to 6 (Sat)
        
        let html = `
            <div class="attendance-calendar-grid">
                <div class="calendar-day-header">Sun</div>
                <div class="calendar-day-header">Mon</div>
                <div class="calendar-day-header">Tue</div>
                <div class="calendar-day-header">Wed</div>
                <div class="calendar-day-header">Thu</div>
                <div class="calendar-day-header">Fri</div>
                <div class="calendar-day-header">Sat</div>
        `;

        // Empty cells for days before the first of the month
        for (let i = 0; i < firstDay; i++) {
            html += `<div class="calendar-day calendar-empty"></div>`;
        }

        const todayDate = new Date();
        const currentM = todayDate.getMonth() + 1;
        const currentY = todayDate.getFullYear();
        const currentD = todayDate.getDate();

        for (let day = 1; day <= daysInMonth; day++) {
            const dateStr = `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
            const status = attData[dateStr] || null;
            const isToday = (day === currentD && month === currentM && year === currentY);
            
            let marker = '';
            if (status) {
                const cls = status === 'Present' ? 'att-present' : (status === 'Absent' ? 'att-absent' : 'att-half');
                marker = `<span class="att-marker ${cls}">${status}</span>`;
            }

            html += `
                <div class="calendar-day ${isToday ? 'calendar-today' : ''}">
                    <span class="day-num">${day}</span>
                    ${marker}
                </div>
            `;
        }
        
        // Fill remaining cells for a complete grid if needed (optional)
        const totalCells = firstDay + daysInMonth;
        const extraCells = (7 - (totalCells % 7)) % 7;
        for (let i = 0; i < extraCells; i++) {
            html += `<div class="calendar-day calendar-empty"></div>`;
        }

        html += `</div>`;
        
        // Legend
        html += `
            <div class="mt-4 d-flex gap-4 justify-content-center border-top pt-3">
                <div class="small"><span class="badge att-present">&nbsp;&nbsp;</span> Present</div>
                <div class="small"><span class="badge att-absent">&nbsp;&nbsp;</span> Absent</div>
                <div class="small"><span class="badge att-half">&nbsp;&nbsp;</span> Half Day</div>
                <div class="small"><span class="badge border bg-white">&nbsp;&nbsp;</span> No Record</div>
            </div>
        `;

        container.innerHTML = html;
    }
</script>

<script>

    // shift schedule ke liye
    function submitShift() {
        const selectedShift = document.querySelector('input[name="shift"]:checked');
        if (selectedShift) {
            // Show a confirmation alert with the selected shift
            alert("Shift Scheduled: " + selectedShift.value);

            // Clear the radio button selection
            document.querySelectorAll('input[name="shift"]').forEach(radio => {
                radio.checked = false;  // Uncheck all radio buttons
            });

            // Close the modal
            const modal = bootstrap.Modal.getInstance(document.getElementById('shiftModal'));
            modal.hide();
        } else {
            alert("Please select a shift.");
        }
    }

    // shift wise attendance
    function submitAttendance() {
        // Get all selected attendance values
        const morningShift = document.querySelector('input[name="morningShift"]:checked');
        const eveningShift = document.querySelector('input[name="eveningShift"]:checked');
        const nightShift = document.querySelector('input[name="nightShift"]:checked');

        if (morningShift && eveningShift && nightShift) {
            // Display selected attendance data
            alert(`Morning Shift: ${morningShift.value}\nEvening Shift: ${eveningShift.value}\nNight Shift: ${nightShift.value}`);

            // Reset form and close the modal
            document.getElementById('attendanceForm').reset();
            const modal = new bootstrap.Modal(document.getElementById('attendanceModal'));
            modal.hide();
        } else {
            alert("Please mark attendance for all shifts.");
        }
    }
</script>
<!-- =========================
     MODAL: Manage Salaries
========================== -->
<div class="modal fade" id="manageSalaryPaymentsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title">Payment History: <span id="salWorkerId" class="text-warning"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-hover align-middle" id="salHistoryTable">
                        <thead class="bg-light">
                            <tr>
                                <th>Date</th>
                                <th>Amount</th>
                                <th>Method</th>
                                <th>Notes</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function manageWorkerPayments(workerId) {
    const modal = new bootstrap.Modal(document.getElementById('manageSalaryPaymentsModal'));
    document.getElementById('salWorkerId').innerText = workerId;
    const tbody = document.querySelector('#salHistoryTable tbody');
    tbody.innerHTML = '<tr><td colspan="5" class="text-center">Loading...</td></tr>';
    modal.show();

    fetch('api_process_payment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'fetch_payments', id: workerId, type: 'Salary' })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            tbody.innerHTML = '';
            if (data.payments.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted">No salary history found.</td></tr>';
                return;
            }
            data.payments.forEach(p => {
                const row = `
                    <tr>
                        <td>${p.payment_date}</td>
                        <td class="fw-bold">₹${parseFloat(p.amount).toFixed(2)}</td>
                        <td><span class="badge bg-light text-dark border">${p.payment_method}</span></td>
                        <td class="small">${p.notes || '-'}</td>
                        <td class="text-end">
                            <button class="btn btn-sm btn-outline-danger" onclick="deleteSalaryPayment(${p.id}, '${workerId}')">
                                <i class="fas fa-trash"></i>
                            </button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        } else {
            alert('Error: ' + data.message);
        }
    });
}

function deleteSalaryPayment(payId, workerId) {
    if (!confirm('Are you sure you want to reverse this salary payment? This will delete the expense entry.')) return;

    fetch('api_process_payment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_payment', payment_id: payId, type: 'Salary' })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            manageWorkerPayments(workerId);
            setTimeout(() => location.reload(), 800);
        } else {
            alert('Error: ' + data.message);
        }
    });
}
</script>

