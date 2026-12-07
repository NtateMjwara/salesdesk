<?php
/**
 * SalesDesk — How It Works: Dealerships
 * Route: /how-it-works/dealers
 *
 * Dec 2026 (branch claude/dealer-hiw): rebuilt from Sfiso's mockup on the shared how-it-works components
 * (includes/hiw_ui.php, assets/css/hw.css, assets/js/how-it-works.js). Two ways to distribute stock:
 * commission-based (brokers pick cars, the dealership pays commission on a sale) and paid listings (the
 * dealership places cars on the desks it chooses, per car per desk per 30 days).
 *
 * Decided with Sfiso, 2 Dec 2026: three plan cards (three lines each, live from Admin → Plans); the workspace
 * section shows a leads list (the hero already shows the dashboard); the partnerships panel carries a
 * "Business Pro and Enterprise" tag (those features are VIP perks).
 *
 * Live values: plans, prices and limits (Admin → Plans), the paid listing price (SD_PUSH_FEE_CENTS), the smallest
 * credit top-up and how long an Elite broker has to answer. No auth required.
 *
 * New pricing, phase 7 (docs/decisions/pricing-model.md): once "New pricing live" is on ($np) the page shows Free /
 * Pro / Elite with listing credit and sales exec seats, Silver and Gold desks instead of Pro and Elite brokers, and no
 * broker networks or VIP perks (retired in phase 6). Until then the page is exactly as before.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/visitor.php';
require_once '../includes/functions.php';
require_once '../includes/session.php';
require_once '../includes/assets.php';   // sdAsset()
require_once '../includes/hiw_ui.php';

applyCachePolicy('public');
$visitor = sdVisitorPeek();   // read only: no row or cookie for a first visit (Dec 2026 audit)

$pageTitle     = 'How It Works for Dealerships | SalesDesk';
$ogTitle       = 'Your inventory. More reach. More opportunities. | SalesDesk';
$ogDescription = 'Connect your dealership to a network of independent automotive marketplaces. Reach new audiences, generate leads and sell more vehicles through commission-based partnerships and affordable paid listings.';
$canonicalUrl  = (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . '/how-it-works/dealers';
$layoutVariant  = 'wide';
$showBreadcrumb = true;
$breadcrumbs    = [
    ['How It Works',    null],
    ['For Dealerships', null],
];

$role = !empty($_SESSION['user_id']) ? (string) ($_SESSION['user_role'] ?? '') : '';

// ── Live numbers, with safe fallbacks ─────────────────────────────────────────────────────────────
$priceCents = 50;       // paid listing on a Pro desk, per car per 30 days
$topupMin   = 'R100';
$answerDays = 3;
$plans      = [];
$names      = [];       // "Pro" is also a broker plan: the business one reads "Business Pro" (Free stays "Free")
$myCode     = '';
$cat        = null;
$np         = false;    // phase 7: the new pricing is live
$goldMax    = 'R5';
try {
    require_once '../includes/database.php';
    require_once '../includes/pricing.php';
    require_once '../includes/credit.php';
    require_once '../includes/pushes.php';
    $cat        = sdPricingCatalogue();
    $priceCents = SD_PUSH_FEE_CENTS;
    $topupMin   = sdPriceText(SD_CREDIT_MIN_TOPUP_CENTS);
    $answerDays = SD_PUSH_ANSWER_DAYS;
    $plans      = $cat['audiences']['organization']['plans'] ?? [];
    $brokerNames = array_map(static fn ($p) => $p['name'], $cat['audiences']['broker']['plans'] ?? []);
    foreach ($plans as $p) {
        $names[$p['code']] = (!$p['is_free'] && in_array($p['name'], $brokerNames, true)) ? 'Business ' . $p['name'] : $p['name'];
    }
    $np = !empty($cat['new_pricing']);
    if ($np) {
        $goldMax = sdPriceText(SD_PUSH_MAX_PRICE_NEW);
    }
    if ($role === 'dealer') {
        $st = Database::getInstance()->prepare('SELECT organization_id FROM dealers WHERE user_id = ? LIMIT 1');
        $st->execute([(int) $_SESSION['user_id']]);
        $orgId = (int) $st->fetchColumn();
        if ($orgId > 0) {
            $myCode = (string) (sdAccountPlan('organization', $orgId)['code'] ?? '');
        }
    }
} catch (Throwable) {}

$money    = static fn (int $cents): string => 'R' . number_format($cents / 100, 2, '.', "\u{00A0}");
$priceTxt = $money($priceCents);   // "R0.50"
$num      = static fn (?int $n): string => number_format((int) $n, 0, '.', "\u{00A0}");
$pro      = $names['business_pro'] ?? 'Business Pro';
$ent      = $names['business_enterprise'] ?? 'Enterprise';

/** The membership cards: three lines each (Sfiso, 2 Dec 2026), numbers from the plan's limits. */
$planLines = static function (array $p) use ($num, $pro, $np): array {
    if ($np) {   // phase 7: plans with sales exec seats and monthly listing credit
        $execs   = sdPlanLimit($p, 'max_execs');
        $execTxt = $execs === null ? 'Unlimited sales execs' : ($execs === 1 ? '1 sales exec' : 'Up to ' . $num($execs) . ' sales execs');
        $credits = (int) sdPlanLimit($p, 'included_credits');
        $fee     = (int) sdPlanLimit($p, 'topup_fee_pct');
        return (int) sdPlanLimit($p, 'can_push') === 0 && $credits === 0
            ? ['List unlimited cars on commission', 'Pay commission only when a car sells', $execTxt]
            : [$num($credits) . ' listing credits included every month', 'Place paid listings on the desks you choose',
               $execTxt . ', ' . $fee . '% fee on top-ups'];
    }
    $brokers    = sdPlanLimit($p, 'max_network_brokers');
    $brokersTxt = $brokers === null ? 'Unlimited network brokers' : 'Up to ' . $num($brokers) . ' broker' . ($brokers === 1 ? '' : 's') . ' in your network';
    switch ($p['code']) {
        case 'business_free':
            return ['List unlimited cars', 'Pay commission only when a car sells', $brokersTxt];
        case 'business_pro':
            return [
                'Place paid listings on brokers’ desks',
                ($brokers === null ? 'Unlimited network brokers' : 'Up to ' . $num($brokers) . ' network brokers') . (sdPlanLimit($p, 'can_invite_brokers') ? ', and invite them' : ''),
                'VIP perks: network-only stock and a bonus',
            ];
        case 'business_enterprise':
            $d = sdPlanLimit($p, 'max_dealerships');
            return [
                $d === null ? 'Several dealerships in one business' : 'Up to ' . $num($d) . ' dealerships in one business',
                $brokersTxt,
                'Everything in ' . $pro . ', invoiced monthly',
            ];
        default:
            return array_slice(array_map(static fn ($f) => $f['text'], $p['features'] ?? []), 0, 3);
    }
};

