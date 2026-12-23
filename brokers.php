<?php
/**
 * SalesDesk — Brokers homepage
 * Route: /brokers (brokers.php, .htaccess §6)
 *
 * Sfiso, 21 Dec 2026 (docs/decisions/audience-homepages.md): the audience strip on top of the header (Buyers ·
 * Brokers · Dealerships) has a homepage for each. This one replaces /how-it-works/brokers (which 301s here) and is
 * built from Sfiso's approved mockup: the old page's information, reorganised for an easier flow (a section bar that
 * stays on screen, how it works as one row of steps with a switch between the two ways, a phone sign-up bar).
 *
 * No prices, fees, plan cards, calculators or commission figures (Sfiso, 21 Dec 2026): brokers earning commission is
 * said in words only. The tiers are free and are described by what they unlock, not by thresholds or listing prices.
 * No auth required.
 */

declare(strict_types=1);

require_once 'includes/security.php';
require_once 'includes/visitor.php';
require_once 'includes/functions.php';
require_once 'includes/session.php';
require_once 'includes/schema.php';
require_once 'includes/assets.php';   // sdAsset()
require_once 'includes/audience_ui.php';
require_once 'includes/structured-data.php';   // renderFaqSchema()

applyCachePolicy('public');
$visitor = sdVisitorPeek();   // read only: no row or cookie for a first visit

$pageTitle     = 'For brokers: your own car marketplace | Salesdesk';
$ogTitle       = 'Your marketplace. Your audience. Your business. | Salesdesk';
$ogDescription = 'Build your own car marketplace with stock from dealerships across South Africa. Earn through sales commissions, paid listings, or both, without owning a single vehicle.';
$canonicalUrl  = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za') . '/brokers';
$layoutVariant = 'wide';
$navAudience   = 'brokers';

$signUp = sdSchemaHasTables('buyer_accounts') ? '/auth/login?as=sell&new=1&pick=broker' : '/auth/register';

$faqs = [
    ['How do I earn money on SalesDesk?',
     'In two ways. Commission, in every tier: add cars from participating dealerships to your desk, and when a buyer enquires through your desk and the dealership completes the sale, you earn the commission the dealership set. Paid listings, on Silver and Gold: dealerships and their sales executives pay to place cars on your desk, and you keep the full fee for every 30 days each car stays on.'],
    ['Does it cost anything to join?',
     'No. Bronze, Silver and Gold are all free.'],
    ['How do I move up to Silver and Gold?',
     'Every desk starts on Bronze. You move up on unique desk visitors or verified leads over the last 90 days, the night you qualify. Tiers are checked on the 1st of every month, and you move down only after missing two checks in a row.'],
    ['What counts as a visitor and a lead?',
     'Visitors are unique people on your desk over 90 days, not counting bots or you. A lead counts once the buyer confirms it with a code sent by email, and not if it is linked to your own phone, email or device.'],
    ['Can I earn without selling a vehicle?',
     'Yes, on Silver and Gold. A paid listing earns you its fee for every 30 days it is on your desk, whether or not the car sells. Dealerships choose which desks they list on, so paid listings are not guaranteed: Gold desks are shown to them first, then desks with the most visitors and leads.'],
    ['What is the difference between Silver and Gold?',
     'On Silver a paid listing goes straight onto your desk; you can’t refuse one, but you can stop it renewing. On Gold you set your own listing price, accept or decline each listing, and dealerships see your desk first.'],
    ['Can I earn from both at the same time?',
     'Yes. The cars you add yourself earn commission, and paid listings come on top. A dealership can’t place a paid listing for a car already on your desk, so the cars you picked keep earning commission. A paid listing earns no commission; its fee is what it pays you.'],
    ['How and when am I paid?',
     'Into your own bank account. Commission is paid per deal once the dealership confirms the sale. Listing earnings are paid monthly.'],
    ['What happens if my tier moves down?',
     'Paid listings already on your desk stay to the end of the 30 days paid for and don’t renew. The cars you added yourself stay, and keep earning commission.'],
    ['Do I need a large social media following?',
     'No. Tiers follow unique desk visitors and verified leads, not followers, so a smaller audience that visits and enquires can reach Silver or Gold.'],
    ['Can I work with several dealerships and brands?',
     'Yes. You can add cars from any participating dealership, and joining anything on SalesDesk never limits what else you can list.'],
];

