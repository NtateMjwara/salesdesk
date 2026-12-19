<?php
/**
 * SalesDesk — Contact us (/contact). Built 18 Dec 2026 from Sfiso's approved mockup (docs/decisions/contact-page.md).
 *
 * WhatsApp, email and the Midrand office (by appointment only), hours with an "open now" line, the message form, the
 * office card, company details and common questions. The form posts back here (POST / redirect / GET): the message is
 * saved for Admin → Communications → Contact form (0068), emailed to support@ and copied to the sender
 * (includes/contact.php). Signed-in brokers, dealer principals and sales execs are pointed to their Messages inbox.
 *
 * Works without JavaScript; assets/js/contact.js narrows the subject list to the "I am" choice, shows the car and
 * visit notes, and counts characters. Styles: assets/css/contact.css. No auth required.
 */

declare(strict_types=1);

require_once 'includes/security.php';
require_once 'includes/visitor.php';
require_once 'includes/functions.php';
require_once 'includes/session.php';
require_once 'includes/csrf.php';
require_once 'includes/response.php';
require_once 'includes/assets.php';
require_once 'includes/contact.php';
require_once 'includes/legal.php';

applyCachePolicy('public');
$visitor = sdVisitorPeek();

$self = '/contact';
$uid  = (int) ($_SESSION['user_id'] ?? 0);
$urole = (string) ($_SESSION['user_role'] ?? '');

// ── Sending ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = static function (array $v, array $errors, string $msg) use ($self): never {
        $v['consent'] = !empty($_POST['consent']);   // the cleaned values leave the tick box out
        $_SESSION['contact_form'] = ['v' => $v, 'errors' => $errors, 'msg' => $msg];
        redirect($self . '#message-form');
    };
    $kept = array_intersect_key($_POST, array_flip(['role', 'subject', 'name', 'email', 'phone', 'visit_when', 'body', 'consent']));
    $kept['when'] = (string) ($kept['visit_when'] ?? '');

    $token = (string) ($_POST[CSRF_TOKEN_NAME] ?? '');
    if ($token === '' || empty($_SESSION[CSRF_TOKEN_NAME]) || !hash_equals((string) $_SESSION[CSRF_TOKEN_NAME], $token)) {
        $back($kept, [], 'This page was open a long time, so we couldn’t send it. Please press Send message again.');
    }
    if (!checkApiRateLimit($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 'contact_form', 5)) {
        $back($kept, [], 'Please wait a minute and try again.');
    }
    // A bot filled in the field people never see: it looks sent, but isn't.
    if (trim((string) ($_POST['website'] ?? '')) !== '') {
        $_SESSION['contact_done'] = ['first' => sdContactFirstName((string) ($_POST['name'] ?? '')), 'email' => (string) ($_POST['email'] ?? ''), 'visit' => false];
        redirect($self . '?sent=1#message-form');
    }
    // Sent faster than anyone can fill the form in: show what's missing, or ask them to press Send again (never a
    // pretend "sent", which a quick person would believe).
    $openedAt = (int) ($_SESSION['contact_form_at'] ?? 0);
    if ($openedAt > 0 && time() - $openedAt < SD_CONTACT_MIN_SECONDS) {
        [$cv, $cerr] = sdContactClean($_POST);
        $_SESSION['contact_form_at'] = time() - SD_CONTACT_MIN_SECONDS;   // a second press goes through
        $back($cv, $cerr, $cerr ? 'Please check the highlighted fields.' : 'Please check your message, then press Send message again.');
    }
    try {
        [$ok, $msg, $errors, $v] = sdContactSubmit($_POST, $uid ?: null);
    } catch (Throwable $e) {
        error_log('[SalesDesk contact] ' . $e->getMessage());
        [$ok, $msg, $errors, $v] = [false, 'Something went wrong. Please try again, or email ' . SD_CONTACT['email'] . '.', [], $kept];
    }
    if (!$ok) {
        $back($v, $errors, $msg);
    }
    unset($_SESSION['contact_form_at']);
    $_SESSION['contact_done'] = ['first' => sdContactFirstName($v['name']), 'email' => $v['email'], 'visit' => $v['subject'] === SD_CONTACT_VISIT];
    redirect($self . '?sent=1#message-form');
}

