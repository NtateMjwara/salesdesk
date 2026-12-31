<?php
/**
 * SalesDesk — Terms of use (/terms). Built 13 Dec 2026 (docs/decisions/legal-pages.md).
 * One set of terms for everyone, with a part for buyers, brokers, dealerships and sales executives. Business details
 * and "Last updated" come from includes/legal.php (also the ECTA s43 details). Prices, fees and limits are never
 * written here: they're whatever the portal shows (Admin → Plans), so this page can't contradict them.
 * Styles: assets/css/legal.css (shared with /privacy). No auth required.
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
$support = '<a href="mailto:' . $e($L['support_email']) . '">' . $e($L['support_email']) . '</a>';

$pageTitle     = 'Terms of use | SalesDesk';
$ogTitle       = 'Terms of use | SalesDesk';
$ogDescription = 'The terms for buyers, brokers, dealerships and sales executives using SalesDesk.';
$canonicalUrl  = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za') . '/terms';
$layoutVariant = 'wide';
$showBreadcrumb = true;
$breadcrumbs   = [['Terms of use', null]];

$toc = [
    'about'     => 'About these terms',
    'what'      => 'What SalesDesk is',
    'everyone'  => 'Using the site',
    'buyers'    => 'Buyers',
    'accounts'  => 'Accounts',
    'brokers'   => 'Brokers',
    'dealers'   => 'Dealerships',
    'execs'     => 'Sales executives',
    'payments'  => 'Payments, refunds and cancelling',
    'content'   => 'Your content and ours',
    'liability' => 'Our responsibility',
    'ending'    => 'Suspending and closing accounts',
    'law'       => 'Changes, law and contact',
];

ob_start();
?>
<div class="lg-page">

  <header class="lg-head">
    <p class="lg-head__eyebrow">Legal</p>
    <h1 class="lg-head__title">Terms of use</h1>
    <p class="lg-head__sub">The rules for using SalesDesk, whether you’re buying a car, running a desk or selling
      cars at a dealership.</p>
    <p class="lg-head__meta">Last updated <?= $e(sdLegalUpdatedText()) ?> · <a href="/privacy">Privacy policy</a></p>
  </header>

  <div class="lg-layout">
    <?= sdLegalToc($toc) ?>

    <article class="lg-body">

      <section class="lg-sec" id="about">
        <h2>1. About these terms</h2>
        <p>These terms are an agreement between you and <?= $e($L['name']) ?> (“SalesDesk”, “we”, “us”). By using
          salesdesk.co.za you agree to them. If you create an account, you agree to them when you sign up.</p>
        <p>Our <a href="/privacy">privacy policy</a> explains how we handle personal information and forms part of
          these terms. If you have a separate signed agreement with SalesDesk, for example as a dealership, that
          agreement applies where it differs from these terms.</p>
      </section>

      <section class="lg-sec" id="what">
        <h2>2. What SalesDesk is</h2>
        <ul>
          <li>SalesDesk is a platform. <strong>Dealerships</strong> list cars; independent <strong>brokers</strong> show
            those cars on their own online showrooms (“desks”); <strong>buyers</strong> enquire; the dealership sells
            the car and pays the broker a commission through SalesDesk.</li>
          <li><strong>SalesDesk doesn’t sell cars</strong> and isn’t a party to the sale. The agreement to buy a car is
            between the buyer and the dealership.</li>
          <li>Car details, photos, prices and availability come from the dealerships and their stock systems. We work
            to keep them accurate, but they can change or be wrong: always confirm with the dealership before you
            buy.</li>
          <li>Price guides, the finance calculator and comparisons are estimates to help you decide, not offers or
            financial advice.</li>
        </ul>
      </section>

      <section class="lg-sec" id="everyone">
        <h2>3. Using the site</h2>
        <p>Everyone who uses SalesDesk agrees not to:</p>
        <ul>
          <li>give false details, or enquire in someone else’s name;</li>
          <li>post anything unlawful, misleading, abusive or that infringes someone else’s rights;</li>
          <li>copy or collect the site’s listings or users’ information with automated tools, or put an unreasonable
            load on the site;</li>
          <li>try to get around security, reach information you’re not allowed to see, or interfere with how the
            site works;</li>
          <li>inflate visitor, follower or enquiry numbers, for example with fake visits or enquiries.</li>
        </ul>
      </section>

      <section class="lg-sec" id="buyers">
        <h2>4. Buyers and private sellers</h2>
        <ul>
          <li>Browsing and enquiring are free. SalesDesk never charges buyers.</li>
          <li>When you enquire, you agree that we pass your details to the dealership selling the car, and show the
            broker who brought you, or whose desk or link you used, your first name and how the enquiry is going (see the
            <a href="/privacy#buyers">privacy policy</a>).</li>
          <li>If a broker’s link or desk brought you to SalesDesk, your enquiry is credited to them, whichever page you
            send it from. When you confirm an enquiry credited to a broker, you’re that broker’s client for
            <?= $e($f['lock_months']) ?> months from your latest enquiry, and your enquiries through other desks or
            straight on SalesDesk go to them (<a href="/privacy#clients">how this works</a>).</li>
          <li>The dealership is responsible for the car, its condition, the price it agrees with you, any warranty and
            any finance. Your rights under the Consumer Protection Act are against the dealership that sells you the
            car.</li>
          <li>A car marked “Private seller” is sold by a private person, not a dealership. The sale is between you and
            the seller; the Consumer Protection Act generally doesn’t cover private sales, so see the car and its
            papers before you pay anything.</li>
        </ul>

        <h3 id="private">Private sellers</h3>
        <ul>
          <li>A SalesDesk account holder may list up to <?= (int) $f['private_cars'] ?> of their own cars at a time, free
            and without commission. Private sellers’ cars aren’t on brokers’ desks.</li>
          <li>You may list only a car that is yours to sell (or that your bank has agreed you may sell), with true
            details and your own photos. The registration number must be the car’s.</li>
          <li>SalesDesk checks every car before it goes live and may turn it down, or take it off at any time, with a
            reason. Checking a car isn’t a promise about it: buyers must see the car and its papers themselves.</li>
          <li>Buyers’ enquiries and messages come through SalesDesk. Use a buyer’s details only to talk about that car.</li>
          <li>Messages are for talking about the car. Don’t ask for or offer deposits, couriers, “release fees” or
            payment links, and don’t send anything abusive. Either side can report the other; SalesDesk may read a
            reported conversation, close it, or take the car off.</li>
          <li>You may lower your price at any time without a new check; buyers who saved the car or whose alerts match
            are told. Any other change, a higher price included, is checked again.</li>
          <li>Private seller accounts are for people selling their own cars. SalesDesk may check whether an account looks
            like a dealer’s (for example the same mobile number on several accounts, many cars sold, or photos of
            another car on SalesDesk) and may take a car off or suggest a dealership account.</li>
          <li>Viewings booked in a conversation are arranged between the buyer and the seller. SalesDesk doesn’t hold
            addresses and isn’t at the viewing: meet in daylight, somewhere public.</li>
          <li>“What’s my car worth?” is a guide from other cars’ asking prices on SalesDesk, not a valuation or an
            offer.</li>
          <li>The sale is between you and the buyer. SalesDesk isn’t a party to it and doesn’t hold any money.</li>
          <li>SalesDesk asks every <?= (int) $f['private_still_days'] ?> days whether your car is still for sale, and
            hides it if you don’t answer within <?= (int) $f['private_answer_days'] ?> days.</li>
          <li>If you take offers from dealerships, an offer is subject to inspection and binds no one until you and the
            dealership sign. Accepting one shares your first name, mobile number and registration number with that
            dealership, takes the car off SalesDesk while it inspects, and ends the other offers. There’s no fee.</li>
          <li>You may answer a dealership’s offer once with a counter-offer, between the offer and your price. If the
            dealership accepts your counter-offer, it’s as if you had accepted an offer at that amount.</li>
          <li>A dealership that makes an offer must honour it as made, subject to the inspection, and use the seller’s
            details only to buy that car.</li>
          <li>A car put up for offers after an enquiry on a dealership’s car (a trade-in) is shown first, for
            <?= (int) $f['trade_hours'] ?> hours from SalesDesk’s check, only to that dealership, then to other
            dealerships. It counts towards your <?= (int) $f['private_cars'] ?> cars.</li>
          <li>The checklist shown when you mark a car sold is a guide, not legal advice.</li>
        </ul>
      </section>

      <section class="lg-sec" id="accounts">
        <h2>5. Accounts</h2>
        <p>Brokers, dealership staff and sales executives need an account. Buyers don’t need one to browse or
          enquire; a buyer can open a free personal account (My SalesDesk) to keep saved cars, alerts and enquiries on
          every device, and signs in with a code we email. With any account, you agree to:</p>
        <ul>
          <li>be at least 18 and give true, up-to-date details;</li>
          <li>use the account yourself, keep your password and sign-in codes safe and tell us at once if you think
            someone else has used it;</li>
          <li>take responsibility for what is done with your account.</li>
        </ul>
        <p>You must keep buyers’ personal information you see in SalesDesk confidential and use it only for the sale
          it came with, as POPIA requires.</p>
      </section>

      <section class="lg-sec" id="brokers">
        <h2>6. Brokers</h2>
        <ul>
          <li><strong>You work for yourself.</strong> You aren’t an employee or agent of SalesDesk or of any dealership,
            and you can’t make promises or agreements for them. You’re responsible for your own tax.</li>
          <li><strong>Open marketplace.</strong> You may show any dealership’s car on your desk, within your plan’s
            limits. Describe cars accurately and don’t change their prices or terms.</li>
          <li><strong>Commission.</strong> You earn the commission shown on a car when the buyer enquired. It becomes
            payable once the dealership has confirmed the sale and paid SalesDesk the commission invoice. We deduct
            our platform fee, shown in your portal, and pay the rest into <strong>your own bank account</strong>.</li>
          <li><strong>Your desk’s figures.</strong> Dealerships and sales executives can see how your desk performs
            (visits, car views, enquiries and sales) when they choose desks for their cars. They can’t see your
            earnings or your buyers’ details.</li>
          <li><strong>Buyers you bring.</strong> A buyer who arrives through your link or desk is remembered as yours on
            that browser for <?= $e(sdLegalDuration($f['ref_days'])) ?> after they last arrived through you, unless they switch that off. Another broker
            can’t take them for the first <?= $e(sdLegalDuration($f['ref_hold_days'])) ?>; after that, a buyer who arrives through another broker becomes
            theirs. If they carry on in another browser, we may match them to you by their internet connection, when it
            points to one broker only; another broker’s own link or desk comes first. Paid listings on another broker’s desk are not included. Don’t use misleading links, pop-ups,
            automatic redirects or fake visits to claim buyers.</li>
          <li><strong>Your clients.</strong> A buyer who confirms an enquiry credited to you stays your client for
            <?= $e($f['lock_months']) ?> months from their latest enquiry, as described in section 4.</li>
          <li><strong>Paid listings.</strong> Dealerships may pay to place cars on your desk, if your tier allows it.
            You earn the listing fee your portal shows, paid once your earnings reach the minimum payout. You don’t
            earn commission when a paid listing sells through your desk. If we suspend your account, paid listings on
            your desk end and you keep the fee for the days they were shown. If you promote a paid listing on social
            media, you must say that it is paid promotion.</li>
          <li><strong>Tiers.</strong> Your tier follows your desk’s real visitors and confirmed enquiries. If numbers are inflated
            (see section 3), we may move you to the tier your real numbers support and hold back earnings that came
            from it.</li>
        </ul>
      </section>

      <section class="lg-sec" id="dealers">
        <h2>7. Dealerships</h2>
        <ul>
          <li>You confirm you’re allowed to list the cars you list, and to let us import them from your website or
            stock system where you’ve agreed to that.</li>
          <li>Keep listings accurate, including the price and the commission you offer, and mark cars sold promptly.
            The commission a car was first listed with stays with it through stock refreshes, and every enquiry keeps
            the commission showing when the buyer enquired.</li>
          <li>Contact buyers promptly and use their details only for the sale they enquired about. Once you receive an
            enquiry, you are responsible for how you use the buyer’s details under POPIA.</li>
          <li><strong>Commission.</strong> When a buyer who enquired through SalesDesk buys the car, record the sale in
            SalesDesk honestly, once it is complete. SalesDesk then sends you a commission invoice, which you pay by its due date. If you
            disagree with one, tell us at <?= $support ?> before the due date.</li>
        </ul>
      </section>

      <section class="lg-sec" id="execs">
        <h2>8. Sales executives</h2>
        <ul>
          <li>You use SalesDesk on behalf of the dealership that approved you, and its rules apply to you too.</li>
          <li>Leads you work belong to the dealership. When you leave it, your access to its cars and leads ends.</li>
          <li>If you buy listing credit yourself, the payment terms in section 9 apply to you.</li>
        </ul>
      </section>

      <section class="lg-sec" id="payments">
        <h2>9. Payments, refunds and cancelling</h2>
        <ul>
          <li>Plans, listing credit, fees and their prices are shown in the portal when you choose them. Prices
            exclude VAT; SalesDesk isn’t registered for VAT.</li>
          <li>You pay by EFT into the bank account on the invoice, with your account number (it starts with DL or SE) as the
            reference. Money without the right reference can take longer to reach your account. Money you pay in excess
            stays on your account and pays your next invoice; ask us at <?= $support ?> if you’d rather have it back.</li>
          <li>A paid plan starts, and its month runs, from the day we receive your payment. An invoice for a plan you
            ordered but haven’t paid for isn’t owed, and is cancelled if it stays unpaid. If you move to a bigger plan, it
            starts the day we receive the payment and we don’t refund the rest of the month on the old one.</li>
          <li>Monthly invoices are due by the date shown on them. If a plan’s invoice stays unpaid after its due date and the
            grace period shown in the portal, the plan ends and the account returns to the free plan.</li>
          <li>If the price of your plan changes, we tell you first and it applies from your next invoice.</li>
          <li>If we offer online payment, it is processed by Stitch (or PayFast for older card subscriptions).</li>
        </ul>

        <h3 id="refunds">Refunds and cancelling</h3>
        <ul>
          <li><strong>Monthly plans</strong> can be stopped at any time on your Plan page. You won’t be invoiced or charged
            again, and the plan stays on until the end of the month you’ve paid for, then your account moves to the
            free plan. We don’t refund the rest of a month.</li>
          <li><strong>Listing credit</strong> doesn’t expire. If you ask us at <?= $support ?> within 7 days of paying
            for a top-up, we refund the credit from that top-up you haven’t used yet. After 7 days, credit isn’t
            refundable. Credit SalesDesk gave you for free is never refundable.</li>
          <li><strong>Paid listings</strong> run for their full 30 days once they start and aren’t refunded. You can stop
            one renewing at any time. If a paid listing doesn’t start, for example because the car sold or the broker
            declined it, the credit goes back to your balance. If we suspend the broker while your listing is running, it
            ends and the credit for the days it wasn’t shown goes back to your balance.</li>
          <li><strong>Commission</strong> is invoiced only for a sale you’ve recorded as complete, so record a sale only
            once it is. Commission you’ve paid isn’t refunded, including when a sale was recorded or paid for before it
            was complete.</li>
          <li><strong>Closing your account</strong> doesn’t entitle you to a refund: unused listing credit is forfeited,
            apart from a refund asked for within the 7 days above.</li>
          <li>Nothing in this section takes away rights you have under the Consumer Protection Act or the Electronic
            Communications and Transactions Act.</li>
        </ul>
      </section>

      <section class="lg-sec" id="content">
        <h2>10. Your content and ours</h2>
        <ul>
          <li>The SalesDesk name, logo, site and software belong to SalesDesk.</li>
          <li>You keep the rights to what you add (photos, descriptions, your desk’s details). You allow SalesDesk to
            show it on SalesDesk and where SalesDesk pages are shared or found, such as search engines and social
            media, for as long as it’s on SalesDesk.</li>
          <li>You confirm you have the right to everything you add.</li>
        </ul>
      </section>

      <section class="lg-sec" id="liability">
        <h2>11. Our responsibility</h2>
        <ul>
          <li>We work to keep SalesDesk available and correct, but we provide it as it is and can’t promise it will
            always be available or free of errors.</li>
          <li>We aren’t responsible for the cars listed, or for what buyers, brokers and dealerships agree with each
            other.</li>
          <li>As far as the law allows, we aren’t liable for indirect losses such as lost profits, and our total
            liability to an account holder is limited to what that account holder paid SalesDesk in the 12 months
            before the claim.</li>
          <li>Nothing in these terms limits rights the law, including the Consumer Protection Act, doesn’t allow us to
            limit.</li>
        </ul>
      </section>

      <section class="lg-sec" id="ending">
        <h2>12. Suspending and closing accounts</h2>
        <ul>
          <li>You can close your account at any time by writing to <?= $support ?>.</li>
          <li>We may suspend or close an account that breaks these terms or the law, or puts buyers or other users at
            risk. Where we can, we’ll tell you why first.</li>
          <li>When an account closes, commission and earnings already earned are still paid, amounts already owed are
            still due, and unused listing credit is forfeited (see <a href="#refunds">Refunds and cancelling</a>).</li>
        </ul>
      </section>

      <section class="lg-sec" id="law">
        <h2>13. Changes, law and contact</h2>
        <p>When we change these terms we update the date at the top, and tell account holders by email or in the
          portal before a significant change applies. Using SalesDesk after that means you accept the new terms.</p>
        <p>These terms are governed by the law of the Republic of South Africa, and South African courts have
          jurisdiction.</p>
        <dl class="lg-facts">
          <?php foreach (sdLegalIdentityLines() as [$label, $value]): ?>
          <div><dt><?= $e($label) ?></dt><dd><?= $e($value) ?></dd></div>
          <?php endforeach; ?>
        </dl>
        <p class="lg-contact">Questions or complaints? Email <?= $support ?>.</p>
      </section>

    </article>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
$extraCss = ($extraCss ?? '') . '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/legal.css')) . '">' . "\n";
require_once 'views/layout-public.php';
