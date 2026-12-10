<?php
/**
 * SalesDesk — Admin: add BB Motor Group's branches as SalesDesk dealerships (10 Dec 2026, 0060).
 * Route: /app/admin/bb-dealerships
 *
 * Superadmins only; every change needs a fresh step-up code. Lists the BB branches in the stock copy (bb_stock,
 * bb_sites), each with the dealership sites that share its used cars, and where each stands on SalesDesk, and puts the
 * ticked ones on SalesDesk: each its own platform-managed dealership with its own business account, BB import switched
 * on and its commission typed in (every BB car is used, so one). Offline by default until there's an agreement;
 * "Bring online" makes them live later.
 * Logic: includes/bb_dealerships.php. Decision: docs/decisions/brand-importers.md, "BB Motor Group".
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
require_once '../../includes/bb_dealerships.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/bb-dealerships';
$ready   = sdBbReady() && sdImportersReady();
$error   = '';
$rowErr  = [];
$num     = static fn($v): float => (float) str_replace([',', ' '], '', (string) $v);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdRequireStepUp($self, 'Confirm it’s you, then press the button again. Nothing was changed.');
    $action = (string) ($_POST['action'] ?? '');

    if (in_array($action, ['online', 'online_all', 'offline', 'offline_all'], true)) {
        // Bring online / Bring offline (the buttons swap). Only dealerships SalesDesk runs.
        $on   = str_starts_with($action, 'online');
        $all  = str_ends_with($action, '_all');
        $done = 0;
        $last = $on ? 'Nothing to bring online.' : 'Nothing to take offline.';
        foreach (sdBbDealerships() as $d) {
            if ($d['user_id'] === null && (bool) $d['is_active'] !== $on
                && ($all || $d['id'] === (int) ($_POST['dealer_id'] ?? 0))) {
                [$ok, $last] = adminSetDealerOnline($adminId, $d['id'], $on);
                $done += $ok ? 1 : 0;
            }
        }
        $_SESSION[$done ? 'flash_ok' : 'flash_error'] = $done > 1
            ? ($on ? "{$done} BB dealerships are now live." : "{$done} BB dealerships are now offline. Their cars are hidden until you bring them back online.")
            : $last;
        redirect($self . '#on-salesdesk');
    }

    if ($action === 'add' && $ready) {
        $type     = ($_POST['comm_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed';
        $fill     = $num($_POST['fill'] ?? '');
        $live     = ($_POST['live'] ?? '') === '1';
        $withCars = !empty($_POST['import_cars']);
        $names    = (array) ($_POST['name'] ?? []);
        $picks    = [];
        foreach ((array) ($_POST['pick'] ?? []) as $code => $on) {
            $code = (int) $code;
            if (!$on || $code <= 0) {
                continue;
            }
            $value = $num($_POST['comm'][$code] ?? '');
            $picks[$code] = ['name' => (string) ($names[$code] ?? ''), 'value' => $value > 0 ? $value : $fill];
            if (($e = sdBbCommissionError($type, $picks[$code]['value'])) !== '') {
                $rowErr[$code] = $e;
            }
        }
        if (!$picks) {
            $error = 'Tick at least one BB branch.';
        } elseif ($rowErr) {
            $error = count($rowErr) . ' ticked branch' . (count($rowErr) === 1 ? ' needs' : 'es need')
                . ' a commission (or a valid one). They’re marked below. Nothing was added.';
        }
        if ($error === '') {
            [$ok, $msg, $touched] = sdBbAddDealerships($picks, $type, $live, $adminId);
            if ($ok && $withCars) {
                $_SESSION['flash_ok'] = $msg . ' Their cars are being imported now; refresh this page in a few minutes to see them.';
                sdRespondThenContinue($self . '#on-salesdesk');
                sdBbImportDealerships($touched, $adminId);
                exit;
            }
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $ok && !$withCars
                ? $msg . ' No cars yet: the nightly BB job brings them in (or import from each dealership’s Import page).'
                : $msg;
            redirect($self . '#on-salesdesk');
        }
    }
}

$plan    = $ready ? sdBbDealershipPlan() : [];
$mine    = $ready ? sdBbDealerships() : [];
$status  = $ready ? sdBbStatus() : null;
$posted  = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrfIn  = [CSRF_TOKEN_NAME => generateCSRFToken()];
$offline = array_filter($mine, static fn($d) => !$d['is_active'] && $d['user_id'] === null);
$liveRun = array_filter($mine, static fn($d) => $d['is_active'] && $d['user_id'] === null);
$counts  = array_count_values(array_column($plan, 'state'));
$fmt     = static fn(int $n): string => number_format($n, 0, '.', ' ');
$pct     = $posted && ($_POST['comm_type'] ?? '') === 'percentage';

$pageTitle  = 'BB dealerships | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/brand-dealerships.css'];
ob_start();
?>
<?= sdUiPageHeader('BB dealerships', 'BB Motor Group’s branches on SalesDesk: each its own dealership and business account, run by SalesDesk until a dealer principal joins.', '', '/app/admin/dealerships', 'Dealerships') ?>

<?php if (!$ready): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0029 Brand importers</strong> and
  <strong>0060 BB import</strong> in <a href="/app/admin/migrations">Database updates</a> first.</div></div>
<?php else: ?>

<?php if ($status['waiting'] > 0): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>
  The BB stock job has read <?= $fmt($status['read']) ?> of <?= $fmt($status['listed']) ?> car pages so far
  (it reads BB’s sites politely, one page at a time). Branches and cars not read yet appear after the next runs.</div></div>
<?php endif; ?>

<?php if (!$plan): ?>
<?= sdUiEmpty('No BB branches yet', 'The list comes from the BB stock job. Run it once (Scheduled jobs → BB stock → Run now), then come back.',
    [['Open Scheduled jobs', '/app/admin/cron#job-bb_nightly']], 'fa-solid fa-code-branch') ?>
<?php else: ?>

<form method="POST" class="card card-body adm-gap" id="add">
  <?= csrf_hidden_field() ?>
  <input type="hidden" name="action" value="add">
  <h2 class="ui-card__title">BB’s branches</h2>
  <p class="adm-muted">
    <?= count($plan) ?> branches with cars read so far (<?= $fmt($status['cars']) ?> used cars on <?= $fmt($status['sites']) ?> dealership sites):
    <?= (int) ($counts['linked'] ?? 0) ?> already on SalesDesk, <?= (int) ($counts['new'] ?? 0) ?> new<?= ($counts['match'] ?? 0) ? ', and ' . (int) $counts['match'] . ' with the same name as a dealership already on SalesDesk' : '' ?>.
    New ones are ticked. A branch is the group of BB sites that show the same used cars; each car is listed once, at the
    branch whose sites show it most. Type a commission for each one you add; you can change a new dealership’s name first.
    Cars with no photos on BB’s sites aren’t listed.
  </p>
  <?php if ($error !== ''): ?><p class="hfd-error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>

  <div class="hfd-types">
    <?= sdUiField('Commission as', '<select class="ui-input" id="comm_type" name="comm_type"><option value="fixed">Fixed amount (R)</option>'
        . '<option value="percentage"' . ($pct ? ' selected' : '') . '>Percentage (%)</option></select>', 'comm_type') ?>
  </div>

  <div class="ui-table-wrap">
    <table class="ui-table hfd-table">
      <thead><tr><th class="hfd-pick">Add</th><th>BB branch</th><th>On SalesDesk</th><th>Commission</th></tr></thead>
      <tbody>
      <?php foreach ($plan as $b):
        $code    = $b['branch_code'];
        $checked = $posted ? !empty($_POST['pick'][$code]) : $b['state'] === 'new';
        $siteBits = array_map(static fn($s) => $s['name'] ?? $s['host'], $b['sites']); ?>
      <tr<?= isset($rowErr[$code]) ? ' class="hfd-row--error"' : '' ?>>
        <td class="hfd-pick">
          <?php if ($b['state'] !== 'linked'): ?>
          <input type="checkbox" class="hfd-check" id="p-<?= $code ?>" name="pick[<?= $code ?>]" value="1"<?= $checked ? ' checked' : '' ?> aria-label="Add <?= htmlspecialchars($b['name']) ?>">
          <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
        </td>
        <td class="hfd-namecell">
          <strong><?= htmlspecialchars($b['name']) ?></strong>
          <div class="adm-sub"><?= $fmt($b['cars']) ?> used <?= $b['cars'] === 1 ? 'car' : 'cars' ?> · branch <?= $code ?></div>
          <?php if ($siteBits): ?><div class="adm-sub"><i class="fa-solid fa-globe" aria-hidden="true"></i> <?= htmlspecialchars(implode(', ', $siteBits)) ?></div><?php endif; ?>
          <?php if (isset($rowErr[$code])): ?><div class="hfd-note"><?= htmlspecialchars($rowErr[$code]) ?></div><?php endif; ?>
        </td>
        <td class="hfd-statecell">
          <?php if ($b['state'] === 'linked'): ?>
            <?= sdUiPill('linked', 'Linked', 'green') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
          <?php elseif ($b['state'] === 'match'): ?>
            <?= sdUiPill('match', 'Same name', 'amber') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
            <div class="adm-sub">Not ticked. Ticking it links this dealership to the BB branch and switches BB import on for it.</div>
          <?php else: ?>
            <label class="adm-sub" for="n-<?= $code ?>">New dealership, named</label>
            <input class="ui-input hfd-name" type="text" id="n-<?= $code ?>" name="name[<?= $code ?>]" maxlength="120"
              value="<?= htmlspecialchars($posted ? (string) ($_POST['name'][$code] ?? $b['suggested']) : $b['suggested']) ?>">
          <?php endif; ?>
        </td>
        <td class="hfd-amountcell">
          <?php if ($b['state'] !== 'linked'): ?>
          <label class="hfd-sr" for="comm-<?= $code ?>">Commission at <?= htmlspecialchars($b['name']) ?></label>
          <input class="ui-input hfd-amount" type="number" id="comm-<?= $code ?>" name="comm[<?= $code ?>]" min="0.01" step="any" inputmode="decimal"
            value="<?= htmlspecialchars($posted ? (string) ($_POST['comm'][$code] ?? '') : '') ?>">
          <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <h3 class="hfd-h3">Same amount for several</h3>
  <p class="adm-sub hfd-help">Optional. Used for every ticked branch whose amount you left empty above.</p>
  <div class="hfd-fill">
    <?= sdUiField('Commission', '<input class="ui-input" type="number" id="fill" name="fill" min="0.01" step="any" inputmode="decimal" value="' . htmlspecialchars($posted ? (string) ($_POST['fill'] ?? '') : '') . '">', 'fill') ?>
  </div>

  <h3 class="hfd-h3">How they start</h3>
  <fieldset class="hfd-choice">
    <legend class="ui-field__label">New dealerships live on SalesDesk?</legend>
    <?php $liveOn = $posted && ($_POST['live'] ?? '') === '1'; ?>
    <label class="hfd-radio"><input type="radio" name="live" value="0"<?= $liveOn ? '' : ' checked' ?>>
      <span><strong>Offline for now</strong><span class="adm-sub">Created with their cars loaded and kept up to date, but hidden from buyers,
      brokers and exec sign-up until you bring them online (below, or on each dealership). Use this until there’s an agreement with BB.</span></span></label>
    <label class="hfd-radio"><input type="radio" name="live" value="1"<?= $liveOn ? ' checked' : '' ?>>
      <span><strong>Live straight away</strong><span class="adm-sub">Cars show on the marketplace at once. Deals closed on them send commission
      invoices to the dealership, so you need BB’s agreement first.</span></span></label>
  </fieldset>
  <label class="hfd-radio"><input type="checkbox" name="import_cars" value="1"<?= (!$posted || !empty($_POST['import_cars'])) ? ' checked' : '' ?>>
    <span><strong>Import their cars now</strong><span class="adm-sub">Each dealership gets the used cars read so far (those with photos),
    and the nightly job keeps them current. Each car gets its commission once, when it’s first imported; you can change cars later.</span></span></label>

  <div class="hfd-actions">
    <?= sdUiButton('Add ticked branches', null, 'primary', 'fa-solid fa-plus', ['type' => 'submit']) ?>
    <span class="adm-sub">You’ll confirm it’s you first. New dealerships are platform-run, verified, each with its own business account and BB import switched on. Add each one’s address on the dealership afterwards.</span>
  </div>
</form>
<?php endif; ?>

<section class="card card-body" id="on-salesdesk">
  <div class="hfd-head">
    <h2 class="ui-card__title">BB dealerships on SalesDesk</h2>
    <div class="hfd-head__actions">
    <?php if (count($offline) > 1): ?>
    <?= sdUiPostButton('Bring all ' . count($offline) . ' online', $csrfIn + ['action' => 'online_all'], 'secondary', 'fa-solid fa-power-off',
        sdUiConfirmAttrs('Bring all ' . count($offline) . ' offline BB dealerships online?', 'Their cars show on the marketplace straight away. Only do this once BB has agreed.', 'Bring online', false)) ?>
    <?php endif; ?>
    <?php if (count($liveRun) > 1): ?>
    <?= sdUiPostButton('Bring all ' . count($liveRun) . ' offline', $csrfIn + ['action' => 'offline_all'], 'secondary', 'fa-solid fa-power-off',
        sdUiConfirmAttrs('Take all ' . count($liveRun) . ' live BB dealerships offline?', 'Their cars are hidden from buyers and brokers until you bring them back online. Nothing is deleted.', 'Bring offline', true)) ?>
    <?php endif; ?>
    </div>
  </div>
  <?php if (!$mine): ?>
  <p class="adm-sub">None yet. Dealerships appear here once BB import is switched on for them.</p>
  <?php else: ?>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>Dealership</th><th>BB branch</th><th>Commission</th><th>Cars</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($mine as $d):
        $c = $d['commission']['used'];
        $show = $c === null ? 'not set' : ($c['type'] === 'percentage'
            ? rtrim(rtrim(number_format($c['value'], 2, '.', ''), '0'), '.') . '%' : 'R' . number_format($c['value'], 0, '.', "\u{00A0}")); ?>
      <tr>
        <td><a href="/app/admin/dealerships-view?id=<?= $d['id'] ?>"><?= htmlspecialchars($d['company_name']) ?></a>
          <div class="adm-sub"><?= $d['user_id'] === null ? 'Run by SalesDesk' : 'Has a dealer principal' ?></div>
          <div class="adm-sub"><?= $d['address'] !== null ? htmlspecialchars($d['address']) : '<span class="hfd-note">No address yet</span>' ?></div></td>
        <td><?= $d['bb_name'] !== null ? htmlspecialchars($d['bb_name']) . ' <span class="adm-sub">(' . (int) $d['branch_code'] . ')</span>' : '<span class="adm-sub">Not linked yet</span>' ?></td>
        <td class="adm-sub"><?= htmlspecialchars($show) ?></td>
        <td class="adm-mono"><?= $fmt($d['cars']) ?></td>
        <td>
          <?php if ($d['is_active']): ?><?= sdUiPill('live', 'Live', 'green') ?>
            <?php if ($d['user_id'] === null): ?>
            <?= sdUiPostButton('Bring offline', $csrfIn + ['action' => 'offline', 'dealer_id' => (string) $d['id']], 'ghost', '',
                sdUiConfirmAttrs('Take ' . $d['company_name'] . ' offline?', 'Its cars are hidden from buyers and brokers until you bring it back online. Nothing is deleted.', 'Bring offline', true)) ?>
            <?php endif; ?>
          <?php else: ?>
            <?= sdUiPill('offline', 'Offline', 'grey') ?>
            <?php if ($d['user_id'] === null): ?>
            <?= sdUiPostButton('Bring online', $csrfIn + ['action' => 'online', 'dealer_id' => (string) $d['id']], 'ghost', '',
                sdUiConfirmAttrs('Bring ' . $d['company_name'] . ' online?', 'Its cars show on the marketplace straight away. Only do this once BB has agreed.', 'Bring online', false)) ?>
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
