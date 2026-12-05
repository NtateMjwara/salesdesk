<?php
/**
 * SalesDesk — CFAO import for sales execs. 0047.
 *
 * Verified execs at a dealership with CFAO import switched on can bring the dealership's CFAO stock in
 * from the nightly CFAO copy (brand importers only for execs, as with Motus). The principal is notified about
 * each import (or the SalesDesk managers, when SalesDesk runs the dealership) and it's in the audit log.
 * Shared page: views/partials/import/cfao-page.php.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
$exec = sdExecImportContext('cfao');

$cfCtx = [
    'dealer_id'    => $exec['dealer_id'],
    'company_name' => $exec['company_name'],
    'actor_id'     => $exec['user_id'],
    'who'          => 'exec',
    'ws'           => null,
    'exec'         => $exec,
    'back'         => null,
];
require __DIR__ . '/../../views/partials/import/cfao-page.php';
