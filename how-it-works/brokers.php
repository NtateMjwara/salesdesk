<?php
/**
 * SalesDesk — How It Works: Brokers
 * Route: /how-it-works/brokers
 *
 * Dec 2026 (branch claude/broker-hiw): rebuilt from Sfiso's mockup. Two ways to earn on one marketplace:
 * commission on cars the broker picks (every plan) and paid listings that dealerships place on the desk
 * (Pro and Elite). Structure and copy are the mockup's; colours and fonts are the site's (global.css tokens),
 * the header and footer are the site's (layout-public.php).
 *
 * Live values: plan names, prices and limits (Admin → Plans), the platform fee, the paid listing price
 * (SD_PUSH_FEE_CENTS), its fee (SD_PUSH_FEE_PCT) and the R500 minimum payout. Paid listings are the
 * "pushes" of docs/decisions/paid-distribution.md; they switch on when Elite is ticked "Offered".
 *
 * Built on the shared how-it-works components (branch claude/dealer-hiw): includes/hiw_ui.php,
 * assets/css/hw.css and assets/js/how-it-works.js (calculator).
 * No auth required.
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

$pageTitle     = 'How It Works for Brokers | SalesDesk';
$ogTitle       = 'Your marketplace. Your audience. Your business. | SalesDesk';
$ogDescription = 'Build your own automotive marketplace using inventory from participating dealerships across South Africa. Earn through paid vehicle listings, sales commissions, or both, without owning a single vehicle.';
$canonicalUrl  = (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . '/how-it-works/brokers';
$layoutVariant  = 'wide';
$showBreadcrumb = true;
$breadcrumbs    = [
    ['How It Works', null],
    ['For Brokers',  null],
];

$role = !empty($_SESSION['user_id']) ? (string) ($_SESSION['user_role'] ?? '') : '';

// ── Live numbers, with safe fallbacks if the database or 0019 isn't there ─────────────────────────
$fee          = 10;          // platform fee % on commission
$listingFee   = 10;          // SalesDesk's % of each paid listing
$listingCents = 50;          // Pro paid listing price per car per 30 days
$listingNet   = 45;          // what the broker keeps of it
$payoutMin    = 'R500';
$plans        = [];          // broker plans as shown in the membership section
$proCents     = 9900;        // calculator's default membership cost
$proMaxCars   = 25000;       // calculator's slider maximum
$proDealers   = 50;
$freeNetworks = 3;
$planNames    = ['pro' => 'Pro', 'elite' => 'Elite'];
$planPrices   = ['pro' => 'R99', 'elite' => 'R199'];
$cat          = null;
$myCode       = '';          // the signed-in broker's plan ("Your plan")
try {
    require_once '../includes/database.php';
    require_once '../includes/pricing.php';
    $cat = sdPricingCatalogue();
    $fee          = (int) $cat['fee_percent'];
    $listingFee   = SD_PUSH_FEE_PCT;
    $listingCents = SD_PUSH_FEE_CENTS;
    $listingNet   = sdPushFeeSplit(SD_PUSH_FEE_CENTS)[1];
    $payoutMin    = sdPriceText(SD_PUSH_PAYOUT_MIN_CENTS);
    foreach ($cat['audiences']['broker']['plans'] ?? [] as $p) {
        $plans[] = $p;
        if ($p['code'] === 'broker_free') {
            $freeNetworks = sdPlanLimit($p, 'max_networks');
        }
        if ($p['code'] === 'broker_pro') {
            $proCents          = (int) $p['price_cents'];
            $proMaxCars        = sdPlanLimit($p, 'max_pushed_cars') ?: 25000;
            $proDealers        = sdPlanLimit($p, 'max_push_dealers');
            $planNames['pro']  = $p['name'];
            $planPrices['pro'] = $p['price_text'];
        }
        if ($p['code'] === SD_ELITE_PLAN_CODE) {
            $planNames['elite']  = $p['name'];
            $planPrices['elite'] = $p['price_text'];
        }
    }
    if ($role === 'broker') {
        $myCode = (string) (sdAccountPlan('broker', (int) $_SESSION['user_id'])['code'] ?? '');
    }
} catch (Throwable) {}

$money      = static fn (int $cents): string => 'R' . number_format($cents / 100, 2, '.', "\u{00A0}");
$listingTxt = $money($listingCents);   // "R0.50"
$listingNetTxt = $money($listingNet);  // "R0.45"
$num        = static fn (?int $n): string => number_format((int) $n, 0, '.', "\u{00A0}");
$pro        = $planNames['pro'];
$elite      = $planNames['elite'];

/**
 * The membership cards: three lines each (Sfiso, 2 Dec 2026). Numbers come from the plan's limits; a plan
 * with an unknown code shows its first three /pricing feature lines.
 */
