<?php
/**
 * SalesDesk — Privacy policy, with the POPIA section (/privacy, /privacy#popia; /popia redirects here).
 * Built 13 Dec 2026 (docs/decisions/legal-pages.md). Business details and the "Last updated" date come from
 * includes/legal.php; every retention period comes from sdLegalFacts(), which reads the code and settings that apply
 * it. When something here stops being true, change the page and SD_LEGAL_UPDATED in the same upload.
 * Styles: assets/css/legal.css (shared with /terms). No auth required.
 */

declare(strict_types=1);

require_once 'includes/security.php';
require_once 'includes/visitor.php';
require_once 'includes/functions.php';
require_once 'includes/session.php';
require_once 'includes/assets.php';
require_once 'includes/legal.php';

applyCachePolicy('public');
$visitor = sdVisitorPeek();

$e  = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$f  = sdLegalFacts();
$L  = SD_LEGAL;
$io = '<a href="mailto:' . $e($L['io_email']) . '">' . $e($L['io_email']) . '</a>';
$leadKeep = sdLegalDuration($f['lead_days']);

$pageTitle     = 'Privacy policy | SalesDesk';
$ogTitle       = 'Privacy policy | SalesDesk';
$ogDescription = 'What SalesDesk collects, who sees it, how long we keep it and your rights under POPIA.';
$canonicalUrl  = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za') . '/privacy';
$layoutVariant = 'wide';
$showBreadcrumb = true;
$breadcrumbs   = [['Privacy policy', null]];

$toc = [
    'summary'  => 'The short version',
    'who'      => 'Who we are',
    'buyers'   => 'If you’re looking for a car',
    'clients'  => 'Staying with your broker',
    'pros'     => 'If you use SalesDesk for work',
    'cookies'  => 'Cookies',
    'sharing'  => 'Who else handles it',
    'keep'     => 'How long we keep it',
    'security' => 'Keeping it safe',
    'popia'    => 'Your rights under POPIA',
    'changes'  => 'Changes to this policy',
];

