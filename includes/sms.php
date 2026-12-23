<?php
/**
 * SalesDesk — sending an SMS (0071, private sellers' mobile check; docs/decisions/private-sellers.md).
 *
 * One provider at a time, set in the server-only includes/sms.config.php (template: sms.config.example.php).
 * Today: BulkSMS (REST API v1, Basic auth with an API token) or 'log' for local testing. Without a config file
 * sdSmsReady() is false and callers carry on without SMS (the mobile number stays "not confirmed").
 */

if (is_file(__DIR__ . '/sms.config.php')) {
    require_once __DIR__ . '/sms.config.php';
}

/** True when an SMS provider is set up. */
function sdSmsReady(): bool
{
    if (!defined('SD_SMS_PROVIDER')) {
        return false;
    }
    if (SD_SMS_PROVIDER === 'log') {
        return true;
    }
    return SD_SMS_PROVIDER === 'bulksms' && defined('SD_SMS_TOKEN_ID') && SD_SMS_TOKEN_ID !== ''
        && defined('SD_SMS_TOKEN_SECRET') && SD_SMS_TOKEN_SECRET !== '';
}

/**
 * A South African mobile number in international form (+27…), or null when it isn't one.
 * Accepts 082 555 1234, 0825551234, +27 82 555 1234, 27825551234.
 */
function sdSmsNumber(string $phone): ?string
{
    $d = preg_replace('/\D/', '', $phone);
    if (str_starts_with($d, '27') && strlen($d) === 11) {
        $d = substr($d, 2);
    } elseif (str_starts_with($d, '0') && strlen($d) === 10) {
        $d = substr($d, 1);
    }
    // SA mobiles start 6, 7 or 8 after the leading 0.
    return preg_match('/^[678]\d{8}$/', $d) ? '+27' . $d : null;
}

/** The number as people write it: 082 555 1234. */
function sdSmsLocal(string $e164): string
{
    $d = '0' . substr(preg_replace('/\D/', '', $e164), 2);
    return substr($d, 0, 3) . ' ' . substr($d, 3, 3) . ' ' . substr($d, 6);
}

/** Send one SMS. Returns [ok, error message for the log]. */
function sdSmsSend(string $to, string $text): array
{
    $num = sdSmsNumber($to);
    if ($num === null) {
        return [false, 'Not a South African mobile number.'];
    }
    if (!sdSmsReady()) {
        return [false, 'No SMS provider is set up (includes/sms.config.php).'];
    }
    if (SD_SMS_PROVIDER === 'log') {
        error_log('[SalesDesk SMS] to ' . $num . ': ' . $text);
        return [true, ''];
    }
    $payload = ['to' => $num, 'body' => $text];
    if (defined('SD_SMS_SENDER') && SD_SMS_SENDER !== '') {
        $payload['from'] = SD_SMS_SENDER;
    }
    $ch = curl_init('https://api.bulksms.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_USERPWD        => SD_SMS_TOKEN_ID . ':' . SD_SMS_TOKEN_SECRET,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($code >= 200 && $code < 300) {
        return [true, ''];
    }
    $msg = $err !== '' ? $err : ('HTTP ' . $code . ' ' . mb_substr((string) $body, 0, 200));
    error_log('[SalesDesk SMS] BulkSMS failed: ' . $msg);
    return [false, $msg];
}
