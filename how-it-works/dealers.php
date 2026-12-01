<?php
/**
 * SalesDesk — How It Works: Dealers
 * Route: /how-it-works/dealers
 *
 * Repositioned pitch (v2): SalesDesk as distribution infrastructure —
 * one dealership, distributed across a network of independent promoter
 * storefronts — rather than a plain "referral platform" explainer.
 *
 * Paid distribution (pushing cars to brokers' desks): the "Push your cars" section, the cost row and the push
 * FAQs show once Elite is ticked "Offered" in Admin → Plans (sdPricingPushFacts()['live']).
 *
 * Styles: assets/css/how-it-works-dealers.css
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

$pageTitle     = 'How It Works for Dealers | SalesDesk';
$ogTitle       = 'Turn One Dealership Into Thousands of Vehicle Marketplaces | SalesDesk';
$ogDescription = 'SalesDesk turns your inventory into a network-distributed marketplace. Approved promoters market your vehicles through their own audiences — you only pay commission when a vehicle sells.';
$canonicalUrl  = (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . '/how-it-works/dealers';
$layoutVariant  = 'wide';
$showBreadcrumb = true;
$breadcrumbs    = [
    ['How It Works', null],
    ['For Dealers',  null],
];

$defaultFee = 10;
$pricingLine = 'Free';            // Pricing page: "Free plan, or Business Pro from R3 000/month (optional)"
$freeCars    = null;              // Free plan's desk-car limit (brokers)
$push        = ['live' => false]; // paid distribution launch copy (sdPricingPushFacts())
try {
    require_once '../includes/database.php';
    require_once '../includes/functions.php';
    $defaultFee = getPlatformConfigInt('platform_fee_percent', 10);
    // Live plan catalogue (Admin → Plans) — see includes/pricing.php.
    require_once '../includes/pricing.php';
    $pricingCat  = sdPricingCatalogue();
    $defaultFee  = $pricingCat['fee_percent'];
    $pricingLine = sdPricingSummaryLine($pricingCat, 'organization');
    $freeCars    = sdPricingFreeLimit($pricingCat, 'broker', 'max_desk_cars');
    $paidPlan    = $pricingCat['audiences']['organization']['from_paid'] ?? null;
    $push        = sdPricingPushFacts($pricingCat);
    // "Pro" is also a broker plan: call the business one "Business Pro" on this page.
    if ($paidPlan && in_array($paidPlan['name'], array_map(static fn ($p) => $p['name'], $pricingCat['audiences']['broker']['plans'] ?? []), true)) {
        $paidPlan['name'] = 'Business ' . $paidPlan['name'];
    }
} catch (Throwable) {}
$paidPlan = $paidPlan ?? null;

ob_start();
?>

<div class="dpv2-page">

<!-- ═══════════════════════════════════════════════════════
     HERO — row on desktop (text left / network right),
     stacks to a column on tablet and mobile.
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-hero">
  <div class="dpv2-wrap">
    <div class="dpv2-hero-grid">

      <div class="dpv2-hero-copy">
        <div class="dpv2-eyebrow"><span class="dpv2-dot"></span>For dealerships</div>
        <h1>Turn one dealership into <em>thousands</em> of vehicle marketplaces.</h1>
        <p class="dpv2-hero-sub">
          Your inventory shouldn't live on one website. SalesDesk lets every approved promoter — brokers, agents, creators, and everyday people with real networks — turn your stock into their own digital showroom. You stay in control of every sale. <?= $push['live'] ? 'You pay commission only when one closes — or push cars to the desks you choose.' : 'You pay only when one closes.' ?>
        </p>

        <div class="dpv2-stat-strip">
          <span><b>1</b> dealership</span>
          <span class="dpv2-arrow">→</span>
          <span><b>5,000+</b> promoter storefronts</span>
          <span class="dpv2-arrow">→</span>
          <span><b>50,000+</b> social storefronts</span>
        </div>

        <div class="dpv2-hero-actions">
          <a href="/auth/register" class="dpv2-btn dpv2-btn-primary">
            <i class="fa-solid fa-store"></i> List your inventory
          </a>
          <a href="/pricing#dealerships" class="dpv2-btn dpv2-btn-ghost-dark">
            See pricing
          </a>
        </div>
      </div>

      <div class="dpv2-hero-visual">
        <div class="dpv2-stage">
          <svg viewBox="0 0 620 620" xmlns="http://www.w3.org/2000/svg">
            <!-- faint scatter suggesting scale beyond the labeled nodes -->
            <g fill="#F2A93B" opacity="0.18">
              <circle cx="420" cy="140" r="2.5"/><circle cx="470" cy="90" r="2"/><circle cx="540" cy="150" r="2.5"/>
              <circle cx="565" cy="230" r="2"/><circle cx="580" cy="320" r="2.5"/><circle cx="560" cy="450" r="2"/>
              <circle cx="500" cy="500" r="2.5"/><circle cx="430" cy="470" r="2"/><circle cx="360" cy="430" r="2.5"/>
              <circle cx="330" cy="380" r="2"/><circle cx="470" cy="300" r="2"/><circle cx="500" cy="380" r="2.5"/>
              <circle cx="400" cy="200" r="2"/><circle cx="330" cy="220" r="2.5"/>
            </g>

            <!-- connecting lines from hub -->
            <g stroke="#F2A93B" stroke-width="1.3" opacity="0.4">
              <line x1="130" y1="310" x2="330" y2="70"/>
              <line x1="130" y1="310" x2="460" y2="40"/>
              <line x1="130" y1="310" x2="580" y2="110"/>
              <line x1="130" y1="310" x2="600" y2="260"/>
              <line x1="130" y1="310" x2="595" y2="400"/>
              <line x1="130" y1="310" x2="520" y2="530"/>
              <line x1="130" y1="310" x2="380" y2="580"/>
              <line x1="130" y1="310" x2="280" y2="520"/>
              <line x1="130" y1="310" x2="260" y2="340"/>
            </g>

            <!-- labeled promoter nodes -->
            <g font-family="IBM Plex Mono, monospace" font-size="12.5" fill="#EDEFF3">
              <circle cx="330" cy="70" r="5" fill="#F2A93B"/>
              <text x="342" y="66">Finance broker</text>

              <circle cx="460" cy="40" r="5" fill="#F2A93B"/>
              <text x="472" y="36">Property agent</text>

              <circle cx="580" cy="110" r="5" fill="#F2A93B"/>
              <text x="480" y="106">Fleet consultant</text>

              <circle cx="600" cy="260" r="5" fill="#F2A93B"/>
              <text x="480" y="264">TikTok creator</text>

              <circle cx="595" cy="400" r="5" fill="#F2A93B"/>
              <text x="460" y="416">WhatsApp community</text>

              <circle cx="520" cy="530" r="5" fill="#F2A93B"/>
              <text x="360" y="550">Facebook automotive page</text>

              <circle cx="380" cy="580" r="5" fill="#F2A93B"/>
              <text x="260" y="602">Insurance advisor</text>

              <circle cx="280" cy="520" r="5" fill="#F2A93B"/>
              <text x="150" y="540">Local influencer</text>

              <circle cx="260" cy="340" r="5" fill="#F2A93B"/>
              <text x="150" y="332">Everyday referrer</text>
            </g>

            <!-- hub -->
            <circle cx="130" cy="310" r="48" fill="#0B1220" stroke="#F2A93B" stroke-width="2"/>
            <circle cx="130" cy="310" r="48" fill="none" stroke="#F2A93B" stroke-width="1" opacity="0.35">
              <animate attributeName="r" values="48;66;48" dur="3.2s" repeatCount="indefinite"/>
              <animate attributeName="opacity" values="0.35;0;0.35" dur="3.2s" repeatCount="indefinite"/>
            </circle>
            <text x="130" y="304" text-anchor="middle" font-family="IBM Plex Mono, monospace" font-size="10.5" fill="#F2A93B" letter-spacing="0.5">YOUR</text>
            <text x="130" y="320" text-anchor="middle" font-family="IBM Plex Mono, monospace" font-size="10.5" fill="#F2A93B" letter-spacing="0.5">INVENTORY</text>
          </svg>
        </div>
      </div>

    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     THE LIMITATION
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-band">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker">The limitation every dealer already knows</div>
    <h2>You wait for buyers to come to you.</h2>
    <p>
      Every dealership has a website. Many advertise on paid platforms. Some spend thousands every month on Facebook and Google. All of it shares the same weakness — it's a single destination, competing against every other dealer on the same platform. When the budget stops, so does the visibility.
    </p>
    <div class="dpv2-channels">
      <span class="dpv2-strike">Your website</span>
      <span class="dpv2-strike">Paid Platform</span>
      <span class="dpv2-strike">Other Paid Platforms</span>
      <span class="dpv2-strike">Facebook ads</span>
      <span class="dpv2-strike">Google ads</span>
    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     COMPARISON
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">The difference</div>
    <h2 class="dpv2-title">One marketplace vs. thousands, running on the same stock.</h2>
    <div class="dpv2-compare-grid">
      <div class="dpv2-compare-card dpv2-trad">
        <span class="dpv2-compare-label">Traditional advertising</span>
        <h3>One marketplace</h3>
        <ul class="dpv2-compare-list">
          <li>You pay to place vehicles where buyers might be looking</li>
          <li>You compete with every other dealer on the platform</li>
          <li>Visibility stops the moment budget stops</li>
        </ul>
        <div class="dpv2-single-dot"><span></span></div>
      </div>
      <div class="dpv2-compare-card dpv2-sd">
        <span class="dpv2-compare-label">SalesDesk</span>
        <h3>Thousands of marketplaces</h3>
        <ul class="dpv2-compare-list">
          <li>Upload your inventory once, to your own dealership account</li>
          <li>Every approved promoter builds their own showroom from it</li>
          <li><?= $push['live'] ? 'Pay commission only when a vehicle sells, or pay to place cars on the desks you choose' : 'You pay a commission only when a vehicle actually sells' ?></li>
        </ul>
        <div class="dpv2-many-dots">
          <span></span><span></span><span></span><span></span><span></span><span></span><span></span><span></span>
        </div>
      </div>
    </div>
  </div>
</section>

<hr class="dpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     IMAGINE THIS
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">Imagine this</div>
    <h2 class="dpv2-title">One vehicle, appearing everywhere your next buyer already is.</h2>
    <p class="dpv2-lead">Every promoter markets under their own name, to people who already trust them. Every one of them is another opportunity to sell the exact same vehicle.</p>
    <div class="dpv2-chip-field">
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>Finance broker's client network</span>
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>Property agent's buyers</span>
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>Fleet consultant's contacts</span>
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>Insurance advisor's customers</span>
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>TikTok creator's audience</span>
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>Facebook automotive page</span>
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>WhatsApp community</span>
      <span class="dpv2-chip"><span class="dpv2-chip-dot"></span>Local influencer's followers</span>
      <span class="dpv2-chip dpv2-ghost">+ hundreds of everyday referrers</span>
    </div>
  </div>
</section>

<hr class="dpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     HOW IT WORKS
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">How it works</div>
    <h2 class="dpv2-title">Six steps. No extra work on your side.</h2>
    <div class="dpv2-flow-list">
      <div class="dpv2-flow-step">
        <div class="dpv2-step-num">1</div>
        <div class="dpv2-step-body"><strong>Upload your inventory</strong><span>List your vehicles exactly as you already do. No new process, no extra data entry.</span></div>
      </div>
      <div class="dpv2-flow-step">
        <div class="dpv2-step-num">2</div>
        <div class="dpv2-step-body"><strong>Set your commission</strong><span>A fixed rand amount or a percentage of the sale price — you decide what a successful sale is worth.</span></div>
      </div>
      <div class="dpv2-flow-step">
        <div class="dpv2-step-num">3</div>
        <div class="dpv2-step-body"><strong>SalesDesk activates the network</strong><span>Approved promoters browse participating dealership inventory and choose which vehicles to market.</span></div>
      </div>
      <div class="dpv2-flow-step">
        <div class="dpv2-step-num">4</div>
        <div class="dpv2-step-body"><strong>Promoters create real demand</strong><span>Shared through trusted networks — not random advertising. Real relationships, real communities, real audiences.</span></div>
      </div>
      <div class="dpv2-flow-step">
        <div class="dpv2-step-num">5</div>
        <div class="dpv2-step-body"><strong>You close the sale</strong><span>The customer buys directly from your dealership. Business continues exactly as it does today.</span></div>
      </div>
      <div class="dpv2-flow-step">
        <div class="dpv2-step-num">6</div>
        <div class="dpv2-step-body"><strong>Pay only when you sell</strong><span>Free to list, no advertising invoices, no monthly commitment — only a commission on a completed sale.</span></div>
      </div>
    </div>
  </div>
</section>

<hr class="dpv2-divider">

<?php if ($push['live']): ?>
<!-- ═══════════════════════════════════════════════════════
     PUSH YOUR CARS (paid distribution)
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section" id="push">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">Paid distribution</div>
    <h2 class="dpv2-title">Don't wait to be picked. Push your cars.</h2>
    <p class="dpv2-lead">On <?= htmlspecialchars($push['push_plans']) ?>, you and your sales executives can pay to place cars on the desks of <?= htmlspecialchars($push['receive_plans']) ?> brokers. Choose desks by reach badge, verified followers, leads and province, then push one car or your whole stock.</p>
    <div class="dpv2-push-grid">
      <div class="dpv2-push-card"><span class="dpv2-push-tag">Pro desks</span><strong><?= htmlspecialchars($push['price']) ?> a car per 30 days</strong><span>Pushes go straight onto the desk.</span></div>
      <div class="dpv2-push-card"><span class="dpv2-push-tag"><?= htmlspecialchars($push['elite']) ?> desks</span><strong>The broker's own price</strong><span>The broker accepts each push. You're only charged when they do.</span></div>
      <div class="dpv2-push-card"><span class="dpv2-push-tag">Prepaid credit</span><strong>Top up from R100</strong><span>Pay online or by EFT. Let each sales executive spend it up to a monthly limit.</span></div>
      <div class="dpv2-push-card"><span class="dpv2-push-tag">No commission</span><strong>On the desk it was pushed to</strong><span>A pushed car pays the push fee, not commission, on that desk. Placements renew every 30 days until you stop them.</span></div>
    </div>
  </div>
</section>

<hr class="dpv2-divider">

<?php endif; ?>
<!-- ═══════════════════════════════════════════════════════
     THREE PRODUCTS / LAYERS
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">Why this changes everything</div>
    <h2 class="dpv2-title">It isn't a referral platform. Referrals are the thinnest layer.</h2>
    <div class="dpv2-layer-stack">
      <div class="dpv2-layer dpv2-l1">
        <div class="dpv2-l-left">
          <span class="dpv2-l-tag dpv2-mono">LAYER 1</span>
          <span class="dpv2-l-name">Marketplace Infrastructure</span>
        </div>
        <span class="dpv2-l-desc">Publish your inventory once</span>
      </div>
      <div class="dpv2-layer dpv2-l2">
        <div class="dpv2-l-left">
          <span class="dpv2-l-tag dpv2-mono">LAYER 2</span>
          <span class="dpv2-l-name">Distribution Network</span>
        </div>
        <span class="dpv2-l-desc">Thousands of independent people distributing it</span>
      </div>
      <div class="dpv2-layer dpv2-l3">
        <div class="dpv2-l-left">
          <span class="dpv2-l-tag dpv2-mono">LAYER 3</span>
          <span class="dpv2-l-name">Performance Commerce</span>
        </div>
        <span class="dpv2-l-desc"><?= $push['live'] ? 'Pay when it sells, or pay to place it' : 'Pay only when it sells' ?></span>
      </div>
    </div>
    <p class="dpv2-layer-caption">Notice where the commission sits — it's the incentive layer that powers the network, not the product itself. The infrastructure and the distribution are the real value.</p>
  </div>
</section>

<hr class="dpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     TRUST / PERFORMANCE
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section-tight">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">Built for performance</div>
    <h2 class="dpv2-title dpv2-title-sm">Every enquiry attributed. Every sale accounted for.</h2>
    <div class="dpv2-trust-strip">
      <span class="dpv2-trust-pill"><svg viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>Attribution locked at point of enquiry</span>
      <span class="dpv2-trust-pill"><svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>POPIA compliant</span>
      <span class="dpv2-trust-pill"><svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>Full audit trail per lead</span>
      <span class="dpv2-trust-pill"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M9 12l2 2 4-4"/></svg>CIPC-verified dealer badge</span>
    </div>
    <div class="dpv2-attr-note">
      Every enquiry is recorded against the desk the buyer enquired through, timestamped and locked at that moment. After that it cannot be displaced — not by a walk-in, not by your own sales team, not by another promoter sharing the same vehicle — creating a clear, auditable record for every transaction and eliminating commission disputes before they start.
    </div>
  </div>
</section>

<hr class="dpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     COST
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section-tight">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">What it will cost you</div>
    <table class="dpv2-cost-table">
      <tr><td class="dpv2-cost-label">Commission per vehicle</td><td class="dpv2-cost-val">You set this — typically R2,500–R8,000 fixed, or 1%–3% of sale price</td></tr>
      <tr><td class="dpv2-cost-label">Platform fee</td><td class="dpv2-cost-val"><?= $defaultFee ?>% deducted from the promoter's commission at payout — not charged to your dealership</td></tr>
      <?php if ($push['live']): ?>
      <tr><td class="dpv2-cost-label">Upfront advertising spend</td><td class="dpv2-cost-val dpv2-green">R0 — commission is paid only on a sale</td></tr>
      <tr><td class="dpv2-cost-label">Pushing cars (optional)</td><td class="dpv2-cost-val"><?= htmlspecialchars($push['push_plans']) ?>: <?= htmlspecialchars($push['price']) ?> a car per 30 days on Pro desks, <?= htmlspecialchars($push['elite']) ?> brokers set their own price · prepaid credit from R100</td></tr>
      <?php else: ?>
      <tr><td class="dpv2-cost-label">Upfront advertising spend</td><td class="dpv2-cost-val dpv2-green">R0 — nothing until a vehicle sells</td></tr>
      <?php endif; ?>
      <tr><td class="dpv2-cost-label">Setup and onboarding</td><td class="dpv2-cost-val dpv2-green">Free — less than 30 minutes to go live</td></tr>
      <tr><td class="dpv2-cost-label">Monthly plan</td><td class="dpv2-cost-val dpv2-green"><?= htmlspecialchars($pricingLine) ?> — <a href="/pricing#dealerships">see pricing</a></td></tr>
    </table>
  </div>
</section>

<hr class="dpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     FAQ
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section">
  <div class="dpv2-wrap">
    <div class="dpv2-kicker-light">Common questions</div>
    <h2 class="dpv2-title">Dealer FAQ</h2>

    <div class="dpv2-faq-list">
      <?php
      $faqs = [
        [
          'Can I control which promoters market my vehicles?',
          'By default any approved, verified promoter can add any active listing to their own storefront. This open model is deliberate: it\'s what turns one dealership into thousands of independent marketplaces. On plans with VIP network perks you can also keep chosen cars network-only, so only brokers in your network can sell them (<a href="/pricing#vip-perks">see pricing</a>). If you have a concern about a specific promoter\'s conduct, our admin team can investigate and restrict their access.'
        ],
        [
          'Is there a monthly fee?',
          'Listing your stock is free on the Free plan, and you only pay the commission you set when a car sells.'
          . ($paidPlan ? ' ' . htmlspecialchars($paidPlan['name']) . ' (from ' . htmlspecialchars(sdPriceText((int) $paidPlan['price_cents'])) . '/month, optional) adds a bigger broker network, broker invitations and VIP network perks' . ($push['live'] ? ', and lets you push cars to brokers’ desks' : '') . ' — <a href="/pricing#dealerships">see pricing</a>.' : '')
        ],
        [
          'What stops two promoters fighting over the same buyer?',
          'The lead goes to the desk the buyer enquires through, and it locks the moment the enquiry is submitted. If a buyer looks at a car on one desk and then enquires through another, the desk they enquired through gets the lead. Once submitted, no one can move it — not another promoter, and not your team.'
        ],
        [
          'What if the buyer already knew about my dealership before a promoter shared it?',
          'Attribution is based on the desk used to submit the enquiry, not prior awareness of your brand. If the enquiry came through a promoter\'s desk, that referral belongs to them — regardless of whether the buyer had heard of your dealership before.'
        ],
        [
          'Does this replace my existing advertising on Cars.co.za, AutoTrader, or my own website?',
          'No — SalesDesk runs alongside whatever you already do. It adds a distribution layer on top of your existing channels rather than competing with them. Most dealers keep their other listings running and treat the promoter network as additional, commission-only reach.'
        ],
        [
          'What does "verified promoter" mean?',
          'Every promoter completes a profile verification step before they can add vehicles to a storefront. This confirms their identity and contact details and gives them a track record visible on their public page — enquiries, listings, and closed deals — which buyers and dealers can both see.'
        ],
        [
          'Who handles the test drive, financing, and paperwork?',
          'You do, exactly as you do today. Promoters generate and market the enquiry; your dealership handles the actual transaction — test drives, finance applications, trade-ins, delivery, and documentation. SalesDesk never inserts itself into the sale itself.'
        ],
        [
          'What happens if a deal falls through after I\'ve marked it closed?',
          'Contact our admin team as soon as possible. Commission records can be reversed before payment is processed. Once EFT is sent to the promoter, the transaction is treated as final — the commission is a cost of the sale.'
        ],
        [
          'Can my existing sales executives work alongside the promoter network?',
          'Yes. Your sales executives keep their own logins, upload inventory, and manage their own lead pipeline exactly as before. Promoter-driven leads and exec-driven leads sit in the same dashboard, each attributed to whoever actually sourced the enquiry.'
        ],
      ];
      if ($push['live']) {
          $faqs[] = [
            'What does pushing a car cost?',
            'On a Pro broker\'s desk, ' . htmlspecialchars($push['price']) . ' a car per 30 days, and the car goes straight on. ' . htmlspecialchars($push['elite']) . ' brokers set their own price and accept each push; your credit is set aside when you push and only charged if they accept within 3 days. Each desk is a separate push. Pushing is for ' . htmlspecialchars($push['push_plans']) . ' — <a href="/pricing#dealerships">see pricing</a>.'
          ];
          $faqs[] = [
            'Do we pay commission on a pushed car?',
            'Not to the broker it was pushed to: the push fee is what that placement costs. The car stays on their desk for the 30 days you paid for and renews from your credit until you stop it, the broker stops it renewing, or the car sells. A car can\'t be pushed to a desk it\'s already on, and brokers who list your cars themselves still earn your commission as before.'
          ];
          $faqs[] = [
            'How do we pay for pushes?',
            'From prepaid push credit: one balance for your business, shared by its dealerships. Top up from R100 and pay online or by EFT. You can let each sales executive spend your credit up to a monthly limit, and executives can also top up their own. Credit doesn\'t expire and isn\'t refunded.'
          ];
      }
      foreach ($faqs as [$q, $a]):
      ?>
      <details class="dpv2-faq-item">
        <summary>
          <span><?= htmlspecialchars($q) ?></span>
          <i class="fa-solid fa-plus dpv2-faq-icon"></i>
        </summary>
        <div class="dpv2-faq-answer"><?= $a ?></div>
      </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<hr class="dpv2-divider">

<!-- ═══════════════════════════════════════════════════════
     CROSS-LINKS
     ═══════════════════════════════════════════════════════ -->
<section class="dpv2-section-tight">
  <div class="dpv2-wrap">
    <div class="dpv2-cross-grid">
      <a href="/how-it-works/brokers" class="dpv2-cross-card">
        <div class="dpv2-cross-icon"><i class="fa-solid fa-id-card"></i></div>
        <div>
          <div class="dpv2-cross-title">How it works for brokers</div>
          <div class="dpv2-cross-desc">Understand the promoter network that drives your leads.</div>
        </div>
      </a>
      <a href="/how-it-works/sales-exec" class="dpv2-cross-card">
        <div class="dpv2-cross-icon"><i class="fa-solid fa-user-tie"></i></div>
        <div>
          <div class="dpv2-cross-title">How it works for sales execs</div>
          <div class="dpv2-cross-desc">See how your floor staff use their SalesDesk login.</div>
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
<section class="dpv2-cta-band">
  <div class="dpv2-wrap">
    <div class="dpv2-cta-inner">
      <div class="dpv2-kicker-light dpv2-mono">Ready when you are</div>
      <div class="dpv2-cta-title">Turn your inventory into a national sales network.</div>
      <div class="dpv2-cta-body">
        Upload your inventory once. Activate thousands of potential promoters. It's free to list: no advertising spend and no risk — only a commission when a vehicle sells through SalesDesk. <?= $push['live'] ? 'Paid plans for broker networks and paid pushing are optional.' : 'Paid plans for broker networks are optional.' ?>
      </div>
      <div class="dpv2-cta-actions">
        <a href="/auth/register" class="dpv2-btn dpv2-btn-primary">
          <i class="fa-solid fa-store"></i> List your inventory
        </a>
        <a href="/auth/login" class="dpv2-btn dpv2-btn-ghost">
          Sign in to your dealer portal
        </a>
      </div>
    </div>
  </div>
</section>

</div><!-- /dpv2-page -->


<?php
$extraCss = '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600;700&family=Inter:wght@400;500;600;700&family=IBM+Plex+Mono:wght@500;600&display=swap" rel="stylesheet">'
          . '<link rel="stylesheet" href="' . htmlspecialchars(sdAsset('/assets/css/how-it-works-dealers.css')) . '">';

$pageContent = ob_get_clean();
$navMode = 'pro';   // the professional pages' own navigation (buyer experience phase 2)
require_once '../views/layout-public.php';
