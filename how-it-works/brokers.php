<?php
/**
 * SalesDesk — How It Works: Auto Brokers / Promoters
 * Route: /how-it-works/brokers
 *
 * Repositioned pitch (v2): SalesDesk as your own vehicle marketplace —
 * "own a marketplace without owning a vehicle" — rather than a plain
 * commission/affiliate explainer.
 *
 * Paid distribution (push fees): the "Get paid for your reach" section, the
 * calculator's Push fees tab and the push FAQs show once Elite is ticked
 * "Offered" in Admin → Plans (sdPricingPushFacts()['live']).
 *
 * Styles: assets/css/how-it-works-brokers.css · Script: assets/js/how-it-works-brokers.js
 * No auth required. Wired into layout-public.php (nav + real site footer).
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
$ogTitle       = 'Own a Vehicle Marketplace — Without Owning a Vehicle | SalesDesk';
$ogDescription = 'Build your own automotive business using inventory from verified dealerships across South Africa. No stock, no premises, no employees, no capital — just your network.';
$canonicalUrl  = (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . '/how-it-works/brokers';
$layoutVariant  = 'wide';
$showBreadcrumb = true;
$breadcrumbs    = [
    ['How It Works', null],
    ['For Brokers',  null],
];

$defaultFee = 10;
$pricingLine = 'Free';            // Pricing page: "Free plan, or Pro from R99/month (optional)"
$freeCars    = null;              // Free plan's desk-car limit (brokers)
$push        = ['live' => false]; // paid distribution launch copy (sdPricingPushFacts())
$pushPlans   = [];                // broker plans that receive pushes, for the reach section
try {
    require_once '../includes/database.php';
    require_once '../includes/functions.php';
    $defaultFee = getPlatformConfigInt('platform_fee_percent', 10);
    // Live plan catalogue (Admin → Plans) — see includes/pricing.php.
    require_once '../includes/pricing.php';
    $pricingCat  = sdPricingCatalogue();
    $defaultFee  = $pricingCat['fee_percent'];
    $pricingLine = sdPricingSummaryLine($pricingCat, 'broker');
    $freeCars    = sdPricingFreeLimit($pricingCat, 'broker', 'max_desk_cars');
    $paidPlan    = $pricingCat['audiences']['broker']['from_paid'] ?? null;
    $push        = sdPricingPushFacts($pricingCat);
    if ($push['live']) {
        foreach ($pricingCat['audiences']['broker']['plans'] as $p) {
            if (!empty($p['cells']['max_pushed_cars']['on'])) {
                $pushPlans[] = $p;
            }
        }
    }
} catch (Throwable) {}
$paidPlan = $paidPlan ?? null;

ob_start();
?>

<div class="bpv2-page">

<!-- ═══════════════════════════════════════════════════════
     HERO — row on desktop (text left / storefront right),
     stacks to a column on tablet and mobile.
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-hero">
  <div class="bpv2-wrap">
    <div class="bpv2-hero-grid">

      <div class="bpv2-hero-copy">
        <div class="bpv2-eyebrow"><span class="bpv2-dot"></span>Build your own automotive business</div>
        <h1>Own a vehicle marketplace. Without owning <em>a single vehicle.</em></h1>
        <p class="bpv2-hero-sub">
          Build your own automotive business using inventory from verified dealerships across South Africa. You build the audience, the brand, and the reputation. We provide the inventory and the technology behind it.
        </p>

        <div class="bpv2-build-strip">
          <span>No <b>stock</b></span>
          <span>No <b>premises</b></span>
          <span>No <b>employees</b></span>
          <span>No <b>capital</b></span>
        </div>

        <div class="bpv2-hero-actions">
          <a href="/auth/register" class="bpv2-btn bpv2-btn-primary">
            <i class="fa-solid fa-rocket"></i> Create my free SalesDesk
          </a>
          <a href="/cars-for-sale/" class="bpv2-btn bpv2-btn-ghost">
            Browse available cars
          </a>
        </div>
      </div>

      <div class="bpv2-hero-visual">
        <div class="bpv2-stage">
          <svg viewBox="0 0 880 500" xmlns="http://www.w3.org/2000/svg">
            <!-- source dealership nodes on the left -->
            <g font-family="IBM Plex Mono, monospace" font-size="12" fill="rgba(255,255,255,0.55)">
              <rect x="20" y="80" width="150" height="42" rx="8" fill="rgba(255,255,255,0.05)" stroke="rgba(255,255,255,0.14)"/>
              <text x="38" y="105">Dealership A</text>

              <rect x="20" y="175" width="150" height="42" rx="8" fill="rgba(255,255,255,0.05)" stroke="rgba(255,255,255,0.14)"/>
              <text x="38" y="200">Dealership B</text>

              <rect x="20" y="270" width="150" height="42" rx="8" fill="rgba(255,255,255,0.05)" stroke="rgba(255,255,255,0.14)"/>
              <text x="38" y="295">Dealership C</text>

              <rect x="20" y="365" width="150" height="42" rx="8" fill="rgba(255,255,255,0.05)" stroke="rgba(255,255,255,0.14)"/>
              <text x="38" y="390">+ hundreds more</text>
            </g>

            <!-- feed lines converging -->
            <g stroke="#F2A93B" stroke-width="1.3" opacity="0.4" fill="none">
              <path d="M170,101 C 260,101 260,220 330,228"/>
              <path d="M170,196 C 260,196 260,224 330,228"/>
              <path d="M170,291 C 260,291 260,232 330,228"/>
              <path d="M170,386 C 260,386 260,238 330,228"/>
            </g>

            <!-- browser storefront -->
            <g>
              <rect x="330" y="70" width="530" height="345" rx="14" fill="#141F33" stroke="#F2A93B" stroke-width="1.5"/>
              <rect x="330" y="70" width="530" height="36" rx="14" fill="#0B1220"/>
              <circle cx="352" cy="88" r="4.5" fill="#EF5B5B"/>
              <circle cx="368" cy="88" r="4.5" fill="#F2A93B"/>
              <circle cx="384" cy="88" r="4.5" fill="#39C56A"/>
              <rect x="410" y="80" width="290" height="16" rx="7" fill="rgba(255,255,255,0.08)"/>
              <text x="420" y="92.5" font-family="IBM Plex Mono, monospace" font-size="11" fill="rgba(255,255,255,0.55)">salesdesk.co.za/yourname</text>

              <text x="352" y="138" font-family="Space Grotesk, sans-serif" font-size="18" font-weight="600" fill="#FFFFFF">Your Motors Marketplace</text>
              <text x="352" y="159" font-family="Inter, sans-serif" font-size="12" fill="rgba(255,255,255,0.5)">142 vehicles &middot; browse, filter, enquire</text>

              <!-- vehicle grid -->
              <g>
                <rect x="352" y="178" width="120" height="80" rx="8" fill="rgba(255,255,255,0.06)" stroke="rgba(255,255,255,0.1)"/>
                <rect x="363" y="189" width="98" height="38" rx="4" fill="#F2A93B" opacity="0.55"/>
                <rect x="363" y="235" width="76" height="8" rx="3" fill="rgba(255,255,255,0.4)"/>
                <rect x="363" y="247" width="48" height="7" rx="3" fill="rgba(255,255,255,0.25)"/>

                <rect x="484" y="178" width="120" height="80" rx="8" fill="rgba(255,255,255,0.06)" stroke="rgba(255,255,255,0.1)"/>
                <rect x="495" y="189" width="98" height="38" rx="4" fill="#F2A93B" opacity="0.4"/>
                <rect x="495" y="235" width="76" height="8" rx="3" fill="rgba(255,255,255,0.4)"/>
                <rect x="495" y="247" width="48" height="7" rx="3" fill="rgba(255,255,255,0.25)"/>

                <rect x="616" y="178" width="120" height="80" rx="8" fill="rgba(255,255,255,0.06)" stroke="rgba(255,255,255,0.1)"/>
                <rect x="627" y="189" width="98" height="38" rx="4" fill="#F2A93B" opacity="0.7"/>
                <rect x="627" y="235" width="76" height="8" rx="3" fill="rgba(255,255,255,0.4)"/>
                <rect x="627" y="247" width="48" height="7" rx="3" fill="rgba(255,255,255,0.25)"/>

                <rect x="352" y="272" width="120" height="80" rx="8" fill="rgba(255,255,255,0.06)" stroke="rgba(255,255,255,0.1)"/>
                <rect x="363" y="283" width="98" height="38" rx="4" fill="#F2A93B" opacity="0.5"/>
                <rect x="363" y="329" width="76" height="8" rx="3" fill="rgba(255,255,255,0.4)"/>
                <rect x="363" y="341" width="48" height="7" rx="3" fill="rgba(255,255,255,0.25)"/>

                <rect x="484" y="272" width="120" height="80" rx="8" fill="rgba(255,255,255,0.06)" stroke="rgba(255,255,255,0.1)"/>
                <rect x="495" y="283" width="98" height="38" rx="4" fill="#F2A93B" opacity="0.65"/>
                <rect x="495" y="329" width="76" height="8" rx="3" fill="rgba(255,255,255,0.4)"/>
                <rect x="495" y="341" width="48" height="7" rx="3" fill="rgba(255,255,255,0.25)"/>

                <rect x="616" y="272" width="120" height="80" rx="8" fill="rgba(255,255,255,0.06)" stroke="rgba(255,255,255,0.1)"/>
                <rect x="627" y="283" width="98" height="38" rx="4" fill="#F2A93B" opacity="0.45"/>
                <rect x="627" y="329" width="76" height="8" rx="3" fill="rgba(255,255,255,0.4)"/>
                <rect x="627" y="341" width="48" height="7" rx="3" fill="rgba(255,255,255,0.25)"/>
              </g>
            </g>
          </svg>
        </div>
      </div>

    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     MORE THAN COMMISSION
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-band">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker">More than commission</div>
    <h2>You're not becoming an affiliate. You're building a business.</h2>
    <p>Traditional vehicle sales require capital, premises, stock, and employees — millions to even get started. SalesDesk removes every one of those barriers, so you invest in relationships instead of inventory.</p>
    <div class="bpv2-barrier-grid">
      <div class="bpv2-barrier"><div class="bpv2-old">Invest in vehicles</div><div class="bpv2-new">Invest in relationships</div></div>
      <div class="bpv2-barrier"><div class="bpv2-old">Manage inventory</div><div class="bpv2-new">Choose which vehicles to feature</div></div>
      <div class="bpv2-barrier"><div class="bpv2-old">Pay overheads</div><div class="bpv2-new">Grow your audience</div></div>
      <div class="bpv2-barrier"><div class="bpv2-old">Chase a salary</div><div class="bpv2-new"><?= $push['live'] ? 'Earn on every sale, and on your reach' : 'Earn a commission per sale' ?></div></div>
    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     YOUR MARKETPLACE, YOUR BRAND
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section">
  <div class="bpv2-wrap">
    <div class="bpv2-split-grid">

      <div>
        <div class="bpv2-kicker-light">Your marketplace, your brand</div>
        <h2 class="bpv2-title">Not a referral link. A complete vehicle marketplace.</h2>
        <p class="bpv2-lead">To your customers, they're visiting your marketplace — not clicking an affiliate link. Every enquiry it generates belongs to you and is automatically attributed to your account.</p>
        <div class="bpv2-feature-grid">
          <div class="bpv2-feature"><svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/></svg><span>Browse hundreds of vehicles</span></div>
          <div class="bpv2-feature"><svg viewBox="0 0 24 24"><path d="M4 6h16M7 12h10M10 18h4"/></svg><span>Filter by make, model, price, location</span></div>
          <div class="bpv2-feature"><svg viewBox="0 0 24 24"><path d="M9 3v18M15 3v18"/><rect x="3" y="3" width="18" height="18" rx="2"/></svg><span>Compare listings side by side</span></div>
          <div class="bpv2-feature"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg><span>View full specifications and images</span></div>
          <div class="bpv2-feature"><svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg><span>Submit enquiries directly to dealerships</span></div>
          <div class="bpv2-feature"><svg viewBox="0 0 24 24"><path d="M12 2l3 6 6 1-4.5 4 1 6-5.5-3-5.5 3 1-6L4 9l6-1z"/></svg><span>Every lead attributed to you, automatically</span></div>
        </div>
      </div>

      <!-- Your brand illustration — a live storefront mockup, not a link -->
      <div class="bpv2-split-visual">
        <div class="bpv2-storefront-mock">
          <div class="bpv2-sf-browserbar">
            <span class="bpv2-sf-dot bpv2-sf-dot-r"></span>
            <span class="bpv2-sf-dot bpv2-sf-dot-a"></span>
            <span class="bpv2-sf-dot bpv2-sf-dot-g"></span>
            <span class="bpv2-sf-url">salesdesk.co.za/thembi</span>
          </div>
          <div class="bpv2-sf-hero">
            <div class="bpv2-sf-avatar">TN</div>
            <div class="bpv2-sf-name">Thembi's AutoDesk</div>
            <div class="bpv2-sf-loc">Johannesburg &middot; Gauteng</div>
            <div class="bpv2-sf-stats">
              <div><strong>8</strong><span>Active</span></div>
              <div><strong>142</strong><span>Views</span></div>
              <div><strong>3</strong><span>Closed</span></div>
            </div>
          </div>
          <div class="bpv2-sf-body">
            <div class="bpv2-sf-label">Available cars (8)</div>
            <div class="bpv2-sf-card">
              <div class="bpv2-sf-card-img"><i class="fa-solid fa-car-side"></i></div>
              <div class="bpv2-sf-card-body">
                <div class="bpv2-sf-card-name">2022 Toyota RAV4</div>
                <div class="bpv2-sf-card-price">R 549 900</div>
              </div>
            </div>
          </div>
        </div>
        <p class="bpv2-visual-caption">Illustrative — every SalesDesk gets its own branded URL, stats, and listings.</p>
      </div>

    </div>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     BUILD IT YOUR WAY
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Build your marketplace your way</div>
    <h2 class="bpv2-title">There's no single way to grow a SalesDesk.</h2>
    <p class="bpv2-lead">Some members build large social audiences. Others rely on professional relationships built over many years. SalesDesk doesn't dictate how you grow — it simply gives you the platform.</p>
    <div class="bpv2-chip-field">
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>Facebook</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>TikTok</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>Instagram</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>WhatsApp</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>LinkedIn</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>Your own website</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>Email newsletters</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>Existing clients</span>
      <span class="bpv2-chip"><span class="bpv2-chip-dot"></span>Community organisations</span>
      <span class="bpv2-chip bpv2-ghost">+ word of mouth</span>
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     HOW IT WORKS
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">How it works</div>
    <h2 class="bpv2-title">Six steps from sign-up to payout.</h2>
    <div class="bpv2-flow-list">
      <div class="bpv2-flow-step"><div class="bpv2-step-num">1</div><div class="bpv2-step-body"><strong>Create your free SalesDesk</strong><span>Your personal vehicle marketplace is live in minutes. Free to start, no setup cost, no inventory to purchase.</span></div></div>
      <div class="bpv2-flow-step"><div class="bpv2-step-num">2</div><div class="bpv2-step-body"><strong>Choose your inventory</strong><span>Browse vehicles from verified dealerships and select the listings that suit your audience. Commission is shown upfront on every listing.</span></div></div>
      <div class="bpv2-flow-step"><div class="bpv2-step-num">3</div><div class="bpv2-step-body"><strong>Build your marketplace</strong><span>Create collections, share vehicles, publish content, and grow your reputation as a trusted automotive marketplace.</span></div></div>
      <div class="bpv2-flow-step"><div class="bpv2-step-num">4</div><div class="bpv2-step-body"><strong>Generate enquiries</strong><span>When buyers enquire through your SalesDesk, every lead is securely attributed to your account from the first click.</span></div></div>
      <div class="bpv2-flow-step"><div class="bpv2-step-num">5</div><div class="bpv2-step-body"><strong>Dealership completes the sale</strong><span>They handle test drives, finance, trade-ins, delivery, and documentation. You focus on generating customers.</span></div></div>
      <div class="bpv2-flow-step"><div class="bpv2-step-num">6</div><div class="bpv2-step-body"><strong>Get paid</strong><span>Once the vehicle sells, your commission is processed. No chasing dealerships, no invoicing — everything is tracked within SalesDesk.</span></div></div>
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     WHY DIFFERENT
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Why SalesDesk is different</div>
    <h2 class="bpv2-title">Every traditional barrier, removed.</h2>
    <div class="bpv2-nb-grid">
      <div class="bpv2-nb-card"><span class="bpv2-nb-tag">No inventory</span><div class="bpv2-nb-title">Sell vehicles without owning them</div></div>
      <div class="bpv2-nb-card"><span class="bpv2-nb-tag">No dealership</span><div class="bpv2-nb-title">Operate entirely online, from anywhere</div></div>
      <div class="bpv2-nb-card"><span class="bpv2-nb-tag">No employees</span><div class="bpv2-nb-title">Build at your own pace</div></div>
      <div class="bpv2-nb-card"><span class="bpv2-nb-tag">No capital</span><div class="bpv2-nb-title">Start with your network and ambition</div></div>
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     SELL FOR THE NETWORKS YOU TRUST (brokers never own or create organisations)
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Business networks</div>
    <h2 class="bpv2-title">Sell for the dealerships and brands you trust.</h2>
    <p class="bpv2-lead">Dealerships and brands run their own broker networks on SalesDesk. Join the ones you sell for: VIP networks add perks such as network-only stock, a bonus on top of commission and a VIP badge on your desk. Joining a network never limits what else you can list — how many you can join depends on your plan (<a href="/pricing#brokers">see pricing</a>).</p>
    <div class="bpv2-team-diagram">
      <svg viewBox="0 0 520 160" xmlns="http://www.w3.org/2000/svg">
        <circle cx="60" cy="80" r="26" fill="#0B1220"/>
        <text x="60" y="84" text-anchor="middle" font-family="IBM Plex Mono, monospace" font-size="10" fill="#F2A93B">YOU</text>
        <g stroke="#F2A93B" stroke-width="1.3" opacity="0.45">
          <line x1="86" y1="80" x2="220" y2="30"/>
          <line x1="86" y1="80" x2="220" y2="80"/>
          <line x1="86" y1="80" x2="220" y2="130"/>
        </g>
        <g font-family="IBM Plex Mono, monospace" font-size="10.5" fill="#59616D">
          <circle cx="240" cy="30" r="16" fill="#F4F5F8" stroke="#E3E6EC"/>
          <text x="264" y="34">Dealer network</text>
          <circle cx="240" cy="80" r="16" fill="#F4F5F8" stroke="#E3E6EC"/>
          <text x="264" y="84">Brand network</text>
          <circle cx="240" cy="130" r="16" fill="#F4F5F8" stroke="#E3E6EC"/>
          <text x="264" y="134">Dealer network</text>
        </g>
        <g stroke="#F2A93B" stroke-width="1" opacity="0.3">
          <line x1="256" y1="30" x2="360" y2="15"/>
          <line x1="256" y1="30" x2="360" y2="45"/>
          <line x1="256" y1="130" x2="360" y2="115"/>
          <line x1="256" y1="130" x2="360" y2="145"/>
        </g>
        <g fill="#F2A93B" opacity="0.55">
          <circle cx="365" cy="15" r="4"/><circle cx="365" cy="45" r="4"/>
          <circle cx="365" cy="115" r="4"/><circle cx="365" cy="145" r="4"/>
          <circle cx="400" cy="80" r="4"/><circle cx="420" cy="60" r="3"/><circle cx="430" cy="100" r="3"/>
        </g>
      </svg>
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<?php if ($push['live']): ?>
<!-- ═══════════════════════════════════════════════════════
     GET PAID FOR YOUR REACH (paid distribution)
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section" id="push-fees">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Paid distribution</div>
    <h2 class="bpv2-title">Get paid for your reach, not only your sales.</h2>
    <p class="bpv2-lead">On <?= htmlspecialchars($push['receive_plans']) ?>, dealerships pay to put their cars on your desk. You earn for every 30 days a car stays on, whether or not it sells. Your own picks still earn commission as before.</p>

    <div class="bpv2-push-plans">
      <?php foreach ($pushPlans as $pp): ?>
      <div class="bpv2-push-plan">
        <div class="bpv2-push-plan-head">
          <span class="bpv2-push-plan-name"><?= htmlspecialchars($pp['name']) ?></span>
          <span class="bpv2-push-plan-price"><?= htmlspecialchars($pp['price_text'] . $pp['per_text']) ?></span>
        </div>
        <ul class="bpv2-push-plan-list">
          <?php foreach ($pp['features'] as $f): if (!in_array($f['key'], ['max_pushed_cars', 'max_push_dealers', 'push_control'], true)) continue; ?>
          <li><i class="fa-solid fa-check" aria-hidden="true"></i><span><?= htmlspecialchars($f['text']) ?></span></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="bpv2-push-facts">
      <div class="bpv2-push-fact"><strong>You keep <?= 100 - (int) $push['fee'] ?>%</strong><span><?= htmlspecialchars($push['net']) ?> of every <?= htmlspecialchars($push['price']) ?> push. SalesDesk’s fee is <?= (int) $push['fee'] ?>%, the same as on commission.</span></div>
      <div class="bpv2-push-fact"><strong>Paid monthly</strong><span>Into your own bank account once <?= htmlspecialchars($push['payout_min']) ?> or more is due. Less carries over to the next month.</span></div>
      <div class="bpv2-push-fact"><strong>Reach badges</strong><span>Silver, Gold and Platinum, from your verified followers and the leads your desk brings in. Dealers see your badge and numbers when they choose where to push.</span></div>
      <div class="bpv2-push-fact"><strong>No commission on pushes</strong><span>A pushed car earns no commission on the desk it was pushed to. The push fee is what it pays you.</span></div>
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<?php endif; ?>
<!-- ═══════════════════════════════════════════════════════
     WHAT YOU CAN EARN
     ═══════════════════════════════════════════════════════ -->
<?php /* Commission tab always; Push fees tab once paid distribution is live.
         Script: assets/js/how-it-works-brokers.js (reads data-fee / data-push-*). */ ?>
