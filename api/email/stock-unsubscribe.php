<?php
/**
 * SalesDesk — one-click unsubscribe for the weekly broker stock email (0031, RFC 8058).
 * URL (List-Unsubscribe header of each email): /api/email/stock-unsubscribe.php?t={token}
 *
 * Mail apps (Gmail, Apple Mail, Outlook) POST "List-Unsubscribe=One-Click" here when the broker
 * presses their Unsubscribe button. There is no session or CSRF token in that request by design:
 * the random 32-hex token in the URL is the proof, and the only thing it can do is turn this one
 * email off. A GET (someone opening the link) goes to the page with a button instead.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/stock_digest.php';

applyCachePolicy('api');
$token = (string) ($_GET['t'] ?? '');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /auth/email-preferences?t=' . rawurlencode($token), true, 303);
    exit;
}

$broker = sdStockDigestByToken($token);
header('Content-Type: text/plain; charset=utf-8');
if (!$broker) {
    http_response_code(404);
    echo 'Unknown link.';
    exit;
}
sdStockDigestSetOptOut((int) $broker['user_id'], true, 'one_click');
echo 'Unsubscribed from the weekly SalesDesk stock email.';
