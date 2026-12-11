<?php
/**
 * SalesDesk — Super Group import for sales execs. 0061.
 *
 * Verified execs at a dealership with Super Group import switched on can bring the dealership's Super Group stock in
 * from the nightly Super Group copy (brand importers only for execs, as with Motus). The principal is notified about
 * each import (or the SalesDesk managers, when SalesDesk runs the dealership) and it's in the audit log.
 * Shared page: views/partials/import/supergroup-page.php.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
$exec = sdExecImportContext('supergroup');

$sgCtx = [
    'dealer_id'    => $exec['dealer_id'],
    'company_name' => $exec['company_name'],
    'actor_id'     => $exec['user_id'],
    'who'          => 'exec',
    'ws'           => null,
    'exec'         => $exec,
    'back'         => null,
];
require __DIR__ . '/../../views/partials/import/supergroup-page.php';
