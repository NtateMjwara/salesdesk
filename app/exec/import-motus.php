<?php
/**
 * SalesDesk — Motus import for sales execs. UX phase 5, 0029; from Motus Select since 0049.
 *
 * Verified execs at a dealership with Motus import switched on can bring the dealership's stock in from
 * Motus (decided by Sfiso, 29 Nov 2026: Motus only, no CSV for execs). The principal is notified about
 * each import (or the SalesDesk managers, when SalesDesk runs the dealership) and it's in the audit log.
 * Shared page: views/partials/import/motus-page.php.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
$exec = sdExecImportContext('motus');

$motusCtx = [
    'dealer_id'    => $exec['dealer_id'],
    'company_name' => $exec['company_name'],
    'actor_id'     => $exec['user_id'],
    'who'          => 'exec',
    'ws'           => null,
    'exec'         => $exec,
    'back'         => null,
];
require __DIR__ . '/../../views/partials/import/motus-page.php';
