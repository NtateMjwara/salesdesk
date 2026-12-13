<?php
/**
 * SalesDesk — one-click "stop announcement emails" (0065, RFC 8058).
 * URL (List-Unsubscribe header of each announcement email): /api/email/announcement-unsubscribe.php?t={token}
 *
 * Mail apps POST "List-Unsubscribe=One-Click" here. The secret token in the URL is the proof, and all it can do is
 * turn off announcement emails for that one person. A GET goes to the page with the button instead.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/announcements.php';

applyCachePolicy('api');
$token = (string) ($_GET['t'] ?? '');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /auth/announcement-emails?t=' . rawurlencode($token), true, 303);
    exit;
}
header('Content-Type: text/plain; charset=utf-8');
$prefs = sdAnnPrefsByToken($token);
if (!$prefs) {
    http_response_code(404);
    echo 'This link doesn’t work any more.';
    exit;
}
[, $msg] = sdAnnSetEmailsOff((int) $prefs['user_id'], true, 'one_click');
echo $msg;