// ── The desk in the hero (illustrative) ─────────────────────────────────────────────────────────
$storefront = sdAuWindow('salesdesk.co.za/urban-auto',
    '<div class="au-win__head"><strong>Urban Auto</strong><small>Browse cars <i class="fa-solid fa-bars" aria-hidden="true"></i></small></div>'
    . '<div class="au-banner"><strong>Find your next car.</strong><small>Quality vehicles from dealerships across South Africa.</small></div>'
    . '<div class="au-cars">'
    . sdAuCar('<ellipse class="au-svg-shadow" cx="105" cy="83" rx="91" ry="7"/><path class="au-svg-body" d="M18 66L23 49L54 44L77 23Q112 15 144 24L169 46L190 52L196 73L17 73Z"/><path class="au-svg-glass" d="M61 43L82 27L113 25L114 43ZM120 25L141 29L157 43H120Z"/><circle class="au-svg-tyre" cx="54" cy="73" r="17"/><circle class="au-svg-rim" cx="54" cy="73" r="9"/><circle class="au-svg-tyre" cx="160" cy="73" r="17"/><circle class="au-svg-rim" cx="160" cy="73" r="9"/>', '2022 · Hatchback', 'Volkswagen Polo', 219900)
    . sdAuCar('<ellipse class="au-svg-shadow" cx="105" cy="83" rx="91" ry="7"/><path class="au-svg-body au-svg-body--dark" d="M15 70L20 46L48 41L66 20H147L170 43L191 49L197 74H15Z"/><path class="au-svg-glass" d="M53 40L70 24H109V40ZM115 24H143L159 40H115Z"/><circle class="au-svg-tyre" cx="50" cy="73" r="17"/><circle class="au-svg-rim" cx="50" cy="73" r="9"/><circle class="au-svg-tyre" cx="160" cy="73" r="17"/><circle class="au-svg-rim" cx="160" cy="73" r="9"/>', '2023 · SUV', 'Toyota Corolla Cross', 329900)
    . '</div>',
    'Illustration of a broker desk');

$workspace = sdAuWindow('Broker workspace',
    '<h3>Good morning, Urban Auto</h3>'
    . sdAuMetrics([['Cars on your desk', '248'], ['Buyer enquiries', '36'], ['Unique visitors · 90 days', '4 210'], ['Your tier', 'Silver']])
    . sdAuTable(['Latest enquiries', 'Status'], [
        ['2022 Volkswagen Polo', ['pill' => 'New']],
        ['2021 Ford Ranger', ['pill' => 'Test drive', 'tone' => 'orange']],
        ['2023 Toyota Corolla Cross', ['pill' => 'Sold', 'tone' => 'green']],
    ])
    . '<p class="au-mock-note">Illustrative · fictional data</p>',
    'Illustration of the broker workspace');

ob_start();
?>
<div class="au-page">

<section class="au-hero">
  <div class="au-hero__grid sd-container">
    <div>
      <p class="au-eyebrow">For brokers</p>
      <h1>Your marketplace. Your audience. <em>Your business.</em></h1>
      <p class="au-lead">Build your own car marketplace using stock from participating dealerships across South Africa. Earn through sales commissions, paid listings, or both, without owning a single vehicle.</p>
      <div class="au-actions">
        <a class="pub-btn pub-btn-accent pub-btn-lg" href="<?= sdAuE($signUp) ?>">Create your SalesDesk <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        <a class="pub-btn pub-btn-ghost pub-btn-lg" href="#how" data-au-jump>See how it works</a>
      </div>
      <?= sdAuList(['No stock', 'No premises', 'No employees'], 'au-ticks') ?>
    </div>
    <div>
      <?= $storefront ?>
      <div class="au-toast"><?= sdAuIcon('fa-solid fa-check') ?><span><strong>New enquiry on your desk</strong><small>2022 Volkswagen Polo · illustrative</small></span></div>
    </div>
  </div>
