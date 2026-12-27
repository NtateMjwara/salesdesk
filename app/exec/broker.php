<?php
/**
 * SalesDesk — Sales exec: one broker's analytics (?desk=), the whole desk or our cars on it (0074; Sfiso, 27 Dec 2026).
 * includes/analytics_brokers.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/analytics_brokers.php';

applyCachePolicy('auth');
$exec = sdAnExec(requireExecVerified(), (int) $_SESSION['user_id']);
$who  = ['role' => 'exec', 'dealer' => $exec['dealer'], 'exec' => $exec, 'base' => '/app/exec', 'can_place' => true];

$pageContent = sdAnBrokerPage($who, $_GET);
if ($pageContent === null) {
    $_SESSION['flash_error'] = 'That broker’s desk isn’t on SalesDesk any more.';
    redirect('/app/exec/brokers');
}
$pageTitle   = 'Broker analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
