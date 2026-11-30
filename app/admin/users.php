<?php
/**
 * SalesDesk — Admin: Users & CIPC Verifications
 * Route: /app/admin/users[?tab=users|verifications]
 *
 * Users tab (revised Oct 2026)
 *   Views:       Current (default — everyone except suspended) · Pending ·
 *                Suspended. Suspended accounts never show in the everyday
 *                list; they live in their own view.
 *   Narrowing:   search (email, name, phone, company, #id), role chips,
 *                quick filters (email unverified / stuck in signup / joined
 *                this week), sort, paginate.
 *   Row:         open a user (/app/admin/users-view?id=), suspend /
 *                reactivate (dealer principals cascade: listings paused,
 *                commissions frozen); superadmin: quick Activate / Verify.
 *   Bulk:        tick rows → bulk bar. Every action that makes sense for
 *                many users (UA_BULK_ACTIONS in includes/user_admin.php):
 *                admins get Suspend, Reactivate, Set car limit; superadmins
 *                also get Activate, Activate + verify, Finish onboarding,
 *                Mark email verified / unverified, Resend verification
 *                code, Send password reset code, Clear lockout, Export.
 *                A confirmation shows how many will change and why the
 *                rest will be skipped.
 *   Export:      superadmin, step-up (whole filtered list, or the selection).
 * Verifications tab: approve / reject dealer and desk-org CIPC documents.
 *
 * Guards
 *   requireRole('admin'); admins only see / act on users connected to the
 *   dealerships and orgs they manage (0014). Superadmins see everyone.
 *   Admin accounts never appear here — see /app/admin/admins.
 *   All writes validate CSRF and write to audit_logs.
 *   No inline CSS / JS: styles in assets/css/admin.css, behaviour in
 *   assets/js/admin.js (data-* hooks).
 *
 * NOTE: csrf_hidden_field() is declared in includes/csrf.php — don't
 * redeclare it here ("Cannot redeclare csrf_hidden_field()").
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/mailer.php';
require_once '../../includes/response.php';
require_once '../../includes/user_admin.php';   // loads admin_scope.php + superadmin.php
require_once '../../includes/entitlements.php';   // PLANS-1: plan + car limit column
require_once '../../includes/business.php';       // 0020: org verification mirrors the dealership
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireRole('admin');

$pdo          = Database::getInstance();
$adminId      = (int) $_SESSION['user_id'];
$isSuperadmin = isSuperadmin($adminId);
$tab          = ($_GET['tab'] ?? '') === 'verifications' ? 'verifications' : 'users';
$filters      = uaFiltersFromRequest($_GET);
$page         = max(1, (int) ($_GET['page'] ?? 1));
$self         = '/app/admin/users';
$back         = $self . (($q = uaFilterQuery($filters, ['page' => $page > 1 ? $page : ''])) ? '?' . $q : '');

// ── CSV export (superadmin, step-up: it's personal information) ──
//    ?export=csv            → the filtered list
//    ?export=csv&ids=4-9-12 → exactly the selected users (from the bulk bar)
if (($_GET['export'] ?? '') === 'csv') {
    if (!$isSuperadmin) {
        $_SESSION['flash_error'] = 'Only a superadmin can export users.';
        redirect($self);
    }
    $exportIds = uaCleanIds(explode('-', is_string($_GET['ids'] ?? null) ? $_GET['ids'] : ''));
    $again     = $exportIds
        ? $self . '?export=csv&ids=' . implode('-', $exportIds)
        : $self . '?' . uaFilterQuery($filters, ['export' => 'csv']);
    sdRequireStepUp($again, 'Exporting users needs a quick confirmation. Nothing was downloaded yet.');
    uaExportCsv($adminId, $filters, $exportIds);
}

// ── POST handler ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action       = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $returnTo     = sdSafeAdminPath((string) ($_POST['return_to'] ?? $self));
    $targetUser   = (int) ($_POST['user_id']   ?? 0);
    $targetDealer = (int) ($_POST['dealer_id'] ?? 0);
    $targetOrg    = (int) ($_POST['org_id']    ?? 0);

    // Superadmin-only single-row actions (bulk checks per action in uaBulk()).
    $superOnly = ['activate', 'activate_verify', 'verify_email', 'set_car_limit'];   // PLANS-1: limits are superadmin-only
    if (in_array($action, $superOnly, true) && !$isSuperadmin) {
        $_SESSION['flash_error'] = 'Only a superadmin can do that.';
        redirect($returnTo);
    }

    // 0014 scope check before ANY single-target action.
    $allowed = match ($action) {
        'suspend_user', 'reactivate_user', 'set_car_limit',
        'activate', 'activate_verify', 'verify_email'      => adminCanActOnUser($adminId, $targetUser),
        'approve_dealer_cipc', 'reject_dealer_cipc'         => $targetDealer > 0 && adminCanActOnDealer($adminId, $targetDealer),
        'approve_org_cipc', 'reject_org_cipc'               => $targetOrg > 0 && adminCanActOnOrg($adminId, $targetOrg),
        'bulk'                                              => true,   // checked per user in uaBulk()
        default                                             => false,
    };
    if (!$allowed) {
        $_SESSION['flash_error'] = 'That account isn’t connected to a dealership or organisation you manage.';
        redirect(str_contains($action, 'cipc') ? $self . '?tab=verifications' : $returnTo);
    }

    // ── Bulk: export goes through the step-up'd GET download ──
    $bulkAction = is_string($_POST['bulk_action'] ?? null) ? $_POST['bulk_action'] : '';
    $bulkIds    = (array) ($_POST['ids'] ?? []);
    if ($action === 'bulk' && $bulkAction === 'export_csv') {
        $ids = uaCleanIds($bulkIds);
        if (!$isSuperadmin || !$ids) {
            $_SESSION['flash_error'] = $isSuperadmin ? 'Tick at least one user first.' : 'Only a superadmin can export users.';
            redirect($returnTo);
        }
        redirect($self . '?export=csv&ids=' . implode('-', $ids));
    }

    // ── User actions ───────────────────────────────────────────
    $userResult = match ($action) {
        'suspend_user'    => uaSetStatus($targetUser, 'suspended', $adminId),
        'reactivate_user' => uaSetStatus($targetUser, 'active', $adminId),
        'set_car_limit'   => uaSetCarLimit($targetUser, (int) ($_POST['car_limit'] ?? 0), $adminId),
        'activate'        => uaActivate($targetUser, $adminId),
        'activate_verify' => uaActivate($targetUser, $adminId, true),
        'verify_email'    => uaSetEmailVerified($targetUser, true, $adminId),
        'bulk'            => uaBulk($bulkAction, $bulkIds, $adminId, ['car_limit' => (int) ($_POST['car_limit'] ?? 0)]),
        default           => null,
    };
    if ($userResult !== null) {
        [$ok, $msg] = $userResult;
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($returnTo);
    }

    // ── Approve dealer CIPC ────────────────────────────────────
    if ($action === 'approve_dealer_cipc') {
        $dealerStmt = $pdo->prepare("
            SELECT d.id, d.company_name, d.verification_status, u.email
            FROM dealers d
            LEFT JOIN users u ON u.id = d.user_id
            WHERE d.id = ?
        ");
        $dealerStmt->execute([$targetDealer]);
        $dealer = $dealerStmt->fetch();
        if ($dealer) {
            $pdo->prepare("
                UPDATE dealers SET verification_status = 'verified', verified_at = NOW(), updated_at = NOW() WHERE id = ?
            ")->execute([$targetDealer]);
            writeAuditLog('dealer.cipc_approved', 'dealer', $targetDealer,
                ['verification_status' => $dealer['verification_status']], ['verification_status' => 'verified'], $adminId);
            sdSyncOrgFromDealer($targetDealer);   // 0020
            if ($dealer['email']) {
                sendDealerVerified(['email' => $dealer['email'], 'company_name' => $dealer['company_name']]);
            }
            $_SESSION['flash_ok'] = "{$dealer['company_name']} verified.";
        }
        redirect($self . '?tab=verifications');
    }

    // ── Reject dealer CIPC ─────────────────────────────────────
    if ($action === 'reject_dealer_cipc') {
        $reason     = mb_substr(trim($_POST['reason'] ?? ''), 0, 500);
        $dealerStmt = $pdo->prepare("
            SELECT d.id, d.company_name, d.verification_status, u.email
            FROM dealers d
            LEFT JOIN users u ON u.id = d.user_id
            WHERE d.id = ?
        ");
        $dealerStmt->execute([$targetDealer]);
        $dealer = $dealerStmt->fetch();
        if ($dealer) {
            $pdo->prepare("UPDATE dealers SET verification_status = 'rejected', updated_at = NOW() WHERE id = ?")
                ->execute([$targetDealer]);
            writeAuditLog('dealer.cipc_rejected', 'dealer', $targetDealer,
                ['verification_status' => $dealer['verification_status']],
                ['verification_status' => 'rejected', 'reason' => $reason], $adminId);
            sdSyncOrgFromDealer($targetDealer);   // 0020
            if ($dealer['email']) {
                sendDealerVerificationRejected(['email' => $dealer['email'], 'company_name' => $dealer['company_name']], $reason);
            }
            $_SESSION['flash_ok'] = 'Verification rejected.';
        }
        redirect($self . '?tab=verifications');
    }

    // ── Approve / reject org CIPC ──────────────────────────────
    if ($action === 'approve_org_cipc' || $action === 'reject_org_cipc') {
        $approve = $action === 'approve_org_cipc';
        $reason  = mb_substr(trim($_POST['reason'] ?? ''), 0, 500);
        $pdo->prepare("
            UPDATE organizations
            SET verification_status = ?, verified_at = " . ($approve ? 'NOW()' : 'verified_at') . ", updated_at = NOW()
            WHERE id = ?
        ")->execute([$approve ? 'verified' : 'rejected', $targetOrg]);
        writeAuditLog($approve ? 'org.cipc_approved' : 'org.cipc_rejected', 'organization', $targetOrg,
            ['verification_status' => 'pending'],
            ['verification_status' => $approve ? 'verified' : 'rejected'] + ($approve ? [] : ['reason' => $reason]), $adminId);
        $_SESSION['flash_ok'] = $approve ? 'Organisation verified.' : 'Organisation verification rejected.';
        redirect($self . '?tab=verifications');
    }

    redirect($returnTo);
}

// ── GET: load data ────────────────────────────────────────────
$counts     = uaViewCounts($adminId, $filters);
$total      = uaCountUsers($adminId, $filters);
$pages      = max(1, (int) ceil($total / UA_PAGE_SIZE));
$page       = min($page, $pages);
$users      = uaListUsers($adminId, $filters, UA_PAGE_SIZE, ($page - 1) * UA_PAGE_SIZE);
$pending    = getPendingVerifications($adminId);
$cipcCount  = count($pending['dealers']) + count($pending['orgs']);
$planSummaries = sdBrokerPlanSummaries(array_map(static fn ($u) => (int) $u['id'],
                   array_filter($users, static fn ($u) => $u['role'] === 'broker')));
$freeDefault   = sdDefaultPlan('broker');
$freeLimit     = ($freeDefault ? sdPlanLimit($freeDefault, 'max_desk_cars') : null) ?? 150;   // bulk input default
$hasFilters = uaHasFilters($filters);
$bulkMenu   = uaBulkMenu($isSuperadmin);
$view       = $filters['view'];
$viewNoun   = ['current' => 'current users', 'pending' => 'pending users', 'suspended' => 'suspended users'][$view];
$firstRow   = $total ? ($page - 1) * UA_PAGE_SIZE + 1 : 0;
$lastRow    = min($total, $page * UA_PAGE_SIZE);

/** Link to the list with some filters changed (page always resets). */
$link = fn(array $set) => $self . (($qs = uaFilterQuery(array_merge($filters, $set))) ? '?' . $qs : '');
/** Toggle a quick filter on / off. */
$chip = fn(string $key, string $val) => $link([$key => $filters[$key] === $val ? '' : $val]);

