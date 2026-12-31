<?php
/**
 * SalesDesk — a booked viewing as a calendar file (private sellers phase 4, 0085).
 * URL: /account/viewing?v={id}&k={token}, from the booked email and the conversation.
 *
 * No sign-in (calendar apps open the link on their own). The token is the viewing's own random key; the file has the
 * car and the time only: no names, numbers or address. Only booked viewings; anything else is "not found".
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/schema.php';
require_once '../includes/private_sellers.php';
require_once '../includes/private_viewings.php';

header('X-Robots-Tag: noindex, nofollow', true);
header('Referrer-Policy: no-referrer', true);
header('Cache-Control: private, no-store');

$v = null;
try {
    $v = sdPrivateViewingByToken((int) ($_GET['v'] ?? 0), (string) ($_GET['k'] ?? ''));
} catch (Throwable $ex) {
    error_log('[SalesDesk viewing ics] ' . $ex->getMessage());
}
if (!$v) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This viewing isn’t booked any more.\n";
    exit;
}
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="salesdesk-viewing.ics"');
echo sdPrivateViewingIcs($v);
