<?php
/**
 * SalesDesk — Broker: Analytics (0074, docs/decisions/analytics.md). Who visits the desk, from where, what they open and
 * tap, and what becomes of it. Dealerships and execs see the same report (Sfiso, 27 Dec 2026), and the page says so.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/analytics_ui.php';

applyCachePolicy('auth');
requireLogin();
requireRole('broker');
$get = sdAnQuery($_GET);

$st = Database::getInstance()->prepare('SELECT id FROM salesdesks WHERE user_id = ? LIMIT 1');
$st->execute([(int) $_SESSION['user_id']]);
$deskId = (int) $st->fetchColumn();
if (!$deskId) {
    redirect('/app/broker/dashboard');
}
$scope = sdAnScopeDesk($deskId);
$r     = sdAnReport($scope, sdAnPeriodKey($get['range'] ?? null));

$pageTitle   = 'Analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
ob_start();
echo sdUiPageHeader('Your desk’s *analytics*', 'Who visits your desk, and what they do there'),
     '<p class="ui-field__help an-privacy">Dealerships and sales execs can see these figures when they choose desks for their cars. They never see your earnings or your buyers’ details.</p>',
     sdAnReportHtml($r, ['path' => '/app/broker/analytics', 'measure' => $get['show'] ?? '', 'interest' => sdAnInterest($scope, $r['period'])]);
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
