<?php
/**
 * CRM 0027: "My day" block for the dealer and exec dashboards (spec 3.2).
 * Needs: $myDay (sdCrmMyDay()), $myDayLeadsPath ('/app/dealer/leads' or '/app/exec/leads'),
 *        $myDayShowAssignee (true on the dealer dashboard, which covers the whole dealership).
 */
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$myDaySections = [
    'overdue'   => ['Overdue follow-ups',    'fa-solid fa-circle-exclamation', 'overdue'],
    'today'     => ['Follow-ups due today',  'fa-regular fa-calendar-check',   null],
    'untouched' => ['Untouched leads',       'fa-solid fa-bolt',               'untouched'],
    'stale'     => ['Gone quiet',            'fa-solid fa-hourglass-half',     'stale'],
];
$myDayTotal = array_sum(array_map(static fn(array $s): int => $s['count'], $myDay));
?>
<section class="crm-myday" aria-labelledby="crmMyDayTitle">
  <div class="d-section-head">
    <h2 class="d-section-head__title" id="crmMyDayTitle">My day</h2>
    <span class="d-section-head__count"><?= (int) $myDayTotal ?></span>
    <span class="d-section-head__spacer"></span>
    <a href="<?= $e($myDayLeadsPath) ?>" class="d-section-head__action">All leads →</a>
  </div>

  <?php if ($myDayTotal === 0): ?>
  <div class="crm-myday__clear">
    <i class="fa-solid fa-mug-hot" aria-hidden="true"></i>
    Nothing needs you right now: no follow-ups due, and every lead has been contacted recently.
  </div>
  <?php else: ?>
  <div class="crm-myday__grid">
    <?php foreach ($myDaySections as $key => [$label, $icon, $view]):
      $sec = $myDay[$key];
      if ($sec['count'] === 0) continue; ?>
    <div class="crm-myday__group crm-myday__group--<?= $key ?>">
      <h3 class="crm-myday__label">
        <i class="<?= $icon ?>" aria-hidden="true"></i> <?= $e($label) ?>
        <span class="crm-myday__n"><?= (int) $sec['count'] ?></span>
      </h3>
      <ul class="crm-myday__list">
        <?php foreach ($sec['items'] as $it): ?>
        <li>
          <a class="crm-myday__item" href="<?= $e($myDayLeadsPath . '?id=' . (int) $it['lead_id']) ?>">
            <span class="crm-myday__who"><?= $e($it['buyer']) ?> <span class="crm-myday__car">· <?= $e($it['car']) ?></span></span>
            <span class="crm-myday__detail"><?= $e($it['detail']) ?><?php if (!empty($myDayShowAssignee)): ?>
              · <span class="<?= $it['assignee'] === null ? 'crm-myday__unassigned' : '' ?>"><?= $e($it['assignee'] ?? 'Unassigned') ?></span><?php endif; ?></span>
          </a>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($sec['count'] > count($sec['items'])): ?>
      <a class="crm-myday__more" href="<?= $e($myDayLeadsPath . ($view ? '?view=' . $view : '')) ?>">
        + <?= (int) ($sec['count'] - count($sec['items'])) ?> more</a>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
