<?php
/**
 * SalesDesk — Buyer demand for a dealership (includes/buyer_demand.php, 1 Dec 2026).
 * What buyers have asked to be emailed about, grouped and anonymous, next to how many of the dealership's own cars
 * fit each group. Business Free: the top 3 groups; Business Pro / Enterprise (biz_demand_detail): the full report.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/business.php';
require_once '../../includes/buyer_demand.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
$ws = requireDealerWorkspace();

$dealerId = (int) $ws['dealer_id'];
$orgId    = sdDealerOrgId($dealerId);
$full     = $orgId && sdPlansReady() && canDo('organization', $orgId, 'biz_demand_detail');
$province = $full && in_array($_GET['province'] ?? '', SD_REQ_PROVINCES, true) ? (string) $_GET['province'] : null;

$dm         = sdBuyerDemand($province);
$dmFull     = $full;
$dmAdmin    = false;
$dmAction   = '/app/dealer/demand';
$dmProvince = $province;
$dmNotReady = 'It starts as soon as buyers can ask to be emailed about cars. Check back soon.';
$dmUpgrade  = ['href' => '/app/dealer/plan',
               'text' => 'Business Pro shows every group of buyers, by province, make and budget, next to how many of your cars fit each one.'];
$dmStock    = static function (array $g) use ($dealerId): array {
    $n = sdDemandStockCount($g, ['dealer_id' => $dealerId]);
    return ['meta' => [sdDemandDealerStockText($n)],
            'href' => $n === 0 ? '/app/dealer/car-upload' : '/app/dealer/inventory'];
};

$pageTitle  = 'Buyer demand';
$pageStyles = ['/assets/css/demand.css'];
ob_start();
require __DIR__ . '/../../views/partials/demand/report.php';
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
