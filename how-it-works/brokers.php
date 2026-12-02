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
 * Styles: assets/css/how-it-works-brokers.css · Script: assets/js/how-it-works-brokers.js (calculator).
 * No auth required.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/visitor.php';
require_once '../includes/functions.php';
require_once '../includes/session.php';
require_once '../includes/assets.php';   // sdAsset()

applyCachePolicy('public');
$visitor = initVisitorSession();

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

ob_start();
?>

<div class="hwb-page">

<!-- ═══ HERO ═══ -->
<div class="hwb-hero">
  <div class="hwb-wrap hwb-hero__grid">
    <div>
      <div class="hwb-eyebrow">For brokers</div>
      <h1>Your marketplace.<br>Your audience.<br><span class="hwb-hl">Your business.</span></h1>
      <p class="hwb-hero__sub">Build your own automotive marketplace using inventory from participating dealerships across South Africa. Earn through paid vehicle listings, sales commissions, or both — without owning a single vehicle.</p>
      <div class="hwb-actions">
        <a class="pub-btn pub-btn-accent" href="/auth/register">Create your SalesDesk <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        <a class="pub-btn pub-btn-ghost" href="#plans">Explore plans</a>
      </div>
      <div class="hwb-checks">
        <span><i class="fa-solid fa-check" aria-hidden="true"></i> No stock</span>
        <span><i class="fa-solid fa-check" aria-hidden="true"></i> No premises</span>
        <span><i class="fa-solid fa-check" aria-hidden="true"></i> No employees</span>
      </div>
    </div>

    <div class="hwb-hero__visual" aria-hidden="true">
      <div class="hwb-browser">
        <div class="hwb-browser__bar"><span class="hwb-browser__dot"></span><span class="hwb-browser__dot"></span><span class="hwb-browser__dot"></span><span class="hwb-browser__url">salesdesk.co.za/urban-auto</span></div>
        <div class="hwb-store">
          <div class="hwb-store__head"><strong>Urban Auto</strong><span>Browse cars <i class="fa-solid fa-bars"></i></span></div>
          <div class="hwb-store__banner"><strong>Find your next car.</strong><p>Discover quality vehicles from dealerships.</p></div>
          <div class="hwb-store__cars">
            <div class="hwb-car">
              <div class="hwb-car__art"><svg viewBox="0 0 210 100"><ellipse class="hwb-svg-shadow" cx="105" cy="83" rx="91" ry="7"/><path class="hwb-svg-body" d="M18 66L23 49L54 44L77 23Q112 15 144 24L169 46L190 52L196 73L17 73Z"/><path class="hwb-svg-glass" d="M61 43L82 27L113 25L114 43ZM120 25L141 29L157 43H120Z"/><path class="hwb-svg-light" d="M26 51L44 51L42 58H24M178 52L191 56L192 61H177"/><circle class="hwb-svg-tyre" cx="54" cy="73" r="17"/><circle class="hwb-svg-rim" cx="54" cy="73" r="9"/><circle class="hwb-svg-tyre" cx="160" cy="73" r="17"/><circle class="hwb-svg-rim" cx="160" cy="73" r="9"/></svg></div>
              <div class="hwb-car__detail"><small>2022 · Hatchback</small><strong>Volkswagen Polo</strong><?= sdRand(219900) ?></div>
            </div>
            <div class="hwb-car">
              <div class="hwb-car__art"><svg viewBox="0 0 210 100"><ellipse class="hwb-svg-shadow" cx="105" cy="83" rx="91" ry="7"/><path class="hwb-svg-body hwb-svg-body--dark" d="M15 70L20 46L48 41L66 20H147L170 43L191 49L197 74H15Z"/><path class="hwb-svg-glass hwb-svg-glass--light" d="M53 40L70 24H109V40ZM115 24H143L159 40H115Z"/><path class="hwb-svg-light" d="M23 48H40V55H22M180 49L193 53V59H180"/><circle class="hwb-svg-tyre" cx="50" cy="73" r="17"/><circle class="hwb-svg-rim" cx="50" cy="73" r="9"/><circle class="hwb-svg-tyre" cx="160" cy="73" r="17"/><circle class="hwb-svg-rim" cx="160" cy="73" r="9"/></svg></div>
              <div class="hwb-car__detail"><small>2023 · SUV</small><strong>Toyota Corolla Cross</strong><?= sdRand(329900) ?></div>
            </div>
          </div>
        </div>
      </div>
      <div class="hwb-toast">
        <span class="hwb-icon hwb-icon--green"><i class="fa-solid fa-chart-line"></i></span>
        <div><strong>Paid listing received</strong><p>Illustrative broker activity</p></div>
        <b>+ <?= $listingNetTxt ?></b>
      </div>
    </div>
  </div>
