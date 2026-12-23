<?php
/**
 * SalesDesk — Dealerships homepage
 * Route: /dealers (dealers.php, .htaccess §6). Not to be confused with /dealerships/, the buyers' directory.
 *
 * Sfiso, 21 Dec 2026 (docs/decisions/audience-homepages.md): the audience strip on top of the header (Buyers ·
 * Brokers · Dealerships) has a homepage for each. This one replaces /how-it-works/dealers (which 301s here, as do
 * /how-it-works/sales-exec and, for dealers, /pricing) and is built from Sfiso's approved mockup: the old page's
 * information, reorganised for an easier flow.
 *
 * No prices, fees, plans, listing credit, calculators or commission figures (Sfiso, 21 Dec 2026). Dealers see plans
 * and prices in the portal after they register. No auth required.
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

$pageTitle     = 'For dealerships: more reach for your stock | Salesdesk';
$ogTitle       = 'Your inventory. More reach. More opportunities. | Salesdesk';
$ogDescription = 'Connect your dealership to a network of independent car marketplaces. Reach new audiences, get more enquiries and sell more cars through commission-based partnerships and paid listings.';
$canonicalUrl  = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za') . '/dealers';
$layoutVariant = 'wide';
$navAudience   = 'dealers';

$signUp = sdSchemaHasTables('buyer_accounts') ? '/auth/login?as=sell&new=1&pick=dealer' : '/auth/register';

$faqs = [
    ['Can I use both ways?',
     'Yes. Brokers can add any of your cars to their desks for commission, and you can place paid listings on the desks you choose. A car can’t get a paid listing on a desk it is already on, and a paid listing earns that broker no commission.'],
    ['Can I choose which brokers advertise my cars?',
     'For paid listings, yes: you choose desks from a directory showing each desk’s tier, unique visitors, leads and province, with Gold desks first. On a Silver desk the car goes straight on; a Gold broker accepts each one first. For commission the marketplace is open: any broker can list your cars.'],
    ['What are Silver and Gold desks?',
     'Brokers on SalesDesk move up from Bronze to Silver and Gold on their results: unique desk visitors and buyer-confirmed leads over the last 90 days. Only Silver and Gold desks take paid listings, so a paid listing always goes to a desk with a proven audience.'],
    ['Who handles the actual sale?',
     'Your dealership: test drives, finance, trade-ins, paperwork and delivery. Buyer enquiries come to your dealership, or to the sales executive working the lead, never to the broker.'],
    ['Can my sales executives use SalesDesk?',
     'Yes. Your sales executives get their own logins: they upload or import cars, and work their leads in the CRM. They can place paid listings too, within limits you set for each of them.'],
    ['What happens when a car is sold?',
     'Mark it sold and it comes off the public site and every broker’s desk straight away; no new enquiries can be made on it. Leads it already brought in stay with the desk they came through.'],
    ['Does SalesDesk guarantee enquiries or sales?',
     'No. A paid listing buys a place on a desk, not guaranteed traffic, enquiries or sales. Commission is only ever paid on a completed sale.'],
    ['Can I keep using Cars.co.za and AutoTrader?',
     'Yes. SalesDesk works alongside your existing advertising.'],
];

// ── Illustrations ─────────────────────────────────────────────────────────────────────────────────
$dashboard = sdAuWindow('Dealer portal',
    '<div class="au-win__head"><strong>Dealership overview</strong><small>Last 30 days</small></div>'
    . sdAuMetrics([['Cars on SalesDesk', '148'], ['Broker desks', '36'], ['Desk placements', '4 280'], ['Enquiries', '216']])
    . sdAuTable(['Desk', 'Cars', 'Leads'], [['Auto Select', '148', '42'], ['Motor Hub', '120', '31'], ['The Car Network', '95', '28']])
    . '<p class="au-mock-note">Illustrative · fictional data</p>',
    'Illustration of the dealer portal');

$leads = sdAuWindow('Dealer portal · Enquiries',
    sdAuTable(['Buyer', 'Car', 'Came through', 'Stage'], [
        ['Thabo',    '2023 VW Polo',      'Auto Select',     ['pill' => 'New']],
        ['Kgomotso', '2022 Toyota RAV4',  'Motor Hub',       ['pill' => 'Contacted', 'tone' => 'orange']],
        ['Nosipho',  '2021 Ford Ranger',  'The Car Network', ['pill' => 'Test drive', 'tone' => 'orange']],
        ['Lerato',   '2022 Suzuki Swift', 'Auto Select',     ['pill' => 'Sold', 'tone' => 'green']],
    ], true)
    . '<p class="au-mock-note">Illustrative CRM · fictional data</p>',
    'Illustration of the dealer CRM');

ob_start();
?>
<div class="au-page">

<section class="au-hero">
  <div class="au-hero__grid sd-container">
    <div>
      <p class="au-eyebrow">For dealerships</p>
      <h1>Your inventory. More reach. <em>More opportunities.</em></h1>
      <p class="au-lead">Connect your dealership to a network of independent car marketplaces. Reach new audiences, get more enquiries and sell more cars through commission-based partnerships and paid listings.</p>
      <div class="au-actions">
        <a class="pub-btn pub-btn-accent pub-btn-lg" href="<?= sdAuE($signUp) ?>">Register your dealership <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        <a class="pub-btn pub-btn-ghost pub-btn-lg" href="#how" data-au-jump>See how it works</a>
      </div>
      <?= sdAuList(['Upload or import your stock', 'Enquiries come to you', 'You close the sale'], 'au-ticks') ?>
    </div>
    <?= $dashboard ?>
  </div>
</section>

<?= sdAuJump([['ways', 'Two ways'], ['reach', 'Reach'], ['how', 'How it works'], ['workspace', 'Your workspace'], ['compare', 'Compare'], ['faq', 'Questions']], 'Register your dealership', $signUp) ?>

<section class="au-sec" id="ways">
  <div class="sd-container">
    <?= sdAuHead('Two ways to distribute', 'Pay for results, or pay for exposure.', 'Use one or both, car by car.') ?>
    <div class="au-grid au-grid--2">
      <div class="au-card">
        <span class="au-tag">Pay on a sale</span>
        <?= sdAuIcon('fa-solid fa-handshake') ?>
        <h3>Commission-based distribution</h3>
        <p>Make your cars available to independent brokers who promote them and bring in buyer enquiries. You pay commission only on a completed sale.</p>
        <?= sdAuList(['No upfront broker listing fees', 'You set the commission on each car', 'Any broker can list your cars']) ?>
      </div>
      <div class="au-card">
        <span class="au-tag au-tag--green">Pay for placement</span>
        <?= sdAuIcon('fa-solid fa-paper-plane') ?>
        <h3>Paid listings</h3>
        <p>Place your cars on the Silver and Gold desks you choose, and reach the audiences those brokers have built.</p>
        <?= sdAuList(['Choose desks by tier, visitors, leads and province', 'Gold desks shown first', 'Not tied to a sale']) ?>
      </div>
    </div>
  </div>
</section>

<section class="au-sec au-sec--soft" id="reach">
  <div class="sd-container">
    <?= sdAuHead('Reach', 'List once. Be seen everywhere.', 'Your next customer may be following a content creator, browsing a Facebook page or talking to someone in their community. SalesDesk puts your cars where they already are.') ?>
    <div class="au-hub">
      <div class="au-hub__centre"><strong>Your stock</strong><small>Managed in one place, uploaded or imported</small></div>
      <div class="au-hub__arrow" aria-hidden="true"><i class="fa-solid fa-arrow-right"></i></div>
      <div class="au-hub__out">
        <div>Content creators<small>Engaged social media audiences</small></div>
        <div>Automotive communities<small>Specific automotive interests</small></div>
        <div>Independent brokers<small>Established customer networks</small></div>
        <div>Digital marketplaces<small>A wider online advertising footprint</small></div>
      </div>
    </div>
  </div>
</section>

<section class="au-sec" id="how">
  <div class="sd-container">
    <?= sdAuHead('How it works', 'From your showroom to new audiences.') ?>
    <?= sdAuSteps('how', 'Way to distribute', [
        ['Commission', [
            ['Register', 'Set up your dealership account.'],
            ['Add your stock', 'Upload or import it.'],
            ['Set a commission', 'On each car.'],
            ['Brokers promote', 'Your cars on their desks.'],
            ['Work the enquiries', 'In your CRM.'],
            ['Close the sale', 'Pay commission on completed sales.'],
        ]],
        ['Paid listings', [
            ['Register', 'Set up your dealership account.'],
            ['Add your stock', 'Upload or import it.'],
            ['Choose desks', 'By tier, visitors, leads and province.'],
            ['Place listings', 'On the desks you picked.'],
            ['Work the enquiries', 'In your CRM.'],
            ['Close the sale', 'You stay in control of it.'],
        ]],
    ]) ?>
  </div>
</section>

<section class="au-sec au-sec--soft" id="workspace">
  <div class="au-split sd-container">
    <div>
      <p class="au-eyebrow">Your workspace</p>
      <h2>Your dealership. One central dashboard.</h2>
      <?= sdAuFeatures([
          ['fa-solid fa-car', 'Inventory', 'Manage every car in one place, or import it.'],
          ['fa-solid fa-paper-plane', 'Paid listings', 'Place and track cars on brokers’ desks.'],
          ['fa-solid fa-inbox', 'Built-in CRM', 'Work every enquiry from new to sold.'],
          ['fa-solid fa-user-tie', 'Your sales team', 'Sales executives with their own logins and leads.'],
          ['fa-solid fa-chart-column', 'Performance', 'See which desks bring you enquiries.'],
      ]) ?>
    </div>
    <?= $leads ?>
  </div>
</section>

<section class="au-sec au-sec--ink">
  <div class="au-split sd-container">
    <div>
      <p class="au-eyebrow">Paid distribution</p>
      <h2>Put your stock on the desks you choose.</h2>
      <p class="au-lead">Choose desks by tier, visitors, leads and province, and keep a listing on for as long as it works.</p>
      <a class="pub-btn pub-btn-accent pub-btn-lg" href="<?= sdAuE($signUp) ?>">Register your dealership <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
    </div>
    <?= sdAuFeatures([
        ['fa-solid fa-paper-plane', 'Choose the desks', 'Place cars on the broker desks that suit your stock.'],
        ['fa-solid fa-trophy', 'Gold desks first', 'See the desks with proven results first.'],
        ['fa-solid fa-user-tie', 'Your sales team', 'Execs can place listings too, within limits you set.'],
        ['fa-solid fa-chart-line', 'Know what works', 'Leads by desk in your dealer portal.'],
    ], true) ?>
  </div>
</section>

<section class="au-sec" id="compare">
  <div class="sd-container">
    <?= sdAuHead('A different approach', 'Extend your existing advertising.', 'SalesDesk works alongside the classified sites you already use.') ?>
    <div class="au-card">
      <?= sdAuTable(['', 'Conventional classifieds', 'SalesDesk'], [
          ['Distribution',      'One central marketplace',    'A network of independent marketplaces'],
          ['Branding',          'Platform-centric',           'Independently branded channels'],
          ['How you pay',       'Typically advertising fees', 'Paid listings or commission on a sale'],
          ['Audience',          'Platform visitors',          'Many independent audiences'],
          ['Who sells the car', 'Your dealership',            'Your dealership'],
      ], true, 'au-table--compare') ?>
    </div>
    <p class="au-note">General comparison; individual classified sites vary.</p>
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
    <h2>Your inventory deserves a bigger audience.</h2>
    <p class="au-lead">Expand your reach, get more enquiries and take control of where your cars are seen.</p>
    <a class="pub-btn pub-btn-accent pub-btn-lg" href="<?= sdAuE($signUp) ?>">Register your dealership <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
  </div>
</section>

<?= sdAuPhoneBar('how', 'Register', $signUp) ?>

</div><!-- /au-page -->
<?= renderFaqSchema($faqs) ?>
<?php
$extraCss = '<link rel="stylesheet" href="' . sdAuE(sdAsset('/assets/css/audience.css')) . '">';
$extraJs  = ['/assets/js/audience.js'];

$pageContent = ob_get_clean();
require_once 'views/layout-public.php';
