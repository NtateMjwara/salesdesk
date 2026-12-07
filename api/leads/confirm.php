<?php
/**
 * SalesDesk — the buyer confirms their enquiry with the code from the email (new pricing, phase 4, 0054).
 * POST /api/leads/confirm.php   action=code  lead_id, code   |   action=resend  lead_id
 *
 * Sent by assets/js/car-detail.js from the box shown after an enquiry. Only the browser that sent the enquiry can use
 * it (the lead is remembered in its session by api/leads/submit.php). Logic: includes/lead_confirm.php.
 *
 * Response JSON: { ok: bool, message: string }
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/lead_confirm.php';

applyCachePolicy('api');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (!checkApiRateLimit($ip, 'lead_confirm', 20)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'message' => 'Too many tries. Please wait a minute.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$submitted = (string) ($_POST[CSRF_TOKEN_NAME] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
$stored    = (string) ($_SESSION[CSRF_TOKEN_NAME] ?? '');
if ($stored === '' || $submitted === '' || !hash_equals($stored, $submitted)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Please reload the page and try again.']);
    exit;
}

$leadId = (int) ($_POST['lead_id'] ?? 0);
try {
    [$ok, $msg] = match ((string) ($_POST['action'] ?? '')) {
        'code'   => sdLeadConfirmByCode($leadId, (string) ($_POST['code'] ?? '')),
        'resend' => sdLeadConfirmResend($leadId),
        default  => [false, 'Something went wrong. Please try again.'],
    };
} catch (Throwable $e) {
    error_log('[SalesDesk leads/confirm] ' . $e->getMessage());
    [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
}
echo json_encode(['ok' => $ok, 'message' => $msg]);