// ── Calculator defaults (also what shows without JavaScript) ──────────────────────────────────────
$calcVehicles   = 100;
$calcDesks      = 20;
$calcPlacements = $calcVehicles * $calcDesks;

// ── FAQ (the mockup's questions, answered with the decided rules) ─────────────────────────────────
$faqs = [
    ['How much does distribution cost?',
     'Commission-based distribution is free to list: you set the commission on each car and pay it only when a car sells. A paid listing on a Pro broker’s desk is ' . $priceTxt . ' a car per 30 days; Elite brokers set their own price. Each desk is a separate listing, and it renews every 30 days from your credit until you stop it, the broker stops it renewing, or the car sells. Prices exclude VAT.'],
    ['Do I have to pay upfront?',
     'No. Commission-based distribution has no upfront cost. Paid listings are prepaid: you top up listing credit from ' . sdHwE($topupMin) . ' (online or by EFT), and each listing draws on it. Credit doesn’t expire and isn’t refunded.'],
    ['Can I use both models?',
     'Yes. Brokers can add any of your cars to their desks for commission, and you can place paid listings on the desks you choose. A car can’t get a paid listing on a desk it’s already on, and a paid listing earns that broker no commission: the listing fee is what it costs you.'],
    ['Can I choose which brokers advertise my vehicles?',
     'For paid listings, yes: you choose desks from a directory showing each broker’s reach badge, leads and province. On a Pro desk the car goes straight on; an Elite broker accepts each one within ' . (int) $answerDays . ' days, and you’re only charged if they do. For commission, the marketplace is open: any broker can list your cars. On ' . sdHwE($pro) . ' and ' . sdHwE($ent) . ' you can keep chosen cars network-only, so only brokers in your network can sell them.'],
    ['Who handles the actual sale?',
     'Your dealership remains responsible for test drives, finance, trade-ins, documentation and delivery. Buyer enquiries come to your dealership, or to the sales executive working the lead, never to the broker.'],
    ['Can my sales executives use SalesDesk?',
     'Yes. Your sales executives get their own logins: they upload or import cars, and work their leads in the CRM. On ' . sdHwE($pro) . ' and ' . sdHwE($ent) . ' they can also place paid listings, from their own credit or from the business’s credit up to a monthly limit you set for each of them.'],
    ['What happens when a vehicle is sold?',
     'Mark it sold and it comes off the public site and every broker’s desk straight away; no new enquiries can be made on it. A paid listing for it ends at once (the current 30 days aren’t refunded). Leads it already brought in stay attributed to the desk they came through.'],
    ['Does SalesDesk guarantee enquiries or sales?',
     'No. A paid listing buys a placement on a desk, not guaranteed traffic, enquiries or sales. Commission is only ever paid on a completed sale.'],
    ['Can I continue using Cars.co.za and AutoTrader?',
     'Yes. SalesDesk is designed to complement existing advertising channels.'],
];

