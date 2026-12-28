<?php
/**
 * SalesDesk — Cookie Consent Banner
 * Include once from views/layout-public.php, right before the closing
 * </body> tag (after the footer, alongside your other footer scripts).
 *
 * Dec 2026: styles and behaviour moved out of the page (assets/css/cookie-consent.css,
 * assets/js/cookie-consent.js); the policy version and category keys reach the script as data
 * attributes. Whether the banner shows is still decided by the script from document.cookie (it slides
 * in, so it never shifts the page). Tried rendering it visible from the server: no measurable gain in
 * load time, and the late web-font swap then moved it (layout shift), so that was reverted.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/cookie-consent.php';

$categories = cookieConsentCategories();
?>
<div class="ckc-banner" id="ckcBanner" role="dialog" aria-live="polite"
     aria-label="Cookie consent" aria-hidden="true"
     data-policy="<?= htmlspecialchars(COOKIE_CONSENT_POLICY_VERSION) ?>"
     data-categories="<?= htmlspecialchars(implode(',', array_keys($categories))) ?>">
  <div class="ckc-banner__inner">
    <div class="ckc-banner__text">
      <p>
        We use cookies to run this site and remember your saved cars. We also remember the broker
        whose link or desk brought you here, so they’re credited if you enquire. You can switch that
        off. See our <a href="/privacy#cookies">Privacy Policy</a>.
      </p>
    </div>
    <div class="ckc-banner__actions">
      <button type="button" class="pub-btn pub-btn-ghost ckc-btn-reject" id="ckcRejectAll">
        Reject non-essential
      </button>
      <button type="button" class="pub-btn pub-btn-ghost ckc-btn-manage" id="ckcManage">
        Manage preferences
      </button>
      <button type="button" class="pub-btn pub-btn-primary" id="ckcAcceptAll">
        Accept all
      </button>
    </div>
  </div>
</div>

<div class="ckc-overlay" id="ckcOverlay" aria-hidden="true">
  <div class="ckc-modal" role="dialog" aria-modal="true" aria-labelledby="ckcModalTitle">
    <div class="ckc-modal__head">
      <h2 id="ckcModalTitle">Cookie preferences</h2>
      <button type="button" class="ckc-modal__close" id="ckcModalClose" aria-label="Close">
        <i class="fa-solid fa-xmark"></i>
      </button>
    </div>

    <div class="ckc-modal__body">
      <p class="ckc-modal__intro">
        Choose which cookies you're comfortable with. You can change this at any time from the
        "Cookie preferences" link in the footer.
      </p>

      <?php foreach ($categories as $key => $cat): ?>
      <div class="ckc-row">
        <div class="ckc-row__text">
          <div class="ckc-row__label">
            <?= htmlspecialchars($cat['label']) ?>
            <?php if ($cat['locked']): ?>
            <span class="ckc-row__badge">Always on</span>
            <?php endif; ?>
          </div>
          <p class="ckc-row__desc"><?= htmlspecialchars($cat['desc']) ?></p>
        </div>
        <label class="ckc-toggle <?= $cat['locked'] ? 'is-locked' : '' ?>">
          <input type="checkbox" data-category="<?= htmlspecialchars($key) ?>"
                 <?= $cat['locked'] ? 'checked disabled' : (!empty($cat['default_on']) ? 'checked data-default-on' : '') ?>>
          <span class="ckc-toggle__track"><span class="ckc-toggle__thumb"></span></span>
        </label>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="ckc-modal__foot">
      <button type="button" class="pub-btn pub-btn-ghost" id="ckcModalRejectAll">
        Reject non-essential
      </button>
      <button type="button" class="pub-btn pub-btn-primary" id="ckcModalSave">
        Save preferences
      </button>
    </div>
  </div>
</div>


