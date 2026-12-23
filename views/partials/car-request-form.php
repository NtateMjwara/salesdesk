<?php
/**
 * SalesDesk — "Email me when a matching car is listed" (buyer experience phase 4, 0036).
 * Used at the bottom of /cars-for-sale/ and desk pages (and in their empty states).
 *
 * Expects:
 *   $crPrefill  array  make, model, body_type, condition_type, price_min, price_max, province (from the page's filters)
 *   $crDeskId   ?int   the desk the page belongs to (matching cars on it will link through it)
 *   $crMakes    array  make names for the make list (optional; default every known make, so a buyer can ask for
 *                      a make that isn't in stock right now)
 *   $crPrices   array  budget presets (rand); default: the filters' price steps (SD_TAX_PRICE_STEPS, Dec 2026)
 *   $crEmpty    bool   true inside the "no cars match" state (different heading)
 *   $crInAccount bool  true in My SalesDesk → Alerts (its own heading; the page reloads once it's added)
 * A signed-in buyer (0070) sees no email field: the alert goes on their account at once, no confirmation email.
 * Posts to /api/car-requests/create.php via assets/js/public.js §Car requests; works only after 0036.
 */
if (!function_exists('sdCarRequestsReady')) {
    require_once __DIR__ . '/../../includes/car_requests.php';
}
if (!sdCarRequestsReady()) {
    return;
}
require_once __DIR__ . '/../../includes/session.php';   // the form carries a CSRF token
require_once __DIR__ . '/../../includes/csrf.php';
$crE      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$crP      = ($crPrefill ?? []) + ['make' => '', 'model' => '', 'body_type' => '', 'condition_type' => '', 'price_min' => null, 'price_max' => null, 'province' => ''];
$crPrices = $crPrices ?? SD_TAX_PRICE_STEPS;   // the same price list as the filters (includes/vehicle_taxonomy.php)
$crId     = 'creq' . substr(md5((string) ($crEmpty ?? '') . ($crDeskId ?? '')), 0, 6);
$crMoney  = 'sdTaxPriceLabel';   // "R250k", as in the filters
require_once __DIR__ . '/../../includes/buyer_accounts.php';
$crBuyer  = sdBuyerCurrent();     // 0070: a signed-in buyer's alerts go on their account
?>
<section class="creq-form<?= !empty($crEmpty) ? ' creq-form--empty' : '' ?><?= !empty($crInAccount) ? ' creq-form--account' : '' ?>"<?= !empty($crInAccount) ? ' aria-label="New alert"' : ' aria-labelledby="' . $crId . 'T"' ?>>
  <?php if (empty($crInAccount)): ?>
  <div class="creq-form__intro">
    <span class="creq-form__icon" aria-hidden="true"><i class="fa-regular fa-bell"></i></span>
    <div>
      <h2 class="creq-form__title" id="<?= $crId ?>T"><?= !empty($crEmpty) ? 'Get an email when one is listed' : 'Not seeing the right car?' ?></h2>
      <p class="creq-form__sub">Tell us your budget and the kind of car. We’ll email you when a match is listed: at most once a day, and you can stop any time.</p>
    </div>
  </div>
  <?php endif; ?>

  <form class="creq-form__form" data-car-request-form<?= !empty($crInAccount) ? ' data-car-request-reload' : '' ?> novalidate>
    <?= csrf_hidden_field() ?>
    <?php if (!empty($crDeskId)): ?><input type="hidden" name="salesdesk_id" value="<?= (int) $crDeskId ?>"><?php endif; ?>
    <?php if ($crP['make'] !== '' && $crP['model'] !== ''): ?><input type="hidden" name="model" value="<?= $crE($crP['model']) ?>"><?php endif; ?>
    <?php if ($crP['condition_type'] !== ''): ?><input type="hidden" name="condition_type" value="<?= $crE($crP['condition_type']) ?>"><?php endif; ?>
    <div class="creq-form__hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

    <div class="creq-form__grid">
      <div class="pub-field">
        <label class="pub-form-label" for="<?= $crId ?>Body">Body type</label>
        <select class="pub-form-input" id="<?= $crId ?>Body" name="body_type">
          <option value="">Any</option>
          <?php foreach (sdTaxSortBodyTypes(sdVocabBodyTypes()) as $b): ?><option value="<?= $crE($b) ?>"<?= $crP['body_type'] === $b ? ' selected' : '' ?>><?= $crE(sdTaxBodyLabel($b)) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="pub-field">
        <label class="pub-form-label" for="<?= $crId ?>Make">Make</label>
        <select class="pub-form-input" id="<?= $crId ?>Make" name="make">
          <option value="">Any</option>
          <?php foreach ($crMakes ?? sdVocabMakes() as $m): ?><option value="<?= $crE($m) ?>"<?= $crP['make'] === $m ? ' selected' : '' ?>><?= $crE($m) ?><?= $crP['make'] === $m && $crP['model'] !== '' ? ' ' . $crE($crP['model']) : '' ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="pub-field">
        <label class="pub-form-label" for="<?= $crId ?>Max">Budget (up to)</label>
        <select class="pub-form-input" id="<?= $crId ?>Max" name="price_max" required>
          <option value="">Choose</option>
          <?php foreach ($crPrices as $v): ?><option value="<?= (int) $v ?>"<?= (int) $crP['price_max'] === (int) $v ? ' selected' : '' ?>><?= $crE($crMoney((int) $v)) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="pub-field">
        <label class="pub-form-label" for="<?= $crId ?>Prov">Province</label>
        <select class="pub-form-input" id="<?= $crId ?>Prov" name="province">
          <option value="">Anywhere</option>
          <?php foreach (SD_REQ_PROVINCES as $pv): ?><option value="<?= $crE($pv) ?>"<?= $crP['province'] === $pv ? ' selected' : '' ?>><?= $crE($pv) ?></option><?php endforeach; ?>
        </select>
      </div>
    </div>
    <?php if (!empty($crP['price_min'])): ?><input type="hidden" name="price_min" value="<?= (int) $crP['price_min'] ?>"><?php endif; ?>

    <div class="creq-form__send">
      <?php if ($crBuyer): ?>
      <input type="hidden" name="email" value="<?= $crE($crBuyer['email']) ?>">
      <label class="creq-form__consent">
        <input type="checkbox" name="consent" value="1" required>
        <span>Email matching cars to <?= $crE($crBuyer['email']) ?>. You can pause or delete it in
          <a href="/account/?tab=alerts">My SalesDesk</a>.</span>
      </label>
      <?php else: ?>
      <div class="pub-field creq-form__email">
        <label class="pub-form-label" for="<?= $crId ?>Email">Your email</label>
        <input class="pub-form-input" type="email" id="<?= $crId ?>Email" name="email" required autocomplete="email" inputmode="email" placeholder="name@example.com">
      </div>
      <label class="creq-form__consent">
        <input type="checkbox" name="consent" value="1" required>
        <span>Email me cars that match. We’ll send a link to confirm first, and only keep your email while the request is on.
          <a href="/privacy">Privacy</a></span>
      </label>
      <?php endif; ?>
      <button class="pub-btn pub-btn-primary" type="submit"><i class="fa-regular fa-bell" aria-hidden="true"></i> Email me matches</button>
    </div>
    <p class="creq-form__msg" data-car-request-msg role="status" hidden></p>
  </form>
</section>
