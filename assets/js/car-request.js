/**
 * SalesDesk — Car request form  (assets/js/car-request.js)
 * [data-car-request-form] (views/partials/car-request-form.php) → /api/car-requests/create.php; the buyer confirms by email.
 * Split out of public.js in the Dec 2026 speed audit (finding 8): views/layout-public.php loads this file only on
 * pages whose HTML has the markup below. Needs public.js first (window.sdToast, window.sdFmt).
 */
(function () {
  'use strict';

  /* ═══════════════════════════════════════════
     CAR REQUESTS (buyer experience phase 4)
     [data-car-request-form] → /api/car-requests/create.php; the buyer confirms by email.
     ═══════════════════════════════════════════ */
  function initCarRequests() {
    document.querySelectorAll('[data-car-request-form]').forEach(function (form) {
      var msg = form.querySelector('[data-car-request-msg]');
      var btn = form.querySelector('button[type="submit"]');
      function say(text, ok) {
        if (!msg) return;
        msg.textContent = text;
        msg.hidden = false;
        msg.className = 'creq-form__msg ' + (ok ? 'is-ok' : 'is-error');
      }
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var email = form.querySelector('[name="email"]');
        var budget = form.querySelector('[name="price_max"]');
        var consent = form.querySelector('[name="consent"]');
        var body = form.querySelector('[name="body_type"]');
        var make = form.querySelector('[name="make"]');
        if (budget && !budget.value) { say('Please choose your budget.', false); budget.focus(); return; }
        if (body && make && !body.value && !make.value) { say('Please choose a body type or a make.', false); body.focus(); return; }
        if (email && !/^\S+@\S+\.\S+$/.test(email.value.trim())) { say('Please enter a valid email address.', false); email.focus(); return; }
        if (consent && !consent.checked) { say('Please tick the box so we may email you.', false); consent.focus(); return; }
        if (btn) btn.disabled = true;
        fetch('/api/car-requests/create.php', { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            say(res.message || (res.ok ? 'Check your email to confirm.' : 'Something went wrong.'), !!res.ok);
            if (res.ok && form.hasAttribute('data-car-request-reload')) { window.location.reload(); return; }   // My SalesDesk → Alerts
            if (res.ok) { var box = form.closest('.creq-form'); if (box) box.classList.add('is-done'); }
            else if (btn) btn.disabled = false;
          })
          .catch(function () { say('Connection error. Please try again.', false); if (btn) btn.disabled = false; });
      });
    });
  }


  initCarRequests();

})();
