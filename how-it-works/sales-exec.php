<?php
/**
 * SalesDesk — How It Works: Sales Executives
 * Route: /how-it-works/sales-exec
 *
 * Informational page explaining the sales executive role, the dealer approval flow, personal performance
 * tracking, and how execs fit into the broader platform.
 * Paid distribution: the "push cars" line shows once Elite is ticked "Offered" in Admin → Plans.
 * No auth required.
 *
 * Dec 2026 (public phase 4): rebuilt on the shared how-it-works system (assets/css/hiw.css, the dark theme)
 * like the broker and dealer pages. Was ~185 inline style="" attributes, a <style> block and onmouseover
 * handlers. Same content; the role switcher at the top gave way to the cross-links all three pages share.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/visitor.php';
require_once '../includes/functions.php';
require_once '../includes/session.php';
require_once '../includes/assets.php';   // sdAsset()

applyCachePolicy('public');
$visitor = sdVisitorPeek();   // read only: no row or cookie for a first visit (Dec 2026 audit)

$push = ['live' => false];   // paid distribution launch copy (sdPricingPushFacts())
try {
    require_once '../includes/database.php';
    require_once '../includes/pricing.php';
    $push = sdPricingPushFacts(sdPricingCatalogue());
} catch (Throwable) {}

$pageTitle     = 'How It Works for Sales Executives | SalesDesk';
$ogTitle       = 'Upload Cars, Manage Leads, Build Your Track Record | SalesDesk';
$ogDescription = 'Sales executives on SalesDesk upload inventory on behalf of their dealership, manage their own lead pipeline, and build a personal performance record that belongs to them.';
$canonicalUrl  = (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . '/how-it-works/sales-exec';
$layoutVariant  = 'wide';
$showBreadcrumb = true;
$breadcrumbs    = [
    ['How It Works', null],
    ['For Sales Executives', null],
];

$canDo = [
    'Upload car listings on behalf of the dealership',
    'Edit and pause your own listings',
    'View and manage leads on your uploaded cars',
    'Move leads through pipeline stages',
    'Add notes and activity to lead records',
    'View your personal analytics dashboard',
    'Update your profile, photo, and contact details',
    'Link to a new dealership if you change employers',
];
if ($push['live']) {
    $canDo[] = 'Place paid listings on brokers’ desks from your own credit, or your dealership’s when it allows ('
             . $push['push_plans'] . ')';
}
$principalDoes = [
    'Confirm a deal as closed (triggers commission)',
    'Approve or reject other sales exec requests',
    'Manage the dealership’s commission offers',
    'View analytics for other team members',
    'Delete or unpublish listings uploaded by others',
    'Manage the dealership’s billing or account settings',
    'Submit CIPC documents for verification',
    'Set the dealership’s brand and contact details',
];

$faqs = [
    ['How long does approval take?',
     'It depends on how responsive your dealer principal is. Most approvals happen within a few hours during business hours. If you haven’t been approved within 48 hours, contact your principal directly — they may not have seen the notification. Our team can also follow up on your behalf if needed.'],
    ['What if my dealership isn’t registered on SalesDesk yet?',
     'You can only link to a dealership that already has an active SalesDesk account. Ask your principal to register first. Once they’re set up, you can submit your request to join their team. Registration is free for dealers.'],
    ['Can I be linked to more than one dealership?',
     'No — a sales executive account is linked to a single dealership at a time. If you change employers, you can update your dealership link, but you’ll need approval from the new principal before you go live again.'],
    ['Is my personal performance data visible to the dealer principal?',
     'Yes — your principal can see aggregated performance metrics for all their execs in their team dashboard. They cannot see personal notes you’ve added to leads, but lead volume, stages, and deal history are visible at the dealership level.'],
    ['What happens to my data if I leave the dealership?',
     'Your account stays with you. Historical performance data (listings you uploaded, leads generated, stages moved) remains on your profile. When you link to a new dealership, new activity is attributed to that new account. Your record is cumulative and portable.'],
    ['Can I upload cars that the dealership didn’t explicitly assign to me?',
     'Yes — any approved exec can upload any car on behalf of the dealership. There’s no "assignment" system — all active inventory belongs to the dealership, and any verified exec can manage it. The distinction is that leads on cars you uploaded are attributed to your account.'],
    ['Do I earn commission when a deal closes on my listing?',
     'No — the commission model is between the dealer and the broker. As a sales executive, you’re a dealership employee uploading inventory on their behalf. Your remuneration structure (salary, incentives, bonuses) is set by your employer, not by SalesDesk.'],
];

ob_start();
?>

<div class="hiw-page">

<!-- ═══════════════════════════════════════════════════════
     HERO — text left, "where you fit" right; stacks on tablet and phone
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-hero">
  <div class="hiw-wrap">
    <div class="hiw-hero-grid">

      <div class="hiw-hero-copy">
        <div class="hiw-eyebrow"><span class="hiw-dot"></span>For dealership sales staff</div>
        <h1>Sell smarter. <em>Build your own record.</em></h1>
        <p class="hiw-hero-sub">
          SalesDesk gives dealership sales executives their own login, their own lead pipeline, and their own
          performance analytics — attributed specifically to them, not just to the dealership. Upload cars,
          manage leads, and build a track record that proves your value.
        </p>
        <div class="hiw-hero-actions">
          <a href="/auth/register" class="pub-btn pub-btn-accent">
            <i class="fa-solid fa-user-tie"></i> Join your dealership
          </a>
          <a href="/how-it-works/dealers" class="pub-btn pub-btn-on-ink">I'm a dealer principal</a>
        </div>
        <div class="hiw-ticks">
          <span><i class="fa-solid fa-circle-check"></i> Free to register</span>
          <span><i class="fa-solid fa-circle-check"></i> Personal analytics</span>
          <span><i class="fa-solid fa-circle-check"></i> Your own lead pipeline</span>
          <span><i class="fa-solid fa-circle-check"></i> Approval required</span>
        </div>
      </div>

      <div class="hiw-hero-visual">
        <div class="hiw-fit" role="img" aria-label="Where sales executives fit: the dealer principal approves you; you upload cars and work your own leads.">
          <div class="hiw-fit-node">
            <span class="hiw-fit-icon"><i class="fa-solid fa-building-user"></i></span>
            <span class="hiw-fit-name">Dealer principal</span>
            <span class="hiw-fit-desc">Owns the dealership account · Approves access</span>
          </div>
          <span class="hiw-fit-line"></span>
          <div class="hiw-fit-node hiw-fit-node--you">
            <span class="hiw-fit-icon"><i class="fa-solid fa-user-tie"></i></span>
            <span class="hiw-fit-name">Sales executive <span class="hiw-fit-you">YOU</span></span>
            <span class="hiw-fit-desc">Upload cars · Manage leads · Track your performance</span>
          </div>
          <span class="hiw-fit-line"></span>
          <div class="hiw-fit-outputs">
            <div class="hiw-fit-out">
              <i class="fa-solid fa-car"></i>
              <strong>Car listings</strong>
              <span>Attributed to you</span>
            </div>
            <div class="hiw-fit-out">
              <i class="fa-solid fa-inbox"></i>
              <strong>Lead pipeline</strong>
              <span>Your leads, your results</span>
            </div>
          </div>
        </div>
      </div>

    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     YOUR PERFORMANCE RECORD (ink band)
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-band">
  <div class="hiw-wrap">
    <div class="hiw-kicker">Your data, your career</div>
    <h2>A track record that belongs to you — not the dealership.</h2>
    <p>
      Most dealership systems track performance at the floor level. SalesDesk attributes every listing, every
      lead, and every deal to the individual exec who drove it. That data is yours. It lives on your account,
      not the employer's.
    </p>
    <div class="hiw-band-grid hiw-band-grid--4">
      <?php foreach ([
        ['fa-car',        'Cars uploaded',    'Every listing you publish is tagged to your account.'],
        ['fa-inbox',      'Leads generated',  'Enquiries on your cars, tracked over time.'],
        ['fa-handshake',  'Deals influenced', 'Pipeline milestones you moved a lead through.'],
        ['fa-chart-line', 'Conversion rate',  'Your personal lead-to-deal conversion over time.'],
      ] as [$icon, $title, $desc]): ?>
      <div class="hiw-band-card">
        <i class="fa-solid <?= $icon ?>"></i>
        <strong><?= $title ?></strong>
        <span><?= $desc ?></span>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     THE APPROVAL PROCESS
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-section">
  <div class="hiw-wrap">
    <div class="hiw-kicker-light">Before you go live</div>
    <h2 class="hiw-title">The approval process, explained</h2>
    <p class="hiw-lead">
      When you register as a sales executive, your account enters a short pending state while your dealer
      principal verifies you. Here's exactly what happens.
    </p>

    <div class="hiw-track">
      <div class="hiw-track-step">
        <div class="hiw-track-top"><i class="fa-solid fa-user-plus"></i></div>
        <strong>You register</strong>
        <span>Create your account and select your role as Sales Executive. Search for your dealership by name — it must already be registered on SalesDesk. Fill in your profile details.</span>
      </div>
      <div class="hiw-track-step">
        <div class="hiw-track-top"><i class="fa-solid fa-building-user"></i><span class="pub-badge pub-badge-pending">Pending</span></div>
        <strong>Request sent to your principal</strong>
        <span>Your registration triggers a notification to the dealer principal. They see your name, profile and request in their team dashboard.</span>
      </div>
      <div class="hiw-track-step">
        <div class="hiw-track-top"><i class="fa-solid fa-clock"></i></div>
        <strong>Usually within 24 hours</strong>
        <span>Your account exists, but you can't upload cars or manage leads yet. You'll get an email the moment your principal approves or rejects your request. Not heard back in 48 hours? Contact your principal directly.</span>
      </div>
      <div class="hiw-track-step">
        <div class="hiw-track-top"><i class="fa-solid fa-circle-check"></i><span class="pub-badge pub-badge-verified">Verified</span></div>
        <strong>Approved: you're live</strong>
        <span>You can start uploading cars and managing leads straight away. Your personal dashboard and analytics are ready to use.</span>
      </div>
    </div>

    <div class="hiw-attr-note hiw-attr-note--icon">
      <i class="fa-solid fa-triangle-exclamation"></i>
      <span><strong>Is your dealership not on SalesDesk yet?</strong> Ask your principal to register first at
      <a href="/auth/register">salesdesk.co.za/auth/register</a>. You can only link to an existing dealership account.</span>
    </div>
  </div>
</section>

<hr class="hiw-divider">

<!-- ═══════════════════════════════════════════════════════
     STEP BY STEP
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-section">
  <div class="hiw-wrap">
    <div class="hiw-kicker-light">Step by step</div>
    <h2 class="hiw-title">From registration to your first lead</h2>

    <div class="hiw-flow-list">
      <?php foreach ([
        ['Register and link to your dealership',
         'Create your SalesDesk account and select Sales Executive as your role. Search for your dealership by name — your principal will receive an approval request. Fill in your profile with a photo and contact details to build buyer confidence.',
         null],
        ['Receive principal approval',
         'Your account is in a pending state until your dealer principal approves you. This usually takes less than 24 hours. You’ll receive an email notification the moment your status changes. No action is needed from you during this window.',
         'You can still log in and explore your dashboard during the pending period — you just can’t publish listings yet.'],
        ['Upload and manage car listings',
         'Once approved, you can add cars to the dealership’s inventory. Each listing you create is linked to your exec account — the principal sees who uploaded it, and your listings feed into the broker marketplace for lead generation.',
         null],
        ['Manage your lead pipeline',
         'Leads generated from cars you uploaded arrive in your personal pipeline. You can move them through stages — contacted, test drive, negotiating — and flag them for the principal when a deal is ready to close. Notes and activity history are tracked per lead.',
         null],
        ['Track your personal performance',
         'Your analytics dashboard shows views, leads, conversion rates, and deal history — all filtered to your own activity. This data is yours: it travels with your account, not with the dealership. If you move to a new employer, your track record moves with you.',
         null],
      ] as $i => [$title, $body, $note]): ?>
      <div class="hiw-flow-step">
        <div class="hiw-step-num"><?= sprintf('%02d', $i + 1) ?></div>
        <div class="hiw-step-body">
          <strong><?= $title ?></strong>
          <span><?= $body ?></span>
          <?php if ($note): ?>
          <div class="hiw-step-note"><i class="fa-solid fa-circle-info"></i><span><?= $note ?></span></div>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<hr class="hiw-divider">

<!-- ═══════════════════════════════════════════════════════
     WHAT YOU CAN DO / WHAT THE PRINCIPAL HANDLES
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-section">
  <div class="hiw-wrap">
    <div class="hiw-kicker-light">Your role, clearly defined</div>
    <h2 class="hiw-title">What you can do as a sales executive</h2>

    <div class="hiw-compare-grid">
      <div class="hiw-compare-card hiw-sd">
        <span class="hiw-compare-label"><i class="fa-solid fa-circle-check"></i> What you can do</span>
        <ul class="hiw-compare-list hiw-compare-list--check">
          <?php foreach ($canDo as $item): ?>
          <li><?= htmlspecialchars($item) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <div class="hiw-compare-card hiw-trad">
        <span class="hiw-compare-label"><i class="fa-solid fa-building-user"></i> Your principal handles</span>
        <ul class="hiw-compare-list">
          <?php foreach ($principalDoes as $item): ?>
          <li><?= htmlspecialchars($item) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>

    <div class="hiw-attr-note hiw-attr-note--icon">
      <i class="fa-solid fa-circle-info"></i>
      <span>This division is intentional — it keeps commission and billing decisions in the hands of the account
      owner, while giving you full ownership over your listings and lead pipeline.</span>
    </div>
  </div>
</section>

<hr class="hiw-divider">

<!-- ═══════════════════════════════════════════════════════
     DASHBOARD (illustration)
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-section">
  <div class="hiw-wrap">
    <div class="hiw-kicker-light">Your dashboard</div>
    <h2 class="hiw-title">See your performance at a glance</h2>

    <div class="hiw-mock">
      <div class="hiw-dash-head">
        <div>
          <div class="hiw-dash-title">My performance</div>
          <div class="hiw-dash-sub">Last 30 days · Zanele Mokoena · Capitol Motors</div>
        </div>
        <span class="pub-badge pub-badge-verified"><i class="fa-solid fa-circle-check"></i> Verified exec</span>
      </div>
      <div class="hiw-dash-stats">
        <?php foreach ([
          ['fa-car',        '12',   'Active listings'],
          ['fa-inbox',      '34',   'Total leads'],
          ['fa-chart-line', '8.8%', 'Conversion rate'],
          ['fa-handshake',  '3',    'Deals influenced'],
        ] as [$icon, $val, $label]): ?>
        <div class="hiw-dash-stat">
          <i class="fa-solid <?= $icon ?>" aria-hidden="true"></i>
          <strong><?= $val ?></strong>
          <span><?= $label ?></span>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="hiw-dash-list">
        <div class="hiw-dash-label">Recent leads on your listings</div>
        <?php foreach ([
          ['TM', 'Thabo Molefe',     '2023 VW Polo',     'New lead',   'pub-badge-desk'],
          ['KD', 'Kgomotso Dlamini', '2022 Toyota RAV4', 'Contacted',  'pub-badge-pending'],
          ['NM', 'Nosipho Mthembu',  '2021 Ford Ranger', 'Test drive', 'pub-badge-accent'],
        ] as [$init, $name, $car, $stage, $badge]): ?>
        <div class="hiw-dash-row">
          <span class="hiw-dash-avatar" aria-hidden="true"><?= $init ?></span>
          <div class="hiw-dash-who"><strong><?= $name ?></strong><span><?= $car ?></span></div>
          <span class="pub-badge <?= $badge ?>"><?= $stage ?></span>
        </div>
        <?php endforeach; ?>
        <div class="hiw-dash-note">Illustrative — data shown is fictional</div>
      </div>
    </div>

    <div class="hiw-attr-note hiw-attr-note--icon">
      <i class="fa-solid fa-id-card"></i>
      <span><strong>Thinking about going independent?</strong> If you ever decide to operate as an independent
      auto broker — alongside your current role or after leaving dealership employment — you can register a
      separate SalesDesk broker account. Your exec history and broker history are tracked separately and don't
      interfere with each other. <a href="/how-it-works/brokers">See how it works for brokers →</a></span>
    </div>
  </div>
</section>

<hr class="hiw-divider">

<!-- ═══════════════════════════════════════════════════════
     FAQ
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-section">
  <div class="hiw-wrap">
    <div class="hiw-kicker-light">Common questions</div>
    <h2 class="hiw-title">Sales executive FAQ</h2>
    <?php $faqItems = $faqs; require __DIR__ . '/../views/partials/faq.php'; ?>
  </div>
</section>

<hr class="hiw-divider">

<!-- ═══════════════════════════════════════════════════════
     CROSS-LINKS
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-section-tight">
  <div class="hiw-wrap">
    <div class="hiw-cross-grid">
      <a href="/how-it-works/brokers" class="hiw-cross-card">
        <div class="hiw-cross-icon"><i class="fa-solid fa-id-card"></i></div>
        <div>
          <div class="hiw-cross-title">How it works for brokers</div>
          <div class="hiw-cross-desc">Earn commission independently — no stock required.</div>
        </div>
      </a>
      <a href="/how-it-works/dealers" class="hiw-cross-card">
        <div class="hiw-cross-icon"><i class="fa-solid fa-building-user"></i></div>
        <div>
          <div class="hiw-cross-title">How it works for dealers</div>
          <div class="hiw-cross-desc">Show your principal how the dealer side of SalesDesk works.</div>
        </div>
      </a>
    </div>
  </div>
</section>

<!-- ═══════════════════════════════════════════════════════
     FINAL CTA
     ═══════════════════════════════════════════════════════ -->
<section class="hiw-cta-band">
  <div class="hiw-wrap">
    <div class="hiw-cta-inner">
      <div class="hiw-kicker-light hiw-mono">Ready when you are</div>
      <div class="hiw-cta-title">Ready to build your record?</div>
      <div class="hiw-cta-body">
        Register your sales executive account, link to your dealership, and start building a performance record
        that's entirely yours.
      </div>
      <div class="hiw-cta-actions">
        <a href="/auth/register" class="pub-btn pub-btn-accent">
          <i class="fa-solid fa-user-tie"></i> Join your dealership
        </a>
        <a href="/auth/login" class="pub-btn pub-btn-on-ink">Sign in</a>
      </div>
      <p class="hiw-cta-foot">
        Your dealership needs to be on SalesDesk first.
        <a href="/how-it-works/dealers">Share this with your principal →</a>
      </p>
    </div>
  </div>
</section>

</div><!-- /hiw-page -->

<?php
$extraCss = '<link rel="stylesheet" href="' . htmlspecialchars(sdAsset('/assets/css/hiw.css')) . '">';

$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
