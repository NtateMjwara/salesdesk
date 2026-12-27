<?php
/**
 * SalesDesk — Sales exec: Brokers (0074: every broker's analytics, over any period).
 * Read-only. Brokers' contact details are not shown: talk to a broker about a lead through the lead's questions.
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

$pageTitle   = 'Brokers';
$pageStyles  = ['/assets/css/analytics.css'];
$pageContent = sdAnBrokersPage($who, $_GET);
require_once '../../views/layout-app.php';