if ($np) {   // phase 7: the new pricing's FAQ
    $paidPlans = array_values(array_filter($plans, static fn ($p) => !$p['is_free']));
    $paidNames = implode(' and ', array_map(static fn ($p) => $names[$p['code']] ?? $p['name'], $paidPlans)) ?: 'Pro and Elite';
    $paidLines = implode('; ', array_map(static fn ($p) => ($names[$p['code']] ?? $p['name']) . ' is ' . $p['price_text'] . ' a month and includes '
        . $num((int) sdPlanLimit($p, 'included_credits')) . ' listing credits', $paidPlans));
    $faqs = [
        ['How much does distribution cost?',
         'Commission-based distribution is free on every plan: list unlimited cars, set the commission on each, and pay it only when a car sells. Paid listings come with ' . sdHwE($paidNames) . ($paidLines !== '' ? ': ' . sdHwE($paidLines) : '') . '. A paid listing on a Silver broker’s desk is ' . $priceTxt . ' a car per 30 days (1 credit); Gold brokers set their own price, up to ' . sdHwE($goldMax) . '. Each desk is a separate listing, and it renews every 30 days from your credit until you stop it, the broker stops it renewing, or the car sells. Prices exclude VAT.'],
        ['What are listing credits?',
         'Paid listings are paid with listing credit. One credit is ' . $priceTxt . ' of listing value, so a Silver listing takes 1 credit per car per 30 days and a Gold broker charging R2 takes 4. Your plan’s credit lands each month it renews. Top up any time from ' . sdHwE($topupMin) . ' of credit, plus your plan’s top-up fee, online or by EFT. Credit never expires and isn’t refunded; on the Free plan it’s frozen until you upgrade.'],
        ['Can I use both models?',
         'Yes. Brokers can add any of your cars to their desks for commission, and you can place paid listings on the desks you choose. A car can’t get a paid listing on a desk it’s already on, and a paid listing earns that broker no commission: the listing fee is what it costs you.'],
        ['Can I choose which brokers advertise my vehicles?',
         'For paid listings, yes: you choose desks from a directory showing each desk’s tier, unique visitors, leads and province, with Gold desks first. On a Silver desk the car goes straight on; a Gold broker accepts each one within ' . (int) $answerDays . ' days, and you’re only charged if they do. For commission, the marketplace is open: any broker can list your cars.'],
        ['What are Silver and Gold desks?',
         'Brokers on SalesDesk are free and move up from Bronze to Silver and Gold on their results: unique desk visitors and buyer-confirmed leads over the last 90 days, or verified followers. Only Silver and Gold desks take paid listings, so a paid listing always goes to a desk with a proven audience.'],
        ['Who handles the actual sale?',
         'Your dealership remains responsible for test drives, finance, trade-ins, documentation and delivery. Buyer enquiries come to your dealership, or to the sales executive working the lead, never to the broker.'],
        ['Can my sales executives use SalesDesk?',
         'Yes. Your sales executives get their own logins: they upload or import cars, and work their leads in the CRM. Free includes 1 sales exec' . implode('', array_map(static fn ($p) => ', ' . ($names[$p['code']] ?? $p['name']) . ' ' . sdLimitText(sdPlanLimit($p, 'max_execs'), 'max_execs'), $paidPlans)) . '. On ' . sdHwE($paidNames) . ' they can also place paid listings, from their own credit or from the business’s credit up to a monthly limit you set for each of them.'],
        ['What happens when a vehicle is sold?',
         'Mark it sold and it comes off the public site and every broker’s desk straight away; no new enquiries can be made on it. A paid listing for it ends at once (the current 30 days aren’t refunded). Leads it already brought in stay attributed to the desk they came through.'],
        ['Does SalesDesk guarantee enquiries or sales?',
         'No. A paid listing buys a placement on a desk, not guaranteed traffic, enquiries or sales. Commission is only ever paid on a completed sale.'],
        ['Can I continue using Cars.co.za and AutoTrader?',
         'Yes. SalesDesk is designed to complement existing advertising channels.'],
    ];
}

