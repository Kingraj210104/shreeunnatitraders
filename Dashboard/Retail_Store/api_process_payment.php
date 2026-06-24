<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../../_conn.php';

$user_name = $_SESSION['user_name'];
if (!$user_name) {
    die('Unauthorized');
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $invoice_id = $_POST['invoice_id'] ?? '';
    $status_action = $_POST['status'] ?? '';
    $payment_amount = isset($_POST['payment_amount']) ? (float)$_POST['payment_amount'] : 0;
    $payment_method = $_POST['payment_method'] ?? 'Cash';
    $payment_notes = $_POST['payment_notes'] ?? '';
    $redirect = $_POST['redirect'] ?? 'store_dashboard.php?page=payments';

    $action = $_POST['action'] ?? '';

    // Standard Status Change
    if (!empty($invoice_id) && !empty($status_action) && $status_action === 'Refund') {
        $stmt = $conn->prepare("UPDATE invoice SET status = ? WHERE invoice_id = ? AND created_for = ?");
        $stmt->bind_param("sss", $status_action, $invoice_id, $user_name);
        $stmt->execute();
        header("Location: $redirect&success=1");
        exit();
    } 
    
    // Standard Payment
    if (!empty($invoice_id) && ($status_action === 'Pay' || $status_action === 'Completed')) {
        $conn->begin_transaction();
        try {
            // Fetch current balances, method, and customer name/ID
            $stmt = $conn->prepare("SELECT balance_amount, paid_amount, payment_method, customer_name, customer_Id FROM invoice WHERE invoice_id = ? AND created_for = ? FOR UPDATE");
            $stmt->bind_param("ss", $invoice_id, $user_name);
            if (!$stmt->execute()) throw new Exception("Fetch failed");
            
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $current_balance = (float)$row['balance_amount'];
                $current_paid = (float)$row['paid_amount'];
                $old_method = $row['payment_method'] ?? 'Cash';
                $customer_name = $row['customer_name'];
                $customer_Id = $row['customer_Id'];
                
                if ($payment_amount < 0.1) throw new Exception("amount_too_low");
                if ($payment_amount > ($current_balance + 0.01)) throw new Exception("amount_exceeds_balance");

                if ($payment_amount > 0) {
                    // If using Advance, check available balance
                    if ($payment_method === 'Advance') {
                        $adv_stmt = $conn->prepare("SELECT SUM(CASE WHEN type='Taken' THEN amount ELSE -amount END) as balance FROM customer_advances WHERE customer_Id = ? AND created_for = ? FOR UPDATE");
                        $adv_stmt->bind_param("ss", $customer_Id, $user_name);
                        $adv_stmt->execute();
                        $adv_balance = (float)($adv_stmt->get_result()->fetch_assoc()['balance'] ?? 0);
                        
                        if ($payment_amount > ($adv_balance + 0.01)) throw new Exception("insufficient_advance");
                    }

                    $new_balance = max(0, $current_balance - $payment_amount);
                    $new_paid = $current_paid + $payment_amount;
                    $new_status = ($new_balance <= 0) ? 'Completed' : 'Pending';

                    $final_method_for_invoice = ($old_method === 'BNPL') ? 'BNPL' : $payment_method;

                    // 1. Update invoice
                    $upd = $conn->prepare("UPDATE invoice SET paid_amount = ?, balance_amount = ?, status = ?, payment_method = ?, notes = ? WHERE invoice_id = ? AND created_for = ?");
                    $upd->bind_param("ddsssss", $new_paid, $new_balance, $new_status, $final_method_for_invoice, $payment_notes, $invoice_id, $user_name);
                    if (!$upd->execute()) throw new Exception("Invoice update failed");

                    // 2. Insert payment history
                    $pay_stmt = $conn->prepare("INSERT INTO invoice_payments (invoice_id, payment_date, amount, payment_method, notes) VALUES (?, CURDATE(), ?, ?, ?)");
                    $pay_stmt->bind_param("sdss", $invoice_id, $payment_amount, $payment_method, $payment_notes);
                    if (!$pay_stmt->execute()) throw new Exception("Payment history failed");

                    // 3. record advance debit if applicable
                    if ($payment_method === 'Advance') {
                        $adv_entry = $conn->prepare("INSERT INTO customer_advances (customer_Id, customer_name, amount, date, type, payment_method, notes, created_for) VALUES (?, ?, ?, CURDATE(), 'Refunded', 'Advance Deduction', ?, ?)");
                        $adv_notes = "Payment for Invoice #$invoice_id. " . $payment_notes;
                        $adv_entry->bind_param("ssdss", $customer_Id, $customer_name, $payment_amount, $adv_notes, $user_name);
                        if (!$adv_entry->execute()) throw new Exception("Advance debit failed");
                    }

                    $conn->commit();
                    header("Location: $redirect&success=1");
                    exit();
                }
            }
        } catch (Exception $e) {
            $conn->rollback();
            $err = $e->getMessage();
            header("Location: $redirect&error=$err");
            exit();
        }
    }
    
    // Update Transaction
    if ($action === 'update_payment') {
        $payment_id = (int)($_POST['payment_id'] ?? 0);
        $new_amount = (float)($_POST['amount'] ?? 0);
        $new_date = $_POST['payment_date'] ?? date('Y-m-d');
        $new_method = $_POST['payment_method'] ?? 'Cash';
        $new_notes = $_POST['notes'] ?? '';

        if ($payment_id > 0) {
            $conn->begin_transaction();
            try {
                // Fetch old payment record
                $stmt = $conn->prepare("SELECT amount, invoice_id FROM invoice_payments WHERE id = ? FOR UPDATE");
                $stmt->bind_param("i", $payment_id);
                $stmt->execute();
                $old_pay = $stmt->get_result()->fetch_assoc();
                
                if ($old_pay) {
                    $inv_id = $old_pay['invoice_id'];
                    $old_amount = (float)$old_pay['amount'];
                    $diff = $new_amount - $old_amount;

                    // 1. Update invoice table (adjust paid and balance)
                    $upd_inv = $conn->prepare("UPDATE invoice SET paid_amount = paid_amount + ?, balance_amount = balance_amount - ? WHERE invoice_id = ? AND created_for = ?");
                    $upd_inv->bind_param("ddss", $diff, $diff, $inv_id, $user_name);
                    if (!$upd_inv->execute()) throw new Exception("invoice_update_failed");

                    // 2. Update payment record
                    $upd_pay = $conn->prepare("UPDATE invoice_payments SET payment_date = ?, amount = ?, payment_method = ?, notes = ? WHERE id = ?");
                    $upd_pay->bind_param("sdssi", $new_date, $new_amount, $new_method, $new_notes, $payment_id);
                    if (!$upd_pay->execute()) throw new Exception("payment_update_failed");

                    // 3. Finalize status
                    $chk = $conn->prepare("SELECT balance_amount FROM invoice WHERE invoice_id = ?");
                    $chk->bind_param("s", $inv_id);
                    $chk->execute();
                    $bal = (float)$chk->get_result()->fetch_assoc()['balance_amount'];
                    $new_s = ($bal <= 0.01) ? 'Completed' : 'Pending';
                    
                    $upd_s = $conn->prepare("UPDATE invoice SET status = ? WHERE invoice_id = ?");
                    $upd_s->bind_param("ss", $new_s, $inv_id);
                    if (!$upd_s->execute()) throw new Exception("status_update_failed");

                    $conn->commit();
                    header("Location: $redirect&success=updated");
                    exit();
                }
            } catch (Exception $e) {
                $conn->rollback();
                $err = $e->getMessage();
                header("Location: $redirect&error=$err");
                exit();
            }
        }
    } 
    
    // Refund Overpayment
    if ($action === 'RefundOverpayment') {
        $inv_id = $_POST['invoice_id'] ?? '';
        $refund_amount = (float)($_POST['amount'] ?? 0);
        $pay_date = $_POST['payment_date'] ?? date('Y-m-d');
        $pay_method = $_POST['payment_method'] ?? 'Cash';
        $pay_notes = $_POST['notes'] ?? 'Overpayment refund';

        if (!empty($inv_id) && $refund_amount > 0) {
            $conn->begin_transaction();
            try {
                // 1. Update invoice: decrease paid, increase balance
                $upd = $conn->prepare("UPDATE invoice SET paid_amount = paid_amount - ?, balance_amount = balance_amount + ? WHERE invoice_id = ? AND created_for = ?");
                $upd->bind_param("ddss", $refund_amount, $refund_amount, $inv_id, $user_name);
                if (!$upd->execute()) throw new Exception("refund_invoice_failed");

                // 2. Record in payment history
                $neg_amount = -$refund_amount;
                $pay_stmt = $conn->prepare("INSERT INTO invoice_payments (invoice_id, payment_date, amount, payment_method, notes) VALUES (?, ?, ?, ?, ?)");
                $pay_stmt->bind_param("ssdss", $inv_id, $pay_date, $neg_amount, $pay_method, $pay_notes);
                if (!$pay_stmt->execute()) throw new Exception("refund_history_failed");
                
                // 3. Re-evaluate status
                $chk = $conn->prepare("SELECT balance_amount FROM invoice WHERE invoice_id = ?");
                $chk->bind_param("s", $inv_id);
                $chk->execute();
                $bal = (float)$chk->get_result()->fetch_assoc()['balance_amount'];
                $new_s = ($bal <= 0.01) ? 'Completed' : 'Pending';
                
                $upd_s = $conn->prepare("UPDATE invoice SET status = ? WHERE invoice_id = ?");
                $upd_s->bind_param("ss", $new_s, $inv_id);
                if (!$upd_s->execute()) throw new Exception("refund_status_failed");

                $conn->commit();
                header("Location: $redirect&success=refunded");
                exit();
            } catch (Exception $e) {
                $conn->rollback();
                $err = $e->getMessage();
                header("Location: $redirect&error=$err");
                exit();
            }
        }
    }

    header("Location: $redirect&error=invalid_input");
    exit();
}
header("Location: store_dashboard.php?page=payments");
exit();
?>