<section class="bpv2-section-tight">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Your potential return</div>
    <h2 class="bpv2-title bpv2-title-sm">See what you could earn.</h2>
    <p class="bpv2-lead bpv2-lead-calc">Move the sliders to match a real listing — the numbers update as you go.</p>

    <div class="bpv2-calc-card" data-bpv2-calc
         data-fee="<?= (int) $defaultFee ?>"
         <?php if ($push['live']): ?>data-push-fee="<?= (int) $push['fee'] ?>" data-push-price="<?= (int) SD_PUSH_FEE_CENTS ?>"<?php endif; ?>>

      <?php if ($push['live']): ?>
      <div class="bpv2-calc-toggle bpv2-calc-mode" role="radiogroup" aria-label="Earnings from">
        <label class="bpv2-calc-radio">
          <input type="radio" name="bpv2CalcMode" value="commission" checked> Commission on sales
        </label>
        <label class="bpv2-calc-radio">
          <input type="radio" name="bpv2CalcMode" value="push"> Push fees (<?= htmlspecialchars($push['receive_plans']) ?>)
        </label>
      </div>
      <?php endif; ?>

      <div data-bpv2-panel="commission">
        <div class="bpv2-calc-controls">
          <div class="bpv2-calc-field">
            <label for="bpv2CalcPrice">Car sale price</label>
            <input type="range" id="bpv2CalcPrice" min="50000" max="2000000" step="25000" value="350000">
            <div class="bpv2-calc-range-labels"><span>R50k</span><span>R2m</span></div>
            <div class="bpv2-calc-value" id="bpv2CalcPriceDisplay">R&nbsp;350&nbsp;000</div>
          </div>
          <div class="bpv2-calc-field">
            <label for="bpv2CalcComm">Commission rate</label>
            <input type="range" id="bpv2CalcComm" min="0.5" max="5" step="0.5" value="2.5">
            <div class="bpv2-calc-range-labels"><span>0.5%</span><span>5%</span></div>
            <div class="bpv2-calc-value" id="bpv2CalcCommDisplay">2.5%</div>
          </div>
        </div>

        <div class="bpv2-calc-toggle">
          <label class="bpv2-calc-radio">
            <input type="radio" name="bpv2CalcType" value="single" checked> Single deal
          </label>
          <label class="bpv2-calc-radio">
            <input type="radio" name="bpv2CalcType" value="monthly"> Monthly (<span id="bpv2DealsPerMonth">3</span> deals)
          </label>
        </div>

        <div class="bpv2-calc-deals-wrap" id="bpv2MonthlySliderWrap" hidden>
          <input type="range" id="bpv2CalcDeals" min="1" max="20" step="1" value="3" aria-label="Deals per month">
          <div class="bpv2-calc-range-labels"><span>1 deal</span><span>20 deals</span></div>
        </div>

        <div class="bpv2-calc-results">
          <div class="bpv2-calc-result">
            <span>Gross commission</span>
            <strong id="bpv2CalcGross">—</strong>
          </div>
          <div class="bpv2-calc-result">
            <span>Platform fee (<?= (int) $defaultFee ?>%)</span>
            <strong id="bpv2CalcFee" class="bpv2-calc-neg">—</strong>
          </div>
          <div class="bpv2-calc-result bpv2-calc-highlight">
            <span>You receive</span>
            <strong id="bpv2CalcNet">—</strong>
          </div>
        </div>
        <p class="bpv2-calc-note">Illustrative only. Actual commission is set by the dealer and varies per listing. EFT paid within 7 business days of deal confirmation.</p>
      </div>

      <?php if ($push['live']): ?>
      <div data-bpv2-panel="push" hidden>
        <div class="bpv2-calc-field bpv2-calc-field-wide">
          <label for="bpv2PushCars">Pushed cars on your desk</label>
          <input type="range" id="bpv2PushCars" min="100" max="25000" step="100" value="1000">
          <div class="bpv2-calc-range-labels"><span>100</span><span>25 000</span></div>
          <div class="bpv2-calc-value" id="bpv2PushCarsDisplay">1&nbsp;000 cars at <?= htmlspecialchars($push['price']) ?></div>
        </div>

        <div class="bpv2-calc-results">
          <div class="bpv2-calc-result">
            <span>Push fees per 30 days</span>
            <strong id="bpv2PushGross">—</strong>
          </div>
          <div class="bpv2-calc-result">
            <span>Platform fee (<?= (int) $push['fee'] ?>%)</span>
            <strong id="bpv2PushFee" class="bpv2-calc-neg">—</strong>
          </div>
          <div class="bpv2-calc-result bpv2-calc-highlight">
            <span>You receive</span>
            <strong id="bpv2PushNet">—</strong>
          </div>
        </div>
        <p class="bpv2-calc-note">Illustrative only, at the Pro price of <?= htmlspecialchars($push['price']) ?> a car per 30 days; <?= htmlspecialchars($push['elite']) ?> brokers set their own price. Dealers choose which desks to push to, so pushes aren’t guaranteed. Paid monthly once <?= htmlspecialchars($push['payout_min']) ?> or more is due.</p>
      </div>
      <?php endif; ?>
    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     WHAT IT COSTS
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section-tight">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">What it costs you</div>
    <table class="bpv2-cost-table">
      <tr><td class="bpv2-cost-label">Setup and registration</td><td class="bpv2-cost-val bpv2-green">Free</td></tr>
      <tr><td class="bpv2-cost-label">Monthly plan</td><td class="bpv2-cost-val bpv2-green"><?= htmlspecialchars($pricingLine) ?> — <a href="/pricing">see pricing</a></td></tr>
      <tr><td class="bpv2-cost-label">Stock or capital required</td><td class="bpv2-cost-val bpv2-green">None — you never own the vehicles</td></tr>
      <?php if ($push['live']): ?>
      <tr><td class="bpv2-cost-label">Platform fee</td><td class="bpv2-cost-val"><?= (int) $defaultFee ?>% of your commission at payout<?= (int) $push['fee'] === (int) $defaultFee ? ', and of push fees' : ', and ' . (int) $push['fee'] . '% of push fees' ?></td></tr>
      <tr><td class="bpv2-cost-label">Cost per lead that doesn't close</td><td class="bpv2-cost-val bpv2-green">R0 — you never pay for leads</td></tr>
      <?php else: ?>
      <tr><td class="bpv2-cost-label">Platform fee</td><td class="bpv2-cost-val"><?= $defaultFee ?>% deducted from your commission at payout</td></tr>
      <tr><td class="bpv2-cost-label">Cost per lead that doesn't close</td><td class="bpv2-cost-val bpv2-green">R0 — you only earn on concluded sales</td></tr>
      <?php endif; ?>
    </table>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     WHO IT'S FOR
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Who SalesDesk is for</div>
    <h2 class="bpv2-title">If people trust your recommendations, you already qualify.</h2>
    <div class="bpv2-who-grid">
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Insurance brokers</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Finance professionals</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Estate agents</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Fleet consultants</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Business owners</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Ex sales executives</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Influencers &amp; creators</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Community leaders</div></div>
      <div class="bpv2-who-chip"><div class="bpv2-w-name">Entrepreneurs</div></div>
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     PROTECTIONS
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section-tight">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Your commission is protected</div>
    <h2 class="bpv2-title bpv2-title-sm">Recognised from first enquiry to final payout.</h2>
    <div class="bpv2-trust-strip">
      <span class="bpv2-trust-pill"><svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>Attribution locked at first enquiry</span>
      <span class="bpv2-trust-pill"><svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>POPIA compliant</span>
      <span class="bpv2-trust-pill"><svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>Full commission audit trail</span>
      <span class="bpv2-trust-pill"><svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>Dispute resolution built in</span>
    </div>
    <div class="bpv2-attr-note">
      The moment a buyer enquires through your tracked link, that referral is yours — permanently. The dealer cannot reassign it, claim it was a walk-in they already knew, or dispute the attribution. Every lead carries a timestamped, tamper-proof record that protects your commission all the way through to payout.
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     FAQ
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section">
  <div class="bpv2-wrap">
    <div class="bpv2-kicker-light">Common questions</div>
    <h2 class="bpv2-title">Broker FAQ</h2>

    <div class="bpv2-faq-list">
      <?php
      $faqs = [
        [
          'Do I need a dealer license or any qualifications to do this?',
          'No. SalesDesk is designed for independent promoters who act as lead generators, not sellers. You\'re connecting buyers with dealerships — the dealer handles the actual transaction, finance, and legal transfer. No licence, certification, or automotive background is required.'
        ],
        [
          'What if a buyer contacts the dealer directly after enquiring through my desk?',
          'Your attribution is locked the moment the buyer submits an enquiry through your desk. If they later call the dealer directly, the lead is already recorded under your desk. The dealer cannot reassign it — attribution is immutable once set.'
        ],
        [
          'What if two brokers share the same car?',
          'Each broker shares the car from their own desk. The lead goes to the desk the buyer enquires through: if a buyer looks at the car on one desk and then enquires through another, the desk they enquired through gets the lead. Once the enquiry is submitted, it\'s locked to that desk and can\'t be moved.'
        ],
        [
          'How many vehicles can I have on my SalesDesk at once?',
          ($freeCars !== null
              ? 'On the Free plan you can have up to ' . number_format($freeCars, 0, '.', ' ') . ' cars on your desk at once.'
                . ($paidPlan ? ' ' . htmlspecialchars($paidPlan['name']) . ' raises the limit — <a href="/pricing#brokers">see pricing</a>.' : '')
              : 'There is no limit on the cars you can have on your desk. <a href="/pricing#brokers">See pricing</a>.')
          . ($push['live'] ? ' Cars dealerships push to your desk don\'t count towards your own limit.' : '')
        ],
        [
          'Is there a monthly fee or subscription?',
          'You can join and run your desk on the Free plan with no monthly fee.'
          . ($push['live']
              ? ' ' . htmlspecialchars($push['receive_plans']) . ' are optional monthly plans that add more room and push fees from dealerships — <a href="/pricing#brokers">see pricing</a>.'
                . ' Our platform fee comes out of what you earn: ' . $defaultFee . '% of commission when a deal pays out, and ' . (int) $push['fee'] . '% of push fees. If you don\'t earn, we don\'t earn.'
              : ($paidPlan ? ' ' . htmlspecialchars($paidPlan['name']) . ' (' . htmlspecialchars(sdPriceText((int) $paidPlan['price_cents'])) . '/month, optional) adds more room — <a href="/pricing#brokers">see pricing</a>.' : '')
                . ' On every plan we take our platform fee (' . $defaultFee . '%) only when a deal closes and commission is paid out. If you don\'t earn, we don\'t earn.')
        ],
        [
          'How and when do I actually get paid?',
          'Once a dealer marks your lead as closed, a commission record is generated automatically. Our admin team reviews and approves the payout — usually the same day — and processes the EFT to your registered bank account within 7 business days.'
          . ($push['live'] ? ' Push fees are paid once a month, to the same bank account, when ' . htmlspecialchars($push['payout_min']) . ' or more is due; less carries over to the next month.' : '')
        ],
        [
          'Can I join a dealership\'s or brand\'s network?',
          'Yes. Dealerships and brands run their own broker networks on SalesDesk. Apply to join the ones you sell for; once approved you get the network\'s perks, such as network-only stock and a bonus on top of commission. Organisations belong to dealerships and brands, so brokers join networks rather than run them, and joining never limits what else you can list.'
        ],
        [
          'What happens if a car I\'ve added gets sold or pulled by the dealer?',
          'If a dealer marks a car as sold or removes it from the marketplace, it\'s automatically hidden from your SalesDesk and no new enquiries can be submitted on it. Any leads you already generated before that point remain attributed to you.'
        ],
      ];
      if ($push['live']) {
          $faqs[] = [
            'What are push fees?',
            'On ' . htmlspecialchars($push['receive_plans']) . ', dealerships and their sales executives can pay to put cars on your desk. On Pro a push is ' . htmlspecialchars($push['price']) . ' a car per 30 days; on ' . htmlspecialchars($push['elite']) . ' you set your own price. You keep the push fee less our ' . (int) $push['fee'] . '% fee (' . htmlspecialchars($push['net']) . ' of a ' . htmlspecialchars($push['price']) . ' push), for every 30 days the car stays on your desk, whether or not it sells.'
          ];
          $faqs[] = [
            'Can I refuse a pushed car?',
            'On Pro, pushes go straight onto your desk. On ' . htmlspecialchars($push['elite']) . ' you choose which pushes to accept, and a push you don\'t answer within 3 days lapses. On both plans a pushed car stays for the 30 days the dealer paid for; you can stop it renewing, and it comes off when those 30 days end.'
          ];
          $faqs[] = [
            'Do I earn commission on a pushed car?',
            'Not on the desk it was pushed to: the push fee is what that placement pays you. Leads on it still count towards your figures and reach badge. A car can\'t be pushed to a desk it\'s already on, so cars you picked yourself keep earning commission as before.'
          ];
      }
      foreach ($faqs as [$q, $a]):
      ?>
      <details class="bpv2-faq-item">
        <summary>
          <span><?= htmlspecialchars($q) ?></span>
          <i class="fa-solid fa-plus bpv2-faq-icon"></i>
        </summary>
        <div class="bpv2-faq-answer"><?= $a ?></div>
      </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<hr class="bpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     CROSS-LINKS
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-section-tight">
  <div class="bpv2-wrap">
    <div class="bpv2-cross-grid">
      <a href="/how-it-works/dealers" class="bpv2-cross-card">
        <div class="bpv2-cross-icon"><i class="fa-solid fa-building-user"></i></div>
        <div>
          <div class="bpv2-cross-title">How it works for dealers</div>
          <div class="bpv2-cross-desc">List your inventory and tap into the promoter network.</div>
        </div>
      </a>
      <a href="/how-it-works/sales-exec" class="bpv2-cross-card">
        <div class="bpv2-cross-icon"><i class="fa-solid fa-user-tie"></i></div>
        <div>
          <div class="bpv2-cross-title">How it works for sales execs</div>
          <div class="bpv2-cross-desc">Upload cars on behalf of a dealership and track your own leads.</div>
        </div>
      </a>
    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     FINAL CTA
     (Real site footer from layout-public.php follows this —
     no standalone pitch-doc footer needed on this page.)
     ═══════════════════════════════════════════════════════ -->
