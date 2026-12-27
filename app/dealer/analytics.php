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
require_once '../../includes/crm.php';

applyCachePolicy('auth');
$ws       = requireDealerWorkspace();
$dealerId = (int) $ws['dealer_id'];
$get      = sdAnQuery($_GET);

$range  = sdAnPeriodKey($get['range'] ?? null);
$scope  = sdAnScopeDealer($dealerId);
$r      = sdAnReport($scope, $range);
$period = $r['period'];

// Brokers' desks on the dealership's cars, straight-on-SalesDesk included.
$rows = [];
foreach (sdAnBrokersOn($scope, $period, 10) as $id => $b) {
    if ($id !== 0 && !isset($b['name'])) {
        continue;
    }
    $rows[] = ['broker' => $id === 0
        ? sdAnName('Straight on SalesDesk', 'No broker')
        : sdAnName((string) $b['name'], (string) $b['broker'], $b['live'] ? '/app/dealer/broker?' . http_build_query(['desk' => $id, 'range' => $range]) : null)] + $b;
}
$after = '<section class="an-block"><h2 class="ui-section-title">Where your enquiries come from</h2>'
    . ($rows ? sdAnTable(['broker' => ['Broker', false]] + SD_AN_COLS, $rows) : '<p class="an-none">No broker activity on your cars in this period yet.</p>')
    . '<p class="an-block__foot">' . sdUiButton('See all brokers', '/app/dealer/brokers?view=all', 'secondary', 'fa-solid fa-handshake') . '</p></section>';

// Sales execs: traffic on the cars they listed; the enquiries assigned to them and their time to first contact.
$end     = sdAnShift($period['to'], 1);
$crm     = sdCrmReady();
$traffic = sdAnTrafficBy($scope, $period, 'exec_id');
$leads   = [];
$who = $crm ? 'l.assigned_user_id' : '(SELECT se.user_id FROM cars c JOIN sales_executives se ON se.id = c.uploaded_by_exec_id WHERE c.id = l.car_id)';
foreach (sdAnRows("SELECT {$who} AS uid, COUNT(*) AS leads, " . ($crm ? 'AVG(TIMESTAMPDIFF(MINUTE, l.created_at, l.first_contact_at))' : 'NULL') . " AS mins
                   FROM leads l WHERE l.dealer_id = ? AND l.created_at >= ? AND l.created_at < ? GROUP BY uid", [$dealerId, $period['from'], $end]) as $x) {
    $leads[(int) $x['uid']] = $x;
}
$sold = array_column(sdAnRows("SELECT {$who} AS uid, COUNT(*) AS n FROM leads l WHERE l.dealer_id = ? AND l.status = 'closed'
                               AND l.status_updated_at >= ? AND l.status_updated_at < ? GROUP BY uid", [$dealerId, $period['from'], $end]), 'n', 'uid');
$execs = [];
foreach (sdAnRows("SELECT se.id, se.user_id, se.job_title, se.verification_status, TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name,
                          (SELECT COUNT(*) FROM cars c WHERE c.uploaded_by_exec_id = se.id AND c.dealer_id = se.dealer_id AND c.status = 'active') AS cars
                   FROM sales_executives se LEFT JOIN profiles p ON p.user_id = se.user_id
                   WHERE se.dealer_id = ? AND se.verification_status IN ('verified', 'suspended')", [$dealerId]) as $x) {
    $l       = $leads[(int) $x['user_id']] ?? ['leads' => 0, 'mins' => null];
    $execs[] = ['exec' => sdAnName((string) $x['name'], (string) $x['job_title'], null, $x['verification_status'] === 'verified' ? '' : sdUiPill('suspended')),
                'cars' => $x['cars'], 'views' => $traffic[(int) $x['id']]['views'] ?? 0, 'leads' => $l['leads'], 'sold' => $sold[(int) $x['user_id']] ?? 0,
                'time' => ['html' => sdUiE(sdAnFirstContact($l['mins']))]];
}
usort($execs, static fn(array $a, array $b): int => [$b['sold'], $b['leads'], $b['views']] <=> [$a['sold'], $a['leads'], $a['views']]);
if ($execs) {
    $after .= '<section class="an-block"><h2 class="ui-section-title">Your sales execs</h2>'
        . sdAnTable(['exec' => ['Sales exec', false], 'cars' => ['Live cars', true], 'views' => ['Car views', true], 'leads' => ['Enquiries', true], 'sold' => ['Sold', true], 'time' => ['First contact', true]], $execs) . '</section>';
}
$after .= sdAnPipelineHtml($scope, $period);

$pageTitle   = 'Analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
ob_start();
echo sdUiPageHeader('*Analytics*', 'How buyers find your cars, and what they do next'),
     sdAnReportHtml($r, ['path' => '/app/dealer/analytics', 'measure' => $get['show'] ?? '', 'value' => true, 'after' => $after]);
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