// ── Render ────────────────────────────────────────────────────
$csrfIn = [CSRF_TOKEN_NAME => generateCSRFToken()];
$exportBtn = ($isSuperadmin && $tab === 'users')
    ? sdUiButton('Export CSV', $self . '?' . uaFilterQuery($filters, ['export' => 'csv']), 'secondary', 'fa-solid fa-file-arrow-down')
    : '';
$sortOptions = ['' => 'Newest first', 'oldest' => 'Oldest first', 'last_login' => 'Last sign-in', 'email' => 'Email A–Z'];
$filterParams = $filters;
if ($filterParams['sort'] === 'newest') { $filterParams['sort'] = ''; }
if ($filterParams['view'] === 'current') { $filterParams['view'] = ''; }
$viewItems = [];
foreach (UA_VIEWS as $key => $label) {
    $viewItems[$key] = ['label' => $label, 'href' => $link(['view' => $key]), 'count' => (int) ($counts[$key] ?? 0)];
}
$clearHref = $self . ($view !== 'current' ? '?view=' . $view : '');
ob_start();
?>
<?= sdUiPageHeader('Users', number_format($counts['current'] ?? 0) . ' current users' . ($isSuperadmin ? '' : ' in your dealerships and organisations'), $exportBtn) ?>

<?= sdUiSegmented([
    'users'         => ['label' => 'Users', 'href' => $self],
    'verifications' => ['label' => 'CIPC verifications', 'href' => $self . '?tab=verifications', 'count' => $cipcCount ?: null, 'alert' => $cipcCount > 0],
], $tab, 'Users sections') ?>

