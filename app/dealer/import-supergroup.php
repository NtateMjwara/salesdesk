<?php
/**
 * SalesDesk — Super Group import (dealer side). 0061.
 *
 * Only for dealerships with Super Group import switched on (Admin → Dealership → Platform controls; see
 * includes/imports.php). Principal, delegate or operating admin; a superadmin may also refresh a principal-owned
 * dealership's stock here. The page itself (dealership picker and import) is shared with verified sales execs:
 * views/partials/import/supergroup-page.php. How the Super Group copy works: includes/supergroup.php.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/dealer_context.php';
// 0015: principal, or admin in a dealer workspace. inventory_refresh: a
// superadmin may also import here on a principal-owned dealership.
$ws = requireDealerWorkspace(['inventory_refresh' => true]);
sdRequireImporterForDealer($ws, 'supergroup');

$sgCtx = [
    'dealer_id'    => (int) $ws['dealer_id'],
    'company_name' => (string) $ws['company_name'],
    'actor_id'     => (int) $_SESSION['user_id'],
    'who'          => 'dealer',
    'ws'           => $ws,
    'exec'         => null,
    'back'         => '/app/dealer/import',
];
require __DIR__ . '/../../views/partials/import/supergroup-page.php';
