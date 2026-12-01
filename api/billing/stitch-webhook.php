<?php
/**
 * SalesDesk — Stitch webhooks (0043; Stitch Express, 1 Dec 2026)
 * Route: POST /api/billing/stitch-webhook   (registered from Admin → Stitch → "Connect to Stitch")
 *
 * Stitch Express sends one event, payment.paid, through Svix, for a payment link or a subscription payment:
 *   {"id": payment id, "status": "PAID", "amount": cents, "type": "LINK"|"SUBSCRIPTION"|…, "linkId", "subscriptionId", …}
 *
 * Following Svix's guidance for receivers:
 *   - The signature (svix-id, svix-timestamp, svix-signature) is checked on the RAW body before anything is decoded,
 *     with a constant-time compare and a 5-minute timestamp window. A failed check gets 400 and nothing is done.
 *   - Each message is handled once: stitch_events.svix_id (repeats get 200 straight away), and for money also Stitch's
 *     payment id (a payment link is applied once; a subscription payment is counted once in billing_events).
 *   - The reply is quick: a verified payload is trusted, so nothing is fetched from Stitch here (Svix gives up on
 *     endpoints that keep timing out or failing). Only an unexpected error (e.g. the database is down) answers 500,
 *     which Svix retries for about a day.
 *
 * No session, no CSRF: this is Stitch's server talking to ours.
 */

declare(strict_types=1);

require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/billing.php';
require_once '../../includes/stitch_payments.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
if (!sdStitchReady()) {
    http_response_code(503);   // 0043 not run yet: Svix will try again
    echo '{"ok":false,"error":"not ready"}';
    exit;
}

$raw     = (string) file_get_contents('php://input');
$headers = [];
foreach (['svix-id', 'svix-timestamp', 'svix-signature'] as $h) {
    $headers[$h] = (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $h))] ?? '');
}
if (!sdStitchVerifyWebhook($raw, $headers)) {
    error_log('[SalesDesk Stitch webhook] refused: signature or timestamp did not check out');
    http_response_code(400);
    echo '{"ok":false,"error":"signature"}';
    exit;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo '{"ok":false,"error":"json"}';
    exit;
}
// The documented body is the payment itself; accept it wrapped in {"type": …, "data": {…}} too.
$event = isset($payload['data']) && is_array($payload['data']) && isset($payload['data']['id']) ? $payload['data'] : $payload;
$kind  = strtoupper((string) ($event['type'] ?? ''));

$eventId = sdStitchLogEvent($headers['svix-id'], 'payment.paid' . ($kind !== '' ? ':' . strtolower($kind) : ''), (string) ($event['id'] ?? ''), $raw);
if ($eventId === null) {
    echo '{"ok":true,"duplicate":true}';
    exit;
}

try {
    $outcome = match (true) {
        strtoupper((string) ($event['status'] ?? 'PAID')) !== 'PAID' => 'ignored: status ' . ($event['status'] ?? ''),
        $kind === 'LINK'                                           => sdStitchHandlePaymentEvent($event),
        $kind === 'SUBSCRIPTION'                                   => !empty($event['subscriptionId'])
            ? sdStitchSubPayment((string) ($event['subscriptionId'] ?? ''), null, (string) ($event['id'] ?? ''), isset($event['amount']) && is_numeric($event['amount']) ? (int) $event['amount'] : null)
            : 'ignored: no subscriptionId',
        default                                                    => 'ignored: ' . ($kind !== '' ? strtolower($kind) . ' payment' : 'unknown type'),
    };
    sdStitchEventOutcome($eventId, $outcome);
    echo json_encode(['ok' => true, 'outcome' => $outcome]);
} catch (Throwable $e) {
    sdStitchEventOutcome($eventId, 'error: ' . mb_substr($e->getMessage(), 0, 140));
    error_log('[SalesDesk Stitch webhook] ' . $e->getMessage());
    http_response_code(500);   // something on our side broke: Svix retries
    echo '{"ok":false}';
}
