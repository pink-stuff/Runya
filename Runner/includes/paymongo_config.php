<?php
/**
 * PayMongo configuration for Runya (GCash).
 * Modelled on Customer_Caffeinity/includes/paymongo_config.php.
 *
 * 1. Get your keys at https://dashboard.paymongo.com/developers  (test keys: sk_test_... / pk_test_...)
 * 2. Paste your SECRET key below. Never commit real keys to a public repo.
 * 3. Test keys never move real money. Switch to sk_live_... only when you go live.
 */
if (!defined('PAYMONGO_SECRET_KEY')) define('PAYMONGO_SECRET_KEY', 'sk_test_XLH6aJBP6U57tRqVsHxJ5Fmk');
if (!defined('PAYMONGO_PUBLIC_KEY')) define('PAYMONGO_PUBLIC_KEY', 'pk_test_PpPztdVc2PbGF7JdGPXUnYAc');   // not used server-side, kept for reference
if (!defined('PAYMONGO_API_BASE'))   define('PAYMONGO_API_BASE',   'https://api.paymongo.com/v1');

/**
 * Public URL of this Runner folder, used for PayMongo's success / failed redirects.
 * Leave '' to detect it automatically (e.g. http://localhost/runya_final/Runner).
 * Set it by hand when running behind a tunnel or a different domain, e.g. 'https://yourdomain.com/Runner'.
 */
if (!defined('RUNYA_SITE_URL')) define('RUNYA_SITE_URL', '');

/**
 * CA bundle for HTTPS calls to PayMongo.
 * XAMPP on Windows often has none configured, which causes "SSL certificate problem".
 * Download https://curl.se/ca/cacert.pem to C:\xampp\php\extras\ssl\cacert.pem (or set a path here).
 * On a live server leave '' and the system bundle is used.
 */
if (!defined('PAYMONGO_CA_BUNDLE')) define('PAYMONGO_CA_BUNDLE', '');

/**
 * DEMO / SIMULATED PAYMENTS
 * true  = no PayMongo account needed. "Pay via GCash" opens a fake GCash page (gcash_sandbox.php) where you press
 *         Approve or Decline, and the registration is confirmed exactly like a real payment. No money moves.
 * false = real PayMongo GCash payments (needs a valid secret key above).
 */
if (!defined('PAYMENT_SIMULATION')) define('PAYMENT_SIMULATION', true);

function paymongo_configured(): bool
{
    if (PAYMENT_SIMULATION) return true;
    return (bool)preg_match('/^sk_(test|live)_[A-Za-z0-9]{10,}$/', PAYMONGO_SECRET_KEY) && stripos(PAYMONGO_SECRET_KEY, 'REPLACE') === false;
}

function paymongo_is_test(): bool
{
    return strpos(PAYMONGO_SECRET_KEY, 'sk_test_') === 0;
}

function runya_base_url(): string
{
    if (RUNYA_SITE_URL !== '') return rtrim(RUNYA_SITE_URL, '/');
    $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir    = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    if (substr($dir, -5) === '/ajax') $dir = dirname($dir);
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim($dir, '/');
}

function paymongo_ca_bundle(): string
{
    if (PAYMONGO_CA_BUNDLE !== '') return PAYMONGO_CA_BUNDLE;
    if ((string)ini_get('curl.cainfo') !== '' || (string)ini_get('openssl.cafile') !== '') return '';
    foreach (['C:/xampp/php/extras/ssl/cacert.pem', 'C:/xampp/php/cacert.pem', 'C:/PHP/cacert.pem'] as $p) {
        if (is_file($p)) return $p;
    }
    return '';
}

/** @return array decoded PayMongo JSON, or ['error' => 'message'] when the request itself failed */
function paymongo_request(string $method, string $endpoint, ?array $body = null): array
{
    if (!function_exists('curl_init')) return ['error' => 'The PHP cURL extension is not enabled.'];
    $ch = curl_init();
    $opts = [
        CURLOPT_URL            => PAYMONGO_API_BASE . $endpoint,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Basic ' . base64_encode(PAYMONGO_SECRET_KEY . ':'),
        ],
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($body ?? []);
    }
    if (($ca = paymongo_ca_bundle()) !== '') $opts[CURLOPT_CAINFO] = $ca;
    curl_setopt_array($ch, $opts);
    $response = curl_exec($ch);
    $error    = curl_error($ch);
    unset($ch);

    if ($error) return ['error' => $error];
    return json_decode((string)$response, true) ?? ['error' => 'Invalid response from PayMongo.'];
}

function paymongo_post(string $endpoint, array $body): array { return paymongo_request('POST', $endpoint, $body); }
function paymongo_get(string $endpoint): array               { return paymongo_request('GET', $endpoint); }

/** First human-readable error from a PayMongo response, or $fallback. */
function paymongo_error(array $resp, string $fallback): string
{
    $msg = $resp['errors'][0]['detail'] ?? $resp['error'] ?? $fallback;
    if (stripos($msg, 'API key') !== false && stripos($msg, 'does not exist') !== false) {
        return 'PayMongo rejected the secret key in includes/paymongo_config.php (it is invalid, revoked, or from another account). Copy the Secret key (sk_test_...) from your own PayMongo dashboard > Developers > API keys, with Test mode on, and paste it there.';
    }
    return $msg;
}