<?php if ($tab === 'users'): ?>

<?= sdUiSegmented($viewItems, $view, 'Account status') ?>

<?= sdUiFilterBar([
    'action' => $self,
    'params' => $filterParams,
    'search' => ['name' => 'q', 'placeholder' => 'Email, name, phone, company or #ID'],
    'fields' => [
        ['name' => 'role', 'label' => 'Role', 'options' => ['' => 'All roles'] + array_combine(UA_ROLES, array_map('uaRoleLabelPlural', UA_ROLES))],
        ['name' => 'verified', 'label' => 'Email', 'options' => ['' => 'Any', 'no' => 'Unverified (' . (int) ($counts['unverified'] ?? 0) . ')', 'yes' => 'Verified']],
        ['name' => 'onboarding', 'label' => 'Signup', 'options' => ['' => 'Any', 'incomplete' => 'Unfinished (' . (int) ($counts['incomplete'] ?? 0) . ')', 'complete' => 'Finished']],
        ['name' => 'joined', 'label' => 'Joined', 'options' => ['' => 'Any time', 'week' => 'This week (' . (int) ($counts['new_week'] ?? 0) . ')']],
        ['name' => 'sort', 'label' => 'Sort', 'options' => $sortOptions],
    ],
    'keep'   => ['view'],
    'count'  => $total,
    'noun'   => ['user', 'users'],
]) ?>

