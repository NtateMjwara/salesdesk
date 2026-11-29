<?php
/**
 * SalesDesk — Superadmin: Admins  (0014)
 * Route: /app/admin/admins
 *
 *   • Every admin account: role tier, status, portfolio size, last login.
 *   • Invite a new admin (step-up confirmed). They set their own password.
 *   • Unmanaged dealerships / orgs ("orphans") — nobody can see or approve
 *     anything for these until they're assigned. Assign in one click.
 *
 * One admin's portfolio, status and superadmin flag: admins-view.php.
 * Superadmins only.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/admin_scope.php';   // also loads superadmin.php

applyCachePolicy('auth');
requireSuperadmin();

$adminId   = (int) $_SESSION['user_id'];
$self      = '/app/admin/admins';
$old       = [];
$formError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    if ($action === 'invite_admin') {
        sdRequireStepUp($self . '?invite=1');
        $old = $_POST;
        [$ok, $msg, $newId] = saInviteAdmin(
            (string) ($_POST['email'] ?? ''),
            (string) ($_POST['first_name'] ?? ''),
            (string) ($_POST['last_name'] ?? ''),
            $adminId
        );
        if ($ok) {
            $_SESSION['flash_ok'] = $msg;
            redirect('/app/admin/admins-view?id=' . (int) $newId);
        }
        $formError = $msg;
    }

    if ($action === 'assign_orphan') {
        $type = ($_POST['type'] ?? '') === 'org' ? 'org' : 'dealer';
        [$ok, $msg] = saAssign($type, (int) ($_POST['entity_id'] ?? 0), (int) ($_POST['admin_user_id'] ?? 0), $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '#orphans');
    }

    if ($formError === '') {
        redirect($self);
    }
}

$admins        = saListAdmins();
$activeAdmins  = array_values(array_filter($admins, fn($a) => $a['status'] === 'active'));
$orphans       = saOrphans();
$orphanCount   = count($orphans['dealers']) + count($orphans['orgs']);
$superCount    = count(array_filter($admins, fn($a) => (int) $a['is_superadmin'] === 1 && $a['status'] === 'active'));
$openForm      = $formError !== '' || isset($_GET['invite']);
$schemaReady   = sdSuperadminSchemaReady();

ob_start();
?>
<?= sdUiPageHeader('Admins', count($activeAdmins) . ' active · ' . $superCount . ' superadmin' . ($superCount === 1 ? '' : 's')
      . ($orphanCount > 0 ? ' · ' . $orphanCount . ' unmanaged' : ''),
      sdUiButton('Invite admin', null, 'primary', 'fa-solid fa-user-plus', ['data-modal-open' => 'inviteAdminModal'])) ?>

<?php if (!$schemaReady): ?>
<p class="adm-viewnote"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
  <span><strong>Superadmin isn’t switched on yet.</strong> Every admin still has full access.
  Run <strong>0014 Superadmin</strong> in <a href="/app/admin/migrations">Database updates</a> to turn it on.</span></p>
<?php endif; ?>

<div class="adm-list">
<?php foreach ($admins as $a):
  $isSuper = (int) $a['is_superadmin'] === 1;
  echo sdUiRow([
      'href'     => '/app/admin/admins-view?id=' . (int) $a['id'],
      'initials' => strtoupper(mb_substr(saAdminLabel($a), 0, 1)),
      'title'    => saAdminLabel($a) . ((int) $a['id'] === $adminId ? ' (you)' : ''),
      'sub'      => $a['email'],
      'meta'     => [
          $isSuper ? 'Superadmin' : 'Admin',
          (int) $a['dealer_count'] . ' dealership' . ((int) $a['dealer_count'] === 1 ? '' : 's'),
          (int) $a['org_count'] . ' org' . ((int) $a['org_count'] === 1 ? '' : 's'),
          'Last in ' . ($a['last_login'] ? date('d M Y', strtotime($a['last_login'])) : 'never'),
      ],
      'pill'     => sdUiPill($a['status']),
  ]);
endforeach; ?>
</div>

<!-- ══ Unmanaged dealerships & orgs ══ -->
<h2 class="ui-section-title" id="orphans">Unmanaged <?= sdUiPill('pending', (string) $orphanCount, $orphanCount ? 'amber' : 'grey') ?></h2>
<p class="adm-muted adm-gap">
  No active admin manages these, so their sales exec and agent requests and CIPC reviews only reach
  superadmins. This includes self-registered dealerships and anything whose admins were suspended.
</p>

<?php if ($orphanCount === 0): ?>
<?= sdUiEmpty('Every dealership and organisation has an active admin.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead>
      <tr><th>Name</th><th>Type</th><th>Location</th><th>Status</th><th>Assign to</th></tr>
    </thead>
    <tbody>
    <?php foreach (['dealer' => $orphans['dealers'], 'org' => $orphans['orgs']] as $type => $rows): ?>
      <?php foreach ($rows as $r): $fid = 'orphan-' . $type . '-' . (int) $r['id']; ?>
      <tr>
        <td class="is-primary">
          <a href="<?= $type === 'dealer' ? '/app/admin/dealerships-view?id=' : '/app/admin/desk-orgs-view?id=' ?><?= (int) $r['id'] ?>"><?= htmlspecialchars($r['name']) ?></a>
        </td>
        <td data-label="Type"><?= $type === 'dealer' ? 'Dealership' . (!empty($r['user_id']) ? ' · self-registered' : '') : 'Desk org' ?></td>
        <td data-label="Location"><?= htmlspecialchars(implode(', ', array_filter([$r['city'], $r['province']])) ?: '—') ?></td>
        <td data-label="Status"><?= $r['is_active'] ? sdUiPill('active') : sdUiPill('inactive', 'Inactive', 'grey') ?></td>
        <td data-label="">
          <form method="POST" class="ui-actions">
            <?= csrf_hidden_field() ?>
            <input type="hidden" name="action" value="assign_orphan">
            <input type="hidden" name="type" value="<?= $type ?>">
            <input type="hidden" name="entity_id" value="<?= (int) $r['id'] ?>">
            <label class="sr-only" for="<?= $fid ?>">Admin</label>
            <select class="ui-input" id="<?= $fid ?>" name="admin_user_id" required>
              <option value="">Choose admin…</option>
              <?php foreach ($activeAdmins as $a): ?>
              <option value="<?= (int) $a['id'] ?>"><?= htmlspecialchars(saAdminLabel($a)) ?></option>
              <?php endforeach; ?>
            </select>
            <?= sdUiButton('Assign', null, 'secondary', '', ['type' => 'submit']) ?>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ══ Invite admin modal ══ -->
<div class="modal-bg<?= $openForm ? ' open' : '' ?>" id="inviteAdminModal">
  <div class="modal adm-modal-wide">
    <div class="modal-title">Invite an admin</div>
    <p class="modal-sub">
      Creates an admin account and emails them a link to set their own password. They start with no
      dealerships or orgs — assign some on the next screen. Use an email that has no broker or dealer account.
    </p>

    <?php if ($formError): ?>
    <div class="alert alert-error"><span class="alert-icon">!</span><div><?= htmlspecialchars($formError) ?></div></div>
    <?php endif; ?>

    <form method="POST" autocomplete="off">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="invite_admin">
      <div class="adm-grid-2">
        <div class="ui-field">
          <label class="ui-field__label" for="ia_first">First name</label>
          <input class="ui-input" id="ia_first" name="first_name" required maxlength="60" value="<?= htmlspecialchars($old['first_name'] ?? '') ?>">
        </div>
        <div class="ui-field">
          <label class="ui-field__label" for="ia_last">Last name <span class="ui-reason__opt">optional</span></label>
          <input class="ui-input" id="ia_last" name="last_name" maxlength="60" value="<?= htmlspecialchars($old['last_name'] ?? '') ?>">
        </div>
      </div>
      <div class="ui-field">
        <label class="ui-field__label" for="ia_email">Email</label>
        <input class="ui-input" id="ia_email" name="email" type="email" required value="<?= htmlspecialchars($old['email'] ?? '') ?>" placeholder="name@salesdesk.co.za">
      </div>
      <div class="modal-actions">
        <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Cancel</button>
        <button type="submit" class="ui-btn ui-btn--primary">Create admin &amp; send invite</button>
      </div>
    </form>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Admins | Superadmin';
$pageStyles  = ['/assets/css/admin.css'];
$pageScripts = ['/assets/js/admin.js'];
require_once '../../views/layout-app.php';
