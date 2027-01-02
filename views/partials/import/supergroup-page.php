<?php
/**
 * SalesDesk — the Super Group import page, shared by the dealer side (app/dealer/import-supergroup.php) and verified
 * sales execs (app/exec/import-supergroup.php). 0061. Handles the POST, then renders in the app layout.
 *
 * The page sets $sgCtx before including this file (after its own guard), the same shape as the Westvaal page:
 *   dealer_id, company_name, actor_id, who ('dealer' | 'exec'), ws (dealer workspace or null), exec (or null), back.
 *
 * HOW IT WORKS: the nightly job keeps a copy of Super Group's new, used and demo stock by dealership
 * (includes/supergroup.php). Here the dealership picks its Super Group dealership (one each way) and imports from that copy.
 * Two commissions: one for new cars, one for used and demo cars, set once on a car's first import and remembered for
 * the nightly job's new cars.
 */

require_once __DIR__ . '/../../../includes/importers/SupergroupImporter.php';
require_once __DIR__ . '/../../../includes/principal_controls.php';
require_once __DIR__ . '/../../../includes/ui.php';
require_once __DIR__ . '/../../../includes/imports.php';
require_once __DIR__ . '/../../../includes/supergroup.php';
require_once __DIR__ . '/../../../includes/superadmin.php';

