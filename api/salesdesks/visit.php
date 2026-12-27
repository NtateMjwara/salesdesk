<?php
/**
 * SalesDesk — A visit to a broker's desk (new pricing, phase 3, 0053; includes/desk_visits.php).
 * POST /api/salesdesks/visit.php   desk=<salesdesks.id>  from=<how they arrived, see api/cars/activity.php>
 *
 * Sent by assets/js/desk-visit.js from the desk's own pages (storefront and car pages), once per page. Counts the
 * browser as one of the desk's unique visitors (broker tiers), and as a visit in the broker's Analytics (0074). Bots, the broker's own browser and staff aren't counted.
 * Creates the sd_vid visitor cookie if the browser has none (a person who opens a desk, as when opening a car).
 *
 * Responses: 204 always for a well-formed request (the page never needs an answer); 403 without the same-origin
 * header; 405 for anything but POST; 429 when rate limited.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
if (isset($_COOKIE['SD_SESS'])) {
    require_once '../../includes/session.php';   // only to tell the desk's owner and staff apart; no session for others
}
require_once '../../includes/visitor.php';
require_once '../../includes/desk_visits.php';
require_once '../../includes/analytics.php';

applyCachePolicy('api');
header('Cache-Control: no-store, private');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    http_response_code(403);
    exit;
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
try {
    if (!checkApiRateLimit($ip, 'desk_visit', 60)) {
        http_response_code(429);
        exit;
    }
    $deskId = (int) ($_POST['desk'] ?? 0);
    if ($deskId > 0 && sdDeskVisitsReady() && !sdDeskVisitIsBot((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
        $visitor = initVisitorSession();
        if (in_array(sdDeskVisitRecord($deskId, $visitor, $ip), ['counted', 'seen'], true)) {
            sdAnDeskVisit($deskId, $visitor, is_string($_POST['from'] ?? null) ? mb_substr($_POST['from'], 0, 120) : '');   // 0074: visits per day
        }
    }
} catch (Throwable $e) {
    error_log('[SalesDesk desk visit] ' . $e->getMessage());
}
http_response_code(204);