<?php if ($view === 'suspended' && $total): ?>
<p class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
  Suspended users can’t sign in. Suspended dealers’ listings stay paused and their pending commissions stay frozen until they’re reactivated.</p>
<?php endif; ?>

<?php if (!$users): ?>
  <?php if ($view === 'current' && ($counts['suspended'] ?? 0) > 0 && $filters['q'] !== ''): ?>
  <?= sdUiEmpty('No current users match.', (int) $counts['suspended'] . ' suspended account' . ($counts['suspended'] === 1 ? '' : 's') . ' match your search.',
        [['Show suspended', $link(['view' => 'suspended'])]], 'fa-solid fa-user-slash', 'no-results') ?>
  <?php elseif ($hasFilters): ?>
  <?= sdUiEmpty('Nothing matches these filters.', '', [['Clear filters', $clearHref]], 'fa-solid fa-user-slash', 'no-results') ?>
  <?php else: ?>
  <?= sdUiEmpty('No ' . $viewNoun . '.', $view === 'pending' ? 'Everyone who signed up has been activated.' : '', [], 'fa-solid fa-user-check', 'done') ?>
  <?php endif; ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table adm-users">
    <thead>
      <tr>
        <th class="adm-col-check"><input type="checkbox" data-check-all aria-label="Select all on this page"></th>
        <th>User</th>
        <th>Role</th>
        <th>Status</th>
        <th>Activity</th>
        <th class="is-num">Plan</th>
        <th><span class="sr-only">Actions</span></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($users as $u):
      $uid         = (int) $u['id'];
      $displayName = uaDisplayName($u);
      $userLink    = '/app/admin/users-view?id=' . $uid;
      $context     = $u['exec_dealer'] ? 'Sales exec at ' . $u['exec_dealer']
                   : ($u['org_name'] ? 'Network · ' . $u['org_name'] . ($u['org_status'] !== 'verified' ? ' (' . $u['org_status'] . ')' : '')
                       . ((int) $u['net_count'] > 1 ? ' +' . ((int) $u['net_count'] - 1) : '') : '');   // 2b: several networks
      $nameLine    = implode(' · ', array_filter([$displayName, $context]));
      $isDealer    = $u['role'] === 'dealer';
      $who         = $displayName ?: $u['email'];
      $rowIn       = $csrfIn + ['user_id' => $uid, 'return_to' => $back];
    ?>
    <tr data-row>
      <td class="adm-col-check">
        <input type="checkbox" name="ids[]" value="<?= $uid ?>" form="bulkForm" data-check-row
               data-bulk-ok="<?= uaBulkEligibleKeys($u, $isSuperadmin) ?>" data-dealer="<?= $isDealer ? '1' : '0' ?>"
               aria-label="Select <?= htmlspecialchars($u['email']) ?>">
      </td>
      <td class="is-primary">
        <a class="adm-user" href="<?= $userLink ?>">
          <span class="ui-row__lead" aria-hidden="true"><?= htmlspecialchars(uaInitials($u)) ?></span>
          <span class="adm-user__text"><span class="adm-user__email" title="<?= htmlspecialchars($u['email']) ?>"><?= htmlspecialchars($u['email']) ?></span>
          <?php if ($nameLine !== ''): ?><span class="adm-sub"><?= htmlspecialchars($nameLine) ?></span><?php endif; ?></span>
        </a>
      </td>
      <td data-label="Role"><?= sdUiPill($u['role'], uaRoleLabel($u['role']), 'blue') ?></td>
      <td data-label="Status">
        <span class="adm-stack"><?= sdUiPill($u['status']) ?>
        <?php if (!$u['email_verified']): ?><span class="adm-sub">Email unverified</span><?php endif; ?>
        <?php if (!$u['onboarding_completed']): ?><span class="adm-sub">Signup unfinished</span><?php endif; ?></span>
      </td>
      <td data-label="Activity">
        <span class="adm-stack"><span>Joined <?= date('d M Y', strtotime($u['created_at'])) ?></span>
        <span class="adm-sub">Last in <?= $u['last_login'] ? date('d M Y', strtotime($u['last_login'])) : 'never' ?></span></span>
      </td>
      <td class="is-num" data-label="Plan">
        <?php if ($u['role'] === 'broker' && ($ps = $planSummaries[$uid] ?? null)): ?>
        <span class="adm-stack"><span class="adm-sub"><?= htmlspecialchars($ps['plan']) ?><?= $ps['comped'] ? ' (comped)' : '' ?></span>
        <span title="<?= $ps['custom'] ? 'Custom limit' : 'Plan limit' ?>"><?= sdLimitText($ps['limit']) ?><?= $ps['custom'] ? '*' : '' ?></span></span>
        <?php elseif ($u['role'] === 'broker'): ?>
        <?= (int) ($u['car_limit'] ?? getPlatformConfigInt('broker_car_limit_default', 10)) ?>
        <?php else: ?>—<?php endif; ?>
      </td>
      <td data-label="">
        <div class="ui-actions">
          <?php if ($isSuperadmin && $u['status'] === 'pending'): ?>
          <?= sdUiPostButton('Activate', $rowIn + ['action' => $u['email_verified'] ? 'activate' : 'activate_verify'], 'secondary') ?>
          <?php elseif ($isSuperadmin && !$u['email_verified'] && $u['status'] === 'active'): ?>
          <?= sdUiPostButton('Verify email', $rowIn + ['action' => 'verify_email'], 'secondary') ?>
          <?php endif; ?>
          <?php if ($u['status'] === 'suspended'): ?>
          <?= sdUiPostButton('Reactivate', $rowIn + ['action' => 'reactivate_user'], 'secondary', '',
                sdUiConfirmAttrs('Reactivate ' . $who . '?', $isDealer ? 'Paused listings will be restored and frozen commissions unfrozen.' : 'They can sign in again.', 'Reactivate', false)) ?>
          <?php else: ?>
          <?= sdUiPostButton('Suspend', $rowIn + ['action' => 'suspend_user'], 'ghost', '',
                sdUiConfirmAttrs('Suspend ' . $who . '?', $isDealer ? 'They can’t sign in. All live listings will be paused and pending commissions frozen. Broker attribution is never affected.' : 'They can’t sign in until they’re reactivated.', 'Suspend')) ?>
          <?php endif; ?>
          <?= sdUiButton($isSuperadmin ? 'Manage' : 'View', $userLink, 'ghost') ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?= sdUiPager($page, $pages, fn(int $p): string => $link(['page' => $p > 1 ? $p : ''])) ?>

