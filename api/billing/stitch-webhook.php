<?php
/**
 * SalesDesk — Stitch webhooks (0043)
 * Route: POST /api/billing/stitch-webhook   (registered from Admin → Stitch → "Connect webhooks")
 *
 * Stitch delivers webhooks through Svix. Every request is checked against the signing secret (svix-id,
 * svix-timestamp, svix-signature) before anything is read; unsigned or stale requests are refused with 401.
 * Each Svix message is handled once (stitch_events.svix_id), and what was done is logged (Admin → Stitch).
 *
 *   payment        Pay by Bank / card payments: SalesDesk asks Stitch for the state, then applies it once
 *                  (includes/stitch_payments.php)
 *   disbursement   broker payouts (includes/stitch_payouts.php)
 *   transaction, collection, payment-consent-request   monthly plans (includes/stitch_billing.php)
 *
 * 2xx = handled (or not ours); 5xx = try again later (Svix retries with back-off). No session, no CSRF: this is
 * Stitch's server talking to ours.
 */

declare(strict_types=1);

require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/billing.php';
require_once '../../includes/stitch_payments.php';
require_once '../../includes/stitch_payouts.php';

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
    http_response_code(401);
    echo '{"ok":false,"error":"signature"}';
    exit;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo '{"ok":false,"error":"json"}';
    exit;
}

// Two shapes: an envelope with "type" (transaction, collection, payment-consent-request), or a GraphQL-shaped body
// {"data":{"client":{"<resource>":{"node":{…}}}}} for payments and disbursements.
$type = (string) ($payload['type'] ?? '');
$resource = '';
if ($type === '' && isset($payload['data']['client']) && is_array($payload['data']['client'])) {
    $key  = (string) array_key_first($payload['data']['client']);
    $type = match ($key) {
        'paymentInitiationRequests' => 'payment',
        'disbursements'             => 'disbursement',
        'refunds'                   => 'refund',
        default                     => $key,
    };
    $resource = (string) ($payload['data']['client'][$key]['node']['id'] ?? '');
} elseif (isset($payload['data']['id'])) {
    $resource = (string) $payload['data']['id'];
}

$eventId = sdStitchLogEvent($headers['svix-id'], $type, $resource, $raw);
if ($eventId === null) {
    echo '{"ok":true,"duplicate":true}';
    exit;
}

try {
    $outcome = match (true) {
        $type === 'payment' || str_starts_with($type, 'payment.')                    => sdStitchHandlePaymentEvent($payload),
        $type === 'disbursement'                                                    => sdStitchHandleDisbursementEvent($payload),
        in_array($type, ['transaction', 'collection', 'payment-consent-request'], true) => sdStitchHandleSubscriptionEvent($payload),
        default                                                                     => 'ignored: ' . ($type ?: 'unknown type'),
    };
    sdStitchEventOutcome($eventId, $outcome);
    if (str_starts_with($outcome, 'error')) {
        http_response_code(502);   // couldn't confirm with Stitch just now: let Svix retry
        echo json_encode(['ok' => false, 'outcome' => $outcome]);
        exit;
    }
    echo json_encode(['ok' => true, 'outcome' => $outcome]);
} catch (Throwable $e) {
    sdStitchEventOutcome($eventId, 'error: ' . mb_substr($e->getMessage(), 0, 140));
    error_log('[SalesDesk Stitch webhook] ' . $e->getMessage());
    http_response_code(500);
    echo '{"ok":false}';
}
