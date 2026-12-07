<?php
/**
 * SalesDesk — Admin: Approvals  (0012, agents added in 0013)
 * Route: /app/admin/approvals[?tab=execs|agents]
 *
 * One place for everything waiting on this admin:
 *   execs  — sales execs asking to join a dealership the admin manages
 *   agents — brokers applying to a business network (plans 2b: scoped through
 *            the dealerships the admin manages)
 *
 * Both lists are scoped (dealer_managers / organization_managers), and the
 * review helpers re-check scope, so a tampered id can't reach anything else.
 * Replaces /app/admin/exec-approvals (which now redirects here).
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/admin_scope.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireRole('admin');
adminRequireSchema('Approvals');   // clear 'run migration' screen if the DB is behind

$adminId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';
    $kind   = ($_POST['kind'] ?? 'exec') === 'agent' ? 'agent' : 'exec';
    $reason = (string) ($_POST['reason'] ?? '');

    if (in_array($action, ['approve', 'reject'], true)) {
        [$ok, $msg] = $kind === 'agent'
            ? adminReviewAgent($adminId, (int) ($_POST['member_id'] ?? $_POST['target_id'] ?? 0), $action, $reason)
            : adminReviewSalesExec($adminId, (int) ($_POST['exec_id'] ?? $_POST['target_id'] ?? 0), $action, $reason);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect('/app/admin/approvals?tab=' . ($kind === 'agent' ? 'agents' : 'execs'));
}

$pending      = adminPendingExecApplications($adminId);
$agentPending = adminPendingAgentApplications($adminId);

$netsLive = !sdNetworksRetired();   // new pricing, phase 6: no network applications once networks are retired
$tab = $_GET['tab'] ?? '';
if (!$netsLive || !in_array($tab, ['execs', 'agents'], true)) {
    $tab = (!$pending && $agentPending) ? 'agents' : 'execs';
}

ob_start();
?>
<?= sdUiPageHeader('Approvals', (count($pending) + count($agentPending)) . ' waiting') ?>

<?= sdUiSegmented([
    'execs'  => ['label' => 'Sales execs', 'href' => '?tab=execs', 'count' => count($pending) ?: null, 'alert' => (bool) $pending],
] + ($netsLive ? [
    'agents' => ['label' => 'Network brokers', 'href' => '?tab=agents', 'count' => count($agentPending) ?: null, 'alert' => (bool) $agentPending],
] : []), $tab, 'Approval queues') ?>

<?php if ($tab === 'execs'): ?>
  <p class="adm-muted adm-gap">
    Sales executives asking to join a dealership you manage. Approving lets them upload cars and receive leads for it.
  </p>
  <?php if (!$pending): ?>
    <?= sdUiEmpty('No sales exec requests waiting.', 'New requests show up here and in your notifications.', [], 'fa-solid fa-circle-check', 'done') ?>
  <?php else: ?>
    <?php $showDealer = true; include __DIR__ . '/../../views/partials/admin/exec-requests-table.php'; ?>
  <?php endif; ?>
<?php else: ?>
  <p class="adm-muted adm-gap">
    Brokers applying to join the network of a dealership you manage. Approved brokers carry the business's name, and their
    leads on its cars count towards the network. They can still share any car, and their commission is unchanged.
  </p>
  <?php if (!$agentPending): ?>
    <?= sdUiEmpty('No network applications waiting.', 'New applications show up here and in your notifications.', [], 'fa-solid fa-circle-check', 'done') ?>
  <?php else: ?>
    <?php $showOrg = true; include __DIR__ . '/../../views/partials/admin/agent-requests-table.php'; ?>
  <?php endif; ?>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Approvals | Admin';
$pageStyles  = ['/assets/css/admin.css'];
$pageScripts = ['/assets/js/admin.js'];
require_once '../../views/layout-app.php';
