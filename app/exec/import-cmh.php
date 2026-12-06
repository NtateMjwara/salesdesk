<?php
/**
 * SalesDesk — CMH import for sales execs. 0050.
 *
 * Verified execs at a dealership with CMH import switched on can bring the dealership's CMH stock in
 * from the nightly CMH copy (brand importers only for execs, as with Motus). The principal is notified about
 * each import (or the SalesDesk managers, when SalesDesk runs the dealership) and it's in the audit log.
 * Shared page: views/partials/import/cmh-page.php.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
$exec = sdExecImportContext('cmh');

$cmhCtx = [
    'dealer_id'    => $exec['dealer_id'],
    'company_name' => $exec['company_name'],
    'actor_id'     => $exec['user_id'],
    'who'          => 'exec',
    'ws'           => null,
    'exec'         => $exec,
    'back'         => null,
];
require __DIR__ . '/../../views/partials/import/cmh-page.php';
