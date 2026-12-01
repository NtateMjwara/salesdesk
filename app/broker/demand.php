<?php
/**
 * SalesDesk — Buyer demand for a broker (includes/buyer_demand.php, 1 Dec 2026).
 * What buyers have asked to be emailed about, grouped and anonymous, with how many fitting cars are on the broker's
 * desk and on the Marketplace. Free: the top 3 groups; Pro (demand_detail): the full report.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/buyer_demand.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$userId = (int) $_SESSION['user_id'];
$st     = Database::getInstance()->prepare('SELECT id FROM salesdesks WHERE user_id = ? LIMIT 1');
$st->execute([$userId]);
$deskId = (int) $st->fetchColumn();

$full     = sdPlansReady() && canDo('broker', $userId, 'demand_detail');
$province = $full && in_array($_GET['province'] ?? '', SD_REQ_PROVINCES, true) ? (string) $_GET['province'] : null;

$dm         = sdBuyerDemand($province);
$dmFull     = $full;
$dmAdmin    = false;
$dmAction   = '/app/broker/demand';
$dmProvince = $province;
$dmNotReady = 'It starts as soon as buyers can ask to be emailed about cars. Check back soon.';
$dmUpgrade  = ['href' => '/app/broker/plan',
               'text' => 'Pro shows every group of buyers, by province, make and budget, so you know which cars to put on your desk.'];
$dmStock    = static function (array $g) use ($deskId, $province): array {
    $desk = $deskId ? sdDemandStockCount($g, ['salesdesk_id' => $deskId]) : 0;
    $mkt  = sdDemandStockCount($g, ['market' => true, 'province' => $province]);
    return ['meta' => [$desk . ' on your desk', number_format($mkt, 0, '.', ' ') . ' on the Marketplace'],
            'href' => sdDemandMarketplaceUrl($g, $province)];
};

$pageTitle  = 'Buyer demand';
$pageStyles = ['/assets/css/demand.css'];
ob_start();
require __DIR__ . '/../../views/partials/demand/report.php';
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