$cardTaglines = [
    'broker_free'      => 'Start your automotive brokerage business.',
    'broker_pro'       => 'Grow your marketplace and monetise your reach.',
    SD_ELITE_PLAN_CODE => 'For larger distribution channels.',
];
$cardLines = static function (array $p) use ($listingTxt, $num): array {
    $cars = sdPlanLimit($p, 'max_desk_cars');
    $nets = sdPlanLimit($p, 'max_networks');
    $carsTxt = $cars === null ? 'Unlimited cars on your desk' : 'Up to ' . $num($cars) . ' cars on your desk';
    $netsTxt = $nets === null ? 'Join unlimited business networks'
             : 'Join up to ' . $num($nets) . ' business network' . ($nets === 1 ? '' : 's');
    switch ($p['code']) {
        case 'broker_free':
            return [$carsTxt, 'Earn commission on cars you choose', $netsTxt];
        case 'broker_pro':
            return [
                ($cars === null && $nets === null) ? 'Unlimited cars and networks' : $carsTxt . ' · ' . lcfirst($netsTxt),
                'Earn from paid listings: ' . $listingTxt . ' a car per 30 days',
                'Reach badge: Silver, Gold or Platinum',
            ];
        case SD_ELITE_PLAN_CODE:
            return ['Choose which paid listings you accept', 'Set your own price per listing', 'Shown first when dealers choose desks'];
        default:
            return array_slice(array_map(static fn ($f) => $f['text'], $p['features'] ?? []), 0, 3);
    }
};

// ── Calculator defaults (also what shows without JavaScript) ──────────────────────────────────────
$calc = ['cars' => 2000, 'deals' => 2, 'commission' => 3500, 'plan' => intdiv($proCents, 100)];
$calcListing = $calc['cars'] * $listingNet / 100;
$calcSales   = $calc['deals'] * $calc['commission'] * (100 - $fee) / 100;
$calcTotal   = $calcListing + $calcSales - $calc['plan'];

