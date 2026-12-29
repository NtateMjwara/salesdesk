<?php
/**
 * Admin partial — superadmin platform controls for one dealership  (0017)
 *
 * Expects: array $dealer (getManagedDealer row), int $dealerId, PDO $pdo
 *
 *   • Listing holds: pull a listing for a platform reason (the dealer is
 *     told why and can't resume it) / release a hold
 *   • Brand importers (0029): switch Motus import (and later brands) on or off
 */

if (!sdPhase3Ready()): ?>
<div class="alert alert-warn adm-gap"><span class="alert-icon">!</span>
  <div>Run <strong>0017 Principal-owned dealerships</strong> in <a href="/app/admin/migrations">Migrations</a> to use these controls.</div>
</div>
<?php return; endif;

$pcCars  = $pdo->prepare("
    SELECT id, make, model, year, price, status, hold_reason, hold_at
    FROM cars WHERE dealer_id = ? AND status <> 'sold'
    ORDER BY (hold_reason IS NULL), status, created_at DESC
    LIMIT 200
");
$pcCars->execute([$dealerId]);
$pcCars = $pcCars->fetchAll();
?>

<?php require_once __DIR__ . '/../../../includes/imports.php'; $pcImpOn = sdDealerBrandImporterKeys($dealerId); ?>
<div class="ui-card adm-card adm-card-wide" id="importers">
  <div class="card-body">
    <h2 class="ui-card__title">Brand importers</h2>
    <p class="adm-muted adm-gap">
      Importers that only work for one brand’s dealer platform. When one is on, it shows under Import for this
      dealership, and its verified sales execs can use it too. The principal is told about every import an exec runs.
    </p>
    <?php if (!sdImportersReady()): ?>
    <p class="adm-muted">Run <strong>0029 Brand importers</strong> in <a href="/app/admin/migrations">Database updates</a> to use these switches.
      Until then, Motus import stays open to every dealership, as before, and execs can’t use it.</p>
    <?php else: ?>
    <ul class="adm-list">
      <?php foreach (sdBrandImporters() as $pcImp): $pcOn = in_array($pcImp['key'], $pcImpOn, true); ?>
      <li class="adm-list-row">
        <div>
          <div class="adm-strong"><?= htmlspecialchars($pcImp['label']) ?> import
            <?= $pcOn ? sdUiPill('on', 'On', 'green') : sdUiPill('off', 'Off', 'grey') ?></div>
          <div class="adm-sub"><?= htmlspecialchars($pcImp['source']) ?></div>
        </div>
        <form method="POST" <?= $pcOn
            ? sdUiConfirmAttrs('Switch ' . $pcImp['label'] . ' import off?', 'It disappears from Import for ' . $dealer['company_name'] . ' and its sales execs. Cars already imported stay listed.', 'Switch off')
            : sdUiConfirmAttrs('Switch ' . $pcImp['label'] . ' import on?', 'Only do this for a dealership on the ' . $pcImp['label'] . ' platform. The principal is told, and its verified sales execs can use it too.', 'Switch on', false) ?>>
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="<?= $pcOn ? 'importer_off' : 'importer_on' ?>">
          <input type="hidden" name="importer" value="<?= htmlspecialchars($pcImp['key']) ?>">
          <button class="ui-btn <?= $pcOn ? 'ui-btn--ghost' : 'ui-btn--secondary' ?>" type="submit"><?= $pcOn ? 'Switch off' : 'Switch on' ?></button>
        </form>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</div>

<div class="ui-card adm-card adm-card-wide">
  <div class="card-body">
    <h2 class="ui-card__title">Listing holds <span class="adm-detail-sub"><?= count(array_filter($pcCars, fn($c) => $c['hold_reason'])) ?> on hold</span></h2>
    <p class="adm-muted adm-gap">
      Pull a listing for a platform reason (misleading price, wrong photos, compliance). It’s paused, the dealer is told
      why, and they can’t resume it — nor can an import — until you release the hold.
    </p>
    <?php if (!$pcCars): ?>
    <p class="adm-muted">No unsold listings.</p>
    <?php else: ?>
    <ul class="adm-list">
      <?php foreach ($pcCars as $car): ?>
      <li class="adm-list-row">
        <div>
          <div class="adm-strong"><?= htmlspecialchars("{$car['year']} {$car['make']} {$car['model']}") ?>
            <?= adminStatusBadge($car['status'] === 'active' ? 'active' : 'inactive') ?>
            <?php if ($car['hold_reason']): ?><span class="ui-pill ui-pill--red"><i class="fa-solid fa-lock"></i> On hold</span><?php endif; ?>
          </div>
          <div class="adm-sub">R <?= number_format((float) $car['price'], 0, '.', ' ') ?>
            <?= $car['hold_reason'] ? ' · “' . htmlspecialchars($car['hold_reason']) . '” since ' . date('j M', strtotime($car['hold_at'])) : '' ?></div>
        </div>
        <?php if ($car['hold_reason']): ?>
        <form method="POST">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="release_hold">
          <input type="hidden" name="car_id" value="<?= (int) $car['id'] ?>">
          <button class="ui-btn ui-btn--ghost" type="submit">Release hold</button>
        </form>
        <?php else: ?>
        <form method="POST" class="adm-inline adm-hold-form">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="hold_listing">
          <input type="hidden" name="car_id" value="<?= (int) $car['id'] ?>">
          <label class="sr-only" for="hold-<?= (int) $car['id'] ?>">Reason</label>
          <input class="ui-input" id="hold-<?= (int) $car['id'] ?>" name="reason" minlength="5" maxlength="255" required placeholder="Reason the dealer will see">
          <button class="ui-btn ui-btn--danger" type="submit">Hold</button>
        </form>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</div>
