<?php
/**
 * SalesDesk — Admin: Analytics, brokers (28 Dec 2026, docs/decisions/analytics.md "Admin").
 * Every broker's desk. includes/analytics_admin.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/analytics_admin.php';

applyCachePolicy('auth');
requireRole('admin');
$a = sdAnAdmin();

$pageContent = sdAnBrokersPage(sdAnAdminWho($a, sdAnPeriodKey($_GET['range'] ?? null)), $_GET);
$pageTitle   = 'Broker analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