<!-- ── Bulk bar: appears (sticky) once rows are ticked.
     Row checkboxes join this form via form="bulkForm". ── -->
<form method="POST" action="<?= $self ?>" id="bulkForm" class="ua-bulkbar" data-bulk-form hidden
      data-email-max="<?= UA_BULK_EMAIL_MAX ?>">
  <?= csrf_hidden_field() ?>
  <input type="hidden" name="action" value="bulk">
  <input type="hidden" name="return_to" value="<?= htmlspecialchars($back) ?>">
  <div class="ua-bulk-count">
    <strong data-bulk-count>0</strong> selected
    <button type="button" class="ua-bulk-clear" data-bulk-clear>Clear</button>
  </div>
  <div class="ua-bulk-controls">
    <select class="ui-input" name="bulk_action" required aria-label="Bulk action" data-bulk-action>
      <option value="">Choose an action…</option>
      <?php foreach ($bulkMenu as $group => $items): ?>
      <optgroup label="<?= htmlspecialchars($group) ?>">
        <?php foreach ($items as $key => $label): $def = UA_BULK_ACTIONS[$key]; ?>
        <option value="<?= $key ?>" data-done="<?= htmlspecialchars($def['done']) ?>"
                data-email="<?= $def['email'] ? '1' : '0' ?>"><?= htmlspecialchars($label) ?></option>
        <?php endforeach; ?>
      </optgroup>
      <?php endforeach; ?>
    </select>
    <label class="ua-bulk-limit" data-bulk-limit hidden>
      <span class="sr-only">Car limit</span>
      <input class="ui-input" type="number" name="car_limit" min="1" max="100000" value="<?= (int) $freeLimit ?>"
             aria-label="New custom car limit"> <span class="adm-muted">cars (custom limit)</span>
    </label>
    <span class="adm-muted ua-bulk-hint" data-bulk-hint></span>
    <button class="ui-btn ui-btn--primary" type="submit" data-bulk-submit disabled>Apply</button>
  </div>