</div>

<div class="hwb-strip">
  <div class="hwb-wrap">
    <span><i class="fa-solid fa-store" aria-hidden="true"></i> Your own branded storefront</span>
    <span><i class="fa-solid fa-building" aria-hidden="true"></i> Multiple dealerships</span>
    <span><i class="fa-solid fa-coins" aria-hidden="true"></i> Two earning models</span>
    <span><i class="fa-solid fa-location-dot" aria-hidden="true"></i> Built for South Africa</span>
  </div>
</div>

<!-- ═══ THE EARNING MODELS ═══ -->
<section class="hwb-section" id="models">
  <div class="hwb-wrap">
    <div class="hwb-center">
      <div class="hwb-eyebrow">The earning models</div>
      <h2>Two ways to earn. One marketplace.</h2>
      <p>Choose how you monetise your SalesDesk, based on your membership plan.</p>
    </div>
    <div class="hwb-grid2">
      <article class="hwb-panel">
        <span class="hwb-tag">Performance-based</span>
        <span class="hwb-icon"><i class="fa-solid fa-chart-line" aria-hidden="true"></i></span>
        <h3>Sales commissions</h3>
        <p>Select vehicles from participating dealerships, promote them to your audience and earn commission when a sale is successfully completed.</p>
        <ul class="hwb-ticks">
          <li>No subscription required on the free plan</li>
          <li>Choose your own inventory</li>
          <li>Earn on completed sales</li>
        </ul>
      </article>
      <article class="hwb-panel">
        <span class="hwb-tag">Upfront revenue</span>
        <span class="hwb-icon hwb-icon--green"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
        <h3>Paid listings</h3>
        <p>Monetise your marketplace by allowing dealerships and sales executives to pay to feature their vehicles on your SalesDesk.</p>
        <ul class="hwb-ticks">
          <li>Upfront listing earnings</li>
          <li>Receive inventory directly</li>
          <li>No completed sale required</li>
        </ul>
      </article>
    </div>
  </div>
</section>

<!-- ═══ YOUR MARKETPLACE, YOUR BRAND ═══ -->
<section class="hwb-section hwb-soft">
  <div class="hwb-wrap hwb-split">
    <div>
      <div class="hwb-eyebrow">Your marketplace, your brand</div>
      <h2>Build something that’s yours.</h2>
      <p class="hwb-split__lead">Your SalesDesk is your own automotive storefront. Bring together vehicles from participating dealerships and give your audience one place to browse, enquire and discover their next car.</p>
      <div class="hwb-features">
        <div class="hwb-feature"><span class="hwb-icon"><i class="fa-solid fa-id-card" aria-hidden="true"></i></span><div><strong>Your own identity</strong><p>Build a recognisable automotive presence.</p></div></div>
        <div class="hwb-feature"><span class="hwb-icon"><i class="fa-solid fa-car-side" aria-hidden="true"></i></span><div><strong>Inventory without ownership</strong><p>Access and showcase participating dealer stock.</p></div></div>
        <div class="hwb-feature"><span class="hwb-icon"><i class="fa-solid fa-gauge" aria-hidden="true"></i></span><div><strong>One central workspace</strong><p>Manage listings, leads and earnings.</p></div></div>
      </div>
    </div>
    <div class="hwb-panel hwb-workspace" aria-label="Broker workspace preview (illustrative)">
      <div class="hwb-eyebrow">Your broker workspace · Preview</div>
      <h3>Good morning, Urban Auto</h3>
      <div class="hwb-workspace__stats">
        <div class="hwb-workspace__stat"><p>Active listings</p><strong>248</strong></div>
        <div class="hwb-workspace__stat"><p>Buyer enquiries</p><strong>36</strong></div>
      </div>
      <div class="hwb-toast">
        <span class="hwb-icon hwb-icon--green"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
        <div><strong>Listing earnings</strong><p>Illustrative activity</p></div>
        <b><?= sdRand(124) ?></b>
      </div>
      <div class="hwb-toast">
        <span class="hwb-icon"><i class="fa-solid fa-chart-line" aria-hidden="true"></i></span>
        <div><strong>Sales commissions</strong><p>Illustrative activity</p></div>
        <b><?= sdRand(6300) ?></b>
      </div>
    </div>
  </div>
