<?php
/**
 * GCash payment for Runya registrations through PayMongo (Sources API, same flow as Customer_Caffeinity).
 *
 *  1. gcash_start()   creates a PayMongo GCash source and returns its checkout_url; the runner is redirected there.
 *  2. GCash redirects back to register_payment.php?pm_status=success|failed.
 *  3. gcash_settle()  asks PayMongo for the source status (never trusts the URL alone). When it is "chargeable"
 *                     the payment is captured and the registration is confirmed. Called on return and by the
 *                     status poller (ajax/check_gcash_status.php).
 *
 * While a payment is pending, registration.payment_ref holds the PayMongo source id (src_...). After capture it
 * holds the PayMongo payment id (pay_...). No schema change is needed.
 * Keys and URLs live in includes/paymongo_config.php.
 */
require_once __DIR__ . '/paymongo_config.php';

const GCASH_HOLD_MINUTES = 20;   // bib hold while the runner is away at GCash

/** Normalises a PH mobile number to 09XXXXXXXXX, or returns null if it is not valid. */
function ph_mobile(string $raw): ?string
{
    $d = preg_replace('/[\s\-()]/', '', $raw);
    if (!preg_match('/^(\+?63|0)?(9\d{9})$/', $d, $m)) return null;
    return '0' . $m[2];
}

/** PayMongo amounts are in centavos. */
function gcash_amount_cents(array $r): int
{
    return (int)round(((float)$r['amount_due']) * 100);
}

/**
 * Creates the GCash source for a pending registration.
 * @return array{ok:bool, checkout_url:string, message:string}
 */
function gcash_start(PDO $pdo, array $r): array
{
    if (PAYMENT_SIMULATION) {   // demo mode: go to the fake GCash page instead of PayMongo
        $pdo->prepare(
            "UPDATE registration SET payment_method = 'gcash', payment_ref = ?, reserved_until = DATE_ADD(NOW(), INTERVAL " . GCASH_HOLD_MINUTES . " MINUTE)
              WHERE registration_id = ? AND user_id = ? AND status = 'pending'"
        )->execute(['sim_' . bin2hex(random_bytes(6)), $r['registration_id'], $r['user_id']]);
        return ['ok' => true, 'checkout_url' => runya_base_url() . '/gcash_sandbox.php?id=' . (int)$r['registration_id'], 'message' => ''];
    }
    if (!paymongo_configured()) {
        return ['ok' => false, 'checkout_url' => '', 'message' => 'GCash payments are not set up yet. Add the PayMongo key in includes/paymongo_config.php.'];
    }
    $cents = gcash_amount_cents($r);
    if ($cents < 2000) {   // PayMongo minimum is PHP 20
        return ['ok' => false, 'checkout_url' => '', 'message' => 'The amount is below the PayMongo minimum of ₱20.'];
    }

    $back = runya_base_url() . '/register_payment.php?id=' . (int)$r['registration_id'];
    $resp = paymongo_post('/sources', ['data' => ['attributes' => [
        'amount'      => $cents,
        'currency'    => 'PHP',
        'type'        => 'gcash',
        'redirect'    => ['success' => $back . '&pm_status=success', 'failed' => $back . '&pm_status=failed'],
        'billing'     => ['name' => trim($r['first_name'] . ' ' . $r['last_name']), 'email' => $r['email']],
        'description' => 'Runya ' . $r['order_ref'] . ' - ' . $r['marathon_name'],
    ]]]);

    $id  = $resp['data']['id'] ?? '';
    $url = $resp['data']['attributes']['redirect']['checkout_url'] ?? '';
    if ($id === '' || $url === '') {
        return ['ok' => false, 'checkout_url' => '', 'message' => paymongo_error($resp, 'Could not start the GCash payment.')];
    }

    // remember the source and keep the bib held while the runner is at GCash
    $pdo->prepare(
        "UPDATE registration SET payment_method = 'gcash', payment_ref = ?, reserved_until = DATE_ADD(NOW(), INTERVAL " . GCASH_HOLD_MINUTES . " MINUTE)
          WHERE registration_id = ? AND user_id = ? AND status = 'pending'"
    )->execute([$id, $r['registration_id'], $r['user_id']]);

    return ['ok' => true, 'checkout_url' => $url, 'message' => ''];
}