</form>

<!-- ── Bulk confirmation (filled by admin.js) ── -->
<div class="modal-bg" id="bulkModal">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="bulkModalTitle">
    <div class="modal-title" id="bulkModalTitle" data-bulk-title>Apply to selected users?</div>
    <ul class="ua-bulk-summary" data-bulk-summary></ul>
    <div class="alert alert-warn ua-modal-alert" data-bulk-warn hidden>
      <span class="alert-icon">⚠</span>
      <div data-bulk-warn-text></div>
    </div>
    <div class="modal-actions">
      <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Cancel</button>
      <button type="button" class="ui-btn ui-btn--primary" data-bulk-confirm>Confirm</button>
    </div>
  </div>
</div>

<?php else: /* tab=verifications */ ?>

<?php
$rejectSheet = static fn(string $action, string $idKey, int $id, string $name): string => sdUiReasonSheet('Reject', $csrfIn + ['action' => $action, $idKey => $id], [
    'title' => 'Reject ' . $name . '?', 'required' => true, 'action' => $self,
    'detail' => 'The reason goes into the email to the applicant, so they know what to fix.',
    'placeholder' => 'e.g. The document is hard to read. Please upload a clear scan of the CIPC certificate.',
    'ok' => 'Reject and notify',
]);
?>
<h2 class="ui-section-title">Dealerships <?= sdUiPill('pending', (string) count($pending['dealers']), count($pending['dealers']) ? 'amber' : 'grey') ?></h2>
<?php if (!$pending['dealers']): ?>
<?= sdUiEmpty('No dealership documents waiting.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>Dealership</th><th>Email</th><th>Location</th><th>Submitted</th><th>Document</th><th><span class="sr-only">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($pending['dealers'] as $d): ?>
    <tr>
      <td class="is-primary"><?= htmlspecialchars($d['company_name']) ?></td>
      <td data-label="Email"><?= htmlspecialchars($d['email'] ?? '—') ?></td>
      <td data-label="Location"><?= htmlspecialchars(implode(', ', array_filter([$d['city'], $d['province']])) ?: '—') ?></td>
      <td data-label="Submitted"><?= date('d M Y', strtotime($d['submitted_at'])) ?></td>
      <td data-label="Document">
        <?php if ($d['cipc_doc_url']): ?>
        <?= sdUiButton('View PDF', $d['cipc_doc_url'], 'ghost', 'fa-solid fa-arrow-up-right-from-square', ['target' => '_blank', 'rel' => 'noopener']) ?>
        <?php else: ?><span class="adm-sub">No document</span><?php endif; ?>
      </td>
      <td data-label="">
        <div class="ui-actions">
          <?= sdUiPostButton('Approve', $csrfIn + ['action' => 'approve_dealer_cipc', 'dealer_id' => (int) $d['id']], 'primary', '',
                sdUiConfirmAttrs('Approve ' . $d['company_name'] . '?', 'They’re marked verified and get an email.', 'Approve', false), $self) ?>
          <?= $rejectSheet('reject_dealer_cipc', 'dealer_id', (int) $d['id'], $d['company_name']) ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2 class="ui-section-title">Organisations <?= sdUiPill('pending', (string) count($pending['orgs']), count($pending['orgs']) ? 'amber' : 'grey') ?></h2>
<?php if (!$pending['orgs']): ?>
<?= sdUiEmpty('No organisation documents waiting.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>Organisation</th><th>Owner email</th><th>CIPC number</th><th>Location</th><th>Submitted</th><th><span class="sr-only">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($pending['orgs'] as $o): ?>
    <tr>
      <td class="is-primary"><?= htmlspecialchars($o['name']) ?></td>
      <td data-label="Owner email"><?= htmlspecialchars($o['owner_email']) ?></td>
      <td data-label="CIPC number"><?= htmlspecialchars($o['cipc_number'] ?? '—') ?></td>
      <td data-label="Location"><?= htmlspecialchars(implode(', ', array_filter([$o['city'], $o['province']])) ?: '—') ?></td>
      <td data-label="Submitted"><?= date('d M Y', strtotime($o['submitted_at'])) ?></td>
      <td data-label="">
        <div class="ui-actions">
          <?= sdUiPostButton('Approve', $csrfIn + ['action' => 'approve_org_cipc', 'org_id' => (int) $o['id']], 'primary', '',
                sdUiConfirmAttrs('Approve ' . $o['name'] . '?', 'The organisation is marked verified.', 'Approve', false), $self) ?>
          <?= $rejectSheet('reject_org_cipc', 'org_id', (int) $o['id'], $o['name']) ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php endif; // tab switch ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Users | Admin';
$pageStyles  = ['/assets/css/admin.css'];
$pageScripts = ['/assets/js/admin.js'];
require_once '../../views/layout-app.php';