</section>

<!-- ═══ HOW IT WORKS ═══ -->
<section class="hwb-section" id="process">
  <div class="hwb-wrap">
    <div class="hwb-center">
      <div class="hwb-eyebrow">How it works</div>
      <h2>Start with a marketplace.<br>Choose how you earn.</h2>
    </div>
    <div class="hwb-stephead"><strong>Create your SalesDesk</strong><p>Set up your branded marketplace and select a plan.</p></div>
    <div class="hwb-connector" aria-hidden="true"></div>
    <div class="hwb-grid2">
      <div class="hwb-steps">
        <div class="hwb-branch">01 / Sales commissions</div>
        <?php foreach ([
            ['Select vehicles', 'Choose from available dealership stock.'],
            ['Promote vehicles', 'Advertise your desk and its cars to generate buyer enquiries.'],
            ['Completed sale', 'The dealership completes the transaction.'],
            ['Earn commission', 'Receive commission on qualifying completed sales.'],
        ] as $i => [$t, $d]): ?>
        <div class="hwb-step"><span class="hwb-num"><?= $i + 1 ?></span><div><strong><?= $t ?></strong><p><?= $d ?></p></div></div>
        <?php endforeach; ?>
      </div>
      <div class="hwb-steps hwb-steps--green">
        <div class="hwb-branch">02 / Paid listings</div>
        <?php foreach ([
            ['Receive listings', 'Dealerships and sales executives submit vehicles.'],
            ['Publish vehicles', 'Feature inventory on your marketplace.'],
            ['Earn upfront', 'Earn from qualifying paid listings without waiting for a sale.'],
            ['Grow your reach', 'Build an audience and attract more paid listings.'],
        ] as $i => [$t, $d]): ?>
        <div class="hwb-step"><span class="hwb-num"><?= $i + 1 ?></span><div><strong><?= $t ?></strong><p><?= $d ?></p></div></div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</section>

<!-- ═══ EARNING POTENTIAL (calculator: assets/js/how-it-works-brokers.js) ═══ -->
<section class="hwb-section hwb-soft" id="calculator">
  <div class="hwb-wrap">
    <div class="hwb-center">
      <div class="hwb-eyebrow">Earning potential</div>
      <h2>What could your SalesDesk earn?</h2>
      <p>Explore illustrative monthly earnings from listings and commissions.</p>
    </div>
    <div class="hwb-calc" data-hwb-calc
         data-fee="<?= (int) $fee ?>" data-listing-net="<?= (int) $listingNet ?>">
      <div>
        <div class="hwb-tabs" role="group" aria-label="Earning model">
          <button type="button" data-mode="listing" aria-pressed="false">Paid listings</button>
          <button type="button" data-mode="commission" aria-pressed="false">Commission</button>
          <button type="button" data-mode="both" aria-pressed="true" class="is-active">Both</button>
        </div>
        <div data-hwb-group="listing">
          <div class="hwb-control">
            <label for="hwbCars">Paid listings per month <output id="hwbCarsOut" for="hwbCars"><?= $num($calc['cars']) ?></output></label>
            <input id="hwbCars" type="range" min="0" max="<?= (int) $proMaxCars ?>" step="100" value="<?= $calc['cars'] ?>">
          </div>
          <div class="hwb-control">
            <label for="hwbPlan">Monthly membership cost (R) <input id="hwbPlan" type="number" min="0" step="1" inputmode="numeric" value="<?= $calc['plan'] ?>"></label>
          </div>
        </div>
        <div data-hwb-group="commission">
          <div class="hwb-control">
            <label for="hwbDeals">Completed sales per month <output id="hwbDealsOut" for="hwbDeals"><?= $calc['deals'] ?></output></label>
            <input id="hwbDeals" type="range" min="0" max="20" step="1" value="<?= $calc['deals'] ?>">
          </div>
          <div class="hwb-control">
            <label for="hwbComm">Average commission per sale <output id="hwbCommOut" for="hwbComm"><?= sdRand($calc['commission']) ?></output></label>
            <input id="hwbComm" type="range" min="500" max="15000" step="500" value="<?= $calc['commission'] ?>">
          </div>
        </div>
        <p class="hwb-note">Illustrative: paid listings at the <?= htmlspecialchars($pro) ?> price of <?= $listingTxt ?> a car per 30 days (<?= htmlspecialchars($elite) ?> brokers set their own), less SalesDesk’s <?= (int) $listingFee ?>% fee; commission less the <?= (int) $fee ?>% platform fee. Dealers choose which desks get paid listings, and set the commission on each car.</p>
      </div>
      <div class="hwb-result" aria-live="polite">
        <p>Estimated monthly earnings</p>
        <div class="hwb-amount" id="hwbTotal"><?= sdRand($calcTotal) ?></div>
        <div class="hwb-result__row" data-hwb-group="listing"><span>Paid listing revenue</span><strong id="hwbListingTotal"><?= sdRand($calcListing) ?></strong></div>
        <div class="hwb-result__row" data-hwb-group="commission"><span>Net sales commission</span><strong id="hwbSalesTotal"><?= sdRand($calcSales) ?></strong></div>
        <div class="hwb-result__row" data-hwb-group="listing"><span>Membership cost</span><strong id="hwbPlanTotal">− <?= sdRand($calc['plan']) ?></strong></div>
        <div class="hwb-bar" aria-hidden="true"><span class="hwb-bar__listing" id="hwbListingBar"></span><span class="hwb-bar__sales" id="hwbSalesBar"></span></div>
        <p class="hwb-legend"><span class="hwb-legend__listing">Listings</span><span class="hwb-legend__sales">Commissions</span> · Earnings not guaranteed.</p>
      </div>
    </div>
  </div>
