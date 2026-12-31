<?php
/**
 * SalesDesk — List your car, for private sellers (0071, docs/decisions/private-sellers.md).
 * URL: /account/sell/   (?edit={listing id} to change a car; ?sent={listing id} after sending)
 *
 *   1. Your details (once per seller): first name if missing, and a mobile number for SalesDesk only (no SMS: the
 *      seller's email is already confirmed by the code they signed in with).
 *   2. The form, in 4 steps (assets/js/sell.js shows one at a time; without JS all four show):
 *        The car (registration number, never shown; make, model, year, variant, mileage, gearbox, price, province,
 *        town) · Photos (at least 4, up to 12, made smaller in the browser before upload) · About the car
 *        (description, service history, finance, "the car is mine to sell") · Check and send (a preview).
 *   3. Sent: "Sent to SalesDesk for checking", usually within one working day, plus a safety tip.
 *   0072 (phase 2): step 4 asks "How do you want to sell it?": buyers and dealership offers, buyers only, or dealership
 *   offers only (not shown to buyers).
 *   0073 (phase 3): ?trade={lead id} lists a trade-in after an enquiry on a dealership's car: dealership offers only,
 *   and that dealership sees it alone for 48 hours from SalesDesk's check (includes/private_tools.php).
 *
 * Up to SD_PRIVATE_MAX_CARS cars at a time. Editing a car sends it back for checking. Not signed in: to the Sign in
 * page's selling tab ("Create a selling account" → Private seller), and back here after.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/car_thumbs.php';
require_once '../../includes/car_listing.php';
require_once '../../includes/vehicle_taxonomy.php';
require_once '../../includes/buyer_accounts.php';
require_once '../../includes/private_sellers.php';
require_once '../../includes/private_offers.php';
require_once '../../includes/private_tools.php';
require_once '../../includes/assets.php';

applyCachePolicy('auth');
header('X-Robots-Tag: noindex, nofollow', true);

if (!sdPrivateReady()) {
    redirect('/account/');
}
$me      = sdBuyerCurrent();
$editId  = (int) ($_GET['edit'] ?? 0);
$tradeId = $editId ? 0 : (int) ($_GET['trade'] ?? 0);
// 0085: from Sell your car's estimate (/sell-my-car: ?for=buyers|offers&make=&model=&year=&km=), kept through signing in.
if (isset($_GET['for']) && !$editId && !$tradeId) {
    $_SESSION['sell_prefill'] = [
        'audience' => in_array($_GET['for'], ['buyers', 'offers'], true) ? (string) $_GET['for'] : 'both',
        'make'     => mb_substr(trim((string) ($_GET['make'] ?? '')), 0, 60),
        'model'    => mb_substr(trim((string) ($_GET['model'] ?? '')), 0, 100),
        'year'     => ($y = (int) ($_GET['year'] ?? 0)) > 0 ? (string) $y : '',
        'mileage'  => isset($_GET['km']) && $_GET['km'] !== '' ? (string) (int) $_GET['km'] : '',
    ];
}
if (!$me) {
    redirect($tradeId > 0
        ? '/auth/login?as=buyer&redirect=' . rawurlencode('/account/sell/?trade=' . $tradeId)
        : '/auth/login?as=sell&new=1&role=private');
}
$myId   = (int) $me['id'];
$self   = '/account/sell/' . ($editId ? '?edit=' . $editId : ($tradeId ? '?trade=' . $tradeId : ''));

// 0073: a trade-in, from an enquiry on a dealership's car (this browser's, or this account's, in the last 30 days).
$trade = null;
if ($tradeId > 0 && !isset($_GET['sent'])) {
    $trade = sdPrivateTradeLead($tradeId, $me);
    if (!$trade) {
        $_SESSION['flash_error'] = 'That trade-in link has expired. You can still list your car for dealership offers.';
        redirect('/account/sell/');
    }
    $st = Database::getInstance()->prepare("SELECT id FROM private_listings WHERE trade_in_lead_id = ? AND account_id = ? AND status IN (" . SD_PRIVATE_OPEN_SQL . ")");
    $st->execute([$tradeId, $myId]);
    if ($had = (int) $st->fetchColumn()) {
        $_SESSION['flash_ok'] = 'Your trade-in for that enquiry is already in My cars.';
        redirect('/account/?tab=cars#car-' . $had);
    }
}

// ── Actions ───────────────────────────────────────────────────
$formError = '';
$formStep  = 1;
$posted    = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $do = (string) ($_POST['do'] ?? '');
    try {
        if ($do === 'phone') {
            $name = sdBuyerCleanName((string) ($_POST['first_name'] ?? ''));
            if ($name === '' && trim((string) ($me['first_name'] ?? '')) === '') {
                $_SESSION['flash_error'] = 'Please enter your first name: buyers see it on your car.';
                redirect($self);
            }
            if ($name !== '') {
                Database::getInstance()->prepare("UPDATE buyer_accounts SET first_name = ? WHERE id = ?")->execute([$name, $myId]);
            }
            [$ok, $msg] = sdPrivatePhoneSave($me, (string) ($_POST['phone'] ?? ''));
            if ($ok) {
                $_SESSION['flash_ok'] = 'You’re ready to sell. You can list up to ' . SD_PRIVATE_MAX_CARS . ' cars.';
            } else {
                $_SESSION['flash_error'] = $msg;
            }
            redirect($self);
        }
        if ($do === 'save') {
            $post = $_POST;
            if ($trade || ($editId && sdPrivatePhase3Ready() && !empty(sdPrivateListingForSeller($myId, $editId)['trade_in_dealer_id']))) {
                $post['audience'] = 'offers';   // a trade-in is for dealership offers only
            }
            [$ok, $msg, $posted, $id] = sdPrivateSave($me, $editId ?: null, $post, $_FILES['photos'] ?? []);
            if ($ok) {
                if ($trade && !$editId) {
                    sdPrivateTradeAttach((int) $id, $trade);
                }
                redirect('/account/sell/?sent=' . $id);
            }
            $formError = $msg;
            // Open the step the problem is on.
            $formStep = match (true) {
                str_contains($msg, 'photo') => 2,
                str_contains($msg, 'yours to sell'), str_contains($msg, 'mobile') => 3,
                default => 1,
            };
        }
    } catch (Throwable $ex) {
        error_log('[SalesDesk sell] ' . $ex->getMessage());
        $formError = 'Something went wrong. Please try again.';
    }
}
$flashOk    = $_SESSION['flash_ok'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_ok'], $_SESSION['flash_error']);
$me = sdBuyerCurrent(true) ?? $me;

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// ── Which screen ──────────────────────────────────────────────
$sentId   = (int) ($_GET['sent'] ?? 0);
$sent     = $sentId ? sdPrivateListingForSeller($myId, $sentId) : null;
$editing  = $editId ? sdPrivateListingForSeller($myId, $editId) : null;
if ($editId && (!$editing || !in_array($editing['listing_status'], ['pending', 'live', 'declined', 'hidden'], true))) {
    $_SESSION['flash_error'] = $editing && $editing['listing_status'] === 'reserved'
        ? 'You accepted a dealership’s offer on this car. If the deal falls through, you can change it again.'
        : 'That car can’t be changed any more.';
    redirect('/account/?tab=cars');
}
$needName  = trim((string) ($me['first_name'] ?? '')) === '';
$needPhone = sdPrivatePhoneNeeded($me) || $needName;
$openCount = sdPrivateOpenCount($myId);
$atLimit   = !$editing && !$sent && $openCount >= SD_PRIVATE_MAX_CARS;
$screen    = $sent ? 'sent' : ($needPhone ? 'mobile' : ($atLimit ? 'limit' : 'form'));

$v    = $posted ?? sdPrivateFormValues($editing);
$opts = sdCarFieldOptions();
$modelLists = [];
foreach ($opts['makes'] as $mk) {
    $modelLists[$mk] = sdVocabModels($mk);
}
$carNo = $editing ? 0 : $openCount + 1;
$offersOn = sdPrivateOffersReady();
$ways = [
    'both'   => ['Buyers and dealership offers', 'Buyers see your car and enquire. Dealerships near you can also make an offer.', 'Shown to buyers · dealerships can make offers'],
    'buyers' => ['Buyers only', 'Buyers see your car and enquire. No dealership offers.', 'Shown to buyers'],
    'offers' => ['Dealership offers only', 'Not shown to buyers. Only dealerships see it, and they make offers. A quick, quiet sale.', 'Not shown to buyers · dealership offers only'],
];
$sentAud = $sent ? (string) ($sent['audience'] ?? 'buyers') : 'buyers';
$p3      = sdPrivatePhase3Ready();
$isTrade = $trade !== null || ($editing && $p3 && !empty($editing['trade_in_dealer_id']));
$tradeDealer = $trade['dealer_name'] ?? '';
if ($isTrade && $tradeDealer === '' && $editing) {
    $st = Database::getInstance()->prepare("SELECT company_name FROM dealers WHERE id = ?");
    $st->execute([(int) $editing['trade_in_dealer_id']]);
    $tradeDealer = (string) $st->fetchColumn();
}
$sentTrade = null;
if ($sent && $p3 && !empty($sent['trade_in_dealer_id'])) {
    $st = Database::getInstance()->prepare("SELECT company_name FROM dealers WHERE id = ?");
    $st->execute([(int) $sent['trade_in_dealer_id']]);
    $sentTrade = (string) $st->fetchColumn();
}
if ($isTrade) {
    $v['audience'] = 'offers';
}
$short = $isTrade && !$editing && sdPrivatePhase4Ready();   // 0085: the short, one-screen trade-in form
if (!$posted && !$editing && !$isTrade && $screen === 'form' && !empty($_SESSION['sell_prefill'])) {
    $v = array_merge($v, array_filter($_SESSION['sell_prefill'], static fn($x) => $x !== ''));
    unset($_SESSION['sell_prefill']);
}

// ── Layout ────────────────────────────────────────────────────
$pageTitle         = ($editing ? 'Change your car' : ($isTrade ? 'Your trade-in' : 'List your car')) . ' | SalesDesk';
$ogDescription     = 'Sell your own car on SalesDesk.';
$metaRobotsNoindex = true;
$layoutVariant     = 'wide';
$bodyClass         = 'page-sell';
$extraCss          = '<link rel="stylesheet" href="' . sdAsset('/assets/css/account.css') . '">' . "\n"
                   . '<link rel="stylesheet" href="' . sdAsset('/assets/css/sell.css') . '">' . "\n";
$extraJs           = ['/assets/js/sell.js'];

$steps = ['The car', 'Photos', 'About the car', 'Check and send'];

ob_start();
?>
<div class="sd-container sl-wrap">
  <a class="sl-backlink" href="/account/?tab=cars"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> My cars</a>

<?php if ($screen === 'sent' && $sentTrade !== null): ?>
  <div class="sl-card sl-done" role="status">
    <span class="sl-done__icon" aria-hidden="true"><i class="fa-solid fa-circle-check"></i></span>
    <h1 class="sl-title">Your <?= $e($sent['model']) ?> is with SalesDesk</h1>
    <ol class="sl-trade-steps">
      <li>SalesDesk checks it, usually within one working day.</li>
      <li><?= $e($sentTrade !== '' ? $sentTrade : 'The dealership') ?> sees it first, for <?= SD_PRIVATE_FIRST_LOOK_HOURS ?> hours, and can make an offer.</li>
      <li>Then other dealerships in <?= $e($sent['province'] ?: 'your province') ?> can make offers too.</li>
      <li>You accept the offer you like, or none. Offers come to My SalesDesk and by email.</li>
    </ol>
    <a class="pub-btn pub-btn-accent pub-btn-lg" href="/account/?tab=cars">Open My SalesDesk</a>
  </div>

<?php elseif ($screen === 'sent'): ?>
  <div class="sl-card sl-done" role="status">
    <span class="sl-done__icon" aria-hidden="true"><i class="fa-solid fa-circle-check"></i></span>
    <h1 class="sl-title">Sent to SalesDesk for checking</h1>
    <p class="sl-lead">We check every private car before it goes live, usually within one working day. We’ll email you as soon as <?= $sentAud === 'offers' ? 'dealerships' : ($sentAud === 'both' ? 'buyers and dealerships' : 'buyers') ?> can see your <?= $e(trim($sent['make'] . ' ' . $sent['model'])) ?>.</p>
    <p class="sl-tip"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Stay safe: never hand over the car or its papers until the money is in your account and has cleared.</p>
    <a class="pub-btn pub-btn-accent pub-btn-lg" href="/account/?tab=cars">Go to My cars</a>
  </div>

<?php elseif ($screen === 'mobile'): ?>
  <div class="sl-card sl-narrow">
    <h1 class="sl-title">Your mobile number</h1>
    <?php if ($flashOk): ?><div class="pub-alert pub-alert--success sl-flash" role="status"><span><?= $e($flashOk) ?></span></div><?php endif; ?>
    <?php if ($flashError): ?><div class="pub-alert pub-alert--error sl-flash" role="alert"><span><?= $e($flashError) ?></span></div><?php endif; ?>
    <p class="sl-lead">Once only. Buyers never see it: SalesDesk uses it if we need to ask you about your car.</p>
    <form method="post" action="<?= $e($self) ?>" class="sl-form">
      <?= csrf_hidden_field() ?><input type="hidden" name="do" value="phone">
      <?php if ($needName): ?>
      <div class="pub-field">
        <label class="pub-form-label" for="slName">First name</label>
        <input class="pub-form-input" type="text" id="slName" name="first_name" autocomplete="given-name" maxlength="<?= SD_BUYER_NAME_MAX ?>" required>
        <p class="sl-hint">Buyers see your first name and town, nothing else.</p>
      </div>
      <?php endif; ?>
      <div class="pub-field">
        <label class="pub-form-label" for="slPhone">Mobile number</label>
        <input class="pub-form-input" type="tel" id="slPhone" name="phone" value="<?= $e($me['phone'] ?? '') ?>" autocomplete="tel" inputmode="tel" placeholder="e.g. 082 555 1234" required>
      </div>
      <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full" type="submit">Continue</button>
    </form>
    <p class="sl-hint">Your car is checked by SalesDesk before it shows. Your email and mobile number are never on your car’s page.</p>
  </div>

<?php elseif ($screen === 'limit'): ?>
  <div class="sl-card sl-narrow">
    <h1 class="sl-title">You have <?= SD_PRIVATE_MAX_CARS ?> cars on SalesDesk</h1>
    <p class="sl-lead">Mark one sold or remove it to list another.</p>
    <a class="pub-btn pub-btn-accent pub-btn-lg" href="/account/?tab=cars">Go to My cars</a>
  </div>

<?php else: ?>
  <header class="sl-head">
    <h1 class="sl-title"><?= $editing ? 'Change your car' : ($isTrade ? 'Your trade-in' : 'List your car') ?></h1>
    <?php if ($isTrade && !$editing): ?>
    <?php if ($short): ?>
    <p class="sl-lead"><?= $e($tradeDealer) ?> sees it first, for <?= SD_PRIVATE_FIRST_LOOK_HOURS ?> hours. One screen: add the rest later in My cars if you like.</p>
    <?php else: ?>
    <p class="sl-lead">For <?= $e($tradeDealer) ?>, who you enquired with about the <?= $e($trade['car']) ?>. Only dealerships see it, never buyers. Your name and number stay hidden until you accept an offer.</p>
    <?php endif; ?>
    <p class="sl-hint">It’s saved in your free SalesDesk account as <?= $e($me['email']) ?>, and counts as car <?= $carNo ?> of the <?= SD_PRIVATE_MAX_CARS ?> you can list.</p>
    <?php else: ?>
    <p class="sl-lead"><?= $editing
        ? 'Saving sends it to SalesDesk to be checked again' . ($editing['listing_status'] === 'live' ? ': buyers don’t see it until then.' : '.')
        : 'Car ' . $carNo . ' of ' . SD_PRIVATE_MAX_CARS . '. SalesDesk checks every car before buyers see it.' ?></p>
    <?php endif; ?>
  </header>
  <?php if ($flashError): ?><div class="pub-alert pub-alert--error sl-flash" role="alert"><span><?= $e($flashError) ?></span></div><?php endif; ?>
  <?php if ($flashOk): ?><div class="pub-alert pub-alert--success sl-flash" role="status"><span><?= $e($flashOk) ?></span></div><?php endif; ?>

  <?php if ($short):   // 0085: the short trade-in form, one screen ?>
  <div class="sl-layout sl-layout--short" data-sell data-sell-single>
    <form class="sl-card sl-main" method="post" action="<?= $e($self) ?>" enctype="multipart/form-data" novalidate data-sell-form>
      <?= csrf_hidden_field() ?><input type="hidden" name="do" value="save"><input type="hidden" name="audience" value="offers">
      <?php if ($formError !== ''): ?><div class="pub-alert pub-alert--error sl-flash" role="alert"><span><?= $e($formError) ?></span></div><?php endif; ?>
      <p class="pub-alert pub-alert--error sl-flash" role="alert" hidden data-sell-error></p>
      <fieldset class="sl-step" data-sell-step="1">
        <legend class="sl-step__title">Get offers for your car</legend>
        <div class="pub-field">
          <label class="pub-form-label" for="slReg">Registration number</label>
          <input class="pub-form-input sl-reg" type="text" id="slReg" name="reg_number" value="<?= $e($v['reg_number']) ?>" maxlength="16" autocomplete="off" autocapitalize="characters" required placeholder="e.g. CA 123-456">
        </div>
        <div class="sl-grid">
          <div class="pub-field">
            <label class="pub-form-label" for="slMake">Make</label>
            <select class="pub-form-input" id="slMake" name="make" required data-model-lists="<?= $e(json_encode($modelLists, JSON_UNESCAPED_UNICODE)) ?>">
              <option value="">Choose a make</option>
              <?= sdCarSelectOptions(array_merge($opts['makes'], ['Other']), (string) $v['make']) ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slModel">Model</label>
            <input class="pub-form-input" type="text" id="slModel" name="model" value="<?= $e($v['model']) ?>" maxlength="100" required list="slModels" autocomplete="off" placeholder="e.g. Polo Vivo">
            <datalist id="slModels">
              <?php foreach ($modelLists[(string) $v['make']] ?? [] as $md): ?><option value="<?= $e($md) ?>"></option><?php endforeach; ?>
            </datalist>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slYear">Year</label>
            <select class="pub-form-input" id="slYear" name="year" required>
              <option value="">Choose</option>
              <?php for ($y = (int) date('Y') + 1; $y >= 1950; $y--): ?>
              <option value="<?= $y ?>"<?= (int) $v['year'] === $y ? ' selected' : '' ?>><?= $y ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slKm">Kilometres</label>
            <input class="pub-form-input" type="number" id="slKm" name="mileage" value="<?= $e($v['mileage']) ?>" min="0" step="1" inputmode="numeric" required placeholder="e.g. 84000">
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slGear">Gearbox</label>
            <select class="pub-form-input" id="slGear" name="transmission" required>
              <option value="">Choose</option>
              <?= sdCarSelectOptions($opts['transmissions'], (string) $v['transmission']) ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slProv">Province</label>
            <select class="pub-form-input" id="slProv" name="province" required>
              <option value="">Choose</option>
              <?= sdCarSelectOptions(SD_TAX_PROVINCES, (string) $v['province']) ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slTown">Town</label>
            <input class="pub-form-input" type="text" id="slTown" name="town" value="<?= $e($v['town']) ?>" maxlength="80" required autocomplete="address-level2" placeholder="e.g. Boksburg">
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slPrice">What you’d like for it (R)</label>
            <input class="pub-form-input" type="number" id="slPrice" name="price" value="<?= $e($v['price']) ?>" min="1000" step="1" inputmode="numeric" required placeholder="e.g. 180000">
            <p class="sl-hint" data-sell-worth aria-live="polite"></p>
          </div>
        </div>
        <p class="pub-form-label sl-photos-label"><?= SD_PRIVATE_PHOTOS_MIN ?> photos: front, back, side, inside</p>
        <div class="sl-photos" data-sell-photos data-min="<?= SD_PRIVATE_PHOTOS_MIN ?>" data-max="<?= SD_PRIVATE_PHOTOS_MAX ?>">
          <label class="sl-photo sl-photo--add" data-sell-add>
            <i class="fa-solid fa-camera" aria-hidden="true"></i>
            <span>Add photos</span>
            <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple data-sell-file class="sr-only">
          </label>
        </div>
        <p class="sl-hint" data-sell-count aria-live="polite"></p>
        <label class="sl-check"><input type="checkbox" name="own_it" value="1" required data-sell-own> The car is mine to sell (or my bank agrees).</label>
      </fieldset>
      <div class="sl-actions">
        <button class="pub-btn pub-btn-accent pub-btn-lg" type="submit" data-sell-submit>Send for offers</button>
      </div>
      <p class="sl-hint">Dealerships see your town, never your name or number, until you accept an offer. Finance, service history and a description can be added later in My cars.</p>
    </form>

    <aside class="sl-side">
      <div class="msd-card">
        <p class="msd-card__label">How it works</p>
        <ol class="sl-how">
          <li>SalesDesk checks your car, usually within one working day.</li>
          <li><?= $e($tradeDealer !== '' ? $tradeDealer : 'The dealership') ?> sees it first, for <?= SD_PRIVATE_FIRST_LOOK_HOURS ?> hours, and can make an offer.</li>
          <li>Then other dealerships in your province can make offers too.</li>
          <li>You accept the offer you like, or none. Offers come to My SalesDesk and by email.</li>
        </ol>
      </div>
    </aside>
  </div>
  <?php else: ?>
  <div class="sl-layout" data-sell data-start="<?= $formStep ?>">
    <nav class="sl-steps" aria-label="Steps" hidden data-sell-nav>
      <ol>
        <?php foreach ($steps as $i => $label): ?>
        <li><button type="button" class="sl-steps__btn" data-sell-goto="<?= $i + 1 ?>"><span class="sl-steps__n"><?= $i + 1 ?></span> <?= $e($label) ?></button></li>
        <?php endforeach; ?>
      </ol>
    </nav>

    <form class="sl-card sl-main" method="post" action="<?= $e($self) ?>" enctype="multipart/form-data" novalidate data-sell-form>
      <?= csrf_hidden_field() ?><input type="hidden" name="do" value="save">
      <p class="sl-stepline" hidden data-sell-line></p>
      <?php if ($formError !== ''): ?><div class="pub-alert pub-alert--error sl-flash" role="alert"><span><?= $e($formError) ?></span></div><?php endif; ?>
      <p class="pub-alert pub-alert--error sl-flash" role="alert" hidden data-sell-error></p>

      <!-- 1. The car -->
      <fieldset class="sl-step" data-sell-step="1">
        <legend class="sl-step__title">The car</legend>
        <div class="pub-field">
          <label class="pub-form-label" for="slReg">Registration number</label>
          <input class="pub-form-input sl-reg" type="text" id="slReg" name="reg_number" value="<?= $e($v['reg_number']) ?>" maxlength="16" autocomplete="off" autocapitalize="characters" required placeholder="e.g. CA 123-456">
          <p class="sl-hint">Never shown to buyers. We use it to make sure the same car isn’t listed twice.</p>
        </div>
        <div class="sl-grid">
          <div class="pub-field">
            <label class="pub-form-label" for="slMake">Make</label>
            <select class="pub-form-input" id="slMake" name="make" required data-model-lists="<?= $e(json_encode($modelLists, JSON_UNESCAPED_UNICODE)) ?>">
              <option value="">Choose a make</option>
              <?= sdCarSelectOptions(array_merge($opts['makes'], ['Other']), (string) $v['make']) ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slModel">Model</label>
            <input class="pub-form-input" type="text" id="slModel" name="model" value="<?= $e($v['model']) ?>" maxlength="100" required list="slModels" autocomplete="off" placeholder="e.g. Corolla Cross">
            <datalist id="slModels">
              <?php foreach ($modelLists[(string) $v['make']] ?? [] as $md): ?><option value="<?= $e($md) ?>"></option><?php endforeach; ?>
            </datalist>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slYear">Year</label>
            <select class="pub-form-input" id="slYear" name="year" required>
              <option value="">Choose</option>
              <?php for ($y = (int) date('Y') + 1; $y >= 1950; $y--): ?>
              <option value="<?= $y ?>"<?= (int) $v['year'] === $y ? ' selected' : '' ?>><?= $y ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slVariant">Variant <small>(optional)</small></label>
            <input class="pub-form-input" type="text" id="slVariant" name="variant" value="<?= $e($v['variant']) ?>" maxlength="150" placeholder="e.g. 1.8 XS">
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slKm">Mileage (km)</label>
            <input class="pub-form-input" type="number" id="slKm" name="mileage" value="<?= $e($v['mileage']) ?>" min="0" step="1" inputmode="numeric" required placeholder="e.g. 68400">
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slGear">Gearbox</label>
            <select class="pub-form-input" id="slGear" name="transmission" required>
              <option value="">Choose</option>
              <?= sdCarSelectOptions($opts['transmissions'], (string) $v['transmission']) ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slFuel">Fuel <small>(optional)</small></label>
            <select class="pub-form-input" id="slFuel" name="fuel_type">
              <option value="">Choose</option>
              <?= sdCarSelectOptions($opts['fuel_types'], (string) $v['fuel_type']) ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slPrice">Price (R)</label>
            <input class="pub-form-input" type="number" id="slPrice" name="price" value="<?= $e($v['price']) ?>" min="1000" step="1" inputmode="numeric" required placeholder="e.g. 329900">
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slProv">Province</label>
            <select class="pub-form-input" id="slProv" name="province" required>
              <option value="">Choose</option>
              <?= sdCarSelectOptions(SD_TAX_PROVINCES, (string) $v['province']) ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="slTown">Town</label>
            <input class="pub-form-input" type="text" id="slTown" name="town" value="<?= $e($v['town']) ?>" maxlength="80" required autocomplete="address-level2" placeholder="e.g. Centurion">
          </div>
        </div>
      </fieldset>

      <!-- 2. Photos -->
      <fieldset class="sl-step" data-sell-step="2">
        <legend class="sl-step__title">Photos</legend>
        <p class="sl-hint">At least <?= SD_PRIVATE_PHOTOS_MIN ?>: the front, the back, the inside and the dashboard showing the mileage. Up to <?= SD_PRIVATE_PHOTOS_MAX ?>. The first photo is the one buyers see first.</p>
        <div class="sl-photos" data-sell-photos data-min="<?= SD_PRIVATE_PHOTOS_MIN ?>" data-max="<?= SD_PRIVATE_PHOTOS_MAX ?>">
          <?php foreach ($v['photos'] as $i => $url): ?>
          <div class="sl-photo" data-sell-kept>
            <img src="<?= $e(sdCarThumbUrl((string) $url)) ?>" alt="Photo <?= $i + 1 ?>" width="200" height="150" decoding="async">
            <label class="sl-photo__remove"><input type="checkbox" name="remove_photos[]" value="<?= $e($url) ?>" data-sell-remove> Remove</label>
          </div>
          <?php endforeach; ?>
          <label class="sl-photo sl-photo--add" data-sell-add>
            <i class="fa-solid fa-camera" aria-hidden="true"></i>
            <span>Add photos</span>
            <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple data-sell-file class="sr-only">
          </label>
        </div>
        <p class="sl-hint" data-sell-count aria-live="polite"></p>
      </fieldset>

      <!-- 3. About the car -->
      <fieldset class="sl-step" data-sell-step="3">
        <legend class="sl-step__title">About the car</legend>
        <div class="pub-field">
          <label class="pub-form-label" for="slDesc">Describe it in your own words</label>
          <textarea class="pub-form-input" id="slDesc" name="description" rows="5" maxlength="3000" placeholder="e.g. One owner, full service history. Tyres replaced in 2025. Selling because we need a bigger car."><?= $e($v['description']) ?></textarea>
        </div>
        <div class="pub-field">
          <label class="pub-form-label" for="slService">Service history</label>
          <select class="pub-form-input" id="slService" name="service_history">
            <?php foreach ($opts['service_history'] as $k => $label): ?>
            <option value="<?= $e($k) ?>"<?= $v['service_history'] === $k ? ' selected' : '' ?>><?= $e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <fieldset class="sl-radios">
          <legend class="pub-form-label">Finance on the car</legend>
          <label class="sl-radio"><input type="radio" name="finance_status" value="paid_off"<?= $v['finance_status'] !== 'financed' ? ' checked' : '' ?>> Paid off</label>
          <label class="sl-radio"><input type="radio" name="finance_status" value="financed"<?= $v['finance_status'] === 'financed' ? ' checked' : '' ?>> Still being paid off</label>
        </fieldset>
        <label class="sl-check"><input type="checkbox" name="own_it" value="1" required data-sell-own> The car is mine to sell (or the bank has agreed), and what I’ve written is true.</label>
      </fieldset>

      <!-- 4. Check and send -->
      <fieldset class="sl-step" data-sell-step="4">
        <legend class="sl-step__title">Check and send</legend>
        <?php if ($isTrade): ?>
        <p class="sl-trade-note"><i class="fa-solid fa-handshake" aria-hidden="true"></i>
          <span><strong>Dealership offers only.</strong> <?= $e($tradeDealer !== '' ? $tradeDealer : 'The dealership you enquired with') ?> sees it first, for <?= SD_PRIVATE_FIRST_LOOK_HOURS ?> hours from SalesDesk’s check. Then other dealerships in your province can make offers too. No fees.</span></p>
        <input type="hidden" name="audience" value="offers">
        <?php elseif ($offersOn): ?>
        <fieldset class="sl-ways">
          <legend class="sl-ways__title">How do you want to sell it?</legend>
          <?php foreach ($ways as $k => [$label, $text, $who]): ?>
          <label class="sl-way">
            <input type="radio" name="audience" value="<?= $e($k) ?>"<?= $v['audience'] === $k ? ' checked' : '' ?> data-sell-way="<?= $e($who) ?>">
            <span class="sl-way__text"><strong class="sl-way__label"><?= $e($label) ?></strong><span class="sl-way__sub"><?= $e($text) ?></span></span>
          </label>
          <?php endforeach; ?>
        </fieldset>
        <?php endif; ?>
        <p class="sl-hint">This is how your car will show once SalesDesk has checked it.</p>
        <div class="sl-preview" data-sell-preview>
          <div class="sl-preview__photo" data-sell-preview-photo><i class="fa-solid fa-car-side" aria-hidden="true"></i></div>
          <div class="sl-preview__body">
            <span class="sl-badge"><i class="fa-solid fa-user" aria-hidden="true"></i> Private seller</span>
            <p class="sl-preview__meta" data-sell-preview-meta></p>
            <p class="sl-preview__name" data-sell-preview-name></p>
            <p class="sl-preview__price" data-sell-preview-price></p>
            <?php if ($offersOn): ?><p class="sl-preview__who" data-sell-preview-who><?= $e($ways[$v['audience']][2] ?? '') ?></p><?php endif; ?>
          </div>
        </div>
        <p class="sl-hint">Buyers see your first name and town, never your mobile number or email<?= $p3 ? ' unless you share your number in a conversation' : '' ?>. <?= $p3 ? 'Messages' : 'Enquiries' ?><?= $offersOn ? ' and offers' : '' ?> come to My SalesDesk and by email.<?= $offersOn ? ' Dealerships see your town, never your name or number, until you accept an offer.' : '' ?></p>
      </fieldset>

      <div class="sl-actions">
        <button class="pub-btn pub-btn-ghost pub-btn-lg" type="button" hidden data-sell-prev>Back</button>
        <button class="pub-btn pub-btn-accent pub-btn-lg" type="button" hidden data-sell-next>Next</button>
        <button class="pub-btn pub-btn-accent pub-btn-lg" type="submit" data-sell-submit><?= $editing ? 'Send for checking again' : ($isTrade ? 'Send for offers' : 'Send for checking') ?></button>
      </div>
    </form>

    <aside class="sl-side">
      <div class="msd-card">
        <p class="msd-card__label">How it works</p>
        <?php if ($isTrade): ?>
        <ol class="sl-how">
          <li>SalesDesk checks your car, usually within one working day.</li>
          <li><?= $e($tradeDealer !== '' ? $tradeDealer : 'The dealership') ?> sees it first, for <?= SD_PRIVATE_FIRST_LOOK_HOURS ?> hours, and can make an offer.</li>
          <li>Then other dealerships in your province can make offers too.</li>
          <li>You accept the offer you like, or none. Offers come to My SalesDesk and by email.</li>
        </ol>
        <?php else: ?>
        <ol class="sl-how">
          <li>SalesDesk checks your car, usually within one working day.</li>
          <?php if ($p3): ?>
          <li>Buyers message you in My SalesDesk. Neither of you sees the other’s number until you choose to share it.</li>
          <?php else: ?>
          <li>Buyers enquire on it. Their name, number and email come to My SalesDesk and by email.</li>
          <?php endif; ?>
          <li>You call them back, show the car, and sell. No fees, no commission.</li>
          <?php if ($offersOn): ?><li>Or let dealerships near you make offers. Accept one and they call you to inspect the car.</li><?php endif; ?>
        </ol>
        <?php endif; ?>
      </div>
    </aside>
  </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-public.php';
