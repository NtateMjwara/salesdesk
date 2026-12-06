<?php
/**
 * SalesDesk — Admin: add Motus Select's dealerships as SalesDesk dealerships (6 Dec 2026, 0049).
 * Route: /app/admin/motus-dealerships
 *
 * Superadmins only; every change needs a fresh step-up code. Lists the Motus Select dealerships in the nightly copy
 * (motus_stock) and where each stands on SalesDesk, and puts the ticked ones on SalesDesk: each its own platform-managed
 * dealership with its own business account, Motus import switched on and its two commissions typed in. Offline by
 * default; "Bring online" makes them live later. The Motus dealerships SalesDesk already had are linked by name when
 * this page opens (and nightly), keeping today's commission.
 * Logic: includes/motus_select_dealerships.php. Decision: docs/decisions/brand-importers.md, "Motus Select".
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
require_once '../../includes/motus_select_dealerships.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/motus-dealerships';
$ready   = sdMotusSelectReady() && sdImportersReady();
$error   = '';
$rowErr  = [];
$num     = static fn($v): float => (float) str_replace([',', ' '], '', (string) $v);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdRequireStepUp($self, 'Confirm it’s you, then press the button again. Nothing was changed.');
    $action = (string) ($_POST['action'] ?? '');

    if (in_array($action, ['online', 'online_all', 'offline', 'offline_all'], true)) {
        // Bring online / Bring offline (Sfiso, 6 Dec 2026: the buttons swap). Only dealerships SalesDesk runs.
        $on   = str_starts_with($action, 'online');
        $all  = str_ends_with($action, '_all');
        $done = 0;
        $last = $on ? 'Nothing to bring online.' : 'Nothing to take offline.';
        foreach (sdMotusSelectDealerships() as $d) {
            if ($d['user_id'] === null && (bool) $d['is_active'] !== $on
                && ($all || $d['id'] === (int) ($_POST['dealer_id'] ?? 0))) {
                [$ok, $last] = adminSetDealerOnline($adminId, $d['id'], $on);
                $done += $ok ? 1 : 0;
            }
        }
        $_SESSION[$done ? 'flash_ok' : 'flash_error'] = $done > 1
            ? ($on ? "{$done} Motus dealerships are now live." : "{$done} Motus dealerships are now offline. Their cars are hidden until you bring them back online.")
            : $last;
        redirect($self . '#on-salesdesk');
    }

    if ($action === 'addresses' && $ready) {
        [$ok, $msg] = sdMotusSelectFillAddresses($adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '#on-salesdesk');
    }

    if ($action === 'add' && $ready) {
        $newType  = ($_POST['new_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed';
        $usedType = ($_POST['used_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed';
        $fillNew  = $num($_POST['fill_new'] ?? '');
        $fillUsed = $num($_POST['fill_used'] ?? '');
        $live     = ($_POST['live'] ?? '') === '1';
        $withCars = !empty($_POST['import_cars']);
        $names    = (array) ($_POST['name'] ?? []);
        $picks    = [];
        foreach ((array) ($_POST['pick'] ?? []) as $branchId => $on) {
            $branchId = (int) $branchId;
            if (!$on || $branchId <= 0) {
                continue;
            }
            $new  = $num($_POST['comm_new'][$branchId] ?? '');
            $used = $num($_POST['comm_used'][$branchId] ?? '');
            $picks[$branchId] = [
                'name' => (string) ($names[$branchId] ?? ''),
                'new'  => $new > 0 ? $new : $fillNew,
                'used' => $used > 0 ? $used : $fillUsed,
            ];
            if (($e = sdMotusSelectCommissionError($usedType, $picks[$branchId]['used'], $newType, $picks[$branchId]['new'])) !== '') {
                $rowErr[$branchId] = $e;
            }
        }
        if (!$picks) {
            $error = 'Tick at least one Motus Select dealership.';
        } elseif ($rowErr) {
            $error = count($rowErr) . ' ticked dealership' . (count($rowErr) === 1 ? ' needs' : 's need')
                . ' both commissions (new cars, and used and demo cars). They’re marked below. Nothing was added.';
        }
        if ($error === '') {
            [$ok, $msg, $touched] = sdMotusSelectAddDealerships($picks, $newType, $usedType, $live, $adminId);
            if ($ok && $withCars) {
                $_SESSION['flash_ok'] = $msg . ' Their cars are being imported now; refresh this page in a few minutes to see them.';
                sdRespondThenContinue($self . '#on-salesdesk');
                sdMotusSelectImportDealerships($touched, $adminId);
                exit;
            }
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $ok && !$withCars
                ? $msg . ' No cars yet: the nightly Motus job brings them in (or import from each dealership’s Import page).'
                : $msg;
            redirect($self . '#on-salesdesk');
        }
    }
}

$autoLinked = $ready && !$_POST ? sdMotusSelectAutoLink() : [];   // existing Motus dealerships, by name (cheap once all are linked)
$plan    = $ready ? sdMotusSelectDealershipPlan() : [];
$mine    = $ready ? sdMotusSelectDealerships() : [];
$status  = $ready ? sdMotusSelectStatus() : null;
$posted  = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrfIn  = [CSRF_TOKEN_NAME => generateCSRFToken()];
$offline = array_filter($mine, static fn($d) => !$d['is_active'] && $d['user_id'] === null);
$liveRun = array_filter($mine, static fn($d) => $d['is_active'] && $d['user_id'] === null);
$counts  = array_count_values(array_column($plan, 'state'));
$fmt     = static fn(int $n): string => number_format($n, 0, '.', ' ');
$typeSel = static function (string $name, string $label) use ($posted): string {
    $pct = $posted && ($_POST[$name] ?? '') === 'percentage';
    return sdUiField($label, '<select class="ui-input" id="' . $name . '" name="' . $name . '"><option value="fixed">Fixed amount (R)</option>'
        . '<option value="percentage"' . ($pct ? ' selected' : '') . '>Percentage (%)</option></select>', $name);
};

$pageTitle  = 'Motus dealerships | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/brand-dealerships.css'];
ob_start();
?>
<?= sdUiPageHeader('Motus dealerships', 'Motus’s dealerships on SalesDesk, from Motus Select (used and demo cars, all brands): each its own dealership and business account, run by SalesDesk until a dealer principal joins.', '', '/app/admin/dealerships', 'Dealerships') ?>

<?php if (!$ready): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0029 Brand importers</strong> and
  <strong>0049 Motus Select</strong> in <a href="/app/admin/migrations">Database updates</a> first.</div></div>
<?php else: ?>

<?php if ($status['waiting'] > 0): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>
  The Motus stock job has read <?= $fmt($status['read']) ?> of <?= $fmt($status['listed']) ?> car pages so far
  (it reads Motus Select politely, one page at a time, so the first full read takes a few nights). Dealerships and cars not
  read yet appear after the next runs. Cars imported before the move to Motus Select are never marked sold until every page
  has been read once.</div></div>
<?php endif; ?>

<?php if ($autoLinked): ?>
<div class="adm-viewnote"><i class="fa-solid fa-link" aria-hidden="true"></i><div>
  Linked by name just now (each keeps today’s commission for both amounts): <?= htmlspecialchars(implode(' ', $autoLinked)) ?></div></div>
<?php endif; ?>

<?php if (!$plan): ?>
<?= sdUiEmpty('No Motus Select dealerships yet', 'The list comes from the Motus stock job. Run it once (Scheduled jobs → Motus stock → Run now), then come back.',
    [['Open Scheduled jobs', '/app/admin/cron#job-motus_nightly']], 'fa-solid fa-code-branch') ?>
<?php else: ?>

<form method="POST" class="card card-body adm-gap" id="add">
  <?= csrf_hidden_field() ?>
  <input type="hidden" name="action" value="add">
  <h2 class="ui-card__title">Motus Select’s dealerships</h2>
  <p class="adm-muted">
    <?= count($plan) ?> dealerships with cars read so far (<?= $fmt($status['cars']) ?> cars: <?= $fmt($status['used']) ?> used,
    <?= $fmt($status['demo']) ?> demo):
    <?= (int) ($counts['linked'] ?? 0) ?> already on SalesDesk, <?= (int) ($counts['new'] ?? 0) ?> new<?= ($counts['match'] ?? 0) ? ', and ' . (int) $counts['match'] . ' with the same name as a dealership already on SalesDesk' : '' ?>.
    New ones are ticked. Type both commissions for each one you add; you can change a new dealership’s name first.
    Motus Select lists used and demo cars only, so the new-car amount is kept for new cars Motus may add later.
  </p>
  <?php if ($error !== ''): ?><p class="hfd-error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>

  <div class="hfd-types">
    <?= $typeSel('new_type', 'New cars: commission as') ?>
    <?= $typeSel('used_type', 'Used and demo: commission as') ?>
  </div>

  <div class="ui-table-wrap">
    <table class="ui-table hfd-table">
      <thead><tr><th class="hfd-pick">Add</th><th>Motus Select dealership</th><th>On SalesDesk</th><th>New cars</th><th>Used and demo</th></tr></thead>
      <tbody>
      <?php $lastProv = null;
      foreach ($plan as $b):
        $bid = $b['dealership_id'];
        if ($b['province'] !== $lastProv): $lastProv = $b['province']; ?>
      <tr class="hfd-grouprow"><th colspan="5" scope="colgroup"><?= htmlspecialchars($b['province'] ?? 'Province not known') ?></th></tr>
      <?php endif;
        $checked = $posted ? !empty($_POST['pick'][$bid]) : $b['state'] === 'new';
        $carBits = [];
        foreach (['used' => 'used', 'demo' => 'demo'] as $k => $w) {
            if ($b[$k] > 0) {
                $carBits[] = $fmt($b[$k]) . ' ' . $w;
            }
        } ?>
      <tr<?= isset($rowErr[$bid]) ? ' class="hfd-row--error"' : '' ?>>
        <td class="hfd-pick">
          <?php if ($b['state'] !== 'linked'): ?>
          <input type="checkbox" class="hfd-check" id="p-<?= $bid ?>" name="pick[<?= $bid ?>]" value="1"<?= $checked ? ' checked' : '' ?> aria-label="Add <?= htmlspecialchars($b['name']) ?>">
          <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
        </td>
        <td class="hfd-namecell">
          <strong><?= htmlspecialchars($b['name']) ?></strong>
          <div class="adm-sub"><?= htmlspecialchars(implode(' · ', $carBits)) ?></div>
          <?php if ($b['state'] !== 'linked'): ?>
          <div class="adm-sub"><?php if ($b['address']): ?><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= htmlspecialchars(sdMotusSelectAddressLine($b['address'])) ?>
          <?php else: ?><span class="hfd-note">Motus Select shows no address for it. Add it on the dealership afterwards.</span><?php endif; ?></div>
          <?php endif; ?>
          <?php if (isset($rowErr[$bid])): ?><div class="hfd-note"><?= htmlspecialchars($rowErr[$bid]) ?></div><?php endif; ?>
        </td>
        <td class="hfd-statecell">
          <?php if ($b['state'] === 'linked'): ?>
            <?= sdUiPill('linked', 'Linked', 'green') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
          <?php elseif ($b['state'] === 'match'): ?>
            <?= sdUiPill('match', 'Same name', 'amber') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
            <div class="adm-sub">Not ticked. Ticking it links this dealership to Motus Select and switches Motus import on for it.</div>
          <?php else: ?>
            <label class="adm-sub" for="n-<?= $bid ?>">New dealership, named</label>
            <input class="ui-input hfd-name" type="text" id="n-<?= $bid ?>" name="name[<?= $bid ?>]" maxlength="120"
              value="<?= htmlspecialchars($posted ? (string) ($_POST['name'][$bid] ?? $b['suggested']) : $b['suggested']) ?>">
          <?php endif; ?>
        </td>
        <?php foreach (['new' => 'comm_new', 'used' => 'comm_used'] as $k => $field): ?>
        <td class="hfd-amountcell">
          <?php if ($b['state'] !== 'linked'): ?>
          <label class="hfd-sr" for="<?= $field ?>-<?= $bid ?>">Commission on <?= $k === 'new' ? 'new' : 'used and demo' ?> cars at <?= htmlspecialchars($b['name']) ?></label>
          <input class="ui-input hfd-amount" type="number" id="<?= $field ?>-<?= $bid ?>" name="<?= $field ?>[<?= $bid ?>]" min="0.01" step="any" inputmode="decimal"
            value="<?= htmlspecialchars($posted ? (string) ($_POST[$field][$bid] ?? '') : '') ?>">
          <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
        </td>
        <?php endforeach; ?>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <h3 class="hfd-h3">Same amounts for several</h3>
  <p class="adm-sub hfd-help">Optional. Used for every ticked dealership whose amount you left empty above.</p>
  <div class="hfd-fill">
    <?= sdUiField('New cars', '<input class="ui-input" type="number" id="fill_new" name="fill_new" min="0.01" step="any" inputmode="decimal" value="' . htmlspecialchars($posted ? (string) ($_POST['fill_new'] ?? '') : '') . '">', 'fill_new') ?>
    <?= sdUiField('Used and demo cars', '<input class="ui-input" type="number" id="fill_used" name="fill_used" min="0.01" step="any" inputmode="decimal" value="' . htmlspecialchars($posted ? (string) ($_POST['fill_used'] ?? '') : '') . '">', 'fill_used') ?>
  </div>

  <h3 class="hfd-h3">How they start</h3>
  <fieldset class="hfd-choice">
    <legend class="ui-field__label">New dealerships live on SalesDesk?</legend>
    <?php $liveOn = $posted && ($_POST['live'] ?? '') === '1'; ?>
    <label class="hfd-radio"><input type="radio" name="live" value="0"<?= $liveOn ? '' : ' checked' ?>>
      <span><strong>Offline for now</strong><span class="adm-sub">Created with their cars loaded and kept up to date, but hidden from buyers,
      brokers and exec sign-up until you bring them online (below, or on each dealership). Use this until there’s an agreement with Motus.</span></span></label>
    <label class="hfd-radio"><input type="radio" name="live" value="1"<?= $liveOn ? ' checked' : '' ?>>
      <span><strong>Live straight away</strong><span class="adm-sub">Cars show on the marketplace at once. Deals closed on them send commission
      invoices to the dealership, so you need Motus’s agreement first.</span></span></label>
  </fieldset>
  <label class="hfd-radio"><input type="checkbox" name="import_cars" value="1"<?= (!$posted || !empty($_POST['import_cars'])) ? ' checked' : '' ?>>
    <span><strong>Import their cars now</strong><span class="adm-sub">Each dealership gets the used and demo cars read so far, and the
    nightly job keeps them current. Each car gets its commission once, when it’s first imported; you can change cars later.</span></span></label>

  <div class="hfd-actions">
    <?= sdUiButton('Add ticked dealerships', null, 'primary', 'fa-solid fa-plus', ['type' => 'submit']) ?>
    <span class="adm-sub">You’ll confirm it’s you first. New dealerships are platform-run, verified, each with its own business account and Motus import switched on.</span>
  </div>
</form>
<?php endif; ?>

<section class="card card-body" id="on-salesdesk">
  <div class="hfd-head">
    <h2 class="ui-card__title">Motus dealerships on SalesDesk</h2>
    <?php $known = array_column(sdMotusSelectBranches(), 'address', 'dealership_id');
    $noAddr = array_filter($mine, static fn($d) => $d['address_id'] === null && $d['branch_id'] !== null && !empty($known[$d['branch_id']])); ?>
    <div class="hfd-head__actions">
    <?php if ($noAddr): ?>
    <?= sdUiPostButton('Fill in ' . count($noAddr) . ' missing address' . (count($noAddr) === 1 ? '' : 'es'), $csrfIn + ['action' => 'addresses'], 'secondary', 'fa-solid fa-location-dot') ?>
    <?php endif; ?>
    <?php if (count($offline) > 1): ?>
    <?= sdUiPostButton('Bring all ' . count($offline) . ' online', $csrfIn + ['action' => 'online_all'], 'secondary', 'fa-solid fa-power-off',
        sdUiConfirmAttrs('Bring all ' . count($offline) . ' offline Motus dealerships online?', 'Their cars show on the marketplace straight away. Only do this once Motus has agreed.', 'Bring online', false)) ?>
    <?php endif; ?>
    <?php if (count($liveRun) > 1): ?>
    <?= sdUiPostButton('Bring all ' . count($liveRun) . ' offline', $csrfIn + ['action' => 'offline_all'], 'secondary', 'fa-solid fa-power-off',
        sdUiConfirmAttrs('Take all ' . count($liveRun) . ' live Motus dealerships offline?', 'Their cars are hidden from buyers and brokers until you bring them back online. Nothing is deleted.', 'Bring offline', true)) ?>
    <?php endif; ?>
    </div>
  </div>
  <?php if (!$mine): ?>
  <p class="adm-sub">None yet. Dealerships appear here once Motus import is switched on for them.</p>
  <?php else: ?>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>Dealership</th><th>On Motus Select</th><th>Commission</th><th>Cars</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($mine as $d):
        $c = $d['commission'];
        $show = static fn(?array $x): string => $x === null ? 'not set' : ($x['type'] === 'percentage'
            ? rtrim(rtrim(number_format($x['value'], 2, '.', ''), '0'), '.') . '%' : 'R' . number_format($x['value'], 0, '.', "\u{00A0}")); ?>
      <tr>
        <td><a href="/app/admin/dealerships-view?id=<?= $d['id'] ?>"><?= htmlspecialchars($d['company_name']) ?></a>
          <div class="adm-sub"><?= $d['user_id'] === null ? 'Run by SalesDesk' : 'Has a dealer principal' ?></div>
          <div class="adm-sub"><?= $d['address'] !== null ? htmlspecialchars($d['address']) : '<span class="hfd-note">No address yet</span>' ?></div></td>
        <td><?= $d['ms_name'] !== null ? htmlspecialchars($d['ms_name']) : '<span class="hfd-note">Not linked yet: tick its Motus Select dealership above, or pick it on its Import page</span>' ?></td>
        <td class="adm-sub">New <?= htmlspecialchars($show($c['new'])) ?><br>Used and demo <?= htmlspecialchars($show($c['used'])) ?></td>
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
                sdUiConfirmAttrs('Bring ' . $d['company_name'] . ' online?', 'Its cars show on the marketplace straight away. Only do this once Motus has agreed.', 'Bring online', false)) ?>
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