// ── Showing ────────────────────────────────────────────────────────────────
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$form  = $_SESSION['contact_form'] ?? null;
unset($_SESSION['contact_form']);
$done  = isset($_GET['sent']) ? ($_SESSION['contact_done'] ?? null) : null;
unset($_SESSION['contact_done']);
if (!$done) {
    $_SESSION['contact_form_at'] = time();
}

$v      = (array) ($form['v'] ?? []);
$errors = (array) ($form['errors'] ?? []);
$topic  = (string) ($_GET['topic'] ?? '');
[$role, $subject] = sdContactRoleSubject(
    (string) ($v['role'] ?? ($topic === 'visit' ? 'other' : ($_GET['role'] ?? 'buyer'))),
    (string) ($v['subject'] ?? ($topic === 'visit' ? SD_CONTACT_VISIT : ''))
);
$val = static fn(string $k): string => (string) ($v[$k] ?? '');
$bodyLen = mb_strlen($val('body'));

// Signed in as a broker, dealer principal or sales exec: their conversation belongs in Messages (0066).
$msgUser = null;
if ($uid > 0 && sdMsgUserCanUse($uid, $urole)) {
    $msgUser = sdMsgPerson($uid);
}

$status  = sdContactOpenStatus();
$c       = SD_CONTACT;
$waUrl   = sdContactWhatsAppUrl();
$fieldErr = static fn(string $k) => isset($errors[$k])
    ? ' aria-invalid="true" aria-describedby="ct-' . $k . '-err"' : '';
$errLine  = static fn(string $k): string => isset($errors[$k])
    ? '<p class="ct-field__error" id="ct-' . $k . '-err"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> ' . htmlspecialchars($errors[$k]) . '</p>' : '';

$base         = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za';
$pageTitle    = 'Contact | Salesdesk';   // Google sitelink (Sfiso, 19 Dec 2026)
$ogTitle      = 'Contact | Salesdesk';
$ogDescription = 'Get in touch with the Salesdesk team: WhatsApp, email or visit us in Midrand. We reply within one working day.';
$canonicalUrl = $base . '/contact';
$layoutVariant = 'wide';

$faqItems = [
    ['How quickly will you reply?',
     'Within one working day. We answer messages, emails and WhatsApps Monday to Friday ' . $e(SD_CONTACT_HOURS[1][0] . '–' . SD_CONTACT_HOURS[1][1])
     . ' and Saturday ' . $e(SD_CONTACT_HOURS[6][0] . '–' . SD_CONTACT_HOURS[6][1]) . '. Anything sent after hours, on a Sunday or on a public holiday is answered the next working day.'],
    ['I’m asking about a car. Who do I contact?',
     'Use <strong>Enquire</strong> or <strong>WhatsApp</strong> on the car’s own page. Your enquiry goes straight to the dealership selling it (or its sales executive), which is the fastest way to an answer. SalesDesk doesn’t hold the cars. <a href="/cars-for-sale/">Browse cars for sale</a>'],
    ['Can I visit your office in Midrand?',
     'Yes, by appointment. Choose <a href="' . $self . '?topic=visit#message-form" data-ct-visit-link>Book a visit</a>, tell us which day and time suit you, and we’ll confirm by email. Please don’t come in before we’ve confirmed.'],
    ['How do I become a SalesDesk broker?',
     'Sign up free and open your desk in a few minutes. You show dealership cars on your own online showroom and earn commission when the dealership sells a car to a buyer you brought. <a href="/how-it-works/brokers">How it works for brokers</a>'],
    ['What do you do with the details I send?',
     'We use them only to reply to you. We keep your message for ' . SD_CONTACT_KEEP_MONTHS . ' months and then delete it. Our <a href="/privacy">privacy policy</a> explains your rights under POPIA.'],
];
$faqAnswerHtml = true;
$faqOpenFirst  = true;

