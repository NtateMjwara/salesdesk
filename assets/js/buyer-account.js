/**
 * SalesDesk — buyer accounts: sign in by emailed code  (assets/js/buyer-account.js, 0070)
 *
 * Drives every [data-buyer-flow] box: the sign-up sheet (views/partials/buyer-signup.php), the Sign in page's
 * "Buying a car" tab and My SalesDesk → My details (change email, data-change="1"). Each box has three steps,
 * [data-bx-step="email|code|done"], and talks to /api/account/code.php.
 *
 *   [data-buyer-signup]                 opens the sheet (data-buyer-signup-title="…" sets its heading)
 *   'sd:wishlist-offer' event (public.js) a guest saved a car: the sheet opens once a visit, to keep it on every device
 *   data-after="/account/"              after signing in, go there instead of showing the done step
 */
(function () {
  'use strict';

  var API = '/api/account/code.php';
  var OFFERED = 'sdBxOffered';

  function post(form, data) {
    var fd = new FormData();
    var tok = form.querySelector('input[name="csrf_token"]');
    if (tok) fd.append('csrf_token', tok.value);
    Object.keys(data).forEach(function (k) { if (data[k] !== null && data[k] !== undefined) fd.append(k, data[k]); });
    return fetch(API, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Something went wrong. Please try again.' }; }); });
  }

  function initFlow(root) {
    var steps = {};
    root.querySelectorAll('[data-bx-step]').forEach(function (s) { steps[s.getAttribute('data-bx-step')] = s; });
    var state = { email: '', name: '', carId: null };

    function show(name) {
      Object.keys(steps).forEach(function (k) { steps[k].hidden = k !== name; });
      var first = steps[name] && steps[name].querySelector('input:not([type="hidden"]), [tabindex="-1"]');
      if (first) setTimeout(function () { first.focus(); }, 30);
    }
    function err(step, text) {
      var p = steps[step] && steps[step].querySelector('[data-bx-error]');
      if (!p) return;
      p.textContent = text || '';
      p.hidden = !text;
    }
    function busy(step, on) {
      var b = steps[step] && steps[step].querySelector('.bx-submit');
      if (b) b.disabled = on;
    }
    function start(fromResend) {
      var form = steps.email;
      var data = { action: 'start', email: state.email, first_name: state.name };
      if (root.getAttribute('data-change') === '1') data.change = '1';
      if (root.getAttribute('data-desk')) data.desk = root.getAttribute('data-desk');
      if (state.carId) data.save_car = state.carId;
      var m = /[?&]ref=([A-Za-z0-9_-]{4,32})/.exec(window.location.search);
      if (m) data.ref = m[1];
      var sentBy = form.querySelector('input[name="sent_by"]:checked');   // 0081: "Did … send you here?"
      if (sentBy) data.sent_by = sentBy.value;
      busy('email', true);
      return post(form, data).then(function (res) {
        busy('email', false);
        if (!res.ok) {
          if (fromResend) { err('code', res.message); } else { err('email', res.message); }
          return;
        }
        var masked = root.querySelector('[data-bx-masked]');
        if (masked) masked.textContent = res.email || state.email;
        err('code', '');
        if (fromResend) {
          if (window.sdToast) window.sdToast('A new code is on its way.');
        } else {
          steps.code.querySelector('input[name="code"]').value = '';
          show('code');
        }
      }).catch(function () { busy('email', false); err(fromResend ? 'code' : 'email', 'Connection error. Please try again.'); });
    }

    if (steps.email) {
      steps.email.addEventListener('submit', function (e) {
        e.preventDefault();
        var emailIn = steps.email.querySelector('input[name="email"]');
        var nameIn = steps.email.querySelector('input[name="first_name"]');
        state.email = (emailIn.value || '').trim();
        state.name = nameIn ? (nameIn.value || '').trim() : '';
        if (!/^\S+@\S+\.\S+$/.test(state.email)) { err('email', 'Please enter a valid email address.'); emailIn.focus(); return; }
        err('email', '');
        start(false);
      });
    }
    if (steps.code) {
      var codeIn = steps.code.querySelector('input[name="code"]');
      codeIn.addEventListener('input', function () { codeIn.value = codeIn.value.replace(/\D/g, '').slice(0, 6); });
      steps.code.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!/^\d{6}$/.test(codeIn.value)) { err('code', 'Enter the 6-digit code from the email.'); codeIn.focus(); return; }
        busy('code', true);
        post(steps.code, { action: 'verify', code: codeIn.value }).then(function (res) {
          busy('code', false);
          if (!res.ok) { err('code', res.message); codeIn.select(); return; }
          var after = root.getAttribute('data-after');
          if (after) { window.location.href = after; return; }
          if (res.changed) { window.location.reload(); return; }
          var title = root.querySelector('[data-bx-done-title]');
          if (title) title.textContent = 'You’re signed in' + (res.first_name ? ', ' + res.first_name : '');
          var text = root.querySelector('[data-bx-done-text]');
          if (text) text.textContent = res.saved_car ? res.saved_car + ' is saved.' : 'Welcome to SalesDesk.';
          root.setAttribute('data-signed-in', '1');
          show('done');
        }).catch(function () { busy('code', false); err('code', 'Connection error. Please try again.'); });
      });
      var back = steps.code.querySelector('[data-bx-back]');
      if (back) back.addEventListener('click', function () { err('email', ''); show('email'); });
      var resend = steps.code.querySelector('[data-bx-resend]');
      if (resend) resend.addEventListener('click', function () { start(true); });
    }

    return {
      reset: function (carId) { state.carId = carId || null; err('email', ''); err('code', ''); show('email'); }
    };
  }

  /* ── The sheet ─────────────────────────────────────────── */
  var sheet = document.querySelector('[data-buyer-sheet]');
  var lastFocus = null;
  var sheetFlow = null;

  function openSheet(opts) {
    if (!sheet) return;
    opts = opts || {};
    var title = sheet.querySelector('[data-bx-title]');
    if (title) title.textContent = opts.title || title.getAttribute('data-default');
    sheet.querySelectorAll('[data-bx-found]').forEach(function (s) {
      s.hidden = s.getAttribute('data-bx-found') !== (opts.carId ? 'car' : 'desk');
    });
    sheetFlow.reset(opts.carId);
    lastFocus = document.activeElement;
    sheet.hidden = false;
    document.documentElement.classList.add('bx-open');
    requestAnimationFrame(function () { sheet.classList.add('open'); });
  }
  function closeSheet() {
    if (!sheet || sheet.hidden) return;
    if (sheet.getAttribute('data-signed-in') === '1') { window.location.reload(); return; }   // the header shows them signed in
    sheet.classList.remove('open');
    document.documentElement.classList.remove('bx-open');
    setTimeout(function () { sheet.hidden = true; }, 220);
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  document.querySelectorAll('[data-buyer-flow]').forEach(function (root) {
    var flow = initFlow(root);
    if (root === sheet) sheetFlow = flow;
  });

  if (sheet) {
    document.addEventListener('click', function (e) {
      var t = e.target.closest('[data-buyer-signup]');
      if (t) { e.preventDefault(); openSheet({ title: t.getAttribute('data-buyer-signup-title') }); return; }
      if (e.target === sheet || e.target.closest('[data-buyer-close]')) closeSheet();
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') closeSheet();
      if (e.key === 'Tab' && !sheet.hidden) {   // keep focus inside the open sheet
        var f = Array.prototype.filter.call(sheet.querySelectorAll('a[href], button, input:not([type="hidden"])'), function (el) {
          return !el.disabled && el.offsetParent !== null;
        });
        if (!f.length) return;
        if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
        else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
      }
    });
    document.addEventListener('sd:wishlist-offer', function (e) {
      try { if (sessionStorage.getItem(OFFERED)) return; sessionStorage.setItem(OFFERED, '1'); } catch (x) { /* private mode: offer anyway */ }
      openSheet({ title: 'Keep your saved cars on every device', carId: e.detail && e.detail.carId });
    });
  }
})();
