<?php
/**
 * SalesDesk — "What's my car worth?" as a short line, for the price field of the trade-in form (private sellers
 * phase 4, 0085). GET /api/private/worth?make=&model=&year=&km=
 *
 * Public and not personal (the same figures as /sell-my-car, includes/car_worth.php). Response JSON:
 * { ok: true, text: "Similar cars on SalesDesk ask R 172 000 – R 191 000." } or { ok: false, text: "" }.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/vehicle_vocab.php';
require_once '../../includes/car_worth.php';

applyCachePolicy('api');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$out = ['ok' => false, 'text' => ''];
try {
    if (!checkApiRateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 'car_worth', 30)) {
        http_response_code(429);
        echo json_encode($out);
        exit;
    }
    $km = trim((string) ($_GET['km'] ?? ''));
    $w  = sdCarWorthEstimate(mb_substr((string) ($_GET['make'] ?? ''), 0, 60), mb_substr((string) ($_GET['model'] ?? ''), 0, 100),
                             (int) ($_GET['year'] ?? 0), $km === '' ? null : (int) preg_replace('/\D/', '', $km));
    if ($w && $w['ok']) {
        $out = ['ok' => true, 'text' => 'Similar cars on SalesDesk ask ' . sdCarWorthRand($w['low']) . ' – ' . sdCarWorthRand($w['high']) . '.'];
    } elseif ($w) {
        $out = ['ok' => false, 'text' => 'Too few similar cars on SalesDesk to compare. Dealership offers will tell you what it’s worth.'];
    }
} catch (Throwable $ex) {
    error_log('[SalesDesk car worth api] ' . $ex->getMessage());
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
