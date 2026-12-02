<?php
/**
 * SalesDesk — Sales exec: Push cars (paid distribution step 4, 0041; includes/pushes.php).
 * Same flow as the dealer page; the exec pays from their own credit or, when allowed, the business's (monthly limit).
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/pushes.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireExecVerified();

$ctx = sdPushContext('exec', (int) $_SESSION['user_id']);
$pp  = sdPushPage($ctx, $ctx !== null, '/app/exec/push', '/app/exec/credit');

$pageTitle   = 'Paid listings';
$pageStyles  = ['/assets/css/push.css'];
$pageScripts = ['/assets/js/push.js'];
ob_start();
require __DIR__ . '/../../views/partials/push/page.php';
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
