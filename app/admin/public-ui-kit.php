<?php
/**
 * SalesDesk — Admin: Public UI kit (public phase 5, Dec 2026). Route: /app/admin/public-ui-kit
 *
 * Superadmins only. The public site's design system on one page, rendered in the real public layout
 * (header, footer, global.css → public-shell.css → public.css), so drift shows up at a glance: tokens
 * (type scale, colours, state colours, radii), buttons, chips and segments, badges, alerts, the form kit,
 * filter fields, the vehicle card, empty state, FAQ, and the how-it-works dark theme.
 * The portal's own kit is /app/admin/ui-kit. Read-only: nothing on this page posts anywhere. Not indexed.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/assets.php';

applyCachePolicy('auth');
requireSuperadmin();

require_once '../../views/partials/filter-fields.php';
require_once '../../views/partials/vehicle-card.php';

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$typeScale = [
    '--fs-4xl' => 'Hero headline (fluid 32–58px)',
    '--fs-3xl' => 'Page title (fluid 26–38px)',
    '--fs-2xl' => 'Section title (fluid 22–28px)',
    '--fs-xl'  => 'Card title, big numbers (20px)',
    '--fs-lg'  => 'Lead text, prices (17px)',
    '--fs-md'  => 'Body, buttons (15px)',
    '--fs-sm'  => 'Secondary text, chips (13px)',
    '--fs-xs'  => 'Labels, meta (12px)',
    '--fs-2xs' => 'Fine print, eyebrows (11px)',
];
$colourGroups = [
    'Brand'  => ['--p', '--p-dark', '--p-light', '--p-b', '--accent', '--accent-dark', '--accent-text', '--accent-bg'],
    'Ink and text' => ['--ink', '--ink-2', '--ink-3', '--text', '--text2', '--muted', '--faint'],
    'Surfaces and borders' => ['--white', '--bg', '--bg2', '--border', '--border2', '--border3'],
    'Status' => ['--green', '--gr-bg', '--gr-b', '--amber', '--amb-bg', '--amb-b', '--red', '--red-bg', '--red-b'],
    'State (Dec 2026)' => ['--green-bright', '--red-text', '--amb-text', '--saved', '--saved-bg', '--ev', '--ev-bg', '--vip', '--vip-bg', '--whatsapp'],
];
$radii = ['--r-xs' => '6px', '--r-sm' => '8px', '--r-md' => '12px', '--r-lg' => '16px', '--r-xl' => '20px', '--r-2xl' => '28px', '--r-full' => 'pill'];

$demoCar = [
    'year' => 2022, 'make' => 'Toyota', 'model' => 'Corolla Cross', 'variant' => '1.8 XS',
    'condition_type' => 'used', 'fuel_type' => 'Petrol', 'transmission' => 'Automatic', 'mileage' => 38500,
    'price' => 389900, 'dealer_city' => 'Pretoria', 'dealer_province' => 'Gauteng', 'dealer_name' => 'Demo Motors',
    'dealer_verified' => 'verified', 'image_urls' => '[]', 'slug' => 'demo',
];
$demoEv = ['year' => 2024, 'make' => 'BYD', 'model' => 'Atto 3', 'variant' => 'Extended Range', 'condition_type' => 'new',
    'fuel_type' => 'Electric', 'transmission' => 'Automatic', 'mileage' => 0] + $demoCar;

$pageTitle         = 'Public UI kit | Admin';
$ogDescription     = 'The SalesDesk public design system.';
$canonicalUrl      = (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . '/app/admin/public-ui-kit';
$metaRobotsNoindex = true;
$extraCss = '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/hiw.css')) . '">'
          . '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/public-ui-kit.css')) . '">';

ob_start();
?>
<div class="sd-container puk">

  <header class="puk-head">
    <p class="pub-eyebrow">Admin · Design system</p>
    <h1 class="puk-title">Public UI kit</h1>
    <p class="puk-lead">Every shared public component, live, in the real public layout. Pages compose these
      instead of writing their own. Rules: <code>docs/ux/public-design-system.md</code>. The portal's kit is
      <a href="/app/admin/ui-kit">Admin → UI kit</a>.</p>
    <nav class="pub-chip-row puk-toc" aria-label="On this page">
      <?php foreach (['type' => 'Type', 'colour' => 'Colour', 'radii' => 'Radii', 'buttons' => 'Buttons', 'chips' => 'Chips',
                      'badges' => 'Badges', 'alerts' => 'Alerts', 'forms' => 'Forms', 'filters' => 'Filter fields',
                      'cards' => 'Vehicle card', 'empty' => 'Empty state', 'faq' => 'FAQ', 'theme' => 'Dark theme'] as $id => $label): ?>
      <a class="pub-chip" href="#<?= $id ?>"><?= $label ?></a>
      <?php endforeach; ?>
    </nav>
  </header>

  <section class="puk-section" id="type">
    <h2 class="pub-section__title pub-section__title--sm">Type scale</h2>
    <p class="puk-note">Nine steps from <code>global.css</code>. Every public font size is one of them; only icon glyphs and
      16px form fields (which stop iPhones zooming) are written in px.</p>
    <div class="puk-type">
      <?php foreach ($typeScale as $token => $use): ?>
      <div class="puk-type__row">
        <code><?= $token ?></code>
        <span class="puk-type__sample puk-fs<?= substr($token, 4) ?>">Find the car, then talk to a real person</span>
        <small><?= $use ?></small>
      </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="puk-section" id="colour">
    <h2 class="pub-section__title pub-section__title--sm">Colour</h2>
    <p class="puk-note">Tokens only: a hex written in a page stylesheet is drift. Brand colours for Facebook and X on the share
      sheet and the finance result gradients are the only exceptions.</p>
    <?php foreach ($colourGroups as $group => $tokens): ?>
    <h3 class="puk-sub"><?= $group ?></h3>
    <div class="puk-swatches">
      <?php foreach ($tokens as $t): ?>
      <div class="puk-swatch"><span class="puk-swatch__chip puk-c<?= $e($t) ?>"></span><code><?= $t ?></code></div>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  </section>

  <section class="puk-section" id="radii">
    <h2 class="pub-section__title pub-section__title--sm">Radii</h2>
    <div class="puk-swatches">
      <?php foreach ($radii as $t => $v): ?>
      <div class="puk-swatch"><span class="puk-radius puk-r<?= substr($t, 3) ?>"></span><code><?= $t ?></code><small><?= $v ?></small></div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="puk-section" id="buttons">
    <h2 class="pub-section__title pub-section__title--sm">Buttons</h2>
    <p class="puk-note"><code>.pub-btn</code> + one variant. One accent (orange) button per view; orange buttons use ink text.</p>
    <div class="puk-row">
      <a class="pub-btn pub-btn-accent" href="#buttons"><i class="fa-solid fa-magnifying-glass"></i> Accent</a>
      <a class="pub-btn pub-btn-primary" href="#buttons">Primary</a>
      <a class="pub-btn pub-btn-dark" href="#buttons">Dark</a>
      <a class="pub-btn pub-btn-ghost" href="#buttons">Ghost</a>
      <a class="pub-btn pub-btn-soft" href="#buttons">Soft</a>
      <a class="pub-btn pub-btn-whatsapp" href="#buttons"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
      <button class="pub-btn pub-btn-ghost" type="button" disabled>Disabled</button>
    </div>
    <div class="puk-row">
      <a class="pub-btn pub-btn-accent pub-btn-sm" href="#buttons">Small</a>
      <a class="pub-btn pub-btn-accent" href="#buttons">Default</a>
      <a class="pub-btn pub-btn-accent pub-btn-lg" href="#buttons">Large</a>
      <a class="pub-btn pub-btn-ghost pub-btn-icon" href="#buttons" aria-label="Save"><i class="fa-regular fa-heart"></i></a>
    </div>
    <div class="puk-row puk-ink">
      <a class="pub-btn pub-btn-accent" href="#buttons">Accent on ink</a>
      <a class="pub-btn pub-btn-on-ink" href="#buttons">On ink</a>
    </div>
  </section>

  <section class="puk-section" id="chips">
    <h2 class="pub-section__title pub-section__title--sm">Chips and segmented control</h2>
    <div class="pub-chip-row">
      <a class="pub-chip" href="#chips"><i class="fa-solid fa-car"></i> SUVs</a>
      <a class="pub-chip is-active" href="#chips"><i class="fa-solid fa-truck-pickup"></i> Bakkies</a>
      <a class="pub-chip" href="#chips">Under R200k</a>
    </div>
    <div class="puk-row">
      <div class="pub-segment" role="radiogroup" aria-label="Condition (demo)">
        <?php foreach (['Any', 'Used', 'New', 'Demo'] as $i => $c): ?>
        <label class="pub-segment__opt"><input type="radio" name="puk_cond"<?= $i === 1 ? ' checked' : '' ?>><span><?= $c ?></span></label>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="puk-row puk-ink">
      <a class="pub-chip pub-chip--on-ink" href="#chips">Chip on ink</a>
    </div>
  </section>

  <section class="puk-section" id="badges">
    <h2 class="pub-section__title pub-section__title--sm">Badges</h2>
    <div class="puk-row">
      <span class="pub-badge">Default</span>
      <span class="pub-badge pub-badge-verified"><i class="fa-solid fa-circle-check"></i> Verified</span>
      <span class="pub-badge pub-badge-avail">Available</span>
      <span class="pub-badge pub-badge-desk">Desk</span>
      <span class="pub-badge pub-badge-accent">Accent</span>
      <span class="pub-badge pub-badge-pending">Pending</span>
      <span class="pub-badge pub-badge-sold">Sold</span>
    </div>
  </section>

  <section class="puk-section" id="alerts">
    <h2 class="pub-section__title pub-section__title--sm">Alerts</h2>
    <div class="puk-stack">
      <div class="pub-alert pub-alert--info"><i class="fa-solid fa-circle-info"></i><span>Info: the dealership answers within a day.</span></div>
      <div class="pub-alert pub-alert--success"><i class="fa-solid fa-circle-check"></i><span>Success: your enquiry was sent.</span></div>
      <div class="pub-alert pub-alert--warn"><i class="fa-solid fa-triangle-exclamation"></i><span>Warning: this car may already be sold.</span></div>
      <div class="pub-alert pub-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span>Error: enter a phone number.</span></div>
    </div>
  </section>

  <section class="puk-section" id="forms">
    <h2 class="pub-section__title pub-section__title--sm">Form kit</h2>
    <div class="puk-form">
      <div class="pub-field">
        <label class="pub-form-label" for="puk-name">Your name <small>(required)</small></label>
        <input class="pub-form-input" id="puk-name" type="text" placeholder="e.g. Thandi">
      </div>
      <div class="pub-field">
        <label class="pub-form-label" for="puk-msg">Message</label>
        <textarea class="pub-form-input" id="puk-msg" rows="3" placeholder="Is the car still available?"></textarea>
      </div>
    </div>
  </section>

  <section class="puk-section" id="filters">
    <h2 class="pub-section__title pub-section__title--sm">Filter fields</h2>
    <p class="puk-note"><code>views/partials/filter-fields.php</code>: the same controls in the hero, Cars for sale and every desk.</p>
    <div class="puk-filters">
      <?= sdFfKeyword('', ['static' => true, 'id' => 'puk-q']) ?>
      <?= sdFfCondition('', ['static' => true]) ?>
      <?= sdFfPrice(null, null, ['open' => true]) ?>
    </div>
  </section>

  <section class="puk-section" id="cards">
    <h2 class="pub-section__title pub-section__title--sm">Vehicle card</h2>
    <p class="puk-note"><code>sdVehicleCard()</code> in <code>views/partials/vehicle-card.php</code>, everywhere a car is listed.</p>
    <div class="vc-grid vc-grid--4">
      <?= sdVehicleCard($demoCar) ?>
      <?= sdVehicleCard($demoEv) ?>
      <?= sdVehicleCard($demoCar, ['variant' => 'compact']) ?>
    </div>
  </section>

  <section class="puk-section" id="empty">
    <h2 class="pub-section__title pub-section__title--sm">Empty state</h2>
    <div class="pub-empty">
      <div class="pub-empty__icon"><i class="fa-solid fa-magnifying-glass"></i></div>
      <div class="pub-empty__title">No cars match yet</div>
      <p class="pub-empty__sub">Every empty screen says what to do next, with one button that does it.</p>
      <div class="pub-empty__actions"><a class="pub-btn pub-btn-accent" href="#empty">Clear filters</a></div>
    </div>
  </section>

  <section class="puk-section" id="faq">
    <h2 class="pub-section__title pub-section__title--sm">FAQ</h2>
    <p class="puk-note"><code>views/partials/faq.php</code>: the Brokers and Dealerships homepages and other public pages.</p>
    <?php
    $faqItems = [
        ['Is SalesDesk free to use?', 'Yes. Buyers never pay, and brokers and dealerships can start on the Free plan.'],
        ['Do prices include VAT?', 'No. All prices are shown excluding VAT.'],
    ];
    require __DIR__ . '/../../views/partials/faq.php';
    ?>
  </section>

  <section class="puk-section" id="theme">
    <h2 class="pub-section__title pub-section__title--sm">How-it-works dark theme</h2>
    <p class="puk-note"><code>assets/css/hiw.css</code>: ink bands and amber highlights. The theme points the shared
      accent tokens at its amber, so the same <code>.pub-btn</code> and <code>.pub-faq</code> follow it.</p>
    <div class="hiw-page puk-theme">
      <section class="hiw-band">
        <div class="hiw-wrap">
          <div class="hiw-kicker">Eyebrow on ink</div>
          <h2>A section on the ink band.</h2>
          <p>Body text on the ink stays at 4.5:1 or better.</p>
          <div class="hiw-cta-actions puk-theme__actions">
            <a class="pub-btn pub-btn-accent" href="#theme">Accent (amber)</a>
            <a class="pub-btn pub-btn-on-ink" href="#theme">On ink</a>
          </div>
        </div>
      </section>
    </div>
  </section>

</div>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-public.php';