// ── Illustrations ─────────────────────────────────────────────────────────────────────────────────
$dashboard = sdHwBrowser('salesdesk.co.za · Dealer portal',
    sdHwMockHead('Dealership overview', 'Last 30 days', true)
    . sdHwMetrics([['Active inventory', '148'], ['Broker partners', '36'], ['Listing placements', $num(4280)], ['Enquiries received', '216']])
    . sdHwMockHead('Enquiry performance', 'Commission · paid listings')
    . sdHwChart([[25, 18], [45, 30], [65, 48], [85, 65]], 'Illustrative: enquiries rising month by month')
    . sdHwMockHead('Distribution partners')
    . sdHwTable(['Marketplace', 'Cars', 'Leads'], [['Auto Select', '148', '42'], ['Motor Hub', '120', '31'], ['The Car Network', '95', '28']], true)
    . sdHwNote('Illustrative dashboard · fictional data'),
    'Illustrative dealer dashboard');

$badge = static fn (string $text, string $kind): array => ['html' => '<span class="pub-badge pub-badge-' . $kind . '">' . sdHwE($text) . '</span>'];
$leads = sdHwBrowser('salesdesk.co.za · Dealer portal',
    sdHwMockHead('Enquiries', 'This week', true)
    . sdHwTable(['Buyer', 'Car', 'Came through', 'Stage'], [
        ['Thabo',    '2023 VW Polo',      'Auto Select',     $badge('New', 'desk')],
        ['Kgomotso', '2022 Toyota RAV4',  'Motor Hub',       $badge('Contacted', 'pending')],
        ['Nosipho',  '2021 Ford Ranger',  'The Car Network', $badge('Test drive', 'accent')],
        ['Lerato',   '2022 Suzuki Swift', 'Auto Select',     $badge('Negotiating', 'verified')],
    ], true)
    . sdHwNote('Illustrative CRM · fictional data'),
    'Illustrative enquiries list');

ob_start();
?>
<div class="hw-page">

