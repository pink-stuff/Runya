<?php
/**
 * Runner self-cancellation with an automatic GCash refund.
 *
 *  - A runner may cancel a CONFIRMED registration within CANCEL_WINDOW_HOURS of registering (paid_at).
 *  - Not allowed once the kit is claimed or the event has started.
 *  - The full amount is refunded to the GCash payment it came from:
 *      PAYMENT_SIMULATION = true  -> a simulated refund is recorded (no money moves)
 *      PAYMENT_SIMULATION = false -> PayMongo Refunds API (POST /refunds on the captured pay_... payment)
 *  - The runner gets a notice in Notifications (From Runya).
 */
require_once __DIR__ . '/paymongo_config.php';
require_once __DIR__ . '/runner_messages.php';

const CANCEL_WINDOW_HOURS = 1;

/** Adds the cancellation / refund columns when they are missing (also in db/runner_cancellation.sql). */
function cancel_columns(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $cols = [
        'cancelled_at'  => 'cancelled_at DATETIME DEFAULT NULL',
        'refund_status' => 'refund_status VARCHAR(20) DEFAULT NULL',
        'refund_ref'    => 'refund_ref VARCHAR(60) DEFAULT NULL',
        'refund_amount' => 'refund_amount DECIMAL(9,2) DEFAULT NULL',
        'refunded_at'   => 'refunded_at DATETIME DEFAULT NULL',
    ];
    foreach ($cols as $name => $ddl) {
        try {
            if (!$pdo->query("SHOW COLUMNS FROM registration LIKE '" . $name . "'")->fetchColumn()) $pdo->exec('ALTER TABLE registration ADD COLUMN ' . $ddl);
        } catch (Throwable $e) { error_log('Runya cancel columns: ' . $e->getMessage()); }
    }
}

/** Unix time until which the runner may still cancel, or null when the registration was never paid. */
function cancel_deadline(array $r): ?int
{
    $start = $r['paid_at'] ?: null;
    if (!$start) return null;
    return strtotime($start) + CANCEL_WINDOW_HOURS * 3600;
}

/** @return array{ok:bool, reason:string} */
function cancel_eligibility(array $r): array
{
    if (($r['status'] ?? '') !== 'confirmed')                      return ['ok' => false, 'reason' => 'Only confirmed registrations can be cancelled.'];
    if (($r['kit_status'] ?? 'unclaimed') === 'claimed')           return ['ok' => false, 'reason' => 'Your race kit has already been claimed.'];
    if (empty($r['date_tba']) && date('Y-m-d', strtotime($r['event_datetime'])) <= date('Y-m-d')) return ['ok' => false, 'reason' => 'The event day has arrived.'];
    $dl = cancel_deadline($r);
    if ($dl === null || time() > $dl)                              return ['ok' => false, 'reason' => 'The ' . CANCEL_WINDOW_HOURS . '-hour cancellation window has passed.'];
    if ((float)$r['amount_due'] <= 0)                              return ['ok' => true, 'reason' => ''];
    if (trim((string)$r['payment_ref']) === '')                    return ['ok' => false, 'reason' => 'No payment is on file to refund.'];
    return ['ok' => true, 'reason' => ''];
}

/** Sends the refund. @return array{ok:bool, ref:string, status:string, message:string} */
function gcash_refund(array $r): array
{
    $amount = (float)$r['amount_due'];
    if ($amount <= 0) return ['ok' => true, 'ref' => '', 'status' => 'refunded', 'message' => ''];

    if (PAYMENT_SIMULATION) {
        return ['ok' => true, 'ref' => 'sim_rf_' . bin2hex(random_bytes(6)), 'status' => 'refunded', 'message' => ''];
    }
    if (!paymongo_configured()) return ['ok' => false, 'ref' => '', 'status' => '', 'message' => 'Refunds are not set up yet.'];
    $payId = (string)$r['payment_ref'];
    if (strpos($payId, 'pay_') !== 0) return ['ok' => false, 'ref' => '', 'status' => '', 'message' => 'This payment cannot be refunded automatically. Please contact Runya.'];

    $resp = paymongo_post('/refunds', ['data' => ['attributes' => [
        'amount'     => (int)round($amount * 100),
        'payment_id' => $payId,
        'reason'     => 'requested_by_customer',
        'notes'      => 'Runya ' . $r['order_ref'] . ' cancelled by runner within ' . CANCEL_WINDOW_HOURS . 'h',
    ]]]);
    $id = $resp['data']['id'] ?? '';
    if ($id === '') return ['ok' => false, 'ref' => '', 'status' => '', 'message' => paymongo_error($resp, 'The GCash refund could not be sent.')];
    $st = (string)($resp['data']['attributes']['status'] ?? 'pending');
    if ($st === 'failed') return ['ok' => false, 'ref' => '', 'status' => '', 'message' => 'GCash declined the refund. Please contact Runya.'];
    return ['ok' => true, 'ref' => $id, 'status' => $st === 'succeeded' ? 'refunded' : 'processing', 'message' => ''];
}