ob_start();
?>
<script type="application/ld+json"><?= json_encode([
    '@context'   => 'https://schema.org',
    '@type'      => 'ContactPage',
    'name'       => 'Contact SalesDesk',
    'url'        => $canonicalUrl,
    'mainEntity' => [
        '@type'   => 'Organization',
        'name'    => 'SalesDesk',
        'legalName' => SD_LEGAL['name'],
        'url'     => $base,
        'email'   => $c['email'],
        'telephone' => $c['phone_e164'],
        'address' => [
            '@type' => 'PostalAddress', 'streetAddress' => $c['street'] . ', ' . $c['area'], 'addressLocality' => $c['city'],
            'addressRegion' => $c['province'], 'postalCode' => $c['postal_code'], 'addressCountry' => 'ZA',
        ],
        'contactPoint' => [[
            '@type' => 'ContactPoint', 'contactType' => 'customer support', 'telephone' => $c['phone_e164'], 'email' => $c['email'],
            'areaServed' => 'ZA', 'availableLanguage' => ['English'],
            'hoursAvailable' => [
                ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'opens' => SD_CONTACT_HOURS[1][0], 'closes' => SD_CONTACT_HOURS[1][1]],
                ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => 'Saturday', 'opens' => SD_CONTACT_HOURS[6][0], 'closes' => SD_CONTACT_HOURS[6][1]],
            ],
        ]],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<div class="ct-page">

  <section class="ct-hero" aria-labelledby="ct-title">
    <div class="sd-container ct-hero__inner">
      <p class="ct-hero__eyebrow">Contact us</p>
      <h1 class="ct-hero__title" id="ct-title">Talk to the people behind <span>SalesDesk</span></h1>
      <p class="ct-hero__sub">Buying a car, running a desk or listing your dealership’s stock: write to us, WhatsApp us or
        book a visit. A real person replies, within one working day.</p>
      <p class="ct-status<?= $status['open'] ? ' is-open' : '' ?>"><span class="ct-status__dot" aria-hidden="true"></span><?= $e($status['text']) ?></p>
    </div>
  </section>

  <div class="sd-container">
    <div class="ct-ways">
      <div class="ct-way">
        <span class="ct-way__icon ct-way__icon--wa" aria-hidden="true"><i class="fa-brands fa-whatsapp"></i></span>
        <p class="ct-way__label">WhatsApp</p>
        <h2 class="ct-way__title"><?= $e($c['whatsapp_display']) ?></h2>
        <p class="ct-way__text"><?= $e(sdContactHoursLine()) ?>. For help with SalesDesk and your account.</p>
        <a class="pub-btn pub-btn-whatsapp ct-way__btn" href="<?= $e($waUrl) ?>" target="_blank" rel="noopener">
          <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat on WhatsApp</a>
      </div>
      <div class="ct-way">
        <span class="ct-way__icon ct-way__icon--mail" aria-hidden="true"><i class="fa-solid fa-envelope"></i></span>
        <p class="ct-way__label">Email</p>
        <h2 class="ct-way__title ct-way__title--long"><?= $e($c['email']) ?></h2>
        <p class="ct-way__text">Write any time. We reply in office hours, within one working day.</p>
        <a class="pub-btn pub-btn-ghost ct-way__btn" href="mailto:<?= $e($c['email']) ?>">Send an email</a>
      </div>
      <div class="ct-way">
        <div class="ct-way__top">
          <span class="ct-way__icon ct-way__icon--visit" aria-hidden="true"><i class="fa-solid fa-location-dot"></i></span>
          <span class="ct-badge">By appointment only</span>
        </div>
        <p class="ct-way__label">Visit us</p>
        <h2 class="ct-way__title"><?= $e($c['city'] . ', ' . $c['province']) ?></h2>
        <p class="ct-way__text"><?= $e($c['street'] . ', ' . $c['area']) ?>. Book a time and we’ll confirm by email.</p>
        <a class="pub-btn pub-btn-dark ct-way__btn" href="<?= $self ?>?topic=visit#message-form" data-ct-visit-link>Book a visit</a>
      </div>
    </div>
  </div>

  <div class="sd-container">
    <div class="ct-main">

      <section class="ct-form-card" id="message-form" aria-labelledby="ct-form-title" tabindex="-1">
<?php if ($done): ?>
        <div class="ct-sent" role="status">
          <span class="ct-sent__icon" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
          <h2 class="ct-form-card__title" id="ct-form-title">Message sent</h2>
          <p class="ct-sent__text">Thanks<?= $done['first'] !== '' ? ', ' . $e($done['first']) : '' ?>. We’ve emailed a copy to
            <strong><?= $e($done['email']) ?></strong>, and the team will reply within one working day.</p>
          <?php if (!empty($done['visit'])): ?>
          <p class="ct-sent__text">We’ll confirm your visit time by email. Visits are by appointment only, so please wait for
            our confirmation before you come in.</p>
          <?php endif; ?>
          <p class="ct-sent__more">Need us sooner? WhatsApp <a href="<?= $e($waUrl) ?>" target="_blank" rel="noopener"><?= $e($c['whatsapp_display']) ?></a>.</p>
          <a class="pub-btn pub-btn-ghost" href="<?= $self ?>#message-form">Send another message</a>
        </div>
<?php elseif ($msgUser): ?>
        <h2 class="ct-form-card__title" id="ct-form-title">Send us a message</h2>
        <div class="ct-signed">
          <p class="ct-signed__who"><span class="ct-signed__avatar" aria-hidden="true"><?= $e(mb_strtoupper(mb_substr(sdMsgPersonName($msgUser), 0, 1))) ?></span>
            <span><strong>You’re signed in as <?= $e(sdMsgPersonName($msgUser)) ?></strong> <span class="ct-muted">· <?= $e(sdMsgPersonLabel($msgUser)) ?></span></span></p>
          <p class="ct-signed__text">Messages from your account go to your <strong>Messages</strong> inbox, so the whole conversation and
            our replies stay in one place.</p>
          <a class="pub-btn pub-btn-primary pub-btn-lg" href="/app/messages?new=1#new"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Write to SalesDesk</a>
        </div>
        <p class="ct-muted ct-small">Not you? <a href="/auth/logout">Sign out</a></p>
<?php else: ?>
        <h2 class="ct-form-card__title" id="ct-form-title">Send us a message</h2>
        <p class="ct-form-card__sub">Tell us who you are and what it’s about, so the right person picks it up.</p>

        <?php if (!empty($form['msg'])): ?>
        <div class="ct-alert" role="alert">
          <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
          <div><strong><?= $e($form['msg']) ?></strong>
            <?php if ($errors): ?><ul><?php foreach ($errors as $k => $m): ?><li><a href="#ct-<?= $e($k) ?>"><?= $e($m) ?></a></li><?php endforeach; ?></ul><?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <form class="ct-form" method="post" action="<?= $self ?>" novalidate data-ct-form>
          <?= csrf_hidden_field() ?>
          <div class="ct-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

          <fieldset class="ct-roles">
            <legend class="pub-form-label">I am</legend>
            <div class="pub-chip-row">
              <?php foreach (SD_CONTACT_ROLES as $rk => $rl): ?>
              <label class="ct-role"><input type="radio" name="role" value="<?= $e($rk) ?>"<?= $rk === $role ? ' checked' : '' ?> data-ct-role><span><?= $e($rl) ?></span></label>
              <?php endforeach; ?>
            </div>
          </fieldset>

          <div class="pub-field">
            <label class="pub-form-label" for="ct-subject">What’s it about?</label>
            <select class="pub-form-input" id="ct-subject" name="subject" data-ct-subject>
              <?php foreach (SD_CONTACT_SUBJECTS as $rk => $list): ?>
              <optgroup label="<?= $e(SD_CONTACT_ROLES[$rk]) ?>" data-role="<?= $e($rk) ?>">
                <?php foreach ($list as $s): ?><option value="<?= $e($s) ?>"<?= $rk === $role && $s === $subject ? ' selected' : '' ?>><?= $e($s) ?></option><?php endforeach; ?>
              </optgroup>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="ct-note" role="note" data-ct-nudge<?= ($role === 'buyer' && $subject === SD_CONTACT_CAR) ? '' : ' hidden' ?>>
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            <p><strong>Fastest answer: enquire on the car’s page.</strong> Your enquiry goes straight to the dealership selling it.
              SalesDesk doesn’t hold the cars, so we’d only pass it on. <a href="/cars-for-sale/">Browse cars for sale</a></p>
          </div>

          <div class="pub-field" data-ct-visit<?= $subject === SD_CONTACT_VISIT ? '' : ' hidden' ?>>
            <label class="pub-form-label" for="ct-when">Preferred day and time</label>
            <input class="pub-form-input" id="ct-when" name="visit_when" maxlength="100" value="<?= $e($val('when')) ?>" placeholder="e.g. Tuesday morning">
            <p class="ct-help">Visits are by appointment only: Mon–Fri <?= $e(SD_CONTACT_HOURS[1][0] . '–' . SD_CONTACT_HOURS[1][1]) ?> or Sat
              <?= $e(SD_CONTACT_HOURS[6][0] . '–' . SD_CONTACT_HOURS[6][1]) ?>. We’ll confirm a time by email.</p>
          </div>

          <div class="ct-row">
            <div class="pub-field<?= isset($errors['name']) ? ' has-error' : '' ?>">
              <label class="pub-form-label" for="ct-name">Full name</label>
              <input class="pub-form-input" id="ct-name" name="name" autocomplete="name" maxlength="100" required value="<?= $e($val('name')) ?>"<?= $fieldErr('name') ?>>
              <?= $errLine('name') ?>
            </div>
            <div class="pub-field<?= isset($errors['email']) ? ' has-error' : '' ?>">
              <label class="pub-form-label" for="ct-email">Email</label>
              <input class="pub-form-input" id="ct-email" name="email" type="email" autocomplete="email" maxlength="190" required value="<?= $e($val('email')) ?>"<?= $fieldErr('email') ?>>
              <?= $errLine('email') ?>
            </div>
          </div>

          <div class="pub-field<?= isset($errors['phone']) ? ' has-error' : '' ?>">
            <label class="pub-form-label" for="ct-phone">Phone <small>(optional)</small></label>
            <input class="pub-form-input ct-phone" id="ct-phone" name="phone" type="tel" autocomplete="tel" maxlength="30" value="<?= $e($val('phone')) ?>"<?= $fieldErr('phone') ?>>
            <?= isset($errors['phone']) ? $errLine('phone') : '<p class="ct-help">Add it if you’d like us to WhatsApp or call you back.</p>' ?>
          </div>

          <div class="pub-field<?= isset($errors['body']) ? ' has-error' : '' ?>">
            <label class="pub-form-label" for="ct-body">Your message</label>
            <textarea class="pub-form-input ct-body" id="ct-body" name="body" rows="7" maxlength="<?= SD_CONTACT_BODY_MAX ?>" required<?= $fieldErr('body') ?> data-ct-body><?= $e($val('body')) ?></textarea>
            <div class="ct-help ct-help--split"><span>Text only. Please don’t send ID or bank details.</span>
              <span class="ct-count" aria-live="polite"><span data-ct-count><?= $e(number_format($bodyLen, 0, '.', ' ')) ?></span> / <?= $e(number_format(SD_CONTACT_BODY_MAX, 0, '.', ' ')) ?></span></div>
            <?= $errLine('body') ?>
          </div>

          <div class="ct-consent<?= isset($errors['consent']) ? ' has-error' : '' ?>">
            <label class="ct-consent__label" for="ct-consent">
              <input type="checkbox" id="ct-consent" name="consent" value="1"<?= !empty($v['consent']) ? ' checked' : '' ?> required<?= $fieldErr('consent') ?>>
              <span>SalesDesk may use these details to reply to me. We keep your message for <?= SD_CONTACT_KEEP_MONTHS ?> months, then delete it.
                <a href="/privacy">Privacy policy</a></span>
            </label>
            <?= $errLine('consent') ?>
          </div>

          <div class="ct-send">
            <button class="pub-btn pub-btn-primary pub-btn-lg" type="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send message</button>
            <span class="ct-muted ct-small">We’ll email you a copy straight away.</span>
          </div>
        </form>
<?php endif; ?>
      </section>

      <aside class="ct-side" aria-label="Office details">
        <div class="ct-card ct-office">
          <div class="ct-map" role="img" aria-label="Map: the corner of Brand Road and Swart Drive, President Park, Midrand">
            <svg aria-hidden="true" focusable="false" viewBox="0 0 360 180" preserveAspectRatio="xMidYMid slice">
              <rect width="360" height="180" fill="#ececec"/>
              <rect x="20" y="14" width="150" height="62" rx="6" fill="#e2e6df"/>
              <rect x="222" y="120" width="120" height="52" rx="6" fill="#e2e6df"/>
              <rect x="222" y="14" width="64" height="58" rx="6" fill="#f4f4f4"/>
              <path d="M0 132 L360 120" stroke="#f9f9f9" stroke-width="8"/>
              <path d="M300 0 L292 180" stroke="#f9f9f9" stroke-width="8"/>
              <path d="M0 98 L360 86" stroke="#ffffff" stroke-width="18"/>
              <path d="M200 0 L190 180" stroke="#ffffff" stroke-width="16"/>
              <text x="22" y="122" font-family="DM Mono, monospace" font-size="10" fill="#5c5c5c" letter-spacing="1.5">BRAND RD</text>
              <text x="210" y="168" font-family="DM Mono, monospace" font-size="10" fill="#5c5c5c" letter-spacing="1.5" transform="rotate(-87 210 168)">SWART DR</text>
              <circle cx="195" cy="92" r="16" fill="#f26b1d" fill-opacity=".18"/>
              <path d="M195 92 C188 80 181 74 181 64 a14 14 0 0 1 28 0 C209 74 202 80 195 92z" fill="#f26b1d"/>
              <circle cx="195" cy="64" r="5" fill="#ffffff"/>
            </svg>
          </div>
          <div class="ct-card__body">
            <div class="ct-card__head">
              <h2 class="ct-card__title">Our office</h2>
              <span class="ct-badge">By appointment only</span>
            </div>
            <address class="ct-address"><?= $e($c['street']) ?><br><?= $e($c['area']) ?><br><?= $e($c['city'] . ', ' . $c['postal_code']) ?></address>
            <div class="ct-card__actions">
              <a class="pub-btn pub-btn-ghost pub-btn-sm" href="<?= $e(sdContactMapsUrl()) ?>" target="_blank" rel="noopener">Open in Google Maps</a>
              <a class="pub-btn pub-btn-ghost pub-btn-sm" href="<?= $e(sdContactDirectionsUrl()) ?>" target="_blank" rel="noopener">Get directions</a>
            </div>
          </div>
        </div>

        <div class="ct-card ct-card__body">
          <h2 class="ct-card__title">Office and WhatsApp hours</h2>
          <dl class="ct-hours">
            <div><dt>Monday to Friday</dt><dd><?= $e(SD_CONTACT_HOURS[1][0] . '–' . SD_CONTACT_HOURS[1][1]) ?></dd></div>
            <div><dt>Saturday</dt><dd><?= $e(SD_CONTACT_HOURS[6][0] . '–' . SD_CONTACT_HOURS[6][1]) ?></dd></div>
            <div><dt>Sunday and public holidays</dt><dd>Closed</dd></div>
          </dl>
          <p class="ct-muted ct-small">Messages and emails sent after hours are answered the next working day.</p>
        </div>

        <div class="ct-card ct-card__body ct-company">
          <h2 class="ct-card__title">Company details</h2>
          <p><?= $e(SD_LEGAL['name']) ?>, trading as SalesDesk. Registered address as above.</p>
          <p>Privacy requests (POPIA) go to our Information Officer:
            <a href="mailto:<?= $e(SD_LEGAL['io_email']) ?>"><?= $e(SD_LEGAL['io_email']) ?></a></p>
        </div>

        <nav class="ct-card ct-links" aria-label="Other help">
          <a href="/how-it-works/brokers">How it works for brokers <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
          <a href="/how-it-works/dealers">How it works for dealerships <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
          <a href="/cars-for-sale/">Browse cars for sale <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        </nav>
      </aside>
    </div>
  </div>

  <section class="sd-container ct-faq" aria-labelledby="ct-faq-title">
    <div class="ct-faq__inner">
      <h2 class="ct-faq__title" id="ct-faq-title">Questions we get a lot</h2>
      <?php require 'views/partials/faq.php'; ?>
    </div>
  </section>

</div>
<?php
$pageContent = ob_get_clean();
$extraCss = ($extraCss ?? '') . '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/contact.css')) . '">' . "\n";
$extraJs  = ['/assets/js/contact.js'];
require_once 'views/layout-public.php';