</section>

<?= sdAuJump([['earn', 'How you earn'], ['how', 'How it works'], ['desk', 'Your desk'], ['tiers', 'Tiers'], ['who', 'Who it’s for'], ['faq', 'Questions']], 'Create your SalesDesk', $signUp) ?>

<section class="au-sec" id="earn">
  <div class="sd-container">
    <?= sdAuHead('How you earn', 'Two ways to earn. One marketplace.', 'Commission in every tier; paid listings once your desk reaches Silver or Gold.') ?>
    <div class="au-grid au-grid--2">
      <div class="au-card">
        <span class="au-tag">Every tier</span>
        <?= sdAuIcon('fa-solid fa-chart-line') ?>
        <h3>Sales commissions</h3>
        <p>Pick cars from participating dealerships, share your desk with your audience, and earn commission when the dealership completes a sale that came through you.</p>
        <?= sdAuList(['Choose your own cars', 'Buyers enquire through your desk', 'Paid into your own bank account per sale']) ?>
      </div>
      <div class="au-card">
        <span class="au-tag au-tag--green">Silver and Gold</span>
        <?= sdAuIcon('fa-solid fa-credit-card') ?>
        <h3>Paid listings</h3>
        <p>Dealerships and their sales executives pay to place cars on your desk. You earn for every 30 days a car stays on, whether it sells or not.</p>
        <?= sdAuList(['No sale needed', 'Cars arrive on your desk for you', 'You keep the full listing fee']) ?>
      </div>
    </div>
  </div>
</section>

<section class="au-sec au-sec--soft" id="how">
  <div class="sd-container">
    <?= sdAuHead('How it works', 'Start with a marketplace. Choose how you earn.') ?>
    <?= sdAuSteps('how', 'Way to earn', [
        ['Commission', [
            ['Create your SalesDesk', 'Every desk starts on Bronze, free.'],
            ['Choose cars', 'From participating dealerships.'],
            ['Share your desk', 'With your audience, anywhere.'],
            ['Buyers enquire', 'Through your desk.'],
            ['The dealership sells', 'They handle the sale.'],
            ['You earn commission', 'Paid into your own bank account.'],
        ]],
        ['Paid listings', [
            ['Create your SalesDesk', 'Every desk starts on Bronze, free.'],
            ['Reach Silver or Gold', 'Through desk visitors and verified leads.'],
            ['Dealerships place cars', 'Listings arrive on your desk.'],
            ['Feature them', 'To your audience.'],
            ['Earn every 30 days', 'No sale needed.'],
            ['Grow your reach', 'More reach brings more listings.'],
        ]],
    ]) ?>
  </div>
</section>

<section class="au-sec" id="desk">
  <div class="au-split sd-container">
    <div>
      <p class="au-eyebrow">Your desk</p>
      <h2>Build something that’s yours.</h2>
      <p class="au-lead">Your SalesDesk is your own online car showroom. Bring together cars from participating dealerships and give your audience one place to browse, enquire and find their next car.</p>
      <?= sdAuFeatures([
          ['fa-solid fa-id-card', 'Your own identity', 'Build a recognisable automotive presence.'],
          ['fa-solid fa-car', 'Cars without owning them', 'Show stock from participating dealerships.'],
          ['fa-solid fa-table-columns', 'One workspace', 'Manage listings, leads and earnings in one place.'],
          ['fa-solid fa-list-check', 'Know where your earnings come from', 'Every paid listing, buyer enquiry and completed sale is tracked to your desk.'],
      ]) ?>
    </div>
    <?= $workspace ?>
  </div>
</section>

