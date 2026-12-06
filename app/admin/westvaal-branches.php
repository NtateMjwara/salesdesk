<?php
/**
 * SalesDesk — Admin: add Westvaal Motor Group's branches as dealerships (30 Nov 2026).
 * Route: /app/admin/westvaal-branches
 *
 * Superadmins only; every change needs a fresh step-up code. Lists the branches in the Westvaal stock copy
 * (westvaal_stock, 0030) and where each stands on SalesDesk, and puts the ticked ones on SalesDesk as ONE dealership
 * per town (4 Dec 2026, 0045): a branch joins its town's Westvaal dealership, or the town's new branches become one
 * new platform-managed dealership. "One dealership per town" merges the dealerships made per department before
 * 0045 (preview, untick or rename, then confirm). Also brings offline ones online.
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
$ready   = sdWestvaalReady() && sdImportersReady() && sdWestvaalLinksReady();
$error   = '';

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
        foreach (sdWestvaalDealerships() as $d) {
            if ($d['user_id'] === null && (bool) $d['is_active'] !== $on
                && ($all || $d['id'] === (int) ($_POST['dealer_id'] ?? 0))) {
                [$ok, $last] = adminSetDealerOnline($adminId, $d['id'], $on);
                $done += $ok ? 1 : 0;
            }
        }
        $_SESSION[$done ? 'flash_ok' : 'flash_error'] = $done > 1
            ? ($on ? "{$done} Westvaal dealerships are now live." : "{$done} Westvaal dealerships are now offline. Their cars are hidden until you bring them back online.")
            : $last;
        redirect($self . '#on-salesdesk');
    }

    if ($action === 'addresses' && $ready) {
        [$ok, $msg] = sdWestvaalFillAddresses($adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '#on-salesdesk');
    }

    if ($action === 'merge' && $ready) {
        $names = (array) ($_POST['town_name'] ?? []);
        $msgs  = [];
        $okAll = true;
        $any   = false;
        foreach ((array) ($_POST['merge'] ?? []) as $targetId => $sources) {
            $sources = array_map('intval', (array) $sources);
            if (!$sources) {
                continue;
            }
            $any = true;
            [$ok, $msg] = sdWestvaalMergeDealers((int) $targetId, $sources,
                isset($names[$targetId]) ? (string) $names[$targetId] : null, $adminId);
            $okAll = $okAll && $ok;
            $msgs[] = $msg;
        }
        if (!$any) {
            $msgs[] = 'Tick at least one dealership to merge. Nothing was changed.';
            $okAll = false;
        }
        $_SESSION[$okAll ? 'flash_ok' : 'flash_error'] = implode(' ', $msgs);
        redirect($self . ($okAll ? '#on-salesdesk' : '#towns'));
    }

    if ($action === 'add' && $ready) {
        $picks = [];
        foreach ((array) ($_POST['pick'] ?? []) as $hash => $on) {
            if ($on && preg_match('/^[0-9a-f]{40}$/', (string) $hash)) {
                $picks[] = (string) $hash;
            }
        }
        $names = array_map('strval', (array) ($_POST['name'] ?? []));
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
            [$ok, $msg, $created] = sdWestvaalAddBranchDealers($picks, $names, $live, $adminId);
            if ($ok && $withCars) {
                // Importing ~40 branches' cars can outlast a web request: answer now, import afterwards.
                $_SESSION['flash_ok'] = $msg . ' Their cars are being imported now; refresh this page in a minute to see them.';
                sdRespondThenContinue($self . '#on-salesdesk');
                sdWestvaalImportNewBranches($created, $commType, $commValue, $adminId);
                exit;
            }
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $ok && !$withCars
                ? $msg . ' No cars yet: the nightly Westvaal job brings them in once each dealership has a commission (or import from its Import page).'
                : $msg;
            redirect($self . '#on-salesdesk');
        }
    }
}

$plan    = $ready ? sdWestvaalBranchPlan() : [];
$towns   = $ready ? sdWestvaalConsolidatePlan() : [];
$mine    = $ready ? sdWestvaalDealerships() : [];
$status  = $ready ? sdWestvaalStatus() : null;
$comm    = $ready ? sdWestvaalSuggestedCommission() : null;
$posted  = $_SERVER['REQUEST_METHOD'] === 'POST';
$csrfIn  = [CSRF_TOKEN_NAME => generateCSRFToken()];
$offline = array_filter($mine, static fn($d) => !$d['is_active'] && $d['user_id'] === null);
$liveRun = array_filter($mine, static fn($d) => $d['is_active'] && $d['user_id'] === null);
$counts  = array_count_values(array_column($plan, 'state'));

$pageTitle  = 'Westvaal branches | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/westvaal-branches.css'];
ob_start();
?>
<?= sdUiPageHeader('Westvaal branches', 'One SalesDesk dealership per town for Westvaal Motor Group, holding all its departments there. SalesDesk runs them until a dealer principal joins.', '', '/app/admin/dealerships', 'Dealerships') ?>

<?php if (!$ready): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0029 Brand importers</strong>,
  <strong>0030 Westvaal stock</strong> and <strong>0045 Westvaal branches per dealership</strong> in <a href="/app/admin/migrations">Database updates</a> first.</div></div>
<?php elseif (!$plan): ?>
<?= sdUiEmpty('No Westvaal branches yet', 'The branch list comes from the Westvaal stock job. Run it once (Scheduled jobs → Westvaal stock → Run now), then come back.',
    [['Open Scheduled jobs', '/app/admin/cron#job-westvaal_nightly']], 'fa-solid fa-code-branch') ?>
<?php else: ?>

<?php if ($status && $status['waiting'] > 0): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>
  The Westvaal stock job has read <?= (int) $status['placed'] ?> of <?= (int) $status['cars'] ?> cars so far, so some
  branches may be missing below. They appear after its next run.</div></div>
<?php endif; ?>

<?php if ($towns):
    $mergeable = 0;
    foreach ($towns as $g) {
        $mergeable += count(array_filter($g['sources'], static fn($d) => !$d['blockers']));
    } ?>
<form method="POST" class="card card-body adm-gap" id="towns"
  <?= sdUiConfirmAttrs('Merge the ticked dealerships?', 'Their cars, enquiries and branches move to each town’s main dealership, and the emptied dealerships and their business accounts are deleted. This can’t be undone.', 'Merge', true) ?>>
  <?= csrf_hidden_field() ?>
  <input type="hidden" name="action" value="merge">
  <h2 class="ui-card__title">One dealership per town</h2>
  <p class="adm-muted">
    <?= count($towns) ?> town<?= count($towns) === 1 ? ' has' : 's have' ?> more than one Westvaal dealership: Westvaal’s site lists each
    department as its own branch. Ticked ones are merged into the town’s main dealership (the one with a dealer principal, otherwise the one
    with most cars): their cars, enquiries and branches move across, and the emptied dealership is deleted. Untick any you want to keep apart.
  </p>
  <?php foreach ($towns as $g):
    $t = $g['target']; $tid = (int) $t['id']; ?>
  <section class="wvb-town" aria-labelledby="town-<?= $tid ?>">
    <h3 class="wvb-h3" id="town-<?= $tid ?>"><?= htmlspecialchars($g['label']) ?></h3>
    <div class="wvb-target">
      <div>
        <div class="adm-sub">Main dealership</div>
        <a href="/app/admin/dealerships-view?id=<?= $tid ?>"><?= htmlspecialchars($t['company_name']) ?></a>
        <?= $t['is_active'] ? sdUiPill('live', 'Live', 'green') : sdUiPill('offline', 'Offline', 'grey') ?>
        <div class="adm-sub"><?= $t['user_id'] !== null ? 'Has a dealer principal' : 'Run by SalesDesk' ?> · <?= (int) $t['cars'] ?> car<?= $t['cars'] === 1 ? '' : 's' ?>
          <?= $t['branch'] !== null ? ' · ' . htmlspecialchars($t['branch']) : '' ?></div>
      </div>
      <?php if ($g['rename']): ?>
      <?= sdUiField('Name after merging', '<input class="ui-input wvb-name" type="text" id="tn-' . $tid . '" name="town_name[' . $tid . ']" maxlength="120" value="'
          . htmlspecialchars((string) ($_POST['town_name'][$tid] ?? $g['name'])) . '">', 'tn-' . $tid,
          $t['is_active'] ? 'Its web address stays the same, so links to it keep working.' : '') ?>
      <?php else: ?>
      <p class="adm-sub wvb-keepname">Keeps its name: it belongs to its dealer principal.</p>
      <?php endif; ?>
    </div>
    <div class="ui-table-wrap">
      <table class="ui-table wvb-table">
        <thead><tr><th class="wvb-pick">Merge</th><th>Dealership</th><th>Cars</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($g['sources'] as $d):
          $cid = 'm-' . $tid . '-' . $d['id']; $blocked = (bool) $d['blockers']; ?>
        <tr>
          <td class="wvb-pick">
            <input type="checkbox" class="wvb-check" id="<?= $cid ?>" name="merge[<?= $tid ?>][]" value="<?= (int) $d['id'] ?>"
              <?= $blocked ? 'disabled' : 'checked' ?> aria-label="Merge <?= htmlspecialchars($d['company_name']) ?> into <?= htmlspecialchars($t['company_name']) ?>">
          </td>
          <td class="wvb-namecell">
            <a href="/app/admin/dealerships-view?id=<?= (int) $d['id'] ?>"><?= htmlspecialchars($d['company_name']) ?></a>
            <?php if ($d['branch'] !== null): ?><div class="adm-sub">On Westvaal’s site: <?= htmlspecialchars($d['branch']) ?></div><?php endif; ?>
            <?php foreach ($d['blockers'] as $why): ?><div class="wvb-check-note"><?= htmlspecialchars($why) ?></div><?php endforeach; ?>
            <?php if ($blocked): ?><div class="adm-sub">Left as it is. Sort this out first, then come back.</div><?php endif; ?>
          </td>
          <td class="adm-mono"><?= (int) $d['cars'] ?></td>
          <td class="wvb-statecell"><?= $d['is_active'] ? sdUiPill('live', 'Live', 'green') : sdUiPill('offline', 'Offline', 'grey') ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if (!$t['is_active'] && array_filter($g['sources'], static fn($d) => $d['is_active'])): ?>
    <p class="wvb-check-note">The main dealership is offline, so cars from live ones here go offline with it until you bring it online.</p>
    <?php elseif ($t['is_active'] && array_filter($g['sources'], static fn($d) => !$d['is_active'])): ?>
    <p class="adm-sub">Cars from offline ones here go live with <?= htmlspecialchars($t['company_name']) ?>.</p>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>
  <div class="wvb-actions">
    <?php if ($mergeable): ?>
    <?= sdUiButton('Merge ticked dealerships', null, 'primary', 'fa-solid fa-code-branch', ['type' => 'submit']) ?>
    <span class="adm-sub">You’ll confirm it’s you first. Each town is merged on its own: if one can’t be, the others still are.</span>
    <?php else: ?>
    <span class="adm-sub">None of these can be merged yet: see the reasons above.</span>
    <?php endif; ?>
  </div>
</form>
<?php endif; ?>

<form method="POST" class="card card-body adm-gap" id="add">
  <?= csrf_hidden_field() ?>
  <input type="hidden" name="action" value="add">
  <h2 class="ui-card__title">Branches</h2>
  <?php $newTowns = count(array_unique(array_column(array_filter($plan, static fn($b) => $b['state'] === 'new'), 'group'))); ?>
  <p class="adm-muted">
    <?= count($plan) ?> branches with cars on westvaal.co.za: <?= (int) ($counts['linked'] ?? 0) ?> already on SalesDesk,
    <?= (int) ($counts['joins'] ?? 0) ?> that would join their town’s Westvaal dealership,
    <?= (int) ($counts['new'] ?? 0) ?> new (<?= $newTowns ?> new dealership<?= $newTowns === 1 ? '' : 's' ?>, one per town)<?= ($counts['match'] ?? 0) ? ', and ' . (int) $counts['match'] . ' that look like a dealership already on SalesDesk' : '' ?>.
    New and joining ones are ticked. You can change a new dealership’s name before adding it.
  </p>
  <?php if ($error !== ''): ?><p class="wvb-error" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>

  <div class="ui-table-wrap">
    <table class="ui-table wvb-table">
      <thead><tr><th class="wvb-pick">Add</th><th>Branch on Westvaal’s site</th><th>Cars</th><th>On SalesDesk</th></tr></thead>
      <tbody>
      <?php $lastGroup = null;
      foreach ($plan as $b):
        if ($b['group'] !== $lastGroup):
          $lastGroup = $b['group'];
          $groupRows = array_filter($plan, static fn($x) => $x['group'] === $b['group']);
          $groupNew  = array_filter($groupRows, static fn($x) => $x['state'] === 'new');
          $gid = 'g-' . substr(md5($b['group']), 0, 10); ?>
      <tr class="wvb-grouprow">
        <th colspan="4" scope="colgroup">
          <span class="wvb-grouprow__town"><?= $b['town'] !== '' ? htmlspecialchars(sdWestvaalTownLabel($b['town'])) : 'Town not known' ?></span>
          <?php if ($groupNew): ?>
          <label class="wvb-grouprow__name" for="<?= $gid ?>"><span class="adm-sub"><?= $b['town'] !== '' ? 'New dealership for this town:' : 'New dealership:' ?></span>
            <input class="ui-input wvb-name" type="text" id="<?= $gid ?>" name="name[<?= htmlspecialchars($b['group']) ?>]" maxlength="120"
              value="<?= htmlspecialchars($posted ? (string) ($_POST['name'][$b['group']] ?? $b['suggested']) : $b['suggested']) ?>"></label>
          <?php endif; ?>
        </th>
      </tr>
      <?php endif;
        $id = 'b-' . substr($b['hash'], 0, 12);
        $checked = $posted ? !empty($_POST['pick'][$b['hash']]) : in_array($b['state'], ['new', 'joins'], true); ?>
      <tr>
        <td class="wvb-pick">
          <?php if ($b['state'] !== 'linked'): ?>
          <input type="checkbox" class="wvb-check" id="<?= $id ?>" name="pick[<?= htmlspecialchars($b['hash']) ?>]" value="1"<?= $checked ? ' checked' : '' ?>
            aria-label="Add <?= htmlspecialchars($b['name']) ?>">
          <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
        </td>
        <td class="wvb-namecell">
          <?= htmlspecialchars($b['name']) ?>
          <?php if ($b['state'] !== 'linked'): ?>
          <div class="adm-sub"><?php if ($b['address']): ?><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= htmlspecialchars(sdWestvaalAddressLine($b['address'])) ?><?= $b['address']['how'] === 'contact_page' ? ' <span class="adm-sub">(from Westvaal’s contact page, ' . htmlspecialchars($b['address']['site']) . ')</span>' : '' ?>
          <?php else: ?><span class="wvb-check-note">No address found: add it on the dealership afterwards.</span><?php endif; ?></div>
          <?php endif; ?>
        </td>
        <td class="adm-mono"><?= (int) $b['cars'] ?></td>
        <td class="wvb-statecell">
          <?php if ($b['state'] === 'linked'): ?>
            <?= sdUiPill('linked', 'Linked', 'green') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
          <?php elseif ($b['state'] === 'joins'): ?>
            <?= sdUiPill('joins', 'Joins', 'blue') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
            <div class="adm-sub">Added as another department of the town’s Westvaal dealership.</div>
          <?php elseif ($b['state'] === 'match'): ?>
            <?= sdUiPill('match', 'Looks like', 'amber') ?> <a href="/app/admin/dealerships-view?id=<?= (int) $b['dealer']['id'] ?>"><?= htmlspecialchars($b['dealer']['company_name']) ?></a>
            <div class="adm-sub">Not ticked. Ticking it adds the branch to this dealership and switches Westvaal import on for it.</div>
          <?php else: ?>
            <span class="adm-sub">New dealership</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <h3 class="wvb-h3">How they start</h3>
  <fieldset class="wvb-choice">
    <legend class="ui-field__label">New dealerships live on SalesDesk?</legend>
    <?php $liveOn = $posted && ($_POST['live'] ?? '') === '1'; ?>
    <label class="wvb-radio"><input type="radio" name="live" value="0"<?= $liveOn ? '' : ' checked' ?>>
      <span><strong>Offline for now</strong><span class="adm-sub">Created with their cars loaded and kept up to date, but hidden from buyers,
      brokers and exec sign-up until you bring them online (below, or on each dealership). Use this until there’s an agreement with Westvaal.</span></span></label>
    <label class="wvb-radio"><input type="radio" name="live" value="1"<?= $liveOn ? ' checked' : '' ?>>
      <span><strong>Live straight away</strong><span class="adm-sub">Cars show on the marketplace at once. Deals closed on them send commission
      invoices to the dealership, so you need Westvaal’s agreement first.</span></span></label>
  </fieldset>

  <label class="wvb-radio wvb-import"><input type="checkbox" name="import_cars" value="1"<?= (!$posted || !empty($_POST['import_cars'])) ? ' checked' : '' ?>>
    <span><strong>Import their cars now</strong><span class="adm-sub">Each dealership gets its branches’ used and demo cars, and the nightly job keeps
    them current. The commission below is set once on each new car (a dealership that already has Westvaal cars keeps its own); you can change cars later.</span></span></label>

  <div class="wvb-comm">
    <?= sdUiField('Commission', '<select class="ui-input" id="commission_type" name="commission_type"><option value="fixed">Fixed amount (R)</option><option value="percentage"'
        . ((($posted ? ($_POST['commission_type'] ?? '') : ($comm['type'] ?? '')) === 'percentage') ? ' selected' : '') . '>Percentage (%)</option></select>', 'commission_type') ?>
    <?= sdUiField('Amount', '<input class="ui-input" type="number" id="commission_value" name="commission_value" min="0.01" step="any" inputmode="decimal" placeholder="e.g. 5000" value="'
        . htmlspecialchars($posted ? (string) ($_POST['commission_value'] ?? '') : ($comm ? rtrim(rtrim(number_format($comm['value'], 2, '.', ''), '0'), '.') : '')) . '">', 'commission_value',
        $comm ? 'Filled in from the newest Westvaal car already on SalesDesk.' : 'No Westvaal cars on SalesDesk yet to copy from.') ?>
  </div>

  <div class="wvb-actions">
    <?= sdUiButton('Add ticked branches', null, $towns ? 'secondary' : 'primary', 'fa-solid fa-plus', ['type' => 'submit']) ?>
    <span class="adm-sub">You’ll confirm it’s you first. New dealerships are platform-run, verified, with Westvaal import switched on.</span>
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
    <?php if (count($liveRun) > 1): ?>
    <?= sdUiPostButton('Bring all ' . count($liveRun) . ' offline', $csrfIn + ['action' => 'offline_all'], 'secondary', 'fa-solid fa-power-off',
        sdUiConfirmAttrs('Take all ' . count($liveRun) . ' live Westvaal dealerships offline?', 'Their cars are hidden from buyers and brokers until you bring them back online. Nothing is deleted.', 'Bring offline', true)) ?>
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
      <thead><tr><th>Dealership</th><th>Branches on Westvaal’s site</th><th>Cars</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($mine as $d): ?>
      <tr>
        <td><a href="/app/admin/dealerships-view?id=<?= $d['id'] ?>"><?= htmlspecialchars($d['company_name']) ?></a>
          <div class="adm-sub"><?= $d['user_id'] === null ? 'Run by SalesDesk' : 'Has a dealer principal' ?></div>
          <div class="adm-sub"><?= $d['address'] !== null ? htmlspecialchars($d['address']) : '<span class="wvb-check-note">No address yet</span>' ?></div></td>
        <td><?php if ($d['branches']): ?><?php foreach ($d['branches'] as $br): ?><div><?= htmlspecialchars($br['name']) ?></div><?php endforeach; ?>
          <?php else: ?><span class="adm-sub">No branch yet</span><?php endif; ?></td>
        <td class="adm-mono"><?= $d['cars'] ?></td>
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
