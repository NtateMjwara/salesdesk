<?php
/**
 * SalesDesk — Sell your car (/sell-my-car). Private sellers, phase 4 (31 Dec 2026, docs/decisions/private-sellers.md),
 * built from Sfiso's approved mockup.
 *
 * "What's my car worth?" (open to everyone, no sign-in: includes/car_worth.php), the three ways to sell (to buyers, to
 * dealerships, both), viewings in the conversation, selling safely and common questions. The estimate is a GET form
 * (?make=&model=&year=&km=#estimate), so it works without JavaScript and can be shared; assets/js/sell-my-car.js only
 * fills the model suggestions for the chosen make. The estimate's buttons carry the car to the sell form.
 *
 * No fees, plans or commission figures (public page rule); the range shown is other cars' asking prices.
 * Styles: assets/css/sell-my-car.css. No auth required.
 */

declare(strict_types=1);

require_once 'includes/security.php';
require_once 'includes/visitor.php';
require_once 'includes/functions.php';
require_once 'includes/session.php';
require_once 'includes/response.php';
require_once 'includes/assets.php';
require_once 'includes/vehicle_vocab.php';
require_once 'includes/car_worth.php';

applyCachePolicy('public');
$visitor = sdVisitorPeek();

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// ── The estimate ─────────────────────────────────────────────────────────────
$makes = sdVocabMakes();
$modelLists = [];
foreach ($makes as $mk) {
    $modelLists[$mk] = sdVocabModels($mk);
}
$thisYear = (int) date('Y');
$in = [
    'make'  => mb_substr(trim((string) ($_GET['make'] ?? '')), 0, 60),
    'model' => mb_substr(trim((string) ($_GET['model'] ?? '')), 0, 100),
    'year'  => (int) ($_GET['year'] ?? 0),
    'km'    => trim((string) ($_GET['km'] ?? '')),
];
$kmNum   = $in['km'] === '' ? null : (int) preg_replace('/\D/', '', $in['km']);
$asked   = $in['make'] !== '' || $in['model'] !== '' || $in['year'] > 0;
$worth   = null;
$askErr  = '';
if ($asked) {
    if ($in['make'] === '' || $in['model'] === '' || $in['year'] < 1980 || $in['year'] > $thisYear + 1) {
        $askErr = 'Please choose the make, the model and the year.';
    } else {
        try {
            $worth = sdCarWorthEstimate($in['make'], $in['model'], $in['year'], $kmNum);
        } catch (Throwable $ex) {
            error_log('[SalesDesk car worth] ' . $ex->getMessage());
            $worth = null;
        }
        if ($worth === null) {
            $askErr = 'We couldn’t read that car. Please check the year and kilometres.';
        }
    }
}
// The estimate's buttons take the car into the sell form (account/sell/index.php reads these, and keeps them through
// signing in).
$carq = static function (string $for) use ($in, $kmNum): string {
    $q = ['for' => $for];
    if ($in['make'] !== '')  { $q['make'] = $in['make']; }
    if ($in['model'] !== '') { $q['model'] = $in['model']; }
    if ($in['year'] > 0)     { $q['year'] = $in['year']; }
    if ($kmNum !== null)     { $q['km'] = $kmNum; }
    return '/account/sell/?' . http_build_query($q);
};
$modelPlural = static function (string $model): string {
    return preg_match('/[sxz]$/i', $model) ? $model : $model . 's';
};

// ── Layout ───────────────────────────────────────────────────────────────────
$base          = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za';
$pageTitle     = 'Sell your car | SalesDesk';
$ogTitle       = 'Sell your car to buyers, dealerships, or both | SalesDesk';
$ogDescription = 'Sell your car free on SalesDesk: to buyers, to dealerships near you, or both. See what similar cars are asking, keep your number private, and book viewings in the conversation.';
$canonicalUrl  = $base . '/sell-my-car';
$layoutVariant = 'wide';
if ($asked) {
    $metaRobotsNoindex = true;   // one page in search, not one per car
}