<?= sdHwHero([
    'eyebrow'    => 'For dealerships',
    'title'      => "Your inventory.\nMore reach.\n*More opportunities.*",
    'sub'        => 'Connect your dealership to a network of independent automotive marketplaces. Reach new audiences, generate leads and sell more vehicles through commission-based partnerships and affordable paid listings.',
    'actions'    => [['Register your dealership', '/auth/register', 'accent', true], ['See how it works', '#models', 'ghost']],
    'checks'     => ['Expand your reach', 'Generate leads', 'Control advertising spend'],
    'visualHtml' => $dashboard . sdHwToast('chart-line', 'green', 'One inventory. Multiple marketplaces.', 'Centralised distribution', 'Connected'),
]) ?>

<?= sdHwStrip([['store', 'Central inventory'], ['share-nodes', 'Independent distribution'], ['coins', 'Flexible payment models'], ['handshake', 'Dealer-controlled sales']]) ?>

<?= sdHwSection(
    sdHwHead('Distribution models', 'Two ways to distribute your inventory.', 'Pay for results or pay for exposure. Choose the approach that suits your stock.')
    . sdHwGrid([
        sdHwCard(['tag' => 'Pay for results', 'icon' => 'chart-line', 'title' => 'Commission-based distribution',
            'text'  => 'Make inventory available to independent brokers who promote vehicles and generate buyer enquiries. Pay commission on successful sales.',
            'ticks' => ['No upfront broker listing fees', 'Set vehicle commissions', 'Pay on qualifying completed sales']]),
        sdHwCard(['tag' => 'Pay for exposure', 'icon' => 'coins', 'tone' => 'green', 'title' => 'Paid inventory distribution',
            'text'  => 'Place paid listings directly on participating SalesDesks and reach the audiences those brokers have built.',
            'ticks' => ['Affordable per-vehicle pricing', 'Choose distribution partners', 'Listing payment does not depend on a sale']]),
    ]),
    '', 'models') ?>

<?= sdHwSection(sdHwSplit(
    sdHwIntro('Distributed marketplaces', 'List once. Be seen everywhere.', [
        'Your next customer may be following a content creator, browsing a Facebook page or engaging with someone in their community.',
        'SalesDesk helps bring your inventory to the places where your potential customers already are.',
    ], sdHwFeatures([
        ['store', 'One central inventory', 'Manage your stock in one place.'],
        ['share-nodes', 'Multiple marketplaces', 'Extend your advertising footprint.'],
        ['users', 'New audiences', 'Reach potential buyers through independent channels.'],
    ])),
    sdHwNetwork(['store', 'Your dealership', 'Central vehicle inventory'],
        [['shop', 'Broker A', 'Automotive page'], ['shop', 'Broker B', 'Content creator'], ['shop', 'Broker C', 'Local community']],
        ['More potential buyers'], 'Your dealership’s stock reaching three brokers’ desks')
), 'soft') ?>

<?= sdHwSection(
    sdHwHead('Distribution partners', 'Find the right audience for your inventory.', 'Connect with brokers and marketplaces that complement your stock and target market.')
    . sdHwProfiles([
        ['bullhorn', 'Content creators', 'Reach engaged social media audiences.'],
        ['car-side', 'Automotive communities', 'Connect with specific automotive interests.'],
        ['chart-line', 'Independent brokers', 'Access established customer networks.'],
        ['globe', 'Digital marketplaces', 'Extend your online advertising footprint.'],
    ])) ?>

