<?php
/**
 * SalesDesk — a sales exec leaves their dealership, or withdraws a request to join one (0057 audit, C2 and C3).
 * POST only, from Settings (approved execs) or the status page (waiting or suspended execs). The work is
 * sdExecLeave() (includes/exec_lifecycle.php): the exec becomes unplaced, their cars come off SalesDesk, their paid
 * listings end, and their open leads go back to Unassigned. The dealership is told.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/exec_lifecycle.php';

applyCachePolicy('auth');
requireLogin();
if (($_SESSION['user_role'] ?? '') !== 'sales_exec' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/app/exec/dashboard');
}
validateCSRF();

$userId = (int) $_SESSION['user_id'];
$st = Database::getInstance()->prepare("SELECT id, dealer_id FROM sales_executives WHERE user_id = ? LIMIT 1");
$st->execute([$userId]);
$se = $st->fetch();

[$ok, $msg] = $se
    ? sdExecLeave((int) $se['id'], (int) $se['dealer_id'], $userId, 'exec', (string) ($_POST['reason'] ?? ''))
    : [false, 'You’re not on a dealership’s team.'];
$_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
redirect('/app/exec/dashboard');   // shows the "Not on a team" page, with Join a dealership