$dealerId = (int) $sgCtx['dealer_id'];
$userId   = (int) $sgCtx['actor_id'];
$isExec   = $sgCtx['who'] === 'exec';
$ws       = $sgCtx['ws'] ?? null;
$csrf     = generateCSRFToken();
$error    = '';
$result   = null;
$status   = sdSupergroupStatus();
$branches = sdSupergroupBranches();
$byId     = array_column($branches, null, 'client_id');
$current  = $status['ready'] ? sdSupergroupDealerBranch($dealerId) : null;
$num      = static fn(string $k): float => (float) str_replace([',', ' '], '', (string) ($_POST[$k] ?? '0'));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    validateCSRF();
    $picked    = (int) ($_POST['client_id'] ?? 0);
    $confirmed = !empty($_POST['confirm_ownership']);
    $usedType  = ($_POST['used_commission_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed';
    $newType   = ($_POST['new_commission_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed';
    $usedValue = $num('used_commission_value');
    $newValue  = $num('new_commission_value');

    if (!$status['ready']) {
        $error = 'Super Group import isn’t set up yet.';
    } elseif ($picked <= 0 || !isset($byId[$picked])) {
        $error = 'Please pick your Super Group dealership from the list.';
    } elseif (!$confirmed) {
        $error = 'Please confirm this is your own dealership’s stock before importing it.';
    } elseif (($e = sdSupergroupCommissionError($usedType, $usedValue, $newType, $newValue)) !== '') {
        $error = $e;
    } else {
        try {
            $result = (new SupergroupImporter())->sync($dealerId, (string) $picked, [
                'initiated_by'          => $userId,
                'used_commission_type'  => $usedType,
                'used_commission_value' => $usedValue,
                'new_commission_type'   => $newType,
                'new_commission_value'  => $newValue,
                'exec_id'               => $isExec ? (int) $sgCtx['exec']['exec_id'] : null,
            ]);
            $current = $picked;
            sdSupergroupSetDealerCommission($dealerId, $usedType, $usedValue, $newType, $newValue);   // for the nightly job's new cars
            try {
                writeAuditLog('vehicle_import.ownership_confirmed', 'dealer', $dealerId, null, [
                    'source_platform' => 'supergroup',
                    'client_id'       => $picked,
                    'client_name'     => $byId[$picked]['name'],
                    'by'              => $isExec ? 'sales_exec' : 'dealer',
                    'imported'        => $result['imported'],
                    'updated'         => $result['updated'],
                    'marked_sold'     => $result['marked_sold'],
                    'relisted'        => $result['relisted'],
                ], $userId);
                if ($isExec) {
                    sdNotifyExecImport($sgCtx['exec'], 'supergroup', $result);
                } else {
                    sdNotifyStockRefresh($ws, SD_IMPORTERS['supergroup']['source_label'], $result);
                }
            } catch (Throwable $logErr) {
                error_log('[SalesDesk supergroup-import] audit/notify: ' . $logErr->getMessage());
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('[SalesDesk supergroup-import] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $error = 'Something went wrong with the import. Please try again or contact support.';
        }
    }
}

$history = sdImportHistory($dealerId, 10, 'supergroup');
$own     = $status['ready'] ? sdSupergroupDealerCommission($dealerId) : ['used' => null, 'new' => null];
$plural  = static fn(int $n, string $one, string $many): string => $n === 1 ? $one : $many;
$picked  = $error !== '' ? (int) ($_POST['client_id'] ?? 0) : (int) $current;
$lastRun = $status['last_run'] ?? null;
$when    = static fn(?string $dt): string => $dt ? date('j M Y \a\t H:i', strtotime($dt)) : '';
$amount  = static fn(?array $c): string => $c !== null ? rtrim(rtrim(number_format($c['value'], 2, '.', ''), '0'), '.') : '';
$curName = $current !== null ? ($byId[$current]['name'] ?? (sdSupergroupBranchNames([$current])[$current] ?? 'your dealership')) : null;

/** Commission type + amount fields for one of the two commissions. */
$commFields = static function (string $key, string $label, string $help, ?array $own) use ($error, $amount): string {
    $type  = $error !== '' ? (string) ($_POST[$key . '_commission_type'] ?? '') : ($own['type'] ?? '');
    $value = $error !== '' ? (string) ($_POST[$key . '_commission_value'] ?? '') : $amount($own);
    return '<div class="imp-grid-2">'
        . sdUiField($label, '<select class="ui-input" id="' . $key . '_commission_type" name="' . $key . '_commission_type">'
            . '<option value="fixed">Fixed amount (R)</option><option value="percentage"' . ($type === 'percentage' ? ' selected' : '') . '>Percentage (%)</option></select>',
            $key . '_commission_type')
        . sdUiField('Amount', '<input class="ui-input" type="number" id="' . $key . '_commission_value" name="' . $key . '_commission_value" min="0.01" step="any" inputmode="decimal" required value="'
            . htmlspecialchars($value) . '">', $key . '_commission_value', $help)
        . '</div>';
};

$pageTitle   = 'Import from Super Group';
$pageStyles  = ['/assets/css/import.css'];
$pageScripts = ['/assets/js/import.js'];

ob_start();
if (!$isExec) {
    require __DIR__ . '/../dealer-listings-paused.php';
}
?>
<?= sdUiPageHeader('Import from *Super Group*',
    $isExec
        ? 'Bring in ' . $sgCtx['company_name'] . '’s new, used and demo cars from supergroupdealerships.co.za. Your dealership is told about every import.'
        : 'Bring in your dealership’s new, used and demo cars from supergroupdealerships.co.za. After that, SalesDesk keeps them up to date every night.',
    '', $sgCtx['back'] ?? null, 'Import') ?>

<?php if ($error): ?>
<div class="alert alert-error imp-gap" role="alert">
  <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
  <div><?= nl2br(htmlspecialchars($error)) ?></div>
</div>
<?php endif; ?>

<?php if (!$status['ready']): ?>
<p class="imp-note imp-note--amber">
  <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
  <?php if (isSuperadmin($userId)): ?>
    Super Group import needs its database update. Run <strong>0061 Super Group import</strong> in Admin → Database updates,
    then add the nightly job shown in Admin → Scheduled jobs.
  <?php else: ?>
    Super Group import is still being set up. Please check back tomorrow, or ask SalesDesk.
  <?php endif; ?>
</p>
<?php elseif (!$branches): ?>
<p class="imp-note">
  <i class="fa-solid fa-clock" aria-hidden="true"></i>
  <span>Super Group stock is still loading. SalesDesk reads it overnight, so your dealership will be here tomorrow
  morning.<?= isSuperadmin($userId) ? ' A superadmin can start it now from Admin → Scheduled jobs → Super Group stock → Run now.' : '' ?></span>
</p>
<?php else: ?>

<?php if ($result !== null): ?>
<section class="ui-card imp-gap">
  <h2 class="ui-card__title"><i class="fa-solid fa-circle-check imp-ok" aria-hidden="true"></i>
    <?= (int) $result['total'] ?> <?= $plural((int) $result['total'], 'car', 'cars') ?> at <?= htmlspecialchars((string) $curName) ?></h2>
  <div class="ui-stats imp-stats">
    <?= sdUiStat((string) $result['imported'], 'New', '', null, 'green') ?>
    <?= sdUiStat((string) $result['updated'], 'Updated', '', null, 'blue') ?>
    <?= sdUiStat((string) $result['marked_sold'], 'Marked sold', '', null, $result['marked_sold'] > 0 ? 'amber' : '') ?>
    <?= sdUiStat((string) $result['failed'], 'Failed', '', null, $result['failed'] > 0 ? 'red' : '') ?>
  </div>
  <?php if ($result['relisted'] > 0): ?>
  <p class="imp-note">
    <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
    <?= (int) $result['relisted'] ?> <?= $plural((int) $result['relisted'], 'car that had left the site is', 'cars that had left the site are') ?> back on it, so
    <?= $plural((int) $result['relisted'], 'it is', 'they are') ?> for sale on SalesDesk again.
  </p>
  <?php endif; ?>
  <?php if ($result['marked_sold'] > 0): ?>
  <p class="imp-note imp-note--amber">
    <i class="fa-solid fa-tag" aria-hidden="true"></i>
    <?= (int) $result['marked_sold'] ?> <?= $plural((int) $result['marked_sold'], 'car is', 'cars are') ?> no longer at this dealership on Super Group’s site,
    so <?= $plural((int) $result['marked_sold'], 'it was', 'they were') ?> marked <strong>sold</strong>. Nothing was deleted.
  </p>
  <?php endif; ?>
  <?php if (($result['skipped'] ?? 0) > 0): ?>
  <p class="imp-note">
    <i class="fa-solid fa-image" aria-hidden="true"></i>
    <?= (int) $result['skipped'] ?> <?= $plural((int) $result['skipped'], 'car has', 'cars have') ?> no photos on Super Group’s site yet, so
    <?= $plural((int) $result['skipped'], 'it isn’t', 'they aren’t') ?> listed<?= !empty($result['removed']) ? ' (' . (int) $result['removed'] . ' already listed without photos ' . $plural((int) $result['removed'], 'was', 'were') . ' removed)' : '' ?>.
    <?= $plural((int) $result['skipped'], 'It’s', 'They’re') ?> added once the photos are up.
  </p>
  <?php endif; ?>
  <?php if (!empty($result['errors'])): ?>
  <h3 class="imp-subhead">Cars with problems<?= count($result['errors']) > 50 ? ' (first 50 of ' . count($result['errors']) . ')' : '' ?></h3>
  <ul class="imp-errors">
    <?php foreach (array_slice($result['errors'], 0, 50) as $err): ?>
    <li><span class="imp-errors__n">#<?= (int) $err['row'] ?></span> <?= htmlspecialchars($err['message']) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <div class="ui-card__actions">
    <?= sdUiButton('View cars', $isExec ? '/app/exec/inventory' : '/app/dealer/inventory', 'secondary', 'fa-solid fa-car') ?>
  </div>
</section>
<?php endif; ?>

<p class="imp-note">
  <i class="fa-solid fa-rotate" aria-hidden="true"></i>
  <span>Super Group stock last read <?= htmlspecialchars($when($lastRun['finished_at'] ?? null)) ?>:
  <?= number_format($status['cars'], 0, '.', ' ') ?> cars (<?= number_format($status['new'], 0, '.', ' ') ?> new,
  <?= number_format($status['used'], 0, '.', ' ') ?> used, <?= number_format($status['demo'], 0, '.', ' ') ?> demo) across <?= count($branches) ?> dealerships.</span>
</p>

<section class="ui-card imp-gap">
  <h2 class="ui-card__title"><?= $current === null ? 'Pick your Super Group dealership' : 'Your Super Group dealership' ?></h2>
  <form method="POST" class="imp-form" data-imp-overlay="impOverlay">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
    <input type="hidden" name="action" value="import">
    <?php
    $opts = '<option value="">Choose your dealership…</option>';
    foreach ($branches as $b) {
        $parts = [];
        foreach (['new' => 'new', 'used' => 'used', 'demo' => 'demo'] as $k => $word) {
            if ($b[$k] > 0) {
                $parts[] = $b[$k] . ' ' . $word;
            }
        }
        $opts .= '<option value="' . $b['client_id'] . '"' . ($b['client_id'] === $picked ? ' selected' : '') . '>'
            . htmlspecialchars($b['name']) . ' (' . implode(', ', $parts) . ')</option>';
    }
    if ($current !== null && !isset($byId[$current])) {
        $opts .= '<option value="' . $current . '" selected>' . htmlspecialchars((string) $curName) . ' (no cars on the site right now)</option>';
    }
    ?>
    <?= sdUiField('Dealership', '<select class="ui-input" id="client_id" name="client_id" required>' . $opts . '</select>', 'client_id',
        $current !== null
            ? 'Picking another dealership stops listing this one: its cars are marked sold.'
            : 'As named on supergroupdealerships.co.za. Each Super Group dealership can go into one SalesDesk dealership.') ?>
    <?= $commFields('new', 'Commission on new cars', 'For brand-new cars.', $own['new']) ?>
    <?= $commFields('used', 'Commission on used and demo cars', 'Both are set once, when a car is first imported (here and in the nightly update). Changes you make to a car later stay.', $own['used']) ?>
    <label class="imp-check">
      <input type="checkbox" name="confirm_ownership" value="1" required>
      <span><?php if (($ws['mode'] ?? '') === 'refresh'): ?>
        I confirm this is <?= htmlspecialchars($sgCtx['company_name']) ?>’s own dealership and SalesDesk may list its stock from Super Group’s site.
      <?php elseif ($isExec): ?>
        I confirm this is <?= htmlspecialchars($sgCtx['company_name']) ?>’s own dealership and I may import its stock for the dealership.
      <?php else: ?>
        I confirm this is my own dealership and I have the right to list its stock on SalesDesk.
      <?php endif; ?></span>
    </label>
    <div class="ui-actions"><?= sdUiButton($current !== null ? 'Check for updates' : 'Import from Super Group', null, 'primary', 'fa-solid fa-car-side', ['type' => 'submit']) ?></div>
  </form>
</section>
<?php endif; ?>

<?php if ($history): ?>
<h2 class="ui-section-title">Recent Super Group imports</h2>
<div class="ui-list"><?= sdImportHistoryRows($history) ?></div>
<?php endif; ?>

<div class="imp-overlay" id="impOverlay" hidden>
  <div class="imp-overlay__box" role="status">
    <i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i>
    <p class="imp-overlay__title">Importing your cars…</p>
    <p class="imp-overlay__text">This can take up to a minute for a big dealership.</p>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
require __DIR__ . '/../../layout-app.php';
