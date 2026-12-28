/**
 * SalesDesk — Cookie consent (banner + preferences modal)
 * Markup: views/partials/cookie-consent-banner.php · Styles: assets/css/cookie-consent.css
 * Moved out of the partial's inline <script>, Dec 2026. The policy version and the category keys come
 * from data attributes on #ckcBanner.
 */
(function () {
  'use strict';

  var banner   = document.getElementById('ckcBanner');
  if (!banner) return;
  var COOKIE_NAME     = 'sd_cookie_consent';
  var POLICY_VERSION  = banner.getAttribute('data-policy') || '';
  var CATEGORY_KEYS   = (banner.getAttribute('data-categories') || 'necessary').split(',');
  var overlay  = document.getElementById('ckcOverlay');
  var modal    = overlay ? overlay.querySelector('.ckc-modal') : null;
  var csrfToken = null;
  var lastFocused = null;

  // ── Cookie helpers ─────────────────────────────────────────
  function readConsentCookie(anyVersion) {
    var match = document.cookie.match(new RegExp('(?:^|; )' + COOKIE_NAME + '=([^;]*)'));
    if (!match) return null;
    try {
      var parsed = JSON.parse(decodeURIComponent(match[1]));
      if (parsed.v !== POLICY_VERSION && !anyVersion) return null;
      return parsed;
    } catch (e) {
      return null;
    }
  }

  function writeConsentCookie(decision) {
    var payload = Object.assign({ v: POLICY_VERSION }, decision);
    var oneYear = 60 * 60 * 24 * 365;
    var secure  = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = COOKIE_NAME + '=' + encodeURIComponent(JSON.stringify(payload)) +
      '; Max-Age=' + oneYear + '; Path=/; SameSite=Lax' + secure;
  }

  function ensureCsrfToken(cb) {
    if (csrfToken) { cb(); return; }
    fetch('/api/consent/token.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { csrfToken = data.csrf_token; cb(); })
      .catch(function () { cb(); }); // proceed anyway; server will reject if token missing
  }

  function submitDecision(action, decision) {
    writeConsentCookie(decision); // instant client-side effect, no round trip needed
    dispatchUpdate(decision);

    ensureCsrfToken(function () {
      var body = new URLSearchParams();
      body.set('csrf_token', csrfToken || '');
      body.set('action', action);
      CATEGORY_KEYS.forEach(function (cat) {
        if (decision[cat]) body.set(cat, '1');
      });

      fetch('/api/consent/save.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
      }).catch(function () {
        // Non-fatal: the visitor's browser cookie (source of truth for
        // their own device) is already set. A failed audit-log write
        // shouldn't be visible to the visitor at all.
      });
    });
  }

  function dispatchUpdate(decision) {
    window.dispatchEvent(new CustomEvent('sd:consent-updated', { detail: decision }));
  }

  function decisionFromAllToggles(value) {
    var decision = {};
    CATEGORY_KEYS.forEach(function (cat) { decision[cat] = true; });
    if (!value) {
      CATEGORY_KEYS.forEach(function (cat) { decision[cat] = (cat === 'necessary'); });
    }
    return decision;
  }

  function decisionFromModalToggles() {
    var decision = {};
    modal.querySelectorAll('input[data-category]').forEach(function (input) {
      decision[input.dataset.category] = input.checked;
    });
    return decision;
  }

  // ── Banner visibility ───────────────────────────────────────
  function showBanner() {
    if (!banner) return;
    banner.setAttribute('aria-hidden', 'false');
    // rAF so the transform transition actually runs from the initial state
    requestAnimationFrame(function () { banner.classList.add('is-visible'); });
  }
  function hideBanner() {
    if (!banner) return;
    banner.classList.remove('is-visible');
    banner.setAttribute('aria-hidden', 'true');
  }

  // ── Preferences modal ───────────────────────────────────────
  function openModal(prefillFromCookie) {
    if (!overlay || !modal) return;
    if (prefillFromCookie) {
      var existing = readConsentCookie();
      modal.querySelectorAll('input[data-category]').forEach(function (input) {
        if (input.disabled) return; // locked/necessary
        var cat = input.dataset.category;
        // No choice under this notice yet: an earlier "no" still counts, otherwise what's on by default is on.
        var before = existing || readConsentCookie(true);
        input.checked = before && cat in before ? !!before[cat] : input.hasAttribute('data-default-on');
      });
    }
    lastFocused = document.activeElement;
    overlay.classList.add('is-open');
    overlay.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    var firstToggle = modal.querySelector('input[data-category]:not([disabled])');
    (firstToggle || modal.querySelector('.ckc-modal__close')).focus();
  }

  function closeModal() {
    if (!overlay) return;
    overlay.classList.remove('is-open');
    overlay.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    if (lastFocused && typeof lastFocused.focus === 'function') lastFocused.focus();
  }

  // Simple focus trap while the modal is open.
  document.addEventListener('keydown', function (e) {
    if (!overlay || !overlay.classList.contains('is-open')) return;
    if (e.key === 'Escape') { closeModal(); return; }
    if (e.key !== 'Tab') return;
    var focusable = modal.querySelectorAll('button, input:not([disabled])');
    if (!focusable.length) return;
    var first = focusable[0], last = focusable[focusable.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  });

  // ── Wire up buttons ──────────────────────────────────────────
  var acceptAllBtn  = document.getElementById('ckcAcceptAll');
  var rejectAllBtn  = document.getElementById('ckcRejectAll');
  var manageBtn     = document.getElementById('ckcManage');
  var modalClose    = document.getElementById('ckcModalClose');
  var modalSave     = document.getElementById('ckcModalSave');
  var modalRejectAll= document.getElementById('ckcModalRejectAll');

  if (acceptAllBtn) acceptAllBtn.addEventListener('click', function () {
    submitDecision('accept_all', decisionFromAllToggles(true));
    hideBanner();
  });

  if (rejectAllBtn) rejectAllBtn.addEventListener('click', function () {
    submitDecision('reject_all', decisionFromAllToggles(false));
    hideBanner();
  });

  if (manageBtn) manageBtn.addEventListener('click', function () { openModal(true); });
  if (modalClose) modalClose.addEventListener('click', closeModal);
  if (overlay) overlay.addEventListener('click', function (e) {
    if (e.target === overlay) closeModal();
  });

  if (modalRejectAll) modalRejectAll.addEventListener('click', function () {
    submitDecision('reject_all', decisionFromAllToggles(false));
    hideBanner();
    closeModal();
  });

  if (modalSave) modalSave.addEventListener('click', function () {
    var decision = decisionFromModalToggles();
    submitDecision('custom', decision);
    hideBanner();
    closeModal();
  });

  // ── Public API for the footer "Cookie preferences" link ──────
  // Attach this to your footer link, e.g.:
  //   <a href="#" id="cookiePreferencesLink">Cookie preferences</a>
  // and it'll auto-wire below. Or call window.sdOpenCookiePreferences()
  // from anywhere.
  window.sdOpenCookiePreferences = function () { openModal(true); };

  var footerLink = document.getElementById('cookiePreferencesLink');
  if (footerLink) {
    footerLink.addEventListener('click', function (e) {
      e.preventDefault();
      window.sdOpenCookiePreferences();
    });
  }

  // ── Decide on load whether to show the banner ────────────────
  // This is the only place visibility is decided — deliberately at
  // runtime from document.cookie, not from server-rendered markup,
  // so this partial stays correct even on cached HTML (see file
  // header comment).
  if (!readConsentCookie()) {
    showBanner();
  } else {
    dispatchUpdate(readConsentCookie()); // let analytics/attribution scripts know the standing decision on every load
  }
})();