<section class="au-sec au-sec--soft" id="tiers">
  <div class="sd-container">
    <?= sdAuHead('Tiers', 'Free at every stage.', 'Every desk starts on Bronze. Unique desk visitors and verified leads move you up to Silver and Gold, where dealerships pay to list cars on your desk.') ?>
    <div class="au-grid au-grid--3">
      <div class="au-card">
        <span class="au-tag au-tag--corner">Free</span>
        <div class="au-medal au-medal--bronze" aria-hidden="true"></div>
        <h3>Bronze</h3>
        <p>Every desk starts here.</p>
        <?= sdAuList(['Add cars from any participating dealership', 'Earn commission on completed sales', 'Your own branded desk']) ?>
      </div>
      <div class="au-card">
        <span class="au-tag au-tag--corner">Free</span>
        <div class="au-medal au-medal--silver" aria-hidden="true"></div>
        <h3>Silver</h3>
        <p>Earned by your audience.</p>
        <?= sdAuList(['Everything in Bronze', 'Paid listings go straight onto your desk', 'Earn without waiting for a sale']) ?>
      </div>
      <div class="au-card">
        <span class="au-tag au-tag--corner">Free</span>
        <div class="au-medal au-medal--gold" aria-hidden="true"></div>
        <h3>Gold</h3>
        <p>Earned by your results.</p>
        <?= sdAuList(['Everything in Silver', 'Accept or decline each paid listing', 'Dealerships see your desk first']) ?>
      </div>
    </div>
  </div>
</section>

<section class="au-sec au-sec--ink" id="who">
  <div class="sd-container">
    <div class="au-split">
      <div>
        <p class="au-eyebrow">Who it’s for</p>
        <h2>Turn your influence into a business.</h2>
        <p class="au-lead">Your audience is valuable. SalesDesk gives you the infrastructure to turn it into income: paid listings, buyer enquiries and commissions.</p>
        <a class="pub-btn pub-btn-accent pub-btn-lg" href="<?= sdAuE($signUp) ?>">Build your marketplace <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
      </div>
      <?= sdAuFeatures([
          ['fa-solid fa-users', 'You build the audience', 'Build trust and grow your reach.'],
          ['fa-solid fa-share-nodes', 'We bring the cars', 'Stock from dealerships across the country.'],
          ['fa-solid fa-coins', 'Activity becomes earnings', 'Paid into your own bank account.'],
      ], true) ?>
    </div>
    <h3 class="au-sub-title">Built for people who connect people.</h3>
    <div class="au-grid au-grid--4">
      <div class="au-card"><h3>Content creators</h3><p>Monetise your community and automotive content.</p></div>
      <div class="au-card"><h3>Independent brokers</h3><p>Build a business around leads and listings.</p></div>
      <div class="au-card"><h3>Car enthusiasts</h3><p>Turn your passion for cars into opportunity.</p></div>
      <div class="au-card"><h3>Established businesses</h3><p>Add car sales to your existing reach.</p></div>
    </div>
  </div>
</section>

<section class="au-sec au-sec--soft" id="faq">
  <div class="sd-container">
    <?= sdAuHead('Questions', 'Frequently asked questions') ?>
    <?= sdAuFaq($faqs) ?>
  </div>
</section>

<section class="au-sec au-final">
  <div class="sd-container">
    <h2>Build your marketplace. Grow your audience. Monetise your reach.</h2>
    <p class="au-lead">Your automotive business starts with a SalesDesk.</p>
    <a class="pub-btn pub-btn-accent pub-btn-lg" href="<?= sdAuE($signUp) ?>">Create your SalesDesk <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
  </div>
</section>

<?= sdAuPhoneBar('how', 'Create your SalesDesk', $signUp) ?>

</div><!-- /au-page -->
<?= renderFaqSchema($faqs) ?>
<?php
$extraCss = '<link rel="stylesheet" href="' . sdAuE(sdAsset('/assets/css/audience.css')) . '">';
$extraJs  = ['/assets/js/audience.js'];

$pageContent = ob_get_clean();
require_once 'views/layout-public.php';