ob_start();
?>
<div class="lg-page">

  <header class="lg-head">
    <p class="lg-head__eyebrow">Legal</p>
    <h1 class="lg-head__title">Privacy policy</h1>
    <p class="lg-head__sub">How SalesDesk looks after your personal information, in plain language. This policy
      follows the Protection of Personal Information Act (POPIA).</p>
    <p class="lg-head__meta">Last updated <?= $e(sdLegalUpdatedText()) ?> · <a href="/terms">Terms</a></p>
  </header>

  <div class="lg-layout">
    <?= sdLegalToc($toc) ?>

    <article class="lg-body">

      <section class="lg-sec lg-summary" id="summary">
        <h2>The short version</h2>
        <ul class="lg-ticks">
          <li>When you enquire about a car, your details go to the <strong>dealership selling it</strong>. The broker
            whose desk you used sees only your first name, the car and how the enquiry is going.</li>
          <li>Buyer details are cleared from enquiries after <strong><?= $e($leadKeep) ?></strong>.</li>
          <li>We don’t sell your information, and we don’t use advertising trackers or other companies’
            analytics. We count visits ourselves, as totals.</li>
          <li>Our servers are in South Africa.</li>
          <li>You can ask what we hold about you, have it corrected or deleted, or complain to the Information
            Regulator. Write to our Information Officer at <?= $io ?>.</li>
        </ul>
      </section>

      <section class="lg-sec" id="who">
        <h2>Who we are</h2>
        <p>SalesDesk is a car sales platform. Dealerships list their cars; independent brokers show those cars on their
          own online showrooms (“desks”); buyers enquire, and the dealership sells the car. SalesDesk is the
          <strong>responsible party</strong> under POPIA for the information collected on this website.</p>
        <dl class="lg-facts">
          <?php foreach (sdLegalIdentityLines() as [$label, $value]): ?>
          <div><dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd></div>
          <?php endforeach; ?>
          <div><dt>Information Officer</dt><dd><?= $e($L['io_name']) ?>, <?= $io ?></dd></div>
        </dl>
        <p>Once a dealership receives your enquiry, it uses your details to help you buy the car, and it is
          responsible for how it uses them from then on.</p>
      </section>

      <section class="lg-sec" id="buyers">
        <h2>If you’re looking for a car</h2>

        <h3>Browsing</h3>
        <p>You can browse and enquire without an account and without telling us who you are. When you save a car or look at
          a car’s page, we set a cookie on your device (see <a href="#cookies">Cookies</a>) and keep a visitor record
          with your IP address, so your saved and recently viewed cars work and so we can count a desk’s visitors
          once.</p>
        <p>If a broker’s link or desk brought you here, we remember which broker, so they’re credited if you enquire or
          open an account. See <a href="#clients">Staying with your broker</a>, which also says how to switch it off.</p>
        <p>We also count, as totals per day, how many people visit SalesDesk, how often each car is shown and opened, how often people tap WhatsApp,
          Enquire, Photos, Save or Share, and which kind of website visitors came from (for example Google or WhatsApp).
          To count each person once a day we keep a scrambled code that changes every day and is deleted after a day. The
          totals can’t be traced back to you. Brokers, dealerships and sales executives see the totals for the desks
          and cars; our own team sees the totals for all of SalesDesk.</p>

        <h3>Your SalesDesk account (My SalesDesk)</h3>
        <p>You can open a free account to keep your saved cars, alerts and enquiries on every device. We keep:</p>
        <ul>
          <li>your email address, and your first name and mobile number if you give them;</li>
          <li>the cars you save, your alerts, and which of your enquiries belong to the account;</li>
          <li>the broker who brought you to SalesDesk, or whose desk you signed up on, if there was one (see
            <a href="#clients">Staying with your broker</a>);</li>
          <li>for each device you’re signed in on, a scrambled code that keeps you signed in for up to
            <?= $e(sdLegalDuration($f['buyer_device_days'])) ?> after you last used it.</li>
        </ul>
        <p>There’s no password: we email you a code each time you sign in, which works for <?= $e($f['buyer_code_mins']) ?>
          minutes and is kept only in scrambled form. In My SalesDesk your enquiries show only the car, the dealership,
          the date and whether the car is still for sale.</p>
        <p>You can change your details, sign out on every device, or delete your account in My SalesDesk at any time.
          Deleting it removes your saved cars and alerts at once; enquiries you sent stay with the dealership as they
          would without an account. An account nobody has signed in to for <strong><?= $e($f['buyer_months']) ?>
          months</strong> is deleted.</p>

        <h3>Enquiring about a car</h3>
        <p>When you enquire, we collect:</p>
        <ul>
          <li>your name and phone number, and your email address if you give it;</li>
          <li>when you plan to buy, and your message if you write one;</li>
          <li>the car, and the desks or broker links you came through, with the dates and the kind of website or app
            (for example WhatsApp);</li>
          <li>that you agreed to share your details, and when.</li>
        </ul>
        <p>We email you a code to confirm the enquiry is really yours. If you’re signed in to your SalesDesk account and
          use its email address, the enquiry counts as confirmed without a code.</p>
        <p>Who sees it:</p>
        <ul>
          <li><strong>The dealership selling the car</strong> and its sales team get your details so they can contact
            you.</li>
          <li><strong>The broker</strong> who brought you to SalesDesk, or whose desk or link you used (or whose client you are; see
            <a href="#clients">Staying with your broker</a>) sees your first name, the car and how the enquiry is
            going. Brokers don’t see your phone number or email address.</li>
          <li><strong>SalesDesk staff</strong> who look after that dealership.</li>
        </ul>
        <p>If you choose to enquire by WhatsApp, we save the enquiry first and then open a WhatsApp chat with the
          dealership or its sales executive, never the broker. WhatsApp handles that chat under its own privacy
          policy.</p>

        <h3>Enquiring about a private seller’s car</h3>
        <p>Some cars are sold by private people, not dealerships, and are marked “Private seller”. When you enquire
          about one, we send your name, mobile number, email address (if you give it) and message to that seller by
          email and in their SalesDesk account, so they can contact you. You tick a box to agree to this first. There’s
          no broker and no commission on these cars, and the seller’s own number is never shown. We clear your details
          from the enquiry when the car is sold or taken off SalesDesk, or after
          <?= $e($leadKeep) ?> at the latest. The seller is responsible for what they keep from it.</p>

        <h3>Messages with a private seller</h3>
        <p>When you’re signed in to your SalesDesk account, you can message a private seller about their car instead.
          We keep the messages, and show them to you and the seller in your accounts; we email the other side when a new
          message arrives. <strong>Neither of you sees the other’s number</strong> unless you press “Share my number”, which
          shows your mobile number to that person, in that conversation only. Messages that mention things like
          deposits, couriers or payment links are marked, and both of you see a warning. Either side can report the
          other: SalesDesk then reads that conversation (and only that one) to decide what to do, and may close it. Shared
          numbers are cleared when the car comes off SalesDesk, and the conversation is deleted
          <?= $e(sdLegalDuration($f['pmsg_days'])) ?> later, or after <?= (int) $f['pmsg_idle_months'] ?> months with no
          message.</p>
        <p>In the conversation, either of you can suggest times to <strong>view the car</strong>, and the other picks one.
          We keep the times and email you both, with a calendar invite and a reminder on the day. The calendar invite
          has the car and the time only. SalesDesk never asks for or keeps an address: you agree where to meet between
          yourselves. Viewings are deleted with the conversation.</p>

        <h3>Trading in your car</h3>
        <p>After you enquire about a dealership’s car, you can put your own car up for offers from dealerships. It’s
          listed from your SalesDesk account like any car you sell (see below), for dealerships only. The dealership you
          enquired with sees it first, for <?= (int) $f['trade_hours'] ?> hours, and knows it’s from your enquiry; then
          other dealerships can make offers too.</p>

        <h3>Car requests</h3>
        <p>If you ask us to email you cars that match what you’re looking for, we keep only your email address and
          the search. We send a link to confirm first; a request that isn’t confirmed is deleted after
          <?= $e(sdLegalDuration($f['request_pending'])) ?>. A request runs for <?= $e(sdLegalDuration($f['request_days'])) ?>
          unless you renew it, and every email has a link to stop it. When it ends, your email address is
          deleted.</p>

        <h3>Writing to us on the contact page</h3>
        <p>When you send us a message on our <a href="/contact">contact page</a>, we keep your name, email address,
          phone number (if you give it), what you wrote and what it’s about, so we can reply. Your IP address is kept
          only in scrambled form, to stop one connection sending too many messages. We email you a copy, and delete
          the message <?= $e($f['contact_months']) ?> months after you sent it.</p>

        <h3>What’s my car worth?</h3>
        <p>When you ask what your car is worth on our <a href="/sell-my-car">Sell your car</a> page, we compare it with
          the asking prices of similar cars on SalesDesk. We keep nothing about you or the car you asked about.</p>

        <h3>Emailing a comparison</h3>
        <p>When you email a car comparison to yourself or someone else, we send it and keep nothing about the
          person it went to.</p>

        <h3>On your device only</h3>
        <p>If you tick “Remember my details on this device” on an enquiry form, your details are stored in your
          browser, not by SalesDesk. Untick it, or clear your browser’s site data, to remove them.</p>
      </section>

      <section class="lg-sec" id="selling">
        <h2>If you sell your own car</h2>
        <p>You can list up to <?= (int) $f['private_cars'] ?> of your own cars at a time from your SalesDesk account. For
          that we keep, besides your account:</p>
        <ul>
          <li><strong>Your mobile number</strong>, so SalesDesk can contact you about your cars. Buyers never see it.
            Your email address is confirmed by the code you sign in with.</li>
          <li><strong>The car’s details, photos, price and town</strong>, which buyers see with your first name.</li>
          <li><strong>The registration number and whether the car is paid off</strong>, which buyers never see. We use
            them to check the car and to stop the same car being listed twice. The registration number is cleared when
            the car is sold or taken off SalesDesk.</li>
          <li><strong>The enquiries and messages buyers send you</strong>, which we show you and email to you. Your number
            is shown to a buyer only if you share it in your conversation with them.</li>
          <li><strong>Your car’s figures</strong>: how often it was viewed and saved, and which dealerships looked at
            it. We show you the totals, never who the buyers were.</li>
          <li><strong>Whether it sold on SalesDesk</strong>, if you tell us when you take it off (to a buyer you met
            here, to a dealership through SalesDesk, somewhere else, or not selling). Only SalesDesk sees your answer; we
            use it to count how well SalesDesk works for sellers.</li>
        </ul>
        <p>To keep dealers posing as private sellers, and scams, off SalesDesk, we check each car before it goes live:
          whether your mobile number is on other SalesDesk accounts, how many private cars those accounts sold lately,
          and whether a photo matches another car on SalesDesk. For the photo check we keep a <strong>fingerprint</strong>
          of each photo (a short number worked out from the picture, from which the photo can’t be rebuilt), and delete
          it <?= $e(sdLegalDuration($f['print_days'])) ?> after the car is sold or with the car. These checks only flag a
          car for a person at SalesDesk to look at; they never decide anything by themselves. If it looks like you sell
          cars for a living, we may email you once to suggest a dealership account.</p>
        <p>Every <?= (int) $f['private_still_days'] ?> days we email to ask whether the car is still for sale. With no
          answer in <?= (int) $f['private_answer_days'] ?> days the car is hidden until you answer, and a car hidden for
          <?= $e(sdLegalDuration($f['private_hidden_days'])) ?> is taken off SalesDesk.</p>
        <h3>Offers from dealerships</h3>
        <p>If you choose to take offers from dealerships, dealerships on SalesDesk see your car with its town and
          province, never your name or number. Only when you <strong>accept a dealership’s offer</strong> do we give that
          dealership your first name, mobile number and the car’s registration number, so it can book an inspection,
          and give you the dealership’s name and address. The dealership may use your details only for buying that car.
          We clear them from the offer <?= $e(sdLegalDuration($f['private_offer_days'])) ?> after the deal is marked
          bought or fell through.</p>
        <p>If you lower your car’s price, we email the buyers who saved it and those whose car alerts match it. They
          don’t get your name or number.</p>
        <p>SalesDesk checks every car before it goes live, and may turn one down or take it off, telling you why. A car
          that was turned down and not changed is removed after <?= $e(sdLegalDuration($f['private_declined_days'])) ?>.
          Buyers’ details we send you are for this car only: don’t use them for anything else or pass them on, and
          delete them once the car is sold.</p>
      </section>

      <section class="lg-sec" id="clients">
        <h2>Staying with your broker</h2>
        <p>Brokers earn commission for the buyers they introduce, so a buyer stays with the broker who first brought
          them:</p>
        <h3>Before you enquire</h3>
        <ul>
          <li>When you arrive on SalesDesk through a broker’s link (from WhatsApp, Facebook, X or anywhere else) or on
            their desk, we remember that broker for this browser, for <strong><?= $e(sdLegalDuration($f['ref_days'])) ?></strong> after you last arrived
            through them. If you enquire about any car, or open an account, that broker is credited.</li>
          <li>If another broker brings you back, the first one keeps you for <strong><?= $e(sdLegalDuration($f['ref_hold_days'])) ?></strong> after you last
            arrived through them. After that, the new broker is remembered instead.</li>
          <li>We keep the date, the broker, the kind of website or app you came from, your kind of device and a
            scrambled code of your IP address.</li>
          <li><strong>If you carry on in another browser or on another device</strong> (for example, you open a link in
            the Facebook app and then use Safari), we may recognise that it’s on the same internet connection as someone
            a broker brought here in the last <?= $e(sdLegalDuration($f['match_days'])) ?>, and credit that broker. This is automatic. We only do it when the
            connection points to one broker and isn’t shared by many people, and a broker’s own link or desk always
            comes first. The enquiry form names the broker before you send it. If it’s the wrong one,
            <a href="/contact">tell us</a> and we’ll look into it.</li>
          <li><strong>You can object at any time:</strong> choose <strong>Cookie preferences</strong> at the bottom of
            any page and switch Functional off. We stop, and delete what we remembered for that browser, its internet connections included. SalesDesk works
            the same without it.</li>
        </ul>
        <h3>After you enquire or sign up</h3>
        <ul>
          <li>When you confirm an enquiry credited to a broker, you become that broker’s client for
            <strong><?= $e($f['lock_months']) ?> months</strong> from your latest enquiry.</li>
          <li>When you open a SalesDesk account and a broker brought you to SalesDesk, or you open it on a broker’s
            desk, you become that broker’s client for <?= $e($f['lock_months']) ?> months too. We say so before you sign
            up. With no broker, opening an account doesn’t tie you to any broker, and if you’re already a broker’s client, you stay theirs.</li>
          <li>During that time, if you enquire about a car through another desk or straight on SalesDesk, that
            enquiry goes to your broker. This doesn’t apply to paid listings on another broker’s desk.</li>
          <li>To recognise you, we keep a scrambled code (a hash) made from your phone number and email address, not
            the number or address itself.</li>
          <li>When the <?= $e($f['lock_months']) ?> months run out, the codes are deleted. If you’d like it ended
            sooner, write to our Information Officer.</li>
        </ul>
      </section>

      <section class="lg-sec" id="pros">
        <h2>If you use SalesDesk for work</h2>
        <p>This part is for brokers, dealerships and sales executives with a SalesDesk account.</p>

        <h3>Your account</h3>
        <ul>
          <li>Your name, email address, phone number, role and the dealership you work with.</li>
          <li>Your password, stored only in scrambled (hashed) form: nobody at SalesDesk can read it.</li>
          <li>Brokers: your desk’s name, photo, description and social links. These are public on your desk.</li>
          <li>If you sign in to YouTube, TikTok, X, Facebook or Instagram to show your followers, we read your
            account’s id, handle and follower count once. We don’t keep access to the account and can’t post for
            you.</li>
        </ul>

        <h3>Money</h3>
        <ul>
          <li>Your bank details, encrypted, used only to pay you commission and paid listing earnings.</li>
          <li>Your account number, invoices, payments and payouts. When you pay us by EFT, we see what your bank puts on our
            bank statement: the date, the amount and the reference.</li>
          <li>If you pay online, the payment is handled by Stitch, or PayFast for older subscriptions. We never see or
            store your card number.</li>
        </ul>

        <h3>Your work in the portal</h3>
        <ul>
          <li>Leads, notes, follow-ups and the actions you take.</li>
          <li>Brokers: how your desk performs (visits, where they came from, car views, taps, enquiries and sales).
            Dealerships and sales executives on SalesDesk can see these figures, to decide which desks to place their
            cars on. They can’t see your earnings or your buyers’ details.</li>
          <li>An audit log of who changed what, and when, with the IP address it came from.</li>
          <li>Conversations with the SalesDesk team in Messages, deleted <?= $e($f['msg_years']) ?> years after the
            last message. Messages are text only.</li>
        </ul>

        <h3>Emails from us</h3>
        <p>We send emails the service needs: new leads, invoices, payouts, security codes. Announcements and the
          weekly stock email can be turned off from the link in each email.</p>

        <h3>If we invited you to join</h3>
        <p>We may email a broker once, at a business address that is public or that someone passed on to us, to
          invite them to SalesDesk. We record where we got the address. There are no reminders, the invite’s
          details are deleted after <?= $e(sdLegalDuration($f['invite_days'])) ?>, and if you choose “Don’t contact
          me again” we keep only a scrambled code of your address so we never email you again.</p>
      </section>

      <section class="lg-sec" id="cookies">
        <h2>Cookies</h2>
        <p>Cookies are small files a website stores in your browser. SalesDesk uses as few as it can. We use
          <strong>no advertising or social media trackers, and no other company’s analytics</strong>, and our fonts and icons come from our
          own server.</p>
        <div class="lg-table-wrap">
          <table class="lg-table">
            <thead>
              <tr><th scope="col">Cookie</th><th scope="col">What it does</th><th scope="col">How long</th><th scope="col">Kind</th></tr>
            </thead>
            <tbody>
              <tr>
                <td data-label="Cookie"><code>SD_SESS</code></td>
                <td data-label="What it does">Keeps you signed in and protects forms against fraud.</td>
                <td data-label="How long">Until you sign out or stop using the site for a while</td>
                <td data-label="Kind">Strictly necessary</td>
              </tr>
              <tr>
                <td data-label="Cookie"><code>sd_cookie_consent</code></td>
                <td data-label="What it does">Remembers your cookie choice.</td>
                <td data-label="How long">12 months</td>
                <td data-label="Kind">Strictly necessary</td>
              </tr>
              <tr>
                <td data-label="Cookie"><code>sd_vid</code></td>
                <td data-label="What it does">Remembers the cars you save and the cars you viewed in the last
                  <?= $e($f['recent_days']) ?> days, and counts you once as a desk’s visitor and once a day in our visit totals.</td>
                <td data-label="How long"><?= $e(sdLegalDuration($f['visitor_days'])) ?></td>
                <td data-label="Kind">Strictly necessary</td>
              </tr>
              <tr>
                <td data-label="Cookie"><code>sd_cache_epoch</code></td>
                <td data-label="What it does">Makes sure your browser loads the latest version of the site after an
                  update.</td>
                <td data-label="How long">12 months</td>
                <td data-label="Kind">Strictly necessary</td>
              </tr>
              <tr>
                <td data-label="Cookie">Your broker (uses <code>sd_vid</code>)</td>
                <td data-label="What it does">Remembers the broker whose link or desk brought you here, so that if you
                  enquire or sign up later, they’re credited. On unless you switch Functional off.</td>
                <td data-label="How long"><?= $e(sdLegalDuration($f['ref_days'])) ?></td>
                <td data-label="Kind">Functional</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p>You can change your choice at any time with <strong>Cookie preferences</strong> at the bottom of every
          page. We keep a record of each choice, with your IP address only in scrambled form, so we can show what
          was agreed to.</p>
      </section>

      <section class="lg-sec" id="sharing">
        <h2>Who else handles it</h2>
        <p>Besides the dealerships and brokers described above, these services handle personal information for us,
          only to provide SalesDesk:</p>
        <ul>
          <li><strong>Our hosting provider</strong>, whose servers are in South Africa.</li>
          <li><strong>Our email provider</strong>, which delivers the emails we send.</li>
          <li><strong>Stitch and PayFast</strong>, only when an account holder pays online.</li>
          <li><strong>WhatsApp, YouTube, TikTok, X, Facebook and Instagram</strong>, only when you choose to use them
            with SalesDesk. Those companies may process information outside South Africa under their own privacy
            policies.</li>
        </ul>
        <p>We don’t sell personal information or give it to anyone for their own marketing. We disclose it to
          others only when the law requires us to, for example under a court order.</p>
      </section>

      <section class="lg-sec" id="keep">
        <h2>How long we keep it</h2>
        <div class="lg-table-wrap">
          <table class="lg-table lg-table--two">
            <thead><tr><th scope="col">Information</th><th scope="col">Kept for</th></tr></thead>
            <tbody>
              <tr><td data-label="Information">Your details on an enquiry (name, phone, email, message, notes about you)</td>
                  <td data-label="Kept for"><?= $e($leadKeep) ?>, then cleared. The record that an enquiry happened
                  (car, desk, dates, outcome, commission) is kept without your details for accounting.</td></tr>
              <tr><td data-label="Information">Scrambled phone and email codes for staying with your broker</td>
                  <td data-label="Kept for"><?= $e($f['lock_months']) ?> months after your latest enquiry</td></tr>
              <tr><td data-label="Information">The broker who brought you, and each arrival through a broker (with your IP address in scrambled form)</td>
                  <td data-label="Kept for"><?= $e(sdLegalDuration($f['ref_days'])) ?>, or until you switch it off. How an enquiry was credited stays with the enquiry’s record.</td></tr>
              <tr><td data-label="Information">Which internet connections your browser used lately (IP address in scrambled form)</td>
                  <td data-label="Kept for">Up to 2 weeks after it was last used there, or until you switch it off</td></tr>
              <tr><td data-label="Information">Your SalesDesk account (email, name, mobile, saved cars, alerts)</td>
                  <td data-label="Kept for">Until you delete it, or <?= $e($f['buyer_months']) ?> months after you last signed in</td></tr>
              <tr><td data-label="Information">Sign-in codes for your SalesDesk account (scrambled)</td>
                  <td data-label="Kept for">Until used, and at most a day after they run out</td></tr>
              <tr><td data-label="Information">A buyer’s details on an enquiry to a private seller</td>
                  <td data-label="Kept for">Until the car is sold or taken off SalesDesk, or <?= $e($leadKeep) ?> at the latest</td></tr>
              <tr><td data-label="Information">Messages between a buyer and a private seller, and numbers shared in them</td>
                  <td data-label="Kept for">Numbers until the car comes off SalesDesk; messages <?= $e(sdLegalDuration($f['pmsg_days'])) ?> after that, or <?= (int) $f['pmsg_idle_months'] ?> months after the last message</td></tr>
              <tr><td data-label="Information">A report on a private car or a buyer (what was written)</td>
                  <td data-label="Kept for"><?= (int) $f['preport_months'] ?> months after SalesDesk handles it</td></tr>
              <tr><td data-label="Information">Fingerprints of car photos (a number, not the photo)</td>
                  <td data-label="Kept for">While the car is on SalesDesk, and <?= $e(sdLegalDuration($f['print_days'])) ?> after it’s sold</td></tr>
              <tr><td data-label="Information">A private seller’s registration number</td>
                  <td data-label="Kept for">Until the car is sold or taken off SalesDesk</td></tr>
              <tr><td data-label="Information">A private seller’s first name, mobile number and registration number on an accepted dealership offer</td>
                  <td data-label="Kept for"><?= $e(sdLegalDuration($f['private_offer_days'])) ?> after the deal is marked bought or fell through</td></tr>
              <tr><td data-label="Information">Car request email address</td>
                  <td data-label="Kept for">While the request is on</td></tr>
              <tr><td data-label="Information">Visitor records and car views (with IP address)</td>
                  <td data-label="Kept for">IP address cleared <?= $e(sdLegalDuration($f['visitor_days'])) ?> after your last visit</td></tr>
              <tr><td data-label="Information">Desk visitor counts (IP address in scrambled form)</td>
                  <td data-label="Kept for"><?= $e(sdLegalDuration($f['desk_visit_days'])) ?> after your last visit</td></tr>
              <tr><td data-label="Information">The scrambled daily code we count visits with</td>
                  <td data-label="Kept for">A day; the totals, which hold nothing about you, are kept</td></tr>
              <tr><td data-label="Information">IP address and browser in the audit log</td>
                  <td data-label="Kept for"><?= $e($f['audit_ip_months']) ?> months</td></tr>
              <tr><td data-label="Information">Failed sign-in attempts</td>
                  <td data-label="Kept for"><?= $e(sdLegalDuration($f['login_days'])) ?></td></tr>
              <tr><td data-label="Information">Messages sent on the contact page</td>
                  <td data-label="Kept for"><?= $e($f['contact_months']) ?> months after you sent it</td></tr>
              <tr><td data-label="Information">Messages with the SalesDesk team</td>
                  <td data-label="Kept for"><?= $e($f['msg_years']) ?> years after the last message</td></tr>
              <tr><td data-label="Information">Account details</td>
                  <td data-label="Kept for">While your account is open. When it closes we delete or anonymise them,
                  except invoices and payment records, which tax law requires us to keep for 5 years.</td></tr>
            </tbody>
          </table>
        </div>
        <p>Emails already sent about your enquiry, for example to the dealership, stay in the recipient’s mailbox. We
          can’t recall them; the recipient is responsible for them.</p>
      </section>

      <section class="lg-sec" id="security">
        <h2>Keeping it safe</h2>
        <ul>
          <li>The whole site runs over an encrypted connection (HTTPS).</li>
          <li>Passwords are hashed and bank details are encrypted.</li>
          <li>People see only what their role needs: a dealership sees its own leads, and a broker never sees a buyer’s
            contact details.</li>
          <li>Sensitive admin actions need an extra emailed code, and every change is recorded in the audit log.</li>
        </ul>
        <p>If personal information is ever accessed by someone who shouldn’t have it, we’ll tell the Information
          Regulator and the people affected as soon as we reasonably can, as POPIA requires.</p>
      </section>

      <section class="lg-sec lg-popia" id="popia">
        <h2>Your rights under POPIA</h2>
        <p>The Protection of Personal Information Act gives you the right to:</p>
        <ul class="lg-ticks">
          <li><strong>know</strong> whether we hold personal information about you, and get a copy of it;</li>
          <li><strong>have it corrected</strong> if it’s wrong, or <strong>deleted</strong> if we no longer may keep
            it;</li>
          <li><strong>object</strong> to us using it, and <strong>withdraw your consent</strong> where we rely on
            it;</li>
          <li><strong>refuse direct marketing</strong>, at any time, from the link in any email;</li>
          <li><strong>complain</strong> to the Information Regulator.</li>
        </ul>

        <h3>How to use your rights</h3>
        <p>Email our Information Officer, <?= $e($L['io_name']) ?>, at <?= $io ?>. Tell us what you’d like and how
          to reach you. We may ask you to prove who you are before we share or change anything, and we’ll reply within
          30 days.</p>

        <h3>Why we may use your information</h3>
        <ul>
          <li><strong>Your consent:</strong> enquiries and car requests.</li>
          <li><strong>Our agreements</strong> with you as a broker, dealership or sales executive: your account,
            leads, invoices and payouts.</li>
          <li><strong>The law:</strong> tax and accounting records.</li>
          <li><strong>Legitimate interests:</strong> keeping SalesDesk secure, preventing fraud, and crediting the broker
            who introduced a buyer (you can object, see <a href="#clients">Staying with your broker</a>).</li>
        </ul>

        <h3>Children</h3>
        <p>SalesDesk is for adults. We don’t knowingly collect information about anyone under 18.</p>

        <h3>Complaints</h3>
        <p>Please talk to us first, so we can put it right. You can also complain to the Information Regulator
          (South Africa) at <a href="https://inforegulator.org.za" rel="noopener" target="_blank">inforegulator.org.za</a>.</p>
      </section>

      <section class="lg-sec" id="changes">
        <h2>Changes to this policy</h2>
        <p>When we change this policy, we update the date at the top. If a change affects how we use information you’ve
          already given us, we’ll tell account holders by email or in the portal before it applies.</p>
        <p class="lg-contact">Questions? Email <?= $io ?>.</p>
      </section>

    </article>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
$extraCss = ($extraCss ?? '') . '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/legal.css')) . '">' . "\n";
require_once 'views/layout-public.php';