<?php ob_start(); ?>
<div class="hw-calc" data-hw-calc="distribution" data-price="<?= (int) $priceCents ?>">
  <div>
    <div class="hw-control">
      <label for="hwVehicles">Number of vehicles <output data-hw-out="vehicles" for="hwVehicles"><?= $num($calcVehicles) ?></output></label>
      <input id="hwVehicles" data-hw-in="vehicles" type="range" min="10" max="1000" step="10" value="<?= $calcVehicles ?>">
    </div>
    <div class="hw-control">
      <label for="hwDesks">Number of broker marketplaces <output data-hw-out="desks" for="hwDesks"><?= $calcDesks ?></output></label>
      <input id="hwDesks" data-hw-in="desks" type="range" min="1" max="200" step="1" value="<?= $calcDesks ?>">
    </div>
    <?php if ($np): /* phase 7 */ ?>
    <div class="hw-price"><strong><?= $priceTxt ?></strong><p>Price per vehicle, per Silver desk, for 30 days (1 listing credit).</p></div>
    <?= sdHwNote('Each paid listing runs for 30 days and renews from your listing credit until you stop it. Gold brokers set their own price, up to ' . sdHwE($goldMax) . '. Paid listings come with ' . sdHwE($pro) . ' and ' . sdHwE($names['business_elite'] ?? 'Elite') . ', which include listing credit every month; prices exclude VAT. No guarantee of traffic, enquiries or sales.') ?>
    <?php else: ?>
    <div class="hw-price"><strong><?= $priceTxt ?></strong><p>Price per vehicle, per Pro marketplace, for 30 days.</p></div>
    <?= sdHwNote('Each paid listing runs for 30 days and renews from your credit until you stop it. Elite brokers set their own price. Paid listings come with ' . sdHwE($pro) . ' and ' . sdHwE($ent) . '; prices exclude VAT. No guarantee of traffic, enquiries or sales.') ?>
    <?php endif; ?>
  </div>
  <div class="hw-result" aria-live="polite">
    <p>Estimated distribution cost for 30 days</p>
    <div class="hw-amount" data-hw-out="cost"><?= sdRand($calcPlacements * $priceCents / 100) ?></div>
    <div class="hw-result__row"><span>Total listing placements</span><strong data-hw-out="placements"><?= $num($calcPlacements) ?></strong></div>
    <div class="hw-result__row"><span><?= $np ? 'Per vehicle per Silver desk' : 'Per vehicle per marketplace' ?></span><strong><?= $priceTxt ?></strong></div>
    <div class="hw-result__row"><span>Per vehicle across selected marketplaces</span><strong data-hw-out="pervehicle"><?= sdRand($calcDesks * $priceCents / 100) ?></strong></div>
  </div>
</div>
<?php $calcHtml = ob_get_clean(); ?>
<?= sdHwSection(sdHwHead('Distribution calculator', 'More exposure. Less expenditure.', 'Estimate the cost of distributing your vehicles across multiple SalesDesks.') . $calcHtml, 'soft', 'calculator') ?>

<?= sdHwSection(
    sdHwHead('How it works', 'From your showroom to new audiences.', 'Register, upload your inventory and choose how to distribute.')
    . sdHwStepBox('Register your dealership', 'Set up your account and complete verification.')
    . sdHwStepBox('Upload your inventory', 'Manage your vehicles centrally.')
    . sdHwStepBox('Choose your distribution model')
    . sdHwConnector()
    . sdHwGrid([
        sdHwSteps('Commission-based', [
            ['Set your commission', 'Choose a reward for a qualifying sale.'],
            ['Brokers select vehicles', 'Partners promote your stock.'],
            ['Receive enquiries', 'Follow buyer opportunities.'],
            ['Pay on completed sales', 'Pay qualifying commissions.'],
        ]),
        sdHwSteps('Paid distribution', [
            ['Select marketplaces', 'Choose participating distribution partners.'],
            ['Place paid listings and pay upfront', 'Submit paid vehicle placements.'],
            ['Expand visibility', 'Make stock available across selected channels.'],
            ['Receive potential enquiries', 'Follow buyer opportunities.'],
        ], 'green'),
    ])
    . sdHwStepBox('Your dealership closes the sale', 'You retain control over the sales process.', true)) ?>

<?= sdHwSection(sdHwSplit(
    sdHwIntro('Dealership workspace', 'Your dealership. One central dashboard.',
        ['Manage your inventory, distribution partners and buyer opportunities from one workspace.'],
        sdHwFeatures([
            ['store', 'Inventory management', 'Manage vehicle listings centrally.'],
            $np ? ['paper-plane', 'Paid listings', 'Place and track cars on brokers’ desks.'] : ['users', 'Broker networks', 'Manage distribution partnerships.'],
            ['inbox', 'Integrated CRM', 'Track enquiries and sales opportunities.'],
            ['user-tie', 'Sales team management', 'Manage sales executives and permissions.'],
            ['chart-column', 'Performance analytics', 'Understand channel performance.'],
            ['wallet', 'Billing and commissions', 'Monitor advertising spend and commissions.', 'green'],
        ])),
    $leads
), 'soft') ?>