// ── FAQ (the mockup's questions, answered with the decided rules) ─────────────────────────────────
$faqs = [
    ['How do I earn money on SalesDesk?',
     'In two ways. <strong>Commission</strong>, on every plan: add cars from participating dealerships to your desk, and when a buyer enquires through your desk and the dealership completes the sale, you earn the commission the dealer set, less our ' . $fee . '% platform fee. <strong>Paid listings</strong>, on ' . htmlspecialchars($pro) . ' and ' . htmlspecialchars($elite) . ': dealerships and their sales executives pay to place cars on your desk, and you earn for every 30 days each car stays on.'],
    ['Can I earn without selling a vehicle?',
     'Yes, on ' . htmlspecialchars($pro) . ' and ' . htmlspecialchars($elite) . '. A paid listing earns you its fee for every 30 days it’s on your desk, whether or not the car sells. Dealers choose which desks they pay to list on, so paid listings aren’t guaranteed: they look at your reach badge, your verified followers and the leads your desk brings in.'],
    ['What is the difference between the two models?',
     'Sales commissions reward a completed sale: you choose the car, and you earn when it sells. Paid listings pay for exposure: the dealer chooses your desk and pays for 30 days at a time. A paid listing earns no commission on your desk; the listing fee is what it pays you.'],
    ['Can dealerships pay to advertise on my SalesDesk?',
     'Yes, when you’re on ' . htmlspecialchars($pro) . ' or ' . htmlspecialchars($elite) . '. Dealerships on a paid business plan, and their sales executives, choose desks from a directory that shows each broker’s reach badge, leads and province. On ' . htmlspecialchars($pro) . ' a paid listing is ' . $listingTxt . ' a car per 30 days and goes straight onto your desk' . ($proMaxCars !== null ? ', up to ' . $num($proMaxCars) . ' cars' . ($proDealers !== null ? ' from up to ' . $num($proDealers) . ' dealerships' : '') : '') . '. On ' . htmlspecialchars($elite) . ' you set your own price and accept each one.'],
    ['Can I earn from both models simultaneously?',
     'Yes. On ' . htmlspecialchars($pro) . ' and ' . htmlspecialchars($elite) . ' the cars you add yourself still earn commission, and paid listings come on top. A dealer can’t place a paid listing for a car that’s already on your desk, so the cars you picked keep earning commission.'],
    ['Do I control which vehicles appear on my marketplace?',
     'You choose every car you add yourself. Paid listings: on ' . htmlspecialchars($pro) . ' they go straight onto your desk; you can’t refuse one, but you can stop it renewing and it comes off when its paid 30 days end. On ' . htmlspecialchars($elite) . ' you accept or decline each one, and one you don’t answer within 3 days lapses. Once a paid listing is on your desk it stays for the 30 days the dealer paid for.'],
    ['How and when are listing payments processed?',
     'A listing fee counts as earned as soon as its 30 days are paid for. Once a month we pay what you’ve earned, less our ' . $listingFee . '% fee (' . $listingNetTxt . ' of a ' . $listingTxt . ' listing), into your own bank account when ' . htmlspecialchars($payoutMin) . ' or more is due; less carries over to the next month. Commission is paid per deal, into the same account, once the dealership confirms the sale.'],
    ['Which plans qualify for paid listings?',
     htmlspecialchars($pro) . ' (' . htmlspecialchars($planPrices['pro']) . '/month) and ' . htmlspecialchars($elite) . ' (' . htmlspecialchars($planPrices['elite']) . '/month). Free is commission-based. Prices exclude VAT — <a href="/pricing#brokers">compare the plans</a>.'],
    ['Do I need a large social media following?',
     'No. You can start with commission on the Free plan and build your audience over time. Reach does shape paid listings: your Silver, Gold or Platinum badge comes from your verified followers plus the leads your desk brings in, so a smaller audience that buys counts too.'],
    ['Can I work with multiple dealerships and brands?',
     'Yes. You can add cars from any participating dealership. You can also join the business networks that dealerships and brands run on SalesDesk, for perks such as network-only stock and a bonus on top of commission'
     . ($freeNetworks !== null ? ': up to ' . $num($freeNetworks) . ' on Free, unlimited on ' . htmlspecialchars($pro) . ' and ' . htmlspecialchars($elite) : '')
     . '. Joining a network never limits what else you can list.'],
];

// ── Illustrations ─────────────────────────────────────────────────────────────────────────────────
$car = static fn (string $svg, string $meta, string $name, int $price): string =>
    '<div class="hw-car"><div class="hw-car__art"><svg viewBox="0 0 210 100">' . $svg . '</svg></div>'
    . '<div class="hw-car__detail"><small>' . sdHwE($meta) . '</small><strong>' . sdHwE($name) . '</strong>' . sdRand($price) . '</div></div>';
