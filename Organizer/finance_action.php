<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me  = require_org();
$pdo = getDbConnection();
require_post();

$ret = (string)($_POST['return'] ?? 'finance.php');
if (!preg_match('#^[A-Za-z_]+\.php(\?[^\s]*)?$#', ltrim($ret, '/'))) $ret = 'finance.php';
$ret = ltrim($ret, '/');
$ret = preg_replace('#^.*/#', '', $ret);

// explicit Admin grant required (checked on the server, not just by hiding the button)
if ((int)$me['can_record_payments'] !== 1) {
    audit('payment.denied', 'registration', (int)($_POST['registration_id'] ?? 0), null, 'Tried to record a payment without permission');
    flash('You do not have permission to record payments. Ask the Admin to grant it.', 'error');
    redirect($ret);
}

$regId  = (int)($_POST['registration_id'] ?? 0);
$method = in_array($_POST['method'] ?? '', ['gcash', 'cash', 'bank', 'other'], true) ? $_POST['method'] : 'gcash';
$ref    = post_str('reference', 60);
$amount = (float)str_replace(',', '', (string)($_POST['amount'] ?? 0));
$date   = (string)($_POST['paid_date'] ?? '');

$st = $pdo->prepare('SELECT r.*, m.marathon_name, m.status AS event_status FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id WHERE r.registration_id = ? AND ' . scope('m'));
$st->execute([$regId]);
$reg = $st->fetch();

if (!$reg) { flash('That registration is not in your events.', 'error'); redirect($ret); }
if (!event_approved(['status' => $reg['event_status']])) { flash('This event is not published yet. Payments can be recorded once Runya Admin approves it.', 'error'); redirect($ret); }
if ($reg['status'] === 'cancelled') { flash('Cancelled registrations cannot be paid.', 'error'); redirect($ret); }
if ($ref === '') { flash('Enter the payment reference number.', 'error'); redirect($ret); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d')) { flash('Enter a valid payment date (not in the future).', 'error'); redirect($ret); }
if (abs($amount - (float)$reg['amount_due']) > 0.009) { flash('The amount must match the fee of ' . peso($reg['amount_due'], true) . '.', 'error'); redirect($ret); }

$dup = $pdo->prepare('SELECT COUNT(*) FROM payment WHERE reference_no = ? AND registration_id <> ? AND status IN ("paid","refunded")');
$dup->execute([$ref, $regId]);
if ($dup->fetchColumn()) { flash('That reference number is already used on another payment.', 'error'); redirect($ret); }

try {
    $pdo->beginTransaction();
    $paidAt = $date . ' ' . date('H:i:s');
    $pending = $pdo->prepare('SELECT payment_id, status FROM payment WHERE registration_id = ? ORDER BY payment_id DESC LIMIT 1 FOR UPDATE');
    $pending->execute([$regId]);
    $last = $pending->fetch();
    if ($last && $last['status'] === 'paid') throw new RuntimeException('This registration is already paid.');

    if ($last && $last['status'] === 'pending') {
        $pdo->prepare('UPDATE payment SET status = "paid", amount = ?, method = ?, reference_no = ?, paid_at = ?, recorded_by = ? WHERE payment_id = ?')
            ->execute([$amount, $method, $ref, $paidAt, $me['user_id'], $last['payment_id']]);
        $payId = (int)$last['payment_id'];
    } else {
        $pdo->prepare('INSERT INTO payment (registration_id, marathon_id, amount, method, reference_no, status, paid_at, recorded_by) VALUES (?,?,?,?,?,"paid",?,?)')
            ->execute([$regId, $reg['marathon_id'], $amount, $method, $ref, $paidAt, $me['user_id']]);
        $payId = (int)$pdo->lastInsertId();
    }
    $pdo->prepare('UPDATE registration SET status = "confirmed", reserved_until = NULL, paid_at = ?, payment_method = ?, payment_ref = ? WHERE registration_id = ?')
        ->execute([$paidAt, $method, $ref, $regId]);
    audit('payment.record', 'payment', $payId, (int)$reg['marathon_id'], 'Recorded ' . peso($amount, true) . ' (' . strtoupper($method) . ' ' . $ref . ') for ' . $reg['order_ref']);
    notify_me('payment', 'Payment recorded: ' . $reg['order_ref'], peso($amount, true) . ' via ' . strtoupper($method), (int)$reg['marathon_id'], 'finance.php?event=' . (int)$reg['marathon_id']);
    $pdo->commit();
    flash('Payment recorded and the registration is confirmed.');
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash($ex instanceof RuntimeException ? $ex->getMessage() : 'Could not record the payment. Please try again.', 'error');
}
redirect($ret);