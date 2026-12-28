<?php
/**
 * SalesDesk — Sales exec: Analytics (0074, docs/decisions/analytics.md). Traffic on the cars they listed at their
 * dealership, and the enquiries assigned to them (0057 audit, B1 and F: the same leads as their Leads page).
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/analytics_ui.php';

applyCachePolicy('auth');
$exec  = sdAnExec(requireExecVerified(), (int) $_SESSION['user_id']);
$get   = sdAnQuery($_GET);
$range = sdAnPeriodKey($get['range'] ?? null);
$scope = sdAnScopeExec($exec);
$r     = sdAnReport($scope, $range);

$mins  = sdAnFirstContactMins($scope, $r['period']);
$after = sdAnBrokersSection($scope, $r['period'], 'Where your enquiries come from', '/app/exec/broker', sdUiButton('See all brokers', '/app/exec/brokers?view=all', 'secondary', 'fa-solid fa-handshake'))
    . sdAnPipelineHtml($scope, $r['period'], $mins !== null ? 'You make first contact after ' . sdAnFirstContact($mins) . ' on average.' : '');

$pageTitle   = 'Analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
ob_start();
echo sdUiPageHeader('*Analytics*', 'The cars you listed, and the enquiries assigned to you'),
     sdAnReportHtml($r, ['path' => '/app/exec/analytics', 'measure' => $get['show'] ?? '', 'value' => true, 'after' => $after]);
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