$storefront = sdHwBrowser('salesdesk.co.za/urban-auto',
    '<div class="hw-mock__head hw-mock__head--lg"><strong>Urban Auto</strong><span>Browse cars <i class="fa-solid fa-bars" aria-hidden="true"></i></span></div>'
    . '<div class="hw-store__banner"><strong>Find your next car.</strong><p>Discover quality vehicles from dealerships.</p></div>'
    . '<div class="hw-store__cars">'
    . $car('<ellipse class="hw-svg-shadow" cx="105" cy="83" rx="91" ry="7"/><path class="hw-svg-body" d="M18 66L23 49L54 44L77 23Q112 15 144 24L169 46L190 52L196 73L17 73Z"/><path class="hw-svg-glass" d="M61 43L82 27L113 25L114 43ZM120 25L141 29L157 43H120Z"/><path class="hw-svg-light" d="M26 51L44 51L42 58H24M178 52L191 56L192 61H177"/><circle class="hw-svg-tyre" cx="54" cy="73" r="17"/><circle class="hw-svg-rim" cx="54" cy="73" r="9"/><circle class="hw-svg-tyre" cx="160" cy="73" r="17"/><circle class="hw-svg-rim" cx="160" cy="73" r="9"/>', '2022 · Hatchback', 'Volkswagen Polo', 219900)
    . $car('<ellipse class="hw-svg-shadow" cx="105" cy="83" rx="91" ry="7"/><path class="hw-svg-body hw-svg-body--dark" d="M15 70L20 46L48 41L66 20H147L170 43L191 49L197 74H15Z"/><path class="hw-svg-glass hw-svg-glass--light" d="M53 40L70 24H109V40ZM115 24H143L159 40H115Z"/><path class="hw-svg-light" d="M23 48H40V55H22M180 49L193 53V59H180"/><circle class="hw-svg-tyre" cx="50" cy="73" r="17"/><circle class="hw-svg-rim" cx="50" cy="73" r="9"/><circle class="hw-svg-tyre" cx="160" cy="73" r="17"/><circle class="hw-svg-rim" cx="160" cy="73" r="9"/>', '2023 · SUV', 'Toyota Corolla Cross', 329900)
    . '</div>');

$workspace = sdHwCard(['bodyHtml' =>
    '<div class="hw-eyebrow">Your broker workspace · Preview</div><h3>Good morning, Urban Auto</h3>'
    . sdHwMetrics([['Active listings', '248'], ['Buyer enquiries', '36']])
    . sdHwToast('coins', 'green', 'Listing earnings', 'Illustrative activity', sdRand(124))
    . sdHwToast('chart-line', '', 'Sales commissions', 'Illustrative activity', sdRand(6300))]);

ob_start();
?>
<div class="hw-page">

<?= sdHwHero([
    'eyebrow'    => 'For brokers',
    'title'      => "Your marketplace.\nYour audience.\n*Your business.*",
    'sub'        => 'Build your own automotive marketplace using inventory from participating dealerships across South Africa. Earn through paid vehicle listings, sales commissions, or both — without owning a single vehicle.',
    'actions'    => [['Create your SalesDesk', '/auth/register', 'accent', true], ['Explore plans', '#plans', 'ghost']],
    'checks'     => ['No stock', 'No premises', 'No employees'],
    'visualHtml' => $storefront . sdHwToast('chart-line', 'green', 'Paid listing received', 'Illustrative broker activity', '+ ' . $listingNetTxt),
]) ?>

<?= sdHwStrip([['store', 'Your own branded storefront'], ['building', 'Multiple dealerships'], ['coins', 'Two earning models'], ['location-dot', 'Built for South Africa']]) ?>

<?= sdHwSection(
    sdHwHead('The earning models', 'Two ways to earn. One marketplace.', 'Choose how you monetise your SalesDesk, based on your membership plan.')
    . sdHwGrid([
        sdHwCard(['tag' => 'Performance-based', 'icon' => 'chart-line', 'title' => 'Sales commissions',
            'text'  => 'Select vehicles from participating dealerships, promote them to your audience and earn commission when a sale is successfully completed.',
            'ticks' => ['No subscription required on the free plan', 'Choose your own inventory', 'Earn on completed sales']]),
        sdHwCard(['tag' => 'Upfront revenue', 'icon' => 'coins', 'tone' => 'green', 'title' => 'Paid listings',
            'text'  => 'Monetise your marketplace by allowing dealerships and sales executives to pay to feature their vehicles on your SalesDesk.',
            'ticks' => ['Upfront listing earnings', 'Receive inventory directly', 'No completed sale required']]),
    ]),
    '', 'models') ?>

