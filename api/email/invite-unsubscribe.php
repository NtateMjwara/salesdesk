<?php
/**
 * SalesDesk — one-click "don't contact me" for broker invites (0064, RFC 8058).
 * URL (List-Unsubscribe header of each invite): /api/email/invite-unsubscribe.php?t={token}
 *
 * Mail apps POST "List-Unsubscribe=One-Click" here. The secret token in the URL is the proof, and all it can do is
 * put that one address on the do-not-contact list. A GET goes to the page with the button instead.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/comms.php';

applyCachePolicy('api');
$token = (string) ($_GET['t'] ?? '');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /auth/invite-optout?t=' . rawurlencode($token), true, 303);
    exit;
}
header('Content-Type: text/plain; charset=utf-8');
[$ok, $msg] = sdCommsOptOut($token, 'one_click');
if (!$ok) {
    http_response_code(404);
}
echo $msg;