</section>

<!-- ═══ COMMERCIAL PARTNERSHIPS ═══ -->
<section class="hwb-section hwb-dark">
  <div class="hwb-wrap hwb-split">
    <div>
      <div class="hwb-eyebrow">Commercial partnerships</div>
      <h2>Turn your influence into a business.</h2>
      <p class="hwb-split__lead">Your audience is valuable. SalesDesk gives you the infrastructure to turn that value into commercial opportunities.</p>
      <p class="hwb-split__lead">Connect with dealerships and automotive sales professionals looking to reach new customers. Attract paid vehicle listings, generate leads, earn commissions and unlock potential automotive brand partnership opportunities.</p>
      <a class="pub-btn pub-btn-accent" href="/auth/register">Build your marketplace <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
    </div>
    <div class="hwb-panel">
      <h3>You build the audience.<br>We provide the infrastructure.</h3>
      <div class="hwb-features hwb-features--spaced">
        <div class="hwb-feature"><span class="hwb-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span><div><strong>Audience</strong><p>Build trust and grow your reach.</p></div></div>
        <div class="hwb-feature"><span class="hwb-icon"><i class="fa-solid fa-share-nodes" aria-hidden="true"></i></span><div><strong>Distribution</strong><p>Connect inventory with potential buyers.</p></div></div>
        <div class="hwb-feature"><span class="hwb-icon hwb-icon--green"><i class="fa-solid fa-coins" aria-hidden="true"></i></span><div><strong>Monetisation</strong><p>Turn qualifying activity into earnings.</p></div></div>
      </div>
    </div>
  </div>
</section>

<!-- ═══ WHO IT'S FOR ═══ -->
<section class="hwb-section">
  <div class="hwb-wrap">
    <div class="hwb-center">
      <div class="hwb-eyebrow">Who it’s for</div>
      <h2>Built for people who connect people.</h2>
    </div>
    <div class="hwb-profiles">
      <?php foreach ([
          ['fa-bullhorn',   'Content creators',       'Monetise your community and automotive content.'],
          ['fa-chart-line', 'Independent brokers',    'Build a business around leads and listings.'],
          ['fa-car-side',   'Car enthusiasts',        'Turn your passion for cars into opportunity.'],
          ['fa-building',   'Established businesses', 'Add automotive distribution to your existing reach.'],
      ] as [$icon, $t, $d]): ?>
      <div class="hwb-panel hwb-profile"><span class="hwb-icon"><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i></span><h3><?= $t ?></h3><p><?= $d ?></p></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ═══ MEMBERSHIP (live from Admin → Plans) ═══ -->