<?= sdHwSection(sdHwSplit(
    sdHwIntro('Your marketplace, your brand', 'Build something that’s yours.',
        ['Your SalesDesk is your own automotive storefront. Bring together vehicles from participating dealerships and give your audience one place to browse, enquire and discover their next car.'],
        sdHwFeatures([
            ['id-card', 'Your own identity', 'Build a recognisable automotive presence.'],
            ['car-side', 'Inventory without ownership', 'Access and showcase participating dealer stock.'],
            ['gauge', 'One central workspace', 'Manage listings, leads and earnings.'],
        ])),
    $workspace
), 'soft') ?>

<?= sdHwSection(
    sdHwHead('How it works', "Start with a marketplace.\nChoose how you earn.")
    . sdHwStepBox('Create your SalesDesk', 'Set up your branded marketplace and select a plan.')
    . sdHwConnector()
    . sdHwGrid([
        sdHwSteps('01 / Sales commissions', [
            ['Select vehicles', 'Choose from available dealership stock.'],
            ['Promote vehicles', 'Advertise your desk and its cars to generate buyer enquiries.'],
            ['Completed sale', 'The dealership completes the transaction.'],
            ['Earn commission', 'Receive commission on qualifying completed sales.'],
        ]),
        sdHwSteps('02 / Paid listings', [
            ['Receive listings', 'Dealerships and sales executives submit vehicles.'],
            ['Publish vehicles', 'Feature inventory on your marketplace.'],
            ['Earn upfront', 'Earn from qualifying paid listings without waiting for a sale.'],
            ['Grow your reach', 'Build an audience and attract more paid listings.'],
        ], 'green'),
    ]),
    '', 'process') ?>

<?php ob_start(); ?>
<div class="hw-calc" data-hw-calc="earnings" data-fee="<?= (int) $fee ?>" data-listing-net="<?= (int) $listingNet ?>">
  <div>
    <div class="hw-tabs" role="group" aria-label="Earning model">
      <button type="button" data-mode="listing" aria-pressed="false">Paid listings</button>
      <button type="button" data-mode="commission" aria-pressed="false">Commission</button>
      <button type="button" data-mode="both" aria-pressed="true" class="is-active">Both</button>
    </div>
    <div data-hw-group="listing">
      <div class="hw-control">
        <label for="hwCars">Paid listings per month <output data-hw-out="cars" for="hwCars"><?= $num($calc['cars']) ?></output></label>
        <input id="hwCars" data-hw-in="cars" type="range" min="0" max="<?= (int) $proMaxCars ?>" step="100" value="<?= $calc['cars'] ?>">
      </div>
      <div class="hw-control">
        <label for="hwPlan">Monthly membership cost (R) <input id="hwPlan" data-hw-in="plan" type="number" min="0" step="1" inputmode="numeric" value="<?= $calc['plan'] ?>"></label>
      </div>
    </div>
    <div data-hw-group="commission">
      <div class="hw-control">
        <label for="hwDeals">Completed sales per month <output data-hw-out="deals" for="hwDeals"><?= $calc['deals'] ?></output></label>
        <input id="hwDeals" data-hw-in="deals" type="range" min="0" max="20" step="1" value="<?= $calc['deals'] ?>">
      </div>
      <div class="hw-control">
        <label for="hwComm">Average commission per sale <output data-hw-out="comm" for="hwComm"><?= sdRand($calc['commission']) ?></output></label>
        <input id="hwComm" data-hw-in="comm" type="range" min="500" max="15000" step="500" value="<?= $calc['commission'] ?>">
      </div>
    </div>
    <?= sdHwNote('Illustrative: paid listings at the ' . sdHwE($pro) . ' price of ' . $listingTxt . ' a car per 30 days (' . sdHwE($elite) . ' brokers set their own), less SalesDesk’s ' . (int) $listingFee . '% fee; commission less the ' . (int) $fee . '% platform fee. Dealers choose which desks get paid listings, and set the commission on each car.') ?>
  </div>
  <div class="hw-result" aria-live="polite">
    <p>Estimated monthly earnings</p>
    <div class="hw-amount" data-hw-out="total"><?= sdRand($calcTotal) ?></div>
    <div class="hw-result__row" data-hw-group="listing"><span>Paid listing revenue</span><strong data-hw-out="listing"><?= sdRand($calcListing) ?></strong></div>
    <div class="hw-result__row" data-hw-group="commission"><span>Net sales commission</span><strong data-hw-out="sales"><?= sdRand($calcSales) ?></strong></div>
    <div class="hw-result__row" data-hw-group="listing"><span>Membership cost</span><strong data-hw-out="plan">− <?= sdRand($calc['plan']) ?></strong></div>
    <div class="hw-bar" aria-hidden="true"><span class="hw-bar__a" data-hw-bar="a"></span><span class="hw-bar__b" data-hw-bar="b"></span></div>
    <p class="hw-legend"><span class="hw-legend__a">Listings</span><span class="hw-legend__b">Commissions</span> · Earnings not guaranteed.</p>
  </div>