/**
 * Cancels the runner's own registration and refunds it.
 * @return array{ok:bool, message:string}
 */
function cancel_registration(PDO $pdo, int $regId, int $uid): array
{
    cancel_columns($pdo);
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare(
            "SELECT r.*, m.marathon_name, m.event_datetime, m.date_tba, c.label AS cat_label, c.title AS cat_title, u.first_name
               FROM registration r JOIN marathon m ON m.marathon_id = r.marathon_id JOIN category c ON c.category_id = r.category_id JOIN user u ON u.user_id = r.user_id
              WHERE r.registration_id = ? AND r.user_id = ? FOR UPDATE"
        );
        $st->execute([$regId, $uid]);
        $r = $st->fetch();
        if (!$r) { $pdo->rollBack(); return ['ok' => false, 'message' => 'Registration not found.']; }

        $el = cancel_eligibility($r);
        if (!$el['ok']) { $pdo->rollBack(); return ['ok' => false, 'message' => $el['reason']]; }

        $rf = gcash_refund($r);
        if (!$rf['ok']) { $pdo->rollBack(); return ['ok' => false, 'message' => $rf['message'] ?: 'The refund failed, so your registration was not cancelled.']; }

        $pdo->prepare(
            "UPDATE registration SET status = 'cancelled', cancelled_at = NOW(), reserved_until = NULL, refund_status = ?, refund_ref = ?, refund_amount = ?, refunded_at = NOW()
              WHERE registration_id = ? AND user_id = ? AND status = 'confirmed'"
        )->execute([$rf['status'], $rf['ref'] !== '' ? $rf['ref'] : null, (float)$r['amount_due'], $regId, $uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Runya cancel: ' . $e->getMessage());
        return ['ok' => false, 'message' => 'Something went wrong, so nothing was changed. Please try again.'];
    }

    cancel_notify($pdo, $r, $rf);
    $amt = peso($r['amount_due'], true);
    return ['ok' => true, 'message' => 'Your registration was cancelled and ' . $amt . ' is being refunded to your GCash.'];
}

/** "Registration cancelled" notice with the refund details (Notifications, From Runya). */
function cancel_notify(PDO $pdo, array $r, array $rf): void
{
    try {
        runner_msg_table($pdo);
        $cat  = $r['cat_title'] ?: $r['cat_label'];
        $body = 'Hi ' . $r['first_name'] . ', your registration for ' . $r['marathon_name'] . ' (' . $cat . ') has been cancelled.'
              . "\nOrder reference: " . $r['order_ref']
              . "\nRefund: " . peso($r['amount_due'], true) . ' to the GCash account you paid with'
              . ($rf['status'] === 'processing' ? ' (processing, it may take a few days to show in your wallet)' : ' (sent)')
              . ($rf['ref'] !== '' ? "\nRefund reference: " . $rf['ref'] : '')
              . "\nYour bib #" . $r['bib_number'] . ' has been released. You can register again anytime while slots are open.';
        $link = 'event_details.php?id=' . (int)$r['marathon_id'];
        try {
            $pdo->prepare('INSERT INTO runner_message (user_id, title, marathon_id, body, link) VALUES (?,?,?,?,?)')
                ->execute([(int)$r['user_id'], 'Registration cancelled and refunded', (int)$r['marathon_id'], $body, $link]);
        } catch (Throwable $e) {
            $pdo->prepare('INSERT INTO runner_message (user_id, body, link) VALUES (?,?,?)')->execute([(int)$r['user_id'], $body, $link]);
        }
    } catch (Throwable $e) {
        error_log('Runya cancel notice: ' . $e->getMessage());
    }
}