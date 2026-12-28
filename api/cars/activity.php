<?php
/**
 * SalesDesk — what buyers do on public pages, counted as totals (0074; includes/analytics.php).
 * POST /api/cars/activity.php, sent by assets/js/car-activity.js:
 *   from   how the visitor arrived: a ?via= tag, the host of the page before, 'internal', or empty
 *   shown  "carId:desk-slug,carId:,…"  cars seen in a list (the desk their link goes to; empty = straight on SalesDesk)
 *   view   carId   a car page was opened        desk  the desk it was opened through (salesdesks.id, 0 = none)
 *   act    whatsapp | enquire | shares | saves | photos, with car and desk (id) or slug
 *
 * A person counts once a day for each thing. Bots and people signed in to the portal aren't counted.
 * Responses: 204 for a well-formed request (the page never needs an answer); 403 / 405 / 429 as elsewhere.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
if (isset($_COOKIE['SD_SESS'])) {
    require_once '../../includes/session.php';   // only to leave out people who work on SalesDesk
    session_write_close();                       // the page's other requests don't wait for this one
}
require_once '../../includes/visitor.php';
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
try {
    if (!checkApiRateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 'car_activity', 120)) {
        http_response_code(429);
        exit;
    }
    $in      = static fn(string $k): string => is_string($_POST[$k] ?? null) ? mb_substr((string) $_POST[$k], 0, 8000) : '';
    $visitor = sdVisitorPeek();   // never makes a visitor record or a cookie
    if (sdAnCounts($visitor)) {
        $from = mb_substr($in('from'), 0, 120);
        sdAnArrived($visitor, $from);
        sdAnSiteVisit($visitor, $from);   // 0078: once a day, whatever the page

        $shown = [];
        foreach (array_slice(explode(',', $in('shown')), 0, SD_AN_MAX_SHOWN) as $pair) {
            if (preg_match('/^(\d{1,9}):([a-z0-9\-]{0,120})$/', $pair, $m)) {
                $shown[(int) $m[1]] = $m[2];
            }
        }
        sdAnCountCars('shown', sdAnResolveCars($shown), $visitor);

        if (($carId = (int) $in('view')) > 0 && ($car = sdAnResolveCars([$carId => (int) $in('desk')]))) {
            sdAnCarView($car[0], $visitor, $from);
        }
        if (in_array($in('act'), ['whatsapp', 'enquire', 'shares', 'saves', 'photos'], true) && ($carId = (int) $in('car')) > 0) {
            $slug = preg_match('/^[a-z0-9\-]{1,120}$/', $in('slug')) ? $in('slug') : '';
            sdAnCountCars($in('act'), sdAnResolveCars([$carId => $slug !== '' ? $slug : (int) $in('desk')]), $visitor);
        }
    }
} catch (Throwable $e) {
    error_log('[SalesDesk car activity] ' . $e->getMessage());
}
http_response_code(204);
