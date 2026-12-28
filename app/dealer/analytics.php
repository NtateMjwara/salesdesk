<?php
/**
 * SalesDesk — Dealer: Analytics (0074, docs/decisions/analytics.md). Traffic, taps, enquiries and sales on the
 * dealership's cars over a week, a month, 90 days, 6 months, a year or all time; its brokers; its sales execs.
 * Numbers: includes/analytics.php; the report: includes/analytics_ui.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/analytics_ui.php';

applyCachePolicy('auth');
$ws       = requireDealerWorkspace();
$dealerId = (int) $ws['dealer_id'];
$get      = sdAnQuery($_GET);

$range  = sdAnPeriodKey($get['range'] ?? null);
$scope  = sdAnScopeDealer($dealerId);
$r      = sdAnReport($scope, $range);
$period = $r['period'];

$after = sdAnBrokersSection($scope, $period, 'Where your enquiries come from', '/app/dealer/broker', sdUiButton('See all brokers', '/app/dealer/brokers?view=all', 'secondary', 'fa-solid fa-handshake'))
    . sdAnExecsSection($dealerId, $scope, $period, 'Your sales execs')
    . sdAnPipelineHtml($scope, $period);

$pageTitle   = 'Analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
ob_start();
echo sdUiPageHeader('*Analytics*', 'How buyers find your cars, and what they do next'),
     sdAnReportHtml($r, ['path' => '/app/dealer/analytics', 'measure' => $get['show'] ?? '', 'value' => true, 'after' => $after]);
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