<?= sdHwSection(
    sdHwHead('A different approach', 'Extend your existing advertising.', 'SalesDesk can complement your conventional automotive advertising channels.')
    . sdHwCard(['bodyHtml' => sdHwTable(['Feature', 'Conventional classifieds', 'SalesDesk'], [
        ['Distribution', 'Central marketplace', '*Independent marketplace network*'],
        ['Branding', 'Platform-centric', '*Independently branded channels*'],
        ['Payment model', 'Typically advertising fees', '*Paid listings or commissions*'],
        ['Audience', 'Platform visitors', '*Multiple independent audiences*'],
        ['Broker partnerships', 'Not generally central', '*Core functionality*'],
        ['Sales transaction', 'Dealership', '*Dealership*'],
    ])])
    . sdHwNote('General comparison; individual classified platforms vary.')) ?>

<?= $np ? sdHwSection(sdHwSplit(   /* phase 7: networks and VIP perks are retired; this panel is about paid listings */
    sdHwIntro('Paid distribution', 'Put your stock on the desks you choose.',
        ['Pro and Elite include listing credit every month. Choose desks by tier, visitors, leads and province, and keep a listing on for as long as it works.'],
        sdHwButton('Register your dealership', '/auth/register', 'accent', true)),
    sdHwCard(['tag' => $pro . ' and ' . ($names['business_elite'] ?? 'Elite'), 'class' => 'hw-card--tagged', 'bodyHtml' => sdHwFeatures([
        ['paper-plane', 'Choose the desks', 'Place cars on the broker desks that suit your stock.'],
        ['trophy', 'Gold desks first', 'See the desks with proven results first.'],
        ['wallet', 'Listing credit included', 'Every month, with your plan.', 'green'],
        ['user-tie', 'Your sales team', 'Execs place listings from their own or the business’s credit.'],
        ['chart-line', 'Know what works', 'Leads by desk in your dealer portal.'],
    ])])
), 'dark') : sdHwSection(sdHwSplit(
    sdHwIntro('Commercial partnerships', 'Build a distribution network around your dealership.',
        ['Establish long-term partnerships with brokers, creators and automotive marketplaces that align with your brand.'],
        sdHwButton('Register your dealership', '/auth/register', 'accent', true)),
    sdHwCard(['tag' => $pro . ' and ' . $ent, 'class' => 'hw-card--tagged', 'bodyHtml' => sdHwFeatures([
        ['user-plus', 'Recruit your own brokers', 'Invite distribution partners.'],
        ['lock', 'Exclusive inventory', 'Share selected stock with your network.'],
        ['coins', 'Partner incentives', 'Reward qualifying performance.', 'green'],
        ['chart-line', 'Network performance', 'Understand enquiries and sales.'],
        ['bullhorn', 'Direct communication', 'Share stock updates and specials.'],
    ])])
), 'dark') ?>

<?= sdHwSection(
    sdHwHead('Membership', 'A plan for your dealership.', 'Explore dealership membership options and distribution privileges.')
    . sdHwPlans($plans, $planLines, ['role' => $role, 'cat' => $cat, 'myCode' => $myCode, 'names' => $names])
    . sdHwNote('Prices exclude VAT. <a href="/pricing#dealerships">Compare every plan on the pricing page</a>.', true),
    'soft', 'plans') ?>

<?= sdHwSection(sdHwHead('Questions & answers', 'Frequently asked questions') . sdHwFaq($faqs), '', 'faq') ?>

<?= sdHwCta('Your inventory deserves a bigger audience.', 'Expand your reach, generate new sales opportunities and take control of how your inventory is distributed.', 'Register your dealership', '/auth/register') ?>

</div><!-- /hw-page -->
<?php
$extraCss = sdHwCss();
$extraJs  = ['/assets/js/how-it-works.js'];

$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
