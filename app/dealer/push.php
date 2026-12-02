<?php
/**
 * SalesDesk — Dealer: Push cars (paid distribution step 4, 0041; includes/pushes.php).
 * Choose brokers' desks, choose cars, review the cost, push. Lists cars on desks (renewal on/off), waiting (Elite) and
 * ended pushes. Anyone who can make changes in the workspace pushes from the business's credit.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/pushes.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
$ws = requireDealerWorkspace();

$ctx = sdPushContext('dealer', (int) $ws['actor_id'], (int) $ws['dealer_id']);
$pp  = sdPushPage($ctx, !empty($ws['can_write']), '/app/dealer/push', '/app/dealer/credit');

$pageTitle   = 'Paid listings';
$pageStyles  = ['/assets/css/push.css'];
$pageScripts = ['/assets/js/push.js'];
ob_start();
require __DIR__ . '/../../views/partials/push/page.php';
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
