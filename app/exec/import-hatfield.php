<?php
/**
 * SalesDesk — Hatfield import for sales execs. 0046.
 *
 * Verified execs at a dealership with Hatfield import switched on can bring the dealership's Hatfield stock in
 * from the nightly Hatfield copy (brand importers only for execs, as with Motus). The principal is notified about
 * each import (or the SalesDesk managers, when SalesDesk runs the dealership) and it's in the audit log.
 * Shared page: views/partials/import/hatfield-page.php.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/imports.php';

applyCachePolicy('auth');
$exec = sdExecImportContext('hatfield');

$hfCtx = [
    'dealer_id'    => $exec['dealer_id'],
    'company_name' => $exec['company_name'],
    'actor_id'     => $exec['user_id'],
    'who'          => 'exec',
    'ws'           => null,
    'exec'         => $exec,
    'back'         => null,
];
require __DIR__ . '/../../views/partials/import/hatfield-page.php';
