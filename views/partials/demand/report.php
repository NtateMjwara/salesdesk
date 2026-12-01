<?php
/**
 * Buyer demand report (includes/buyer_demand.php), shared by the dealer, broker and admin pages.
 *
 * Expects:
 *   $dm          sdBuyerDemand() result
 *   $dmFull      bool: the full report (paid plan, or admin); false = the top SD_DEMAND_TEASER groups
 *   $dmStock     ?callable(array $group): ?array{meta: list<string>, href: ?string} — how much stock fits, per group
 *   $dmUpgrade   ?array{href: string, text: string} — where Free accounts go to see the rest
 *   $dmAction    this page's path (for the province filter)
 *   $dmProvince  ?string the province filter
 *   $dmNotReady  text shown before database update 0036 has run
 *   $dmAdmin     bool: admin view (every group, however small)
 */
$dmBuyers = static fn(int $n): string => number_format($n, 0, '.', ' ') . ' buyer' . ($n === 1 ? '' : 's');
$dmBars   = static function (string $title, array $items) use ($dmBuyers): string {
    if (!$items) {
        return '';
    }
    $max  = max(array_column($items, 'count')) ?: 1;
    $html = '<ul class="dm-bars">';
    foreach ($items as $it) {
        $html .= '<li class="dm-bars__item"><span class="dm-bars__label">' . htmlspecialchars($it['label']) . '</span>'
               . '<span class="dm-bars__n">' . (int) $it['count'] . '</span>'
               . '<progress class="dm-bars__bar" max="' . (int) $max . '" value="' . (int) $it['count'] . '" aria-label="'
               . htmlspecialchars($it['label'] . ': ' . $dmBuyers((int) $it['count'])) . '"></progress></li>';
    }
    return sdUiCard($title, $html . '</ul>', '', 'dm-card');
};
?>
<?= sdUiPageHeader('Buyer *demand*', 'What buyers have asked SalesDesk to email them about, right now. Counts only: never who asked.') ?>

<?php if (!$dm['ready']): ?>
<?= sdUiEmpty('Buyer demand isn’t on yet', $dmNotReady, [], 'fa-solid fa-chart-line') ?>
<?php else: ?>

<?php if ($dmFull): ?>
<?= sdUiFilterBar([
    'action' => $dmAction, 'params' => ['province' => (string) $dmProvince],
    'search' => null,
    'fields' => [['name' => 'province', 'label' => 'Province', 'options' => ['' => 'All of South Africa'] + array_combine(SD_REQ_PROVINCES, SD_REQ_PROVINCES)]],
    'count'  => $dm['total'], 'noun' => ['buyer looking', 'buyers looking'],
]) ?>
<?php endif; ?>

<?php if ($dm['total'] === 0): ?>
<?= sdUiEmpty($dmProvince ? 'No buyers looking in ' . $dmProvince . ' yet' : 'No buyers looking yet',
    'Buyers ask to be emailed when the car they want is listed (on Cars for sale and every desk). Their requests show up here, grouped and anonymous.',
    [], 'fa-solid fa-chart-line') ?>
<?php else: ?>

<?php $dmTop = $dm['groups'][0] ?? null; ?>
<div class="ui-stats">
  <?= sdUiStat(number_format($dm['total'], 0, '.', ' '), 'Buyers looking now', $dmProvince ? 'In ' . $dmProvince . ' or anywhere' : 'All of South Africa', null, 'blue') ?>
  <?php if ($dmTop): ?>
  <?= sdUiStat(sdDemandWhatLabel($dmTop), 'Most wanted', ucfirst(sdDemandBandLabel((int) $dmTop['hi'])) . ' · ' . $dmBuyers((int) $dmTop['count']), null, 'amber') ?>
  <?php endif; ?>
</div>

<section aria-labelledby="dmWant">
  <h2 class="ui-section-title" id="dmWant">What buyers want</h2>
  <?php $dmShow = $dmFull ? $dm['groups'] : array_slice($dm['groups'], 0, SD_DEMAND_TEASER); ?>
  <?php if (!$dmShow): ?>
  <?= sdUiEmpty('Not enough buyers in any one group yet',
      'A group shows once ' . SD_DEMAND_MIN_GROUP . ' or more buyers want the same kind of car in the same budget, so no one buyer can be recognised.',
      [], 'fa-solid fa-user-lock', 'no-results') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($dmShow as $g):
      $st = $dmStock ? $dmStock($g) : null; ?>
    <?= sdUiRow([
        'icon'  => $g['body_type'] !== '' ? 'fa-solid fa-car-side' : 'fa-solid fa-car',
        'title' => sdDemandGroupLabel($g),
        'sub'   => $dmBuyers((int) $g['count']),
        'meta'  => $st['meta'] ?? [],
        'href'  => $st['href'] ?? null,
    ]) ?>
    <?php endforeach; ?>
  </div>
  <?php if ($dmFull && $dm['other'] > 0): ?>
  <p class="dm-note"><?= (int) $dm['other'] ?> more buyer<?= (int) $dm['other'] === 1 ? '' : 's' ?> in smaller groups<?= $dmAdmin ? '' : ' (fewer than ' . SD_DEMAND_MIN_GROUP . ' buyers each, so they aren’t shown)' ?>.</p>
  <?php endif; ?>
  <?php endif; ?>
</section>

<?php if (!$dmFull && $dmUpgrade): ?>
<?= sdUiCard('See the *full picture*',
    '<p class="dm-lock__text">' . htmlspecialchars($dmUpgrade['text']) . '</p>'
    . sdUiButton('See plans', $dmUpgrade['href'], 'primary', 'fa-solid fa-gem'),
    '', 'dm-lock') ?>
<?php elseif ($dmFull): ?>
<div class="dm-grid">
  <?= $dmBars('By province', $dm['by_province']) ?>
  <?= $dmBars('By body type', $dm['by_body']) ?>
  <?= $dmBars('By make', $dm['by_make']) ?>
  <?= $dmBars('By budget', $dm['by_band']) ?>
</div>
<p class="dm-note">Live car requests only: buyers who confirmed by email and haven’t stopped. A buyer’s budget is the most they said they’d spend.
<?= $dmAdmin ? 'Admins see every group; dealers and brokers only see groups of ' . SD_DEMAND_MIN_GROUP . ' or more.' : 'Groups of fewer than ' . SD_DEMAND_MIN_GROUP . ' buyers are never shown.' ?></p>
<?php endif; ?>

<?php endif; ?>
<?php endif; ?>
