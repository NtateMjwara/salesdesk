<?php
/**
 * SalesDesk — one-click unsubscribe for car request emails (0036, RFC 8058).
 * URL (List-Unsubscribe header of each digest): /api/email/car-request-unsubscribe.php?t={token}
 *
 * Mail apps POST "List-Unsubscribe=One-Click" here. The secret token in the URL is the proof, and all it can do is
 * stop this one request (which also removes the email address). A GET goes to the request's page instead.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/car_requests.php';

applyCachePolicy('api');
$token = (string) ($_GET['t'] ?? '');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /car-requests/?t=' . rawurlencode($token), true, 303);
    exit;
}
header('Content-Type: text/plain; charset=utf-8');
if (!sdCarRequestByToken($token)) {
    http_response_code(404);
    echo 'Unknown link.';
    exit;
}
[, $msg] = sdCarRequestStop($token);
echo $msg;