/**
 * Checks the PayMongo source of a registration and finishes the payment when GCash has authorised it.
 * @return array{status:string, message:string}  status: paid | pending | failed | none
 */
function gcash_settle(PDO $pdo, array $r): array
{
    if ($r['status'] === 'confirmed') return ['status' => 'paid', 'message' => ''];

    $sourceId = (string)($r['payment_ref'] ?? '');
    if (PAYMENT_SIMULATION) {   // demo mode: the sandbox page confirms or declines; nothing to ask PayMongo
        if (strpos($sourceId, 'sim_') === 0) return ['status' => 'pending', 'message' => ''];
        return ['status' => 'failed', 'message' => 'The GCash payment was declined or not completed. You can try again.'];
    }
    if (strpos($sourceId, 'src_') !== 0) return ['status' => 'none', 'message' => 'No GCash payment has been started.'];

    $src = paymongo_get('/sources/' . rawurlencode($sourceId));
    if (isset($src['error']) || empty($src['data']['attributes'])) {
        return ['status' => 'pending', 'message' => paymongo_error($src, '')];   // network hiccup: keep waiting
    }
    $attr   = $src['data']['attributes'];
    $status = (string)($attr['status'] ?? 'pending');

    if ($status === 'chargeable') {
        if ((int)($attr['amount'] ?? 0) !== gcash_amount_cents($r)) {
            return gcash_reset($pdo, $r, 'The authorised amount does not match this registration.');
        }
        $pay = paymongo_post('/payments', ['data' => ['attributes' => [
            'amount'      => gcash_amount_cents($r),
            'currency'    => 'PHP',
            'description' => 'Runya ' . $r['order_ref'] . ' - ' . $r['marathon_name'],
            'source'      => ['id' => $sourceId, 'type' => 'source'],
        ]]]);
        $payStatus = $pay['data']['attributes']['status'] ?? '';
        if (in_array($payStatus, ['paid', 'pending'], true) && !empty($pay['data']['id'])) {
            // the money is captured: confirm even if the hold clock ran out while the runner was at GCash
            $pdo->prepare(
                "UPDATE registration SET status = 'confirmed', payment_method = 'gcash', payment_ref = ?, paid_at = NOW(), reserved_until = NULL
                  WHERE registration_id = ? AND user_id = ? AND status = 'pending'"
            )->execute([$pay['data']['id'], $r['registration_id'], $r['user_id']]);
            require_once __DIR__ . '/runner_messages.php';
            runner_notify_registration_confirmed($pdo, (int)$r['registration_id'], (int)$r['user_id']);
            return ['status' => 'paid', 'message' => ''];
        }
        return ['status' => 'pending', 'message' => paymongo_error($pay, '')];
    }

    if ($status === 'consumed') {   // another request already captured it a moment ago
        $chk = $pdo->prepare('SELECT status FROM registration WHERE registration_id = ?');
        $chk->execute([$r['registration_id']]);
        return $chk->fetchColumn() === 'confirmed' ? ['status' => 'paid', 'message' => ''] : ['status' => 'pending', 'message' => ''];
    }

    if (in_array($status, ['cancelled', 'expired'], true)) {
        return gcash_reset($pdo, $r, 'The GCash payment was cancelled or expired.');
    }
    return ['status' => 'pending', 'message' => ''];
}

/** Forgets a failed source so the runner can try again (the bib stays held until the hold ends). */
function gcash_reset(PDO $pdo, array $r, string $message): array
{
    $pdo->prepare("UPDATE registration SET payment_ref = NULL, payment_method = NULL WHERE registration_id = ? AND user_id = ? AND status = 'pending'")
        ->execute([$r['registration_id'], $r['user_id']]);
    return ['status' => 'failed', 'message' => $message];
}