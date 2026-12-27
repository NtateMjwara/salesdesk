<?php
/**
 * SalesDesk — Dealer: Brokers (0057 audit, E1: who carries the dealership's cars; 0074: every broker's analytics, over any period).
 * Read-only. Brokers' contact details are not shown: talk to a broker about a lead through the lead's questions.
 * includes/analytics_brokers.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/analytics_brokers.php';

applyCachePolicy('auth');
$ws  = requireDealerWorkspace();
$who = ['role' => 'dealer', 'dealer' => (int) $ws['dealer_id'], 'exec' => null, 'base' => '/app/dealer', 'can_place' => !empty($ws['can_write'])];

$pageTitle   = 'Brokers';
$pageStyles  = ['/assets/css/analytics.css'];
$pageContent = sdAnBrokersPage($who, $_GET);
require_once '../../views/layout-app.php';
