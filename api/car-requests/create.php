<?php
/**
 * SalesDesk — make a car request (buyer experience phase 4, 0036).
 * POST /api/car-requests/create.php   (form on Cars for sale and desk pages, assets/js/public.js §Car requests)
 *
 * Fields: csrf token, email, consent (1), body_type, make, model, condition_type, price_min, price_max, province,
 * salesdesk_id (the desk the form is on, optional), website (honeypot, must be empty).
 * Sends the confirmation email (double opt-in). Response: { ok: bool, message: string }.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/car_requests.php';
require_once '../../includes/buyer_accounts.php';

applyCachePolicy('api');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}
$submitted = $_POST[CSRF_TOKEN_NAME] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (empty($_SESSION[CSRF_TOKEN_NAME]) || !hash_equals((string) $_SESSION[CSRF_TOKEN_NAME], (string) $submitted)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Please reload the page and try again.']);
    exit;
}
if (!checkApiRateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 'car_request', 4)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'message' => 'Please wait a minute and try again.']);
    exit;
}
if (trim((string) ($_POST['website'] ?? '')) !== '') {        // honeypot: looks fine to a bot, does nothing
    echo json_encode(['ok' => true, 'message' => 'Check your email to confirm.']);
    exit;
}

try {
    // 0070: a signed-in buyer asking with their account's email: on at once, in their My SalesDesk (no confirm email).
    $buyer = sdBuyerCurrent();
    $email = (string) ($_POST['email'] ?? '');
    if ($buyer && str_contains($email, '@') && sdBuyerEmailKey($email) === sdBuyerEmailKey((string) $buyer['email'])) {
        [$ok, $msg] = !empty($_POST['consent'])
            ? sdBuyerAlertCreate($buyer, $_POST)
            : [false, 'Please tick the box so we may email you matching cars.'];
        if (!$ok) {
            http_response_code(422);
        }
        echo json_encode(['ok' => $ok, 'message' => $msg]);
        exit;
    }
    [$ok, $msg] = sdCarRequestCreate($_POST, (string) ($_POST['email'] ?? ''), !empty($_POST['consent']),
        isset($_POST['salesdesk_id']) && ctype_digit((string) $_POST['salesdesk_id']) ? (int) $_POST['salesdesk_id'] : null);
    if (!$ok) {
        http_response_code(422);
    }
    echo json_encode(['ok' => $ok, 'message' => $msg]);
} catch (Throwable $e) {
    error_log('[SalesDesk car-requests/create] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Something went wrong. Please try again.']);
}