<section class="bpv2-cta-band">
  <div class="bpv2-wrap">
    <div class="bpv2-cta-inner">
      <div class="bpv2-kicker-light bpv2-mono">Ready when you are</div>
      <div class="bpv2-cta-title">Launch your own vehicle marketplace today.</div>
      <div class="bpv2-cta-body">
        Every successful automotive business starts with a single customer. No stock, no premises, no employees, no capital investment — just your ambition, your network, and a marketplace that's entirely your own.
      </div>
      <div class="bpv2-cta-actions">
        <a href="/auth/register" class="bpv2-btn bpv2-btn-primary">
          <i class="fa-solid fa-rocket"></i> Create my free SalesDesk
        </a>
        <a href="/auth/login" class="bpv2-btn bpv2-btn-ghost">
          Sign in
        </a>
      </div>
    </div>
  </div>
</section>

</div><!-- /bpv2-page -->


<?php
$extraCss = '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&family=IBM+Plex+Mono:wght@500;600&display=swap" rel="stylesheet">'
          . '<link rel="stylesheet" href="' . htmlspecialchars(sdAsset('/assets/css/how-it-works-brokers.css')) . '">';
$extraJs  = ['/assets/js/how-it-works-brokers.js'];

$pageContent = ob_get_clean();
$navMode = 'pro';   // the professional pages' own navigation (buyer experience phase 2)
require_once '../views/layout-public.php';
