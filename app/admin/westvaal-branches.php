<?php
/**
 * SalesDesk — Admin: add Westvaal Motor Group's branches as dealerships (30 Nov 2026).
 * Route: /app/admin/westvaal-branches
 *
 * Superadmins only; every change needs a fresh step-up code. Lists the branches in the Westvaal stock copy
 * (westvaal_stock, 0030) and where each stands on SalesDesk, creates platform-managed dealerships for the ticked
 * ones (Westvaal import on, linked to their branch by a first import), and brings offline ones online.
 * Logic: includes/westvaal_branches.php. Decision: docs/decisions/brand-importers.md.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once __DIR__ . '/../../includes/ui.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/admin_scope.php';
require_once '../../includes/cron.php';
require_once '../../includes/westvaal_branches.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/westvaal-branches';
$ready   = sdWestvaalReady() && sdImportersReady();
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdRequireStepUp($self, 'Confirm it’s you, then press the button again. Nothing was changed.');
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'online' || $action === 'online_all') {
        $ids = [];
        foreach (sdWestvaalDealerships() as $d) {
            if (!$d['is_active'] && $d['user_id'] === null
                && ($action === 'online_all' || $d['id'] === (int) ($_POST['dealer_id'] ?? 0))) {
                $ids[] = $d['id'];
            }
        }
        $done = 0;
        $last = 'Nothing to bring online.';
        foreach ($ids as $id) {
            [$ok, $last] = adminSetDealerOnline($adminId, $id, true);
            $done += $ok ? 1 : 0;
        }
        $_SESSION[$done ? 'flash_ok' : 'flash_error'] = $done > 1 ? "{$done} Westvaal dealerships are now live." : $last;
        redirect($self . '#on-salesdesk');
    }

    if ($action === 'addresses' && $ready) {
        [$ok, $msg] = sdWestvaalFillAddresses($adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '#on-salesdesk');
    }

    if ($action === 'add' && $ready) {
        $picks = [];
        foreach ((array) ($_POST['pick'] ?? []) as $hash => $on) {
            if ($on && preg_match('/^[0-9a-f]{40}$/', (string) $hash)) {
                $picks[(string) $hash] = (string) ($_POST['name'][$hash] ?? '');
            }
        }
        $live      = ($_POST['live'] ?? '') === '1';
        $withCars  = !empty($_POST['import_cars']);
        $commType  = ($_POST['commission_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed';
        $commValue = (float) str_replace([',', ' '], '', (string) ($_POST['commission_value'] ?? '0'));

        if (!$picks) {
            $error = 'Tick at least one branch.';
        } elseif ($withCars && $commValue <= 0) {
            $error = 'Set the commission for their cars, or untick “Import their cars now”.';
        } elseif ($withCars && $commType === 'percentage' && $commValue > 30) {
            $error = 'Percentage commission must be 30% or less.';
        }
        if ($error === '') {
            [$ok, $msg, $created] = sdWestvaalAddBranchDealers($picks, $live, $adminId);
            if ($ok && $withCars) {
                // Importing ~40 branches' cars can outlast a web request: answer now, import afterwards.
                $_SESSION['flash_ok'] = $msg . ' Their cars are being imported now; refresh this page in a minute to see them.';
                sdRespondThenContinue($self . '#on-salesdesk');
                sdWestvaalImportNewBranches($created, $commType, $commValue, $adminId);
                exit;
            }
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $ok && !$withCars
                ? $msg . ' No cars yet: each one links to its branch on its first Westvaal import (Import page).'
                : $msg;
            redirect($self . '#on-salesdesk');
        }
    }
}

$plan    = $ready ? sdWestvaalBranchPlan() : [];
$mine    = $ready ? sdWestvaalDealerships() : [];
$status  = $ready ? sdWestvaalStatus() : null;
$comm    = $ready ? sdWestvaalSuggestedCommission() : null;
$posted  = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrfIn  = [CSRF_TOKEN_NAME => generateCSRFToken()];
$offline = array_filter($mine, static fn($d) => !$d['is_active'] && $d['user_id'] === null);
$counts  = array_count_values(array_column($plan, 'state'));

$pageTitle  = 'Westvaal branches | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/westvaal-branches.css'];
ob_start();
?>
<?= sdUiPageHeader('Westvaal branches', 'Add Westvaal Motor Group’s branches as dealerships that SalesDesk runs until a dealer principal joins.', '', '/app/admin/dealerships', 'Dealerships') ?>

<?php if (!$ready): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0029 Brand importers</strong> and
  <strong>0030 Westvaal stock</strong> in <a href="/app/admin/migrations">Database updates</a> first.</div></div>
<?php elseif (!$plan): ?>
<?= sdUiEmpty('No Westvaal branches yet', 'The branch list comes from the Westvaal stock job. Run it once (Scheduled jobs → Westvaal stock → Run now), then come back.',
    [['Open Scheduled jobs', '/app/admin/cron#job-westvaal_nightly']], 'fa-solid fa-code-branch') ?>
<?php else: ?>

<?php if ($status && $status['waiting'] > 0): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>
  The Westvaal stock job has read <?= (int) $status['placed'] ?> of <?= (int) $status['cars'] ?> cars so far, so some
  branches may be missing below. They appear after its next run.</div></div>
<?php endif; ?>

<form method="POST" class="card card-body adm-gap" id="add">
  <?= csrf_hidden_field() ?>
  <input type="hidden" name="action" value="add">
  <h2 class="ui-card__title">Branches</h2>
  <p class="adm-muted">
    <?= count($plan) ?> branches with cars on westvaal.co.za: <?= (int) ($counts['new'] ?? 0) ?> new,
    <?= (int) ($counts['match'] ?? 0) ?> that look like a dealership already on SalesDesk, <?= (int) ($counts['linked'] ?? 0) ?> already linked.
    New ones are ticked. You can change a name before adding it.
  </p>
  <?php if ($error !== ''): ?><p class="wvb-error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>

  <div class="ui-table-wrap">
    <table class="ui-table wvb-table">
      <thead><tr><th class="wvb-pick">Add</th><th>Name on SalesDesk</th><th>Cars</th><th>On SalesDesk</th></tr></thead>
      <tbody>
      <?php foreach ($plan as $b):
        $id = 'b-' . substr($b['hash'], 0, 12);
        $checked = $posted ? !empty($_POST['pick'][$b['hash']]) : $b['state'] === 'new';
        $name = $posted ? (string) ($_POST['name'][$b['hash']] ?? $b['suggested']) : $b['suggested']; ?>
      <tr>
        <td class="wvb-pick">
          <?php if ($b['state'] !== 'linked'): ?>
          <input type="checkbox" class="wvb-check" id="<?= $id ?>" name="pick[<?= htmlspecialchars($b['hash']) ?>]" value="1"<?= $checked ? ' checked' : '' ?>
            aria-label="Add <?= htmlspecialchars($b['name']) ?>">
          <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
        </td>
        <td class="wvb-namecell">
          <?php if ($b['state'] !== 'linked'): ?>
          <input class="ui-input wvb-name" type="text" name="name[<?= htmlspecialchars($b['hash']) ?>]" maxlength="120"
            value="<?= htmlspecialchars($name) ?>" aria-label="SalesDesk name for <?= htmlspecialchars($b['name']) ?>">
          <?php else: ?><?= htmlspecialchars($b['name']) ?><?php endif; ?>
          <div class="adm-sub">On Westvaal’s site: <?= htmlspecialchars($b['name']) ?></div>
          <?php if ($b['state'] !== 'linked'): ?>
          <div class="adm-sub"><?php if ($b['address']): ?><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= htmlspecialchars(sdWestvaalAddressLine($b['address'])) ?><?= $b['address']['how'] === 'contact_page' ? ' <span class="adm-sub">(from Westvaal’s contact page, ' . htmlspecialchars($b['address']['site']) . ')</span>' : '' ?>
          <?php else: ?><span class="wvb-check-note">No address found: add it on the dealership afterwards.</span><?php endif; ?></div>
          <?php endif; ?>
        </td>
        <td class="adm-mono"><?= (int) $b['cars'] ?></td>
        <td class="wvb-statecell">
          <?php if ($b['state'] === 'linked'): ?>
            <?= sdUiPill('linked', 'Linked', 'green') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
          <?php elseif ($b['state'] === 'match'): ?>
            <?= sdUiPill('match', 'Looks like', 'amber') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
            <div class="adm-sub">Not ticked. Tick it only if it’s a different branch. To link the existing one, import Westvaal from its Import page.</div>
          <?php else: ?>
            <span class="adm-sub">Not yet</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <h3 class="wvb-h3">How they start</h3>
  <fieldset class="wvb-choice">
    <legend class="ui-field__label">Live on SalesDesk?</legend>
    <?php $liveOn = $posted && ($_POST['live'] ?? '') === '1'; ?>
    <label class="wvb-radio"><input type="radio" name="live" value="0"<?= $liveOn ? '' : ' checked' ?>>
      <span><strong>Offline for now</strong><span class="adm-sub">Created with their cars loaded and kept up to date, but hidden from buyers,
      brokers and exec sign-up until you bring them online (below, or on each dealership). Use this until there’s an agreement with Westvaal.</span></span></label>
    <label class="wvb-radio"><input type="radio" name="live" value="1"<?= $liveOn ? ' checked' : '' ?>>
      <span><strong>Live straight away</strong><span class="adm-sub">Cars show on the marketplace at once. Deals closed on them send commission
      invoices to the dealership, so you need Westvaal’s agreement first.</span></span></label>
  </fieldset>

  <label class="wvb-radio wvb-import"><input type="checkbox" name="import_cars" value="1"<?= (!$posted || !empty($_POST['import_cars'])) ? ' checked' : '' ?>>
    <span><strong>Import their cars now</strong><span class="adm-sub">Each dealership gets its branch’s used and demo cars, and the nightly job keeps
    them current. The commission below is set once on each car; you can change cars later.</span></span></label>

  <div class="wvb-comm">
    <?= sdUiField('Commission', '<select class="ui-input" id="commission_type" name="commission_type"><option value="fixed">Fixed amount (R)</option><option value="percentage"'
        . ((($posted ? ($_POST['commission_type'] ?? '') : ($comm['type'] ?? '')) === 'percentage') ? ' selected' : '') . '>Percentage (%)</option></select>', 'commission_type') ?>
    <?= sdUiField('Amount', '<input class="ui-input" type="number" id="commission_value" name="commission_value" min="0.01" step="any" inputmode="decimal" placeholder="e.g. 5000" value="'
        . htmlspecialchars($posted ? (string) ($_POST['commission_value'] ?? '') : ($comm ? rtrim(rtrim(number_format($comm['value'], 2, '.', ''), '0'), '.') : '')) . '">', 'commission_value',
        $comm ? 'Filled in from the newest Westvaal car already on SalesDesk.' : 'No Westvaal cars on SalesDesk yet to copy from.') ?>
  </div>

  <div class="wvb-actions">
    <?= sdUiButton('Add ticked branches', null, 'primary', 'fa-solid fa-plus', ['type' => 'submit']) ?>
    <span class="adm-sub">You’ll confirm it’s you first. Each one is platform-run, verified, with Westvaal import switched on.</span>
  </div>
</form>
<?php endif; ?>

<?php if ($ready): ?>
<section class="card card-body" id="on-salesdesk">
  <div class="wvb-head">
    <h2 class="ui-card__title">Westvaal dealerships on SalesDesk</h2>
    <?php $noAddr = array_filter($mine, static fn($d) => $d['address_id'] === null); ?>
    <div class="wvb-head__actions">
    <?php if ($noAddr): ?>
    <?= sdUiPostButton('Fill in ' . count($noAddr) . ' missing address' . (count($noAddr) === 1 ? '' : 'es'), $csrfIn + ['action' => 'addresses'], 'secondary', 'fa-solid fa-location-dot') ?>
    <?php endif; ?>
    <?php if (count($offline) > 1): ?>
    <?= sdUiPostButton('Bring all ' . count($offline) . ' online', $csrfIn + ['action' => 'online_all'], 'secondary', 'fa-solid fa-power-off',
        sdUiConfirmAttrs('Bring all ' . count($offline) . ' offline Westvaal dealerships online?', 'Their cars show on the marketplace straight away.', 'Bring online', false)) ?>
    <?php endif; ?>
    </div>
  </div>
  <?php if ($noAddr): ?>
  <p class="adm-muted">Addresses come from each branch’s own car pages on westvaal.co.za, or for branches with only demo cars, from
    Westvaal’s contact page matched on the branch’s name. Addresses already set are never changed.</p>
  <?php endif; ?>
  <?php if (!$mine): ?>
  <p class="adm-sub">None yet. Dealerships appear here once Westvaal import is switched on for them.</p>
  <?php else: ?>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>Dealership</th><th>Branch</th><th>Cars</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($mine as $d): ?>
      <tr>
        <td><a href="/app/admin/dealerships-view?id=<?= $d['id'] ?>"><?= htmlspecialchars($d['company_name']) ?></a>
          <div class="adm-sub"><?= $d['user_id'] === null ? 'Run by SalesDesk' : 'Has a dealer principal' ?></div>
          <div class="adm-sub"><?= $d['address'] !== null ? htmlspecialchars($d['address']) : '<span class="wvb-check-note">No address yet</span>' ?></div></td>
        <td><?= $d['branch'] !== null ? htmlspecialchars($d['branch']) : '<span class="adm-sub">Not linked yet (no Westvaal import)</span>' ?></td>
        <td class="adm-mono"><?= $d['cars'] ?></td>
        <td>
          <?php if ($d['is_active']): ?><?= sdUiPill('live', 'Live', 'green') ?>
          <?php else: ?>
            <?= sdUiPill('offline', 'Offline', 'grey') ?>
            <?php if ($d['user_id'] === null): ?>
            <?= sdUiPostButton('Bring online', $csrfIn + ['action' => 'online', 'dealer_id' => (string) $d['id']], 'ghost', '',
                sdUiConfirmAttrs('Bring ' . $d['company_name'] . ' online?', 'Its cars show on the marketplace straight away.', 'Bring online', false)) ?>
            <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
