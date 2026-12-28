<?php
/**
 * SalesDesk — sign in to a buyer account with an emailed code (0070, docs/decisions/buyer-accounts.md).
 * POST /api/account/code.php
 *   action=start   email, first_name (optional), desk (the desk page's slug, optional), ref (a broker link, optional),
 *                  save_car (a car id to save once signed in, optional), change=1 (a signed-in buyer's new email)
 *   action=verify  code
 *
 * Used by the sign-up sheet (assets/js/buyer-account.js), the Sign in page's "Buying a car" tab and My SalesDesk →
 * My details. Only the browser that asked for the code can type it (includes/buyer_accounts.php).
 *
 * Response JSON: { ok, message, email?, new?, first_name?, saved_car? }
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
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
$action = (string) ($_POST['action'] ?? '');
if (!checkApiRateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 'buyer_code_' . ($action === 'verify' ? 'verify' : 'start'), $action === 'verify' ? 20 : 6)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'message' => 'Please wait a minute and try again.']);
    exit;
}

try {
    if ($action === 'start') {
        $ctx = ['first_name' => (string) ($_POST['first_name'] ?? '')];
        if (!empty($_POST['change'])) {
            $me = sdBuyerCurrent();
            if (!$me) {
                http_response_code(401);
                echo json_encode(['ok' => false, 'message' => 'Please sign in again.']);
                exit;
            }
            $ctx = ['account_id' => (int) $me['id']];
        } else {
            require_once '../../includes/broker_memory.php';
            if (sdMemReady() && !empty($_POST['sent_by'])) {
                sdMemAnswer(initVisitorSession(), $_POST['sent_by']);   // 0081: "Did … send you here?"
            }
            $desk = sdBuyerSignupDesk((string) ($_POST['desk'] ?? ''), (string) ($_POST['ref'] ?? ''));
            $ctx['desk_id'] = $desk ? (int) $desk['id'] : null;
            $car = (string) ($_POST['save_car'] ?? '');
            $ctx['save_car_id'] = ctype_digit($car) ? (int) $car : null;
        }
        [$ok, $msg, $masked] = sdBuyerCodeStart((string) ($_POST['email'] ?? ''), $ctx);
        if (!$ok) {
            http_response_code(422);
        }
        echo json_encode(['ok' => $ok, 'message' => $msg, 'email' => $masked]);
        exit;
    }
    if ($action === 'verify') {
        [$ok, $msg, $res] = sdBuyerCodeVerify((string) ($_POST['code'] ?? ''));
        if (!$ok) {
            http_response_code(422);
        }
        echo json_encode(['ok' => $ok, 'message' => $msg] + $res);
        exit;
    }
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Unknown action.']);
} catch (Throwable $e) {
    error_log('[SalesDesk account/code] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Something went wrong. Please try again.']);
}
