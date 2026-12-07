<?php
/**
 * SalesDesk — Admin: Unplaced sales execs  (0018, dealer workspace Phase 4)
 * Route: /app/admin/unplaced-execs
 *
 *   • Sales execs with no dealership: skipped choosing one at signup, or
 *     their request was declined. Search by name / email, filter by province.
 *   • Invite one to a dealership you can run (Operate, or delegated by its
 *     principal). The exec accepts or declines — nobody is placed without
 *     saying yes.
 *   • Invitations you've sent (superadmins: everyone's), with Withdraw.
 *
 * Every admin can see the list; only admins who can run a dealership can
 * invite. See includes/exec_placement.php.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/admin_scope.php';   // superadmin + dealer workspace helpers

applyCachePolicy('auth');
requireRole('admin');

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/unplaced-execs';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';
    if ($action === 'invite') {
        [$ok, $msg] = sdInviteExec((int) ($_POST['exec_user_id'] ?? 0), (int) ($_POST['dealer_id'] ?? 0),
            $adminId, (string) ($_POST['message'] ?? ''));
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    } elseif ($action === 'cancel') {
        [$ok, $msg] = sdCancelExecInvitation((int) ($_POST['invitation_id'] ?? 0), $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect($self . (!empty($_POST['back']) ? '?' . preg_replace('/[^a-zA-Z0-9=&%+_.-]/', '', (string) $_POST['back']) : ''));
}

$q        = trim($_GET['q'] ?? '');
$province = in_array($_GET['province'] ?? '', SD_PROVINCES, true) ? $_GET['province'] : '';
$execs    = sdUnplacedExecs(['q' => $q, 'province' => $province]);
$targets  = sdInviteDealerships($adminId);
$sent     = sdSentExecInvitations($adminId, 30);
$ready    = sdExecPlacementReady();
$backQs   = http_build_query(array_filter(['q' => $q, 'province' => $province]));

ob_start();
?>
<?= sdUiPageHeader('Unplaced *sales execs*', count($execs) . ' without a dealership') ?>

<?php if (!$ready): ?>
<p class="adm-viewnote"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
  <span>Run <strong>0018 Unplaced sales execs</strong> in <a href="/app/admin/migrations">Database updates</a> to send invitations.</span></p>
<?php endif; ?>

<p class="adm-muted adm-gap">
  These sales execs signed up but aren’t working at a dealership. They skipped choosing one, or their request
  was declined. Invite one to a dealership you run: they get an email and decide. If they accept, they’re verified
  straight away.
  <?php if (!$targets): ?><br><strong>You can’t send invitations yet.</strong> You need <em>Operate</em> on a
  dealership SalesDesk runs, or a principal’s delegated access.<?php endif; ?>
</p>

<?= sdUiFilterBar([
    'action' => $self,
    'params' => ['q' => $q, 'province' => $province],
    'search' => ['name' => 'q', 'placeholder' => 'Search name or email…'],
    'fields' => [['name' => 'province', 'label' => 'Province', 'options' => ['' => 'All provinces'] + array_combine(SD_PROVINCES, SD_PROVINCES)]],
    'count'  => count($execs),
    'noun'   => ['sales exec', 'sales execs'],
]) ?>

<?php if (!$execs): ?>
<?= $q !== '' || $province !== ''
    ? sdUiEmpty('Nothing matches these filters.', '', [['Clear filters', $self]], 'fa-solid fa-user-clock', 'no-results')
    : sdUiEmpty('Every sales exec is placed at a dealership.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead>
      <tr><th>Sales exec</th><th>Location</th><th>Why unplaced</th><th>Signed up</th><th><?= $targets ? 'Invite to' : '' ?></th></tr>
    </thead>
    <tbody>
    <?php foreach ($execs as $x):
      $name = trim(($x['first_name'] ?? '') . ' ' . ($x['last_name'] ?? '')) ?: $x['email']; ?>
      <tr>
        <td class="is-primary">
          <div class="adm-stack"><span><?= htmlspecialchars($name) ?></span>
          <div class="adm-sub"><?= htmlspecialchars($x['email']) ?><?= $x['phone'] ? ' · ' . htmlspecialchars($x['phone']) : '' ?></div>
          <?php if ((int) $x['open_invites'] > 0): ?>
          <?= sdUiPill('pending', (int) $x['open_invites'] . ' open invitation' . ((int) $x['open_invites'] === 1 ? '' : 's')) ?>
          <?php endif; ?></div>
        </td>
        <td data-label="Location"><?= htmlspecialchars(implode(', ', array_filter([$x['city'], $x['province']])) ?: '—') ?></td>
        <td data-label="Why unplaced">
          <?php if ($x['verification_status'] === 'left'): /* 0057 audit */ ?>
          Left <?= htmlspecialchars($x['declined_by'] ?? 'a dealership') ?>, or was removed from its team
          <?php if ($x['rejection_reason']): ?><div class="adm-sub">“<?= htmlspecialchars($x['rejection_reason']) ?>”</div><?php endif; ?>
          <?php elseif ($x['verification_status'] === 'rejected'): ?>
          Declined by <?= htmlspecialchars($x['declined_by'] ?? 'a dealership') ?>
          <?php if ($x['rejection_reason']): ?><div class="adm-sub">“<?= htmlspecialchars($x['rejection_reason']) ?>”</div><?php endif; ?>
          <?php else: ?>
          Skipped choosing a dealership
          <?php endif; ?>
        </td>
        <td data-label="Signed up"><?= date('d M Y', strtotime($x['created_at'])) ?></td>
        <td data-label="">
          <?php if ($targets && $ready): ?>
          <form method="POST" class="ui-actions adm-invite">
            <?= csrf_hidden_field() ?>
            <input type="hidden" name="action" value="invite">
            <input type="hidden" name="exec_user_id" value="<?= (int) $x['user_id'] ?>">
            <input type="hidden" name="back" value="<?= htmlspecialchars($backQs) ?>">
            <label class="sr-only" for="inv-d-<?= (int) $x['user_id'] ?>">Dealership</label>
            <select class="ui-input" id="inv-d-<?= (int) $x['user_id'] ?>" name="dealer_id" required>
              <?php if (count($targets) > 1): ?><option value="">Choose…</option><?php endif; ?>
              <?php foreach ($targets as $t): ?>
              <option value="<?= (int) $t['id'] ?>"><?= htmlspecialchars($t['company_name']) ?><?= $t['mode'] === 'delegate' ? ' (delegated)' : '' ?></option>
              <?php endforeach; ?>
            </select>
            <label class="sr-only" for="inv-m-<?= (int) $x['user_id'] ?>">Message</label>
            <input class="ui-input" id="inv-m-<?= (int) $x['user_id'] ?>" name="message" maxlength="255" placeholder="Short note (optional)">
            <?= sdUiButton('Invite', null, 'secondary', '', ['type' => 'submit']) ?>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($sent): ?>