</div>
<?php $calcHtml = ob_get_clean(); ?>
<?= sdHwSection(sdHwHead('Earning potential', 'What could your SalesDesk earn?', 'Explore illustrative monthly earnings from listings and commissions.') . $calcHtml, 'soft', 'calculator') ?>

<?= sdHwSection(sdHwSplit(
    sdHwIntro('Commercial partnerships', 'Turn your influence into a business.', [
        'Your audience is valuable. SalesDesk gives you the infrastructure to turn that value into commercial opportunities.',
        'Connect with dealerships and automotive sales professionals looking to reach new customers. Attract paid vehicle listings, generate leads, earn commissions and unlock potential automotive brand partnership opportunities.',
    ], sdHwButton('Build your marketplace', '/auth/register', 'accent', true)),
    sdHwCard(['title' => "You build the audience.\nWe provide the infrastructure.", 'bodyHtml' => sdHwFeatures([
        ['users', 'Audience', 'Build trust and grow your reach.'],
        ['share-nodes', 'Distribution', 'Connect inventory with potential buyers.'],
        ['coins', 'Monetisation', 'Turn qualifying activity into earnings.', 'green'],
    ], true)])
), 'dark') ?>

<?= sdHwSection(
    sdHwHead('Who it’s for', 'Built for people who connect people.')
    . sdHwProfiles([
        ['bullhorn', 'Content creators', 'Monetise your community and automotive content.'],
        ['chart-line', 'Independent brokers', 'Build a business around leads and listings.'],
        ['car-side', 'Car enthusiasts', 'Turn your passion for cars into opportunity.'],
        ['building', 'Established businesses', 'Add automotive distribution to your existing reach.'],
    ])) ?>

<?= sdHwSection(
    sdHwHead('Membership', 'A plan for every stage.', 'Start with commissions or unlock paid listing opportunities with eligible membership tiers.')
    . sdHwPlans($plans, $cardLines, ['role' => $role, 'cat' => $cat, 'myCode' => $myCode, 'taglines' => $cardTaglines])
    . sdHwNote('Prices exclude VAT. <a href="/pricing#brokers">Compare every plan on the pricing page</a>.', true),
    'soft', 'plans') ?>

<?= sdHwSection(
    sdHwHead('Transparency', 'Know where your earnings come from.', 'Keep track of listing activity, buyer enquiries and qualifying sales from your broker workspace.')
    . sdHwGrid([
        sdHwCard(['icon' => 'list-check', 'title' => 'Listing payment tracking', 'text' => 'View paid listing activity and the earnings associated with qualifying placements.']),
        sdHwCard(['icon' => 'circle-check', 'tone' => 'green', 'title' => 'Lead and commission tracking', 'text' => 'Follow buyer enquiries and qualifying sales attributed to your marketplace.']),
    ])) ?>

<?= sdHwSection(sdHwHead('Questions & answers', 'Frequently asked questions') . sdHwFaq($faqs), 'soft', 'faq') ?>

<?= sdHwCta("Build your marketplace.\nGrow your audience. Monetise your reach.", 'Your automotive business starts with a SalesDesk.', 'Create your SalesDesk', '/auth/register') ?>

</div><!-- /hw-page -->
<?php
$extraCss = sdHwCss();
$extraJs  = ['/assets/js/how-it-works.js'];

$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
