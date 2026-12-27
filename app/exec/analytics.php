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
require_once '../../includes/crm.php';

applyCachePolicy('auth');
$exec  = sdAnExec(requireExecVerified(), (int) $_SESSION['user_id']);
$get   = sdAnQuery($_GET);
$range = sdAnPeriodKey($get['range'] ?? null);
$scope = sdAnScopeExec($exec);
$r     = sdAnReport($scope, $range);

$rows = [];
foreach (sdAnBrokersOn($scope, $r['period'], 10) as $id => $b) {
    if ($id !== 0 && !isset($b['name'])) {
        continue;
    }
    $rows[] = ['broker' => $id === 0
        ? sdAnName('Straight on SalesDesk', 'No broker')
        : sdAnName((string) $b['name'], (string) $b['broker'], $b['live'] ? '/app/exec/broker?' . http_build_query(['desk' => $id, 'range' => $range]) : null)] + $b;
}
$after = '<section class="an-block"><h2 class="ui-section-title">Where your enquiries come from</h2>'
    . ($rows ? sdAnTable(['broker' => ['Broker', false]] + SD_AN_COLS, $rows) : '<p class="an-none">No broker activity on your cars in this period yet.</p>')
    . '<p class="an-block__foot">' . sdUiButton('See all brokers', '/app/exec/brokers?view=all', 'secondary', 'fa-solid fa-handshake') . '</p></section>';
$mins = sdCrmReady() ? sdAnRows("SELECT AVG(TIMESTAMPDIFF(MINUTE, l.created_at, l.first_contact_at)) AS m FROM leads l WHERE {$scope['l'][0]} AND l.created_at >= ? AND l.created_at < ?",
    [...$scope['l'][1], $r['period']['from'], sdAnShift($r['period']['to'], 1)])[0]['m'] : null;
$after .= sdAnPipelineHtml($scope, $r['period'], $mins !== null ? 'You make first contact after ' . sdAnFirstContact($mins) . ' on average.' : '');

$pageTitle   = 'Analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
ob_start();
echo sdUiPageHeader('*Analytics*', 'The cars you listed, and the enquiries assigned to you'),
     sdAnReportHtml($r, ['path' => '/app/exec/analytics', 'measure' => $get['show'] ?? '', 'value' => true, 'after' => $after]);
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
