<?php
/**
 * SalesDesk — Admin: UI kit (UX campaign phase 1). Route: /app/admin/ui-kit
 *
 * Superadmins only. Every shared component (includes/ui.php, assets/css/ui.css) shown live, in
 * each of its states, with the call that produces it, for reviewing the design system and for
 * checking new screens against it. Read-only: the demo forms post nowhere.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireSuperadmin();

$self = '/app/admin/ui-kit';
$view = in_array($_GET['view'] ?? '', ['all', 'mine', 'untouched', 'overdue'], true) ? $_GET['view'] : 'all';
$code = static fn(string $s): string => '<pre class="kit-code"><code>' . sdUiE($s) . '</code></pre>';
$demoRows = [
    ['title' => 'Ayanda Mokoena', 'sub' => '2022 Toyota Corolla 1.8 XS', 'meta' => ['Sipho’s SalesDesk', 'Enquired 2h ago'], 'pill' => sdUiPill('new'), 'value' => 'R 250 000', 'href' => '#', 'initials' => 'AM'],
    ['title' => 'Ben Botha', 'sub' => '2021 Ford Ranger 2.0 XLT', 'meta' => ['Thabo Exec', 'Follow-up today 14:00'], 'pill' => sdUiPill('test_drive'), 'value' => 'R 400 000', 'href' => '#', 'initials' => 'BB'],
    ['title' => 'Chloe Naidoo', 'sub' => '2020 VW Polo 1.0 TSI', 'meta' => ['SalesDesk (no broker)'], 'pill' => sdUiPill('closed'), 'value' => 'R 180 000', 'href' => '#', 'initials' => 'CN'],
];

$pageTitle  = 'UI kit | Admin';
$pageStyles = ['/assets/css/ui-kit.css'];
ob_start();

echo sdUiPageHeader('UI *kit*', 'Every shared component, live. New screens use these instead of their own markup.',
    sdUiButton('Read the brief', '#principles', 'secondary', 'fa-solid fa-book-open'));
?>

<nav class="kit-toc" aria-label="On this page">
  <?php foreach (['principles' => 'Principles', 'type' => 'Type', 'colour' => 'Colour', 'buttons' => 'Buttons', 'pills' => 'Status pills',
                  'segmented' => 'Segmented control', 'filters' => 'Filters', 'rows' => 'List rows', 'table' => 'Data table',
                  'stats' => 'Stat cards', 'empty' => 'Empty states', 'forms' => 'Form fields', 'confirm' => 'Confirm', 'actionbar' => 'Action bar'] as $id => $label): ?>
  <a href="#<?= $id ?>"><?= $label ?></a>
  <?php endforeach; ?>
</nav>

<section class="kit-section" id="principles">
  <h2 class="ui-section-title">Principles</h2>
  <ol class="kit-rules">
    <li><strong>One screen, one job.</strong> The answer to the screen's question comes first.</li>
    <li><strong>One primary action per screen</strong>, in thumb reach on phones (the action bar). Destructive actions are never the loudest.</li>
    <li><strong>Show the work, not the chrome.</strong> On a phone, content starts in the first screenful.</li>
    <li><strong>Lists and details are separate on phones</strong>: a row opens a full-screen detail with Back.</li>
    <li><strong>Every empty screen says what to do next</strong>, with one button that does it.</li>
    <li><strong>Readable by default</strong>: body text 15px, nothing under 12px, tap targets at least 44px.</li>
    <li><strong>Built once, used everywhere</strong>: if two pages need it, it's a component here.</li>
  </ol>
</section>

<section class="kit-section" id="type">
  <h2 class="ui-section-title">Type: six sizes</h2>
  <div class="kit-card kit-type">
    <p class="kit-type__title">Lead <em>pipeline</em> <span>Page title · serif · 24px phone / 28px desktop · <code>sdUiPageHeader('Lead *pipeline*')</code></span></p>
    <p class="kit-type__num">R 1 250 000 <span>Big number · 28px</span></p>
    <p class="kit-type__section">Follow-ups due today <span>Section title · 18px</span></p>
    <p class="kit-type__emph">Ayanda Mokoena <span>Emphasis · 16px (row titles)</span></p>
    <p class="kit-type__body">The dealership contacts the buyer directly. <span>Body · 15px</span></p>
    <p class="kit-type__cap">Enquired 2h ago · Sipho’s SalesDesk <span>Caption · 12px (the smallest anything gets)</span></p>
  </div>
</section>

<section class="kit-section" id="colour">
  <h2 class="ui-section-title">Colour</h2>
  <div class="kit-swatches">
    <?php foreach (['blue' => 'Primary · actions, links, new', 'green' => 'Success · closed, paid, active', 'amber' => 'Attention · pending, contacted, paused',
                    'red' => 'Danger · overdue, failed, destructive', 'teal' => 'Test drive', 'purple' => 'Negotiating', 'grey' => 'Neutral · lost, draft'] as $t => $use): ?>
    <div class="kit-swatch kit-swatch--<?= $t ?>"><span></span><strong><?= ucfirst($t) ?></strong><small><?= $use ?></small></div>
    <?php endforeach; ?>
  </div>
</section>

<section class="kit-section" id="buttons">
  <h2 class="ui-section-title">Buttons</h2>
  <div class="kit-card kit-row">
    <?= sdUiButton('List a car', '#', 'primary', 'fa-solid fa-plus') ?>
    <?= sdUiButton('Export CSV', '#', 'secondary', 'fa-solid fa-download') ?>
    <?= sdUiButton('View all', '#', 'ghost') ?>
    <?= sdUiButton('Mark as lost', null, 'danger') ?>
    <?= sdUiButton('Saving…', null, 'primary', '', ['disabled' => true]) ?>
  </div>
  <?= $code("sdUiButton('List a car', '/app/dealer/car-upload', 'primary', 'fa-solid fa-plus')  // primary | secondary | ghost | danger") ?>
  <p class="kit-note">One filled (primary) button per screen. Every button is at least 44px tall.</p>
</section>

<section class="kit-section" id="pills">
  <h2 class="ui-section-title">Status pills: one style for every status</h2>
  <div class="kit-card kit-row kit-row--wrap">
    <?php foreach (SD_UI_STATES as $state => [$label, $tone]): ?><?= sdUiPill($state) ?><?php endforeach; ?>
  </div>
  <?= $code("sdUiPill('test_drive')            // label and colour come from SD_UI_STATES\nsdUiPill('custom', 'Network only', 'purple')") ?>
</section>

<section class="kit-section" id="segmented">
  <h2 class="ui-section-title">Segmented control: the one tab style</h2>
  <?= sdUiSegmented([
      'all'       => ['label' => 'All', 'href' => $self . '?view=all#segmented', 'count' => 15],
      'mine'      => ['label' => 'Mine', 'href' => $self . '?view=mine#segmented', 'count' => 4],
      'untouched' => ['label' => 'Untouched', 'href' => $self . '?view=untouched#segmented', 'count' => 5, 'alert' => true],
      'overdue'   => ['label' => 'Overdue follow-ups', 'href' => $self . '?view=overdue#segmented', 'count' => 1, 'alert' => true],
  ], $view, 'Lead views') ?>
  <?= $code("sdUiSegmented(['all' => ['label' => 'All', 'href' => '?view=all', 'count' => 15], …], \$view, 'Lead views')") ?>
  <p class="kit-note">For switching views of the same list. Scrolls sideways on phones; red counts flag views that need attention.</p>
</section>

<section class="kit-section" id="filters">
  <h2 class="ui-section-title">Filters: one pattern for every list</h2>
  <?= sdUiFilterBar([
      'action' => $self,
      'params' => $_GET,
      'search' => ['name' => 'q', 'placeholder' => 'Search name, phone or car'],
      'fields' => [
          ['name' => 'stage', 'label' => 'Stage', 'options' => ['' => 'Any stage', 'new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test drive', 'negotiation' => 'Negotiating']],
          ['name' => 'intent', 'label' => 'Buying', 'options' => ['' => 'Any time', 'within_30d' => 'Within 30 days', 'one_to_3mo' => 'In 1–3 months', 'browsing' => 'Browsing']],
          ['name' => 'sort', 'label' => 'Sort', 'options' => ['' => 'Newest first', 'oldest' => 'Oldest first', 'value' => 'Highest value']],
      ],
      'keep'   => ['view'],
      'count'  => 12,
      'noun'   => ['lead', 'leads'],
  ]) ?>
  <?= $code("sdUiFilterBar(['action' => '/app/dealer/leads', 'params' => \$_GET,\n  'search' => ['name' => 'q', 'placeholder' => 'Search name, phone or car'],\n  'fields' => [['name' => 'stage', 'label' => 'Stage', 'options' => […]], …],\n  'keep' => ['view'], 'count' => \$total, 'noun' => ['lead', 'leads']])") ?>
  <p class="kit-note">Try it: search runs as you type; “Filters” is a panel on desktop and a bottom sheet on phones; every applied filter becomes a chip you can remove.</p>
</section>

<section class="kit-section" id="rows">
  <h2 class="ui-section-title">List rows</h2>
  <div class="ui-list"><?php foreach ($demoRows as $r): ?><?= sdUiRow($r) ?><?php endforeach; ?></div>
  <?= $code("sdUiRow(['title' => \$name, 'sub' => \$car, 'meta' => [\$desk, \$age], 'pill' => sdUiPill(\$status), 'value' => \$price, 'href' => \$url, 'initials' => 'AM'])") ?>
  <p class="kit-note">The one row for leads, cars, users and invoices. On phones a row opens a full-screen detail.</p>
</section>

<section class="kit-section" id="table">
  <h2 class="ui-section-title">Data table</h2>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>Dealership</th><th>Plan</th><th>Status</th><th class="is-num">Leads</th><th class="is-num">Owed</th></tr></thead>
      <tbody>
        <tr><td class="is-primary" data-label="">Cars &amp; More Boksburg</td><td data-label="Plan">Business Pro</td><td data-label="Status"><?= sdUiPill('active') ?></td><td class="is-num" data-label="Leads">15</td><td class="is-num" data-label="Owed">R 5 000</td></tr>
        <tr><td class="is-primary" data-label="">Other Motors</td><td data-label="Plan">Free</td><td data-label="Status"><?= sdUiPill('pending') ?></td><td class="is-num" data-label="Leads">2</td><td class="is-num" data-label="Owed">R 0</td></tr>
      </tbody>
    </table>
  </div>
  <?= $code('<table class="ui-table"> … <td data-label="Plan">…</td>   // below 768px each row stacks into a card') ?>
</section>

<section class="kit-section" id="stats">
  <h2 class="ui-section-title">Stat cards</h2>
  <div class="ui-stats">
    <?= sdUiStat('5', 'Untouched leads', 'oldest 58 days', '#', 'amber') ?>
    <?= sdUiStat('15', 'Leads this month', '9 last month', '#', 'blue') ?>
    <?= sdUiStat('6.7%', 'Conversion', '1 of 15 closed', null, 'green') ?>
    <?= sdUiStat('R 5 000', 'Commission owed', 'due 5 Dec') ?>
  </div>
  <?= $code("sdUiStat('5', 'Untouched leads', 'oldest 58 days', '/app/dealer/leads?view=untouched', 'amber')  // tappable when it has a link") ?>
</section>

<section class="kit-section" id="empty">
  <h2 class="ui-section-title">Empty states: a next step, never a dead end</h2>
  <div class="kit-grid">
    <?= sdUiEmpty('No cars listed yet', 'Brokers can’t send you buyers until you list a car.', [['List a car', '#'], ['Import from your website', '#']], 'fa-solid fa-car') ?>
    <?= sdUiEmpty('Nothing matches these filters', 'Try fewer filters, or search by phone number.', [['Clear filters', '#', 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results') ?>
    <?= sdUiEmpty('All caught up', 'No follow-ups due and every lead has been contacted. Next: Ben Botha, tomorrow 09:00.', [], 'fa-solid fa-check', 'done') ?>
  </div>
  <?= $code("sdUiEmpty('No cars listed yet', 'Brokers can’t send you buyers until you list a car.', [['List a car', '/app/dealer/car-upload']], 'fa-solid fa-car')  // kinds: first-use | no-results | done") ?>
</section>

<section class="kit-section" id="forms">
  <h2 class="ui-section-title">Form fields</h2>
  <form class="kit-card kit-form" action="#forms" aria-label="Form field examples">
    <?= sdUiField('Buyer’s name', '<input class="ui-input" id="kitName" value="Ayanda Mokoena">', 'kitName', 'As the buyer gave it.') ?>
    <?= sdUiField('Phone', '<input class="ui-input" id="kitPhone" value="082 111" inputmode="tel">', 'kitPhone', '', 'That number is too short.') ?>
    <?= sdUiField('Stage', '<select class="ui-input" id="kitStage"><option>New</option><option>Contacted</option></select>', 'kitStage') ?>
    <?= sdUiField('Note', '<textarea class="ui-input" id="kitNote" placeholder="What was said, what’s next"></textarea>', 'kitNote', 'Only what the sale needs: no ID numbers or banking details.') ?>
  </form>
  <?= $code("sdUiField('Phone', '<input class=\"ui-input\" id=\"phone\" name=\"phone\">', 'phone', 'Help text', \$error)") ?>
</section>

<section class="kit-section" id="copy-pager">
  <h2 class="ui-section-title">Copy button and pager (phase 3)</h2>
  <p class="kit-note">The copy button only appears where the browser can copy. The pager shows the first, last and nearby pages.</p>
  <div class="ui-card__actions"><?= sdUiCopyButton('https://salesdesk.co.za/sipho-d/') ?></div>
  <?= sdUiPager(5, 12, static fn(int $p): string => '#copy-pager') ?>
  <?= $code("sdUiCopyButton(\$url)  ·  sdUiPager(\$page, \$pages, fn(int \$p) => '/app/broker/inventory?page=' . \$p)") ?>
</section>

<section class="kit-section" id="cards">
  <h2 class="ui-section-title">Cards, read-only values and photo picker (phase 2)</h2>
  <?= sdUiCard('Company *profile*',
      sdUiPhotoField('kitLogo', 'Add logo', null, '<i class="fa-solid fa-building" aria-hidden="true"></i>', 'JPG, PNG or WebP, up to 2 MB.', true)
      . '<div class="kit-gap"></div>'
      . sdUiReadonly('Your page on SalesDesk', 'salesdesk.co.za/dealers/cars-and-more', 'Contact SalesDesk to change this address.'),
      'A titled group of related fields or facts.') ?>
  <?= $code("sdUiCard('Company *profile*', \$bodyHtml, 'One-line explanation')") ?>
  <?= $code("sdUiReadonly('Email address', \$email, 'Contact SalesDesk to change it.')") ?>
  <?= $code("sdUiPhotoField('logo', 'Add logo', \$currentUrl, \$fallbackHtml, 'JPG, PNG or WebP, up to 2 MB.', true)") ?>
</section>

<section class="kit-section" id="settings">
  <h2 class="ui-section-title">Settings screen (phase 2)</h2>
  <p class="kit-note">iPhone-style: on phones the list of sections is the first screen and a section opens on its own; on desktop the list sits on the left. The open section comes from <code>?section=</code>.</p>
  <?= sdUiSettings([
      'company' => ['label' => 'Company', 'icon' => 'fa-solid fa-building', 'sub' => 'Cars & More Boksburg', 'href' => '#settings'],
      'address' => ['label' => 'Address', 'icon' => 'fa-solid fa-location-dot', 'sub' => 'Boksburg, Gauteng', 'href' => '#settings'],
  ], 'company', false, sdUiCard('Company *profile*', '<p class="kit-note">The open section’s cards go here.</p>'), '#settings') ?>
  <?= $code("sdUiSettings(\$items, \$active, \$explicit, \$sectionHtml, '/app/dealer/settings')") ?>
</section>

<section class="kit-section" id="confirm">
  <h2 class="ui-section-title">Confirm sheet</h2>
  <form class="kit-card kit-row" action="#confirm" method="get" <?= sdUiConfirmAttrs('Mark this lead as lost?', 'It leaves the pipeline and its open follow-ups are cancelled. You can reopen it later.', 'Mark lost') ?>>
    <input type="hidden" name="demo" value="confirmed">
    <?= sdUiButton('Mark as lost', null, 'danger', 'fa-solid fa-xmark', ['type' => 'submit']) ?>
    <?php if (($_GET['demo'] ?? '') === 'confirmed'): ?><?= sdUiPill('done', 'Confirmed (demo: nothing changed)', 'green') ?><?php endif; ?>
  </form>
  <?= $code("<form method=\"post\" <?= sdUiConfirmAttrs('Mark this lead as lost?', 'What will happen…', 'Mark lost') ?>>") ?>
  <p class="kit-note">A bottom sheet on phones, a dialog on desktop. Without JavaScript the form simply submits.</p>
</section>

<section class="kit-section" id="actionbar">
  <h2 class="ui-section-title">Action bar</h2>
  <p class="kit-note">Holds the screen’s primary action. On phones it’s fixed just above the tab bar (look at the bottom of this screen on a phone); on desktop it’s a right-aligned row.</p>
  <?= $code("sdUiActionBar(sdUiButton('Log a call', null, 'secondary') . sdUiButton('Move stage', null, 'primary'))") ?>
</section>

<?= sdUiActionBar(sdUiButton('Log a call', '#actionbar', 'secondary', 'fa-solid fa-phone') . sdUiButton('Move stage', '#actionbar', 'primary', 'fa-solid fa-arrow-right')) ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
