<?php
/**
 * SalesDesk — Buyer demand, platform view (superadmins; includes/buyer_demand.php, 1 Dec 2026).
 * Every group of live car requests, however small (dealers and brokers only see groups of SD_DEMAND_MIN_GROUP or
 * more), with how many cars on SalesDesk fit each one. Counts only: no buyer details.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/buyer_demand.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/superadmin.php';
requireSuperadmin();   // platform-wide page

$province = in_array($_GET['province'] ?? '', SD_REQ_PROVINCES, true) ? (string) $_GET['province'] : null;

$dm         = sdBuyerDemand($province, 1);
$dmFull     = true;
$dmAdmin    = true;
$dmAction   = '/app/admin/demand';
$dmProvince = $province;
$dmNotReady = 'Run database update 0036 (car requests) in Database updates first.';
$dmUpgrade  = null;
$dmStock    = static function (array $g) use ($province): array {
    $n = sdDemandStockCount($g, ['market' => true, 'province' => $province]);
    return ['meta' => [number_format($n, 0, '.', ' ') . ' car' . ($n === 1 ? '' : 's') . ' on SalesDesk fit'], 'href' => null];
};

$pageTitle  = 'Buyer demand';
$pageStyles = ['/assets/css/demand.css'];
ob_start();
require __DIR__ . '/../../views/partials/demand/report.php';
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
