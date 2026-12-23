<?php
/**
 * SalesDesk — a buyer's enquiry on a private seller's car (0071, docs/decisions/private-sellers.md).
 * POST /api/private/enquire.php   car_id, name, phone, email (optional), message, consent=1, csrf_token
 *
 * Saved in private_enquiries and emailed to the seller (includes/private_sellers.php: sdPrivateEnquire()). Never a
 * lead: no commission, no broker, no client lock. A signed-in buyer sees it in My SalesDesk → Enquiries.
 * Used by assets/js/private-enquiry.js on the car page. Response JSON: { ok, message }.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/buyer_accounts.php';
require_once '../../includes/private_sellers.php';

applyCachePolicy('api');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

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
if (!sdPrivateReady()) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'message' => 'Please try again soon.']);
    exit;
}
if (!checkApiRateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 'private_enquiry', 5)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'message' => 'Please wait a minute and try again.']);
    exit;
}

try {
    $buyer = sdBuyerCurrent();
    [$ok, $msg] = sdPrivateEnquire((int) ($_POST['car_id'] ?? 0), [
        'name'    => (string) ($_POST['name'] ?? ''),
        'phone'   => (string) ($_POST['phone'] ?? ''),
        'email'   => (string) ($_POST['email'] ?? ''),
        'message' => (string) ($_POST['message'] ?? ''),
        'consent' => !empty($_POST['consent']),
    ], $buyer ? (int) $buyer['id'] : null);
    if (!$ok) {
        http_response_code(422);
    }
    echo json_encode(['ok' => $ok, 'message' => $msg]);
} catch (Throwable $e) {
    error_log('[SalesDesk private enquiry] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Something went wrong. Please try again.']);
}