<h2 class="ui-section-title"><?= isSuperadmin($adminId) ? 'Invitations' : 'Invitations you’ve sent' ?></h2>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>Sales exec</th><th>Dealership</th><th>Status</th><th>Sent</th><th><span class="sr-only">Actions</span></th></tr></thead>
    <tbody>
    <?php foreach ($sent as $s):
      $status = $s['is_expired'] ? 'expired' : $s['status']; ?>
      <tr>
        <td class="is-primary">
          <div><?= htmlspecialchars(trim(($s['first_name'] ?? '') . ' ' . ($s['last_name'] ?? '')) ?: $s['exec_email']) ?></div>
          <div class="adm-sub"><?= htmlspecialchars($s['exec_email']) ?></div>
        </td>
        <td data-label="Dealership"><?= htmlspecialchars($s['company_name']) ?>
          <?php if (isSuperadmin($adminId)): ?><div class="adm-sub">by <?= htmlspecialchars(trim(($s['inviter_first'] ?? '') . ' ' . ($s['inviter_last'] ?? '')) ?: '—') ?></div><?php endif; ?>
        </td>
        <td data-label="Status"><?= match ($status) {
              'accepted'  => sdUiPill('verified', 'Accepted'),
              'declined'  => sdUiPill('rejected', 'Declined'),
              'cancelled' => sdUiPill('cancelled', 'Withdrawn', 'grey'),
              'expired'   => sdUiPill('expired', 'Expired', 'grey'),
              default     => sdUiPill('pending', 'Waiting'),
            } ?></td>
        <td data-label="Sent"><?= date('d M Y', strtotime($s['created_at'])) ?></td>
        <td data-label="">
          <?php if ($status === 'pending'): ?>
          <?= sdUiPostButton('Withdraw', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'cancel', 'invitation_id' => (int) $s['id']], 'ghost', '',
                sdUiConfirmAttrs('Withdraw this invitation?', 'The sales exec can no longer accept it.', 'Withdraw')) ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Unplaced sales execs | Admin';
$pageStyles  = ['/assets/css/admin.css'];
$pageScripts = ['/assets/js/admin.js'];
require_once '../../views/layout-app.php';