$faqItems = [
    ['How is “What’s my car worth?” worked out?',
     'From the asking prices of cars on SalesDesk of the same make and model, a year either side, with similar kilometres. We show the middle half of those prices, and only when there are at least ' . SD_PRICE_MIN_SIMILAR . ' such cars. It’s a guide, not an offer.'],
    ['Does it cost anything to sell my car?',
     'No. Listing your car is free, and SalesDesk takes no commission when it sells.'],
    ['Who sees my number?',
     'Nobody, until you press <strong>Share my number</strong> in a conversation, or accept a dealership’s offer. Your registration number is never shown to buyers.'],
    ['How do viewings work?',
     'In the conversation with a buyer, either of you suggests up to three times. The other picks one, and you both get it by email with a calendar invite, plus a reminder that morning. You agree where to meet between yourselves: SalesDesk never holds an address.'],
    ['How many cars can I sell?',
     'Two at a time. Selling cars for a living? <a href="/dealers">List your stock as a dealership</a> instead.'],
    ['Why does SalesDesk check my car first?',
     'To keep scams off SalesDesk. We look at every private car before buyers or dealerships see it, usually within a working day.'],
];
$faqAnswerHtml = true;

ob_start();
?>
<div class="sm-page">

  <section class="sm-hero" id="estimate" aria-labelledby="sm-title">
    <div class="sd-container sm-hero__inner">
      <div class="sm-hero__copy">
        <p class="sm-eyebrow">Sell your car</p>
        <h1 class="sm-hero__title" id="sm-title">Sell your car to buyers, dealerships, or both</h1>
        <p class="sm-hero__sub">List it free. SalesDesk checks every car before it goes live, your number stays private until you choose to share it, and you decide which offer to take.</p>
        <ul class="sm-ticks">
          <li><i class="fa-solid fa-check" aria-hidden="true"></i>Free, with no commission</li>
          <li><i class="fa-solid fa-check" aria-hidden="true"></i>Messages and offers in your SalesDesk account</li>
          <li><i class="fa-solid fa-check" aria-hidden="true"></i>Book viewings in the conversation</li>
        </ul>
      </div>

      <div class="sm-worth">
        <h2 class="sm-worth__title">What’s my car worth?</h2>
        <p class="sm-worth__sub">Free, no sign-in. We compare it with similar cars on SalesDesk.</p>
        <form class="sm-worth__form" method="get" action="/sell-my-car#estimate" data-sm-worth>
          <div class="pub-field">
            <label class="pub-form-label" for="smMake">Make</label>
            <select class="pub-form-input" id="smMake" name="make" required data-model-lists="<?= $e(json_encode($modelLists, JSON_UNESCAPED_UNICODE)) ?>">
              <option value="">Choose</option>
              <?php foreach ($makes as $mk): ?>
              <option value="<?= $e($mk) ?>"<?= strcasecmp($mk, $in['make']) === 0 ? ' selected' : '' ?>><?= $e($mk) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="smModel">Model</label>
            <input class="pub-form-input" type="text" id="smModel" name="model" value="<?= $e($in['model']) ?>" maxlength="100" required list="smModels" autocomplete="off" placeholder="e.g. Polo Vivo">
            <datalist id="smModels">
              <?php foreach ($modelLists[$in['make']] ?? [] as $md): ?><option value="<?= $e($md) ?>"></option><?php endforeach; ?>
            </datalist>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="smYear">Year</label>
            <select class="pub-form-input" id="smYear" name="year" required>
              <option value="">Choose</option>
              <?php for ($y = $thisYear + 1; $y >= 1990; $y--): ?>
              <option value="<?= $y ?>"<?= $in['year'] === $y ? ' selected' : '' ?>><?= $y ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="smKm">Kilometres</label>
            <input class="pub-form-input" type="text" id="smKm" name="km" value="<?= $e($kmNum !== null ? number_format($kmNum, 0, '.', ' ') : '') ?>" inputmode="numeric" maxlength="9" autocomplete="off" placeholder="e.g. 84 000">
          </div>
          <button type="submit" class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full sm-worth__go">Show me</button>
        </form>

        <?php if ($askErr !== ''): ?>
        <p class="sm-result sm-result--err" role="alert"><?= $e($askErr) ?></p>
        <?php elseif ($worth && $worth['ok']): ?>
        <div class="sm-result sm-result--range" role="status">
          <p class="sm-result__lead"><?= (int) $worth['count'] ?> similar <?= $e($worth['years']) ?> <?= $e($modelPlural($worth['model'])) ?> on SalesDesk are asking</p>
          <p class="sm-result__range"><?= $e(sdCarWorthRand($worth['low'])) ?> – <?= $e(sdCarWorthRand($worth['high'])) ?></p>
          <p class="sm-result__note">The middle half of their asking prices<?php if ($worth['km_low'] !== null): ?>, with <?= $e(number_format((int) $worth['km_low'], 0, '.', ' ')) ?> – <?= $e(number_format((int) $worth['km_high'], 0, '.', ' ')) ?> km<?php endif; ?>. A guide, not an offer: what a car sells for depends on its condition and history.</p>
          <div class="sm-result__actions">
            <a class="pub-btn pub-btn-primary" href="<?= $e($carq('buyers')) ?>">List it for buyers</a>
            <a class="pub-btn pub-btn-ghost" href="<?= $e($carq('offers')) ?>">Get dealership offers</a>
          </div>
        </div>
        <?php elseif ($worth): ?>
        <div class="sm-result sm-result--few" role="status">
          <p class="sm-result__few">Too few to compare</p>
          <p class="sm-result__note"><?= $worth['count'] === 0 ? 'No similar cars are' : ($worth['count'] === 1 ? 'Only 1 similar car is' : 'Only ' . (int) $worth['count'] . ' similar cars are') ?> on SalesDesk, so we won’t guess. Dealership offers are a good way to find out what it’s worth.</p>
          <div class="sm-result__actions">
            <a class="pub-btn pub-btn-primary" href="<?= $e($carq('offers')) ?>">Get dealership offers</a>
            <a class="pub-btn pub-btn-ghost" href="<?= $e($carq('buyers')) ?>">List it for buyers</a>
          </div>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <section class="sm-sec" id="ways" aria-labelledby="sm-ways-title">
    <div class="sd-container">
      <h2 class="sm-h2" id="sm-ways-title">Three ways to sell</h2>
      <p class="sm-lede">You choose when you list, and can change it later.</p>
      <div class="sm-ways">
        <article class="sm-way">
          <h3 class="sm-way__title">To buyers</h3>
          <p>Your car shows on SalesDesk with your first name and town. Buyers message you, and you book viewings in the conversation.</p>
        </article>
        <article class="sm-way" id="dealerships">
          <h3 class="sm-way__title">To dealerships</h3>
          <p>Dealerships near you make offers that stand for 1 to 7 days. Counter once if you like. Accept one and they call you to inspect it.</p>
        </article>
        <article class="sm-way">
          <h3 class="sm-way__title">Both</h3>
          <p>Buyers see it and dealerships can make offers. Whatever comes first, the choice is yours.</p>
        </article>
      </div>
      <div class="sm-cta">
        <a class="pub-btn pub-btn-accent pub-btn-lg" href="/account/sell/">List your car</a>
        <span>Takes about 10 minutes. Have 4 photos and your registration number ready.</span>
      </div>
    </div>
  </section>

  <section class="sm-sec sm-sec--soft" aria-labelledby="sm-view-title">
    <div class="sd-container sm-split">
      <div>
        <h2 class="sm-h2 sm-h2--sm" id="sm-view-title">Viewings, booked in the conversation</h2>
        <p class="sm-lede">A buyer suggests up to three times, you pick one, and you both get it in your calendar with a reminder that morning. You agree where to meet between yourselves.</p>
      </div>
      <div class="sm-safe">
        <h3 class="sm-way__title">Selling safely</h3>
        <ul>
          <li>Meet in daylight, somewhere public, and bring someone along.</li>
          <li>Wait until the money has cleared in your account before you hand over keys.</li>
          <li>SalesDesk never asks for a fee to release a payment.</li>
        </ul>
      </div>
    </div>
  </section>

  <section class="sm-sec" aria-labelledby="sm-faq-title">
    <div class="sd-container sm-faq">
      <h2 class="sm-h2 sm-h2--sm" id="sm-faq-title">Questions</h2>
      <?php require 'views/partials/faq.php'; ?>
    </div>
  </section>

</div>
<?php
$pageContent = ob_get_clean();
$extraCss = ($extraCss ?? '') . '<link rel="stylesheet" href="' . $e(sdAsset('/assets/css/sell-my-car.css')) . '">' . "\n";
$extraJs  = ['/assets/js/sell-my-car.js'];
require_once 'views/layout-public.php';
