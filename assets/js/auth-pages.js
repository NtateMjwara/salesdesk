/**
 * SalesDesk — sign-in, sign-up and password-reset page behaviour  (assets/js/auth-pages.js)
 *
 * Moved out of inline <script> blocks and onclick="" / onchange="" attributes in auth/login.php,
 * auth/register.php and auth/reset_password.php for the strict Content-Security-Policy (Dec 2026 speed audit, P3).
 * Loaded by views/layout-auth.php on every auth page; each part starts only when its markup is on the page.
 *
 *   [data-pw-toggle="inputId"]        show / hide a password
 *   #pwForm + .pw-req + #matchHint    password rules and "passwords match" (register, reset)
 *   [data-dealer-picker]              sales exec signup: find your dealership (/api/dealers/search.php)
 *   #desk_display_name + #slug-preview broker signup: desk address and availability (/api/salesdesks/check-slug.php)
 *   #addrForm[data-location]          province → municipality → city → suburb (window.SA_LOCATIONS, sa-locations.js)
 *
 * The OTP boxes start from global.js (form[data-otp-hidden]).
 */
(function () {
  'use strict';

  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function icon(cls) { return '<i class="' + cls + '" aria-hidden="true"></i>'; }

  /* ── Show / hide password ───────────────────────────────────── */
  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-pw-toggle]');
    if (!btn) return;
    var input = $(btn.getAttribute('data-pw-toggle'));
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.innerHTML = icon(show ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye');
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });

  /* ── Password rules (register step "password", reset) ─────── */
  (function () {
    var form = $('pwForm'), pw = $('password'), confirm = $('confirm_password'), hint = $('matchHint');
    if (!form || !pw || !confirm || !hint) return;
    var checks = {
      'r-len': function (v) { return v.length >= 8; },
      'r-up':  function (v) { return /[A-Z]/.test(v); },
      'r-low': function (v) { return /[a-z]/.test(v); },
      'r-num': function (v) { return /[0-9]/.test(v); },
      'r-spc': function (v) { return /[^A-Za-z0-9]/.test(v); }
    };
    function evalMatch() {
      var ok = !!pw.value && pw.value === confirm.value;
      hint.classList.toggle('ok', ok);
      hint.innerHTML = ok
        ? icon('fa-solid fa-circle-check auth-ico-xs') + ' Passwords match'
        : icon('fa-regular fa-circle auth-ico-xs') + ' Passwords must match';
    }
    function evalPw() {
      var v = pw.value, ok = true;
      Object.keys(checks).forEach(function (id) {
        var el = $(id);
        if (!el) return;
        var met = checks[id](v);
        el.classList.toggle('met', met);
        el.querySelector('.r-icon').innerHTML = icon(met ? 'fa-solid fa-circle-check' : 'fa-regular fa-circle');
        if (!met) ok = false;
      });
      evalMatch();
      return ok;
    }
    pw.addEventListener('input', evalPw);
    confirm.addEventListener('input', evalMatch);
    form.addEventListener('submit', function (e) {
      if (!evalPw()) { e.preventDefault(); pw.focus(); return; }
      if (pw.value !== confirm.value) { e.preventDefault(); confirm.focus(); }
    });
    pw.focus();
  })();

  /* ── Sales exec signup: pick your dealership ───────────────── */
  (function () {
    var root = document.querySelector('[data-dealer-picker]');
    if (!root) return;
    var hiddenId = $('selectedDealerId'), hiddenName = $('selectedDealerName');
    var chip = $('dealerChip'), chipName = $('chipName'), searchWrap = $('dealerSearchWrap');
    var searchEl = $('dealerSearch'), resultsEl = $('dealerResults'), submitBtn = $('dealerSubmitBtn');
    var timer, found = [];

    function updateSubmit() { if (submitBtn) submitBtn.disabled = !hiddenId.value; }
    function select(id, name) {
      hiddenId.value = id; hiddenName.value = name; chipName.textContent = name;
      chip.hidden = false; searchWrap.hidden = true;
      resultsEl.classList.remove('open');
      updateSubmit();
    }
    function clear() {
      hiddenId.value = ''; hiddenName.value = '';
      chip.hidden = true; searchWrap.hidden = false;
      if (searchEl) searchEl.focus();
      updateSubmit();
    }
    function doSearch(q) {
      resultsEl.innerHTML = '<div class="dealer-result-empty">' + icon('fa-solid fa-circle-notch fa-spin') + ' Searching…</div>';
      resultsEl.classList.add('open');
      fetch('/api/dealers/search.php?q=' + encodeURIComponent(q))
        .then(function (r) { return r.json(); })
        .then(function (data) {
          found = Array.isArray(data) ? data : [];
          if (!found.length) { resultsEl.innerHTML = '<div class="dealer-result-empty">No dealerships found.</div>'; return; }
          resultsEl.innerHTML = found.map(function (d, i) {
            return '<button type="button" class="dealer-result-item" data-dealer-index="' + i + '">'
              + '<div class="dealer-result-name">' + esc(d.company_name) + '</div>'
              + '<div class="dealer-result-meta">' + esc(d.city || '')
              + (d.verification_status === 'verified' ? ' &nbsp;·&nbsp; <span class="auth-ok">✓ Verified</span>' : '')
              + '</div></button>';
          }).join('');
        })
        .catch(function () {
          resultsEl.innerHTML = '<div class="dealer-result-empty">Search unavailable — please try again.</div>';
        });
    }

    if (searchEl) {
      searchEl.addEventListener('input', function () {
        clearTimeout(timer);
        var q = searchEl.value.trim();
        if (q.length < 2) { resultsEl.innerHTML = ''; resultsEl.classList.remove('open'); return; }
        timer = setTimeout(function () { doSearch(q); }, 280);
      });
    }
    resultsEl.addEventListener('click', function (e) {
      var item = e.target.closest('[data-dealer-index]');
      if (!item) return;
      var d = found[+item.getAttribute('data-dealer-index')];
      if (d) select(d.id, d.company_name);
    });
    root.addEventListener('click', function (e) { if (e.target.closest('[data-dealer-clear]')) clear(); });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('.dealer-search-wrap')) resultsEl.classList.remove('open');
    });
    updateSubmit();
  })();

  /* ── Broker signup: desk address and whether it's free ─────── */
  (function () {
    var input = $('desk_display_name'), preview = $('slug-preview'), slugVal = $('slug-val'), submitBtn = $('desk-submit-btn');
    if (!input || !preview || !slugVal) return;
    var hintEl = null, timer = null, lastChecked = '', lastResult = null;

    function toSlug(v) {
      return v.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').substring(0, 60);
    }
    function hint(html, state) {
      if (!hintEl) {
        hintEl = document.createElement('p');
        hintEl.className = 'slug-hint';
        preview.parentNode.insertBefore(hintEl, preview.nextSibling);
      }
      hintEl.innerHTML = html || '';
      hintEl.classList.toggle('is-ok', state === 'ok');
      hintEl.classList.toggle('is-bad', state === 'bad');
      hintEl.hidden = !html;
    }
    function setSubmit(on) { if (submitBtn) submitBtn.disabled = !on; }
    function showPreview(slug) {
      preview.hidden = !slug;
      if (slug) slugVal.textContent = slug;
    }
    function apply(slug, available) {
      if (available) {
        hint(icon('fa-solid fa-circle-check auth-ico-xs') + ' ' + esc('salesdesk.co.za/' + slug) + ' is available', 'ok');
        setSubmit(true);
      } else {
        hint(icon('fa-solid fa-circle-xmark auth-ico-xs') + ' That slug is taken — try a different name', 'bad');
        setSubmit(false);
      }
    }
    function check(slug) {
      fetch('/api/salesdesks/check-slug.php?slug=' + encodeURIComponent(slug))
        .then(function (r) { return r.json(); })
        .then(function (data) {
          lastChecked = slug; lastResult = data.available === true;
          if (toSlug(input.value) === slug) apply(slug, lastResult);
        })
        .catch(function () { hint(''); setSubmit(true); });
    }
    function onInput() {
      var slug = toSlug(input.value);
      showPreview(slug);
      if (!slug) { hint(''); setSubmit(false); lastChecked = ''; lastResult = null; return; }
      if (slug === lastChecked && lastResult !== null) { apply(slug, lastResult); return; }
      hint(icon('fa-solid fa-circle-notch fa-spin auth-ico-xs') + ' Checking availability…');
      setSubmit(false);
      clearTimeout(timer);
      timer = setTimeout(function () { check(slug); }, 320);
    }
    input.addEventListener('input', onInput);
    if (input.value) { var s = toSlug(input.value); showPreview(s); if (s) check(s); }
    else { input.focus(); }
  })();

  /* ── Address: province → municipality → city → suburb ──────── */
  (function () {
    var form = document.querySelector('#addrForm[data-location]');
    if (!form) return;
    var LOC = window.SA_LOCATIONS || {};
    var prov = $('province'), muni = $('municipality'), city = $('city'), sub = $('suburb');
    var mg = $('muni-group'), cg = $('city-group'), sg = $('suburb-group');

    function fill(el, items, selected) {
      var label = el.previousElementSibling ? el.previousElementSibling.textContent.trim().split(' ')[0] : 'Select';
      el.innerHTML = '<option value="">— ' + esc(label) + ' —</option>';
      items.forEach(function (v) {
        var o = document.createElement('option');
        o.value = v; o.textContent = v;
        if (v === selected) o.selected = true;
        el.appendChild(o);
      });
    }
    function step(list, el, group, selected) {
      if (!list.length) { group.hidden = true; return false; }
      group.hidden = false;
      fill(el, list, selected || '');
      return true;
    }
    prov.addEventListener('change', function () {
      cg.hidden = true; sg.hidden = true;
      step((LOC.municipalities || {})[prov.value] || [], muni, mg);
    });
    muni.addEventListener('change', function () {
      sg.hidden = true;
      step((LOC.cities || {})[muni.value] || [], city, cg);
    });
    city.addEventListener('change', function () {
      step((LOC.suburbs || {})[city.value] || [], sub, sg);
    });

    // Coming back to this step: put back what was chosen (data-saved-* on the form).
    var d = form.dataset;
    if (d.savedProvince) {
      step((LOC.municipalities || {})[d.savedProvince] || [], muni, mg, d.savedMunicipality);
      if (d.savedMunicipality) step((LOC.cities || {})[d.savedMunicipality] || [], city, cg, d.savedCity);
      if (d.savedCity) step((LOC.suburbs || {})[d.savedCity] || [], sub, sg, d.savedSuburb);
    }
  })();
})();
