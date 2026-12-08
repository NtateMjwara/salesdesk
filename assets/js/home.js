/**
 * SalesDesk — Homepage JavaScript  (v2)
 * assets/js/home.js
 *
 * Loaded via $extraJs from index.php (deferred, after public.js).
 *
 * v2 (public UX/UI overhaul):
 *   – Hero search behaviour moved here from the inline <script> in
 *     views/partials/hero-search-widget.php (now a plain GET form).
 *   – Activity tabs moved to the shared [data-tabs] module in public.js.
 *   – The dynamic --vh helper was removed: the hero no longer sizes
 *     itself from viewport height.
 *
 * Modules:
 *   1. Live result count ("Show N cars") via /api/cars/search.php
 *   2. Clean submit (empty fields are not sent → tidy URLs)
 *   3. Set-state styling for selects/chips + "More filters" badge
 *   4. Reset
 *
 * v3 (Sfiso, 8 Dec 2026): the card no longer locks its height or scrolls inside when "More filters" opens;
 * it simply grows (the old module 5 was removed).
 * v3.1 (Sfiso, 8 Dec 2026): 5. on phones "More filters" opens a full-screen dialog (#hsSheet). The card has
 * two search buttons now (the card's and the dialog's); both show the live count.
 */
(function () {
  'use strict';

  var form = document.getElementById('heroSearch');
  if (!form) return;

  var labels   = form.querySelectorAll('[data-hs-label]');   // the card's button and the phone dialog's
  var submits  = form.querySelectorAll('.hs__submit');
  var moreCnt  = form.querySelector('[data-hs-more-count]');
  var total    = parseInt(form.getAttribute('data-total') || '0', 10);
  var fmt      = new Intl.NumberFormat('en-ZA');
  var timer    = null;
  var ctrl     = null;

  function params() {
    var p = new URLSearchParams();
    new FormData(form).forEach(function (v, k) {
      v = String(v).trim();
      if (v !== '') p.append(k, v);
    });
    return p;
  }

  function hasFilters(p) {
    var n = 0;
    p.forEach(function () { n++; });
    return n > 0;
  }

  /* 1. Live count */
  function setLabel(n, filtered) {
    var text;
    if (n === null)     text = 'Search cars';
    else if (n === 0)   text = 'No exact matches — search anyway';
    else                text = 'Show ' + (window.sdFmt ? window.sdFmt.num(n) : fmt.format(n)) + ' ' + (n === 1 ? 'car' : 'cars');
    labels.forEach(function (l) { l.textContent = text; });
    submits.forEach(function (b) {
      if (n === null || n === 0) b.removeAttribute('aria-label');
      else b.setAttribute('aria-label', text + (filtered ? ' matching your filters' : ''));
    });
  }
  function setLoading(on) { submits.forEach(function (b) { b.classList.toggle('is-loading', on); }); }

  function fetchCount() {
    var p = params();
    if (!hasFilters(p)) { setLabel(total || null, false); return; }

    if (ctrl && ctrl.abort) ctrl.abort();
    ctrl = window.AbortController ? new AbortController() : null;
    p.set('per_page', '1');
    p.set('count_only', '1');   // perf: the API stops after the (cached) count
    setLoading(true);

    fetch('/api/cars/search.php?' + p.toString(), ctrl ? { signal: ctrl.signal } : {})
      .then(function (r) { return r.json(); })
      .then(function (d) { setLabel(typeof d.total === 'number' ? d.total : null, true); })
      .catch(function (e) { if (!e || e.name !== 'AbortError') setLabel(null); })
      .finally(function () { setLoading(false); });
  }

  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(fetchCount, 260);
  }

  /* 3. Visual state */
  // v5 (Dec 2026): the fields are the shared filter fields (views/partials/filter-fields.php). Their
  // "set" look comes from CSS (:has(input:checked), a select with a value); here we only keep the
  // .active class in step for browsers without :has(), and count what's chosen under "More filters".
  var moreBody = form.querySelector('.hs__more-body');
  function syncState() {
    form.querySelectorAll('.filter-chip input, .body-tile input').forEach(function (c) {
      c.parentNode.classList.toggle('active', c.checked);
    });
    var more = 0;
    if (moreBody) {
      moreBody.querySelectorAll('input:checked').forEach(function () { more++; });
      moreBody.querySelectorAll('select').forEach(function (s) { if (s.value) more++; });
    }
    if (moreCnt) { moreCnt.textContent = more; moreCnt.hidden = more === 0; }
  }

  form.addEventListener('change', function () { syncState(); schedule(); });
  form.addEventListener('input', function (e) { if (e.target.name === 'q') schedule(); });

  /* Keep min ≤ max for price and year */
  function guardRange(minName, maxName) {
    var min = form.elements[minName], max = form.elements[maxName];
    if (!min || !max) return;
    function check(changed) {
      if (min.value && max.value && parseInt(min.value, 10) > parseInt(max.value, 10)) {
        if (changed === min) max.value = ''; else min.value = '';
        syncState();
      }
    }
    min.addEventListener('change', function () { check(min); });
    max.addEventListener('change', function () { check(max); });
  }
  guardRange('price_min', 'price_max');
  guardRange('year_min', 'year_max');
  guardRange('mileage_min', 'mileage_max');

  /* 2. Clean submit — disable empty fields so they are not serialised */
  form.addEventListener('submit', function () {
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name) return;
      if ((el.type === 'radio' || el.type === 'checkbox') ? false : String(el.value).trim() === '') el.disabled = true;
      if (el.type === 'radio' && el.checked && el.value === '') el.disabled = true;
    });
    // Re-enable if the page is restored from bfcache
    setTimeout(function () {
      Array.prototype.forEach.call(form.elements, function (el) { el.disabled = false; });
    }, 800);
  });

  /* 4. Reset */
  form.addEventListener('reset', function () {
    setTimeout(function () { syncState(); setLabel(total || null, false); }, 0);
  });

  window.addEventListener('pageshow', syncState);
  syncState();

  /* 5. Phones: "More filters" as a full-screen dialog (Sfiso, 8 Dec 2026). The dialog is a <dialog> inside the
        form, opened with showModal(), so it sits above everything (header included), Escape closes it and the page
        behind can't be reached. Its fields are the "More filters" fields themselves, moved in while it's open and
        back into the card when it closes, so nothing is duplicated and everything still submits with the form.
        X / Escape: close without searching, and put the page back where it was. The dialog's button: search. */
  var sheet     = document.getElementById('hsSheet');
  var sheetBody = sheet && sheet.querySelector('[data-hs-sheet-body]');
  var details   = form.querySelector('.hs__more');
  var phone     = window.matchMedia('(max-width: 640px)');
  var savedY    = 0;
  var searching = false;

  function lockPage() {
    savedY = window.scrollY || window.pageYOffset || 0;
    document.documentElement.classList.add('pub-scroll-lock');
    // iOS ignores overflow:hidden on its own: pin the body where it is (inline styles set from script are allowed)
    document.body.style.position = 'fixed';
    document.body.style.top = (-savedY) + 'px';
    document.body.style.left = '0';
    document.body.style.right = '0';
  }
  function unlockPage(restore) {
    document.documentElement.classList.remove('pub-scroll-lock');
    document.body.style.position = '';
    document.body.style.top = '';
    document.body.style.left = '';
    document.body.style.right = '';
    if (restore) window.scrollTo(0, savedY);
  }

  function openSheet() {
    if (!moreBody || !sheetBody) return;
    details.open = false;                     // never open inline as well
    sheetBody.appendChild(moreBody);          // the fields move in (still inside the form)
    searching = false;
    lockPage();
    sheet.showModal();
    sheetBody.scrollTop = 0;
  }
  function closeSheet() { if (sheet.open) sheet.close(); }

  if (sheet && sheetBody && details && moreBody && typeof sheet.showModal === 'function') {
    details.querySelector('summary').addEventListener('click', function (e) {
      if (!phone.matches) return;             // tablets and desktop: the inline "More filters" as before
      e.preventDefault();
      openSheet();
    });

    sheet.addEventListener('close', function () {
      details.appendChild(moreBody);          // back into the card, values kept
      unlockPage(!searching);                 // a search leaves the page anyway; X / Escape put it back as it was
      syncState();
    });

    sheet.querySelector('[data-hs-sheet-close]').addEventListener('click', closeSheet);

    // The dialog's button submits the form; the dialog closes first (the fields go back into the form's card
    // before the browser collects them, so the search gets every filter).
    form.addEventListener('submit', function () {
      if (!sheet.open) return;
      searching = true;
      closeSheet();
    }, true);

    // Rotating or resizing past the phone width closes the dialog without searching.
    var onChange = function () { if (!phone.matches) closeSheet(); };
    if (phone.addEventListener) phone.addEventListener('change', onChange); else if (phone.addListener) phone.addListener(onChange);
  }
})();
