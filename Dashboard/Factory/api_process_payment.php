<?php
ini_set('display_errors', 0);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$user_name = $_SESSION['user_name'];
if (!$user_name) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $contentType = $_SERVER["CONTENT_TYPE"] ?? '';
    if (strpos($contentType, 'application/json') !== false) {
        $data = json_decode(file_get_contents("php://input"), true);
        $action = $data['action'] ?? '';
        $type = $data['type'] ?? 'Invoice'; // Invoice, Purchase, Salary

        if ($action === 'fetch_payments') {
            $id = $data['id'] ?? '';
            $table = ($type === 'Salary') ? 'worker_salary_payments' : (($type === 'Purchase') ? 'factory_purchase_payments' : 'factory_invoice_payments');
            $id_col = ($type === 'Salary') ? 'worker_id' : 'invoice_id';
            
            $stmt = $conn->prepare("SELECT * FROM $table WHERE $id_col = ? ORDER BY payment_date DESC, id DESC");
            $stmt->bind_param("s", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            $payments = [];
            while ($row = $result->fetch_assoc()) {
                $payments[] = $row;
            }
            echo json_encode(['success' => true, 'payments' => $payments]);
            exit;
        }

        if ($action === 'delete_payment') {
            $payment_id = $data['payment_id'] ?? 0;
            $conn->begin_transaction();
            try {
                if ($type === 'Invoice') {
                    $stmt = $conn->prepare("SELECT invoice_id, amount FROM factory_invoice_payments WHERE id = ? FOR UPDATE");
                    $stmt->bind_param("i", $payment_id); $stmt->execute();
                    $pay = $stmt->get_result()->fetch_assoc();
                    if ($pay) {
                        $inv_id = $pay['invoice_id'];
                        $amount = (float)$pay['amount'];
                        $conn->query("DELETE FROM factory_invoice_payments WHERE id = $payment_id");
                        $conn->query("UPDATE factory_invoice SET paid_amount = paid_amount - $amount, balance_amount = balance_amount + $amount WHERE invoice_id = '$inv_id'");
                        $conn->query("UPDATE factory_invoice SET status = IF(balance_amount <= 0.01, 'Completed', 'Pending') WHERE invoice_id = '$inv_id'");
                    }
                } elseif ($type === 'Purchase') {
                    $stmt = $conn->prepare("SELECT invoice_id, amount, expense_id FROM factory_purchase_payments WHERE id = ? FOR UPDATE");
                    $stmt->bind_param("i", $payment_id); $stmt->execute();
                    $pay = $stmt->get_result()->fetch_assoc();
                    if ($pay) {
                        $inv_id = $pay['invoice_id'];
                        $amount = (float)$pay['amount'];
                        $exp_id = $pay['expense_id'];
                        $conn->query("DELETE FROM factory_purchase_payments WHERE id = $payment_id");
                        $conn->query("UPDATE factory_purchase_records SET paid_amount = paid_amount - $amount, balance_amount = balance_amount + $amount WHERE invoice_id = '$inv_id'");
                        if($exp_id) $conn->query("DELETE FROM factory_expenses WHERE id = '$exp_id'");
                    }
                } elseif ($type === 'Salary') {
                    $stmt = $conn->prepare("SELECT amount, expense_id FROM worker_salary_payments WHERE id = ? FOR UPDATE");
                    $stmt->bind_param("i", $payment_id); $stmt->execute();
                    $pay = $stmt->get_result()->fetch_assoc();
                    if ($pay) {
                        $exp_id = $pay['expense_id'];
                        $conn->query("DELETE FROM worker_salary_payments WHERE id = $payment_id");
                        if($exp_id) $conn->query("DELETE FROM factory_expenses WHERE id = '$exp_id'");
                    }
                }
                $conn->commit();
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
        }
    }

    // Default Fallback for Pay Modals (Form POST)
    $invoice_id = $_POST['invoice_id'] ?? '';
    $status_action = $_POST['status'] ?? '';
    $payment_amount = isset($_POST['payment_amount']) ? (float)$_POST['payment_amount'] : 0;
    $payment_method = $_POST['payment_method'] ?? 'Cash';
    $payment_notes = $_POST['payment_notes'] ?? '';
    $redirect = $_POST['redirect'] ?? 'factory_dashboard.php?page=billing_system';

    if (!empty($invoice_id) && ($status_action === 'Pay' || $status_action === 'Completed')) {
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT balance_amount, paid_amount FROM factory_invoice WHERE invoice_id = ? AND created_for = ? FOR UPDATE");
            $stmt->bind_param("ss", $invoice_id, $user_name);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $current_balance = (float)$row['balance_amount'];
                $current_paid = (float)$row['paid_amount'];
                if ($payment_amount < 0.01) throw new Exception("Amount must be greater than zero.");
                if ($payment_amount > ($current_balance + 0.01)) throw new Exception("Payment exceeds balance.");

                $new_balance = max(0, $current_balance - $payment_amount);
                $new_paid = $current_paid + $payment_amount;
                $new_status = ($new_balance <= 0.01) ? 'Completed' : 'Pending';

                $upd = $conn->prepare("UPDATE factory_invoice SET paid_amount = ?, balance_amount = ?, status = ? WHERE invoice_id = ? AND created_for = ?");
                $upd->bind_param("ddsss", $new_paid, $new_balance, $new_status, $invoice_id, $user_name);
                $upd->execute();

                $pay_stmt = $conn->prepare("INSERT INTO factory_invoice_payments (invoice_id, payment_date, amount, payment_method, notes) VALUES (?, CURDATE(), ?, ?, ?)");
                $pay_stmt->bind_param("sdss", $invoice_id, $payment_amount, $payment_method, $payment_notes);
                $pay_stmt->execute();

                $conn->commit();
                header("Location: $redirect&success=1");
                exit();
            }
        } catch (Exception $e) {
            $conn->rollback();
            $err = urlencode($e->getMessage());
            header("Location: $redirect&error=$err");
            exit();
        }
    }
}
header("Location: factory_dashboard.php?page=billing_system&error=Invalid+Request");
exit();
