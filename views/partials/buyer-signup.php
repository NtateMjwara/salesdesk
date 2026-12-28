<?php
/**
 * SalesDesk — the buyer sign-up sheet (0070, docs/decisions/buyer-accounts.md).
 * views/partials/buyer-signup.php, rendered by views/layout-public.php for guests (nobody signed in, as a buyer or in
 * the portal). Behaviour: assets/js/buyer-account.js; styles: assets/css/buyer-account.css. A centred box on desktop,
 * a bottom sheet on phones.
 *
 * Opened by [data-buyer-signup] buttons (optionally data-buyer-signup-title="…") and, once a visit, after a guest
 * saves a car (public.js sends 'sd:wishlist-offer' with the car). Three steps: email (first name optional), the code,
 * done. Sign-up and sign-in are one step: a new email makes the account.
 *
 * Expects (optional) $buyerSignupDesk: ['id','name','slug'] of the broker's desk the page belongs to; otherwise the
 * broker link the visitor came with (sdBuyerSignupDesk()). The small print says that broker becomes theirs.
 */
require_once __DIR__ . '/../../includes/buyer_accounts.php';
require_once __DIR__ . '/../../includes/csrf.php';
if (!sdBuyerAccountsReady()) {
    return;
}
require_once __DIR__ . '/../../includes/broker_memory.php';
// 0081: the broker who brought this buyer comes before the desk on the page; with neither, maybe a desk to ask about.
$bsDesk  = sdMemDeskForPage($buyerSignupDesk ?? sdBuyerSignupDesk());
$bsGuess = $bsDesk ? null : sdMemGuess(sdVisitorPeek());
$bsE    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="bx-overlay" id="buyerSignup" role="dialog" aria-modal="true" aria-labelledby="bxTitle" hidden
     data-buyer-sheet data-buyer-flow<?= $bsDesk ? ' data-desk="' . $bsE($bsDesk['slug']) . '"' : '' ?>>
  <div class="bx-sheet">
    <div class="bx-sheet__handle" aria-hidden="true"></div>
    <button class="bx-sheet__close" type="button" data-buyer-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>

    <form class="bx-step" data-bx-step="email" novalidate>
      <?= csrf_hidden_field() ?>
      <h2 class="bx-sheet__title" id="bxTitle" data-bx-title data-default="Save cars and get alerts on any device">Save cars and get alerts on any device</h2>
      <p class="bx-sheet__lead">We’ll email you a 6-digit code. No password to remember.</p>
      <label class="pub-form-label" for="bxName">First name <span class="bx-opt">(optional)</span></label>
      <input class="pub-form-input bx-input" type="text" id="bxName" name="first_name" autocomplete="given-name" maxlength="<?= SD_BUYER_NAME_MAX ?>">
      <label class="pub-form-label" for="bxEmail">Email address</label>
      <input class="pub-form-input bx-input" type="email" id="bxEmail" name="email" autocomplete="email" inputmode="email" required>
      <?php if ($bsGuess): $sentByDesk = $bsGuess; $sentById = 'bxSentBy'; $sentByWhat = 'signup'; include __DIR__ . '/sent-by.php'; endif; ?>
      <p class="bx-error" data-bx-error role="alert" hidden></p>
      <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full bx-submit" type="submit">Email me a code</button>
      <p class="bx-small">
        <?php if ($bsDesk): ?>
        <?php if (isset($buyerSignupDesk) && (int) ($buyerSignupDesk['id'] ?? 0) === (int) $bsDesk['id']): ?>
        You found <span data-bx-found="car" hidden>this car</span><span data-bx-found="desk">us</span> through <?= $bsE($bsDesk['name']) ?>,
        <?php else: ?>
        You came to SalesDesk through <?= $bsE($bsDesk['name']) ?>,
        <?php endif; ?>
        so they become your broker: for 6 months, enquiries you make on SalesDesk go to them.
        <?php elseif (!$bsGuess): ?>
        Signing up straight on SalesDesk ties you to no broker.
        <?php endif; ?>
        See our <a href="/privacy">Privacy Policy</a> and <a href="/terms">Terms</a>.
      </p>
    </form>

    <form class="bx-step" data-bx-step="code" novalidate hidden>
      <?= csrf_hidden_field() ?>
      <h2 class="bx-sheet__title">Check your email</h2>
      <p class="bx-sheet__lead">We sent a 6-digit code to <strong data-bx-masked></strong>. It works for <?= SD_BUYER_CODE_MINUTES ?> minutes.</p>
      <label class="pub-form-label" for="bxCode">Code</label>
      <input class="pub-form-input bx-input bx-code" type="text" id="bxCode" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" required>
      <p class="bx-error" data-bx-error role="alert" hidden></p>
      <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full bx-submit" type="submit">Confirm</button>
      <div class="bx-links">
        <button class="bx-link" type="button" data-bx-back>Change email</button>
        <button class="bx-link" type="button" data-bx-resend>Send it again</button>
      </div>
    </form>

    <div class="bx-step" data-bx-step="done" hidden>
      <span class="bx-done__icon" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
      <h2 class="bx-sheet__title" data-bx-done-title tabindex="-1">You’re signed in</h2>
      <p class="bx-sheet__lead"><span data-bx-done-text></span> Your saved cars, alerts and enquiries are in My SalesDesk, on any device.</p>
      <div class="bx-done__actions">
        <a class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full" href="/account/">Go to My SalesDesk</a>
        <button class="pub-btn pub-btn-ghost pub-btn-lg pub-btn-full" type="button" data-buyer-close data-bx-reload>Keep browsing</button>
      </div>
    </div>
  </div>
</div>