<section class="hwb-section hwb-soft" id="plans">
  <div class="hwb-wrap">
    <div class="hwb-center">
      <div class="hwb-eyebrow">Membership</div>
      <h2>A plan for every stage.</h2>
      <p>Start with commissions or unlock paid listing opportunities with eligible membership tiers.</p>
    </div>
    <?php if ($plans): ?>
    <div class="hwb-plans hwb-plans--<?= count($plans) ?>">
      <?php foreach ($plans as $p):
          $cta = sdPricingCta($p, $role, $cat);
          $label = $role === ''
              ? ($p['is_free'] ? 'Get started' : 'Get ' . $p['name'])
              : $cta['label'];
      ?>
      <div class="hwb-panel hwb-plan<?= $p['featured'] ? ' hwb-plan--featured' : '' ?>">
        <?php if ($role === 'broker' && (sdAccountPlan('broker', (int) $_SESSION['user_id'])['code'] ?? '') === $p['code']): ?>
        <span class="hwb-tag hwb-tag--mine">Your plan</span>
        <?php elseif ($p['featured']): ?>
        <span class="hwb-tag hwb-tag--accent">Most popular</span>
        <?php endif; ?>
        <h3><?= htmlspecialchars($p['name']) ?></h3>
        <div class="hwb-plan__price"><strong><?= htmlspecialchars($p['price_text']) ?></strong><?= $p['is_free'] ? '' : '<span>' . htmlspecialchars($p['per_text']) . '</span>' ?></div>
        <p><?= htmlspecialchars($cardTaglines[$p['code']] ?? (string) ($p['tagline'] ?? '')) ?></p>
        <ul class="hwb-ticks">
          <?php foreach ($cardLines($p) as $line): ?>
          <li><?= htmlspecialchars($line) ?></li>
          <?php endforeach; ?>
        </ul>
        <a class="pub-btn pub-btn-full <?= $p['featured'] ? 'pub-btn-accent' : 'pub-btn-ghost' ?>" href="<?= htmlspecialchars($cta['href']) ?>"><?= htmlspecialchars($label) ?></a>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="hwb-note hwb-note--center">Prices exclude VAT. <a href="/pricing#brokers">Compare every plan on the pricing page</a>.</p>
  </div>
</section>

<!-- ═══ TRANSPARENCY ═══ -->
<section class="hwb-section">
  <div class="hwb-wrap">
    <div class="hwb-center">
      <div class="hwb-eyebrow">Transparency</div>
      <h2>Know where your earnings come from.</h2>
      <p>Keep track of listing activity, buyer enquiries and qualifying sales from your broker workspace.</p>
    </div>
    <div class="hwb-grid2">
      <div class="hwb-panel"><span class="hwb-icon"><i class="fa-solid fa-list-check" aria-hidden="true"></i></span><h3>Listing payment tracking</h3><p>View paid listing activity and the earnings associated with qualifying placements.</p></div>
      <div class="hwb-panel"><span class="hwb-icon hwb-icon--green"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span><h3>Lead and commission tracking</h3><p>Follow buyer enquiries and qualifying sales attributed to your marketplace.</p></div>
    </div>
  </div>
</section>

<!-- ═══ FAQ ═══ -->
<section class="hwb-section hwb-soft" id="faq">
  <div class="hwb-wrap">
    <div class="hwb-center">
      <div class="hwb-eyebrow">Questions &amp; answers</div>
      <h2>Frequently asked questions</h2>
    </div>
    <div class="hwb-faq">
      <?php $faqItems = $faqs; $faqAnswerHtml = true; require __DIR__ . '/../views/partials/faq.php'; ?>
    </div>
  </div>
</section>

<!-- ═══ CTA ═══ -->
<section class="hwb-section hwb-dark hwb-cta">
  <div class="hwb-wrap">
    <h2>Build your marketplace.<br>Grow your audience. Monetise your reach.</h2>
    <p>Your automotive business starts with a SalesDesk.</p>
    <a class="pub-btn pub-btn-accent pub-btn-lg" href="/auth/register">Create your SalesDesk <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
  </div>
</section>

</div><!-- /hwb-page -->

<?php
$extraCss = '<link rel="stylesheet" href="' . htmlspecialchars(sdAsset('/assets/css/how-it-works-brokers.css')) . '">';
$extraJs  = ['/assets/js/how-it-works-brokers.js'];

$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
