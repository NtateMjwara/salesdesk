/**
 * SalesDesk — Dealerships directory and dealership pages (dealerships/index.php, dealerships/dealer.php;
 * 19 Dec 2026, docs/decisions/dealerships-directory.md). Both pages work without this. With it:
 *   - search suggestions (dealer groups, towns, dealerships) from the page's own data, by keyboard or tap;
 *   - filters apply as you change them on a computer; on a phone they open as a bottom sheet whose
 *     "Show N dealerships" button counts as you tick;
 *   - Near me asks the browser for your location, rounds it to about a kilometre and sorts by distance
 *     (the location goes in this page's address only: never sent anywhere else, never saved);
 *   - "Show more" adds the next dealerships without leaving the page.
 */
(function () {
  'use strict';

  var root = document.querySelector('[data-dl]');
  var ddForm = document.querySelector('[data-dd-form]');

  // ── Dealership page: model, price and sort apply as they change ──────────
  if (ddForm) {
    ddForm.addEventListener('change', function (ev) {
      if (ev.target.hasAttribute('data-dl-auto')) { submitClean(ddForm); }
    });
  }
  if (!root) { return; }
  root.classList.add('is-js');

  var form   = root.querySelector('[data-dl-form]');
  var dataEl = document.getElementById('dl-data');
  var data   = {};
  try { data = JSON.parse(dataEl ? dataEl.textContent : '{}') || {}; } catch (e) { data = {}; }
  var dealers = data.d || [];
  var brands  = data.b || [];
  var phone   = window.matchMedia('(max-width: 860px)');

  /** Leave empty fields out of the address, so links stay short and shareable. */
  function submitClean(f) {
    Array.prototype.forEach.call(f.querySelectorAll('input, select'), function (el) {
      if ((el.type === 'search' || el.tagName === 'SELECT' || el.type === 'hidden') && el.value === '') { el.disabled = true; }
      if (el.name === 'sort' && el.value === (el.getAttribute('data-default') || 'most')) { el.disabled = true; }   // the default sort
    });
    f.submit();
  }

  function fmt(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0'); }
  function low(s) { return String(s || '').toLowerCase(); }

  // ── Filters: on a computer they apply at once; on a phone the sheet counts ─
  var sheet   = root.querySelector('[data-dl-sheet]');
  var scrim   = root.querySelector('[data-dl-scrim]');
  var openBtn = root.querySelector('[data-dl-open]');
  var apply   = root.querySelector('[data-dl-apply]');
  var lastFocus = null;

  function sheetOpen() { return sheet && sheet.classList.contains('is-open'); }

  function checked(name) {
    return Array.prototype.map.call(form.querySelectorAll('input[name="' + name + '"]:checked'), function (i) { return i.value; });
  }

  /** How many dealerships the sheet's choices would show (the same rules as the server). */
  function liveCount() {
    var q = low(form.elements.q ? form.elements.q.value : '').trim().split(/\s+/).filter(Boolean);
    var town = form.elements.town ? low(form.elements.town.value) : '';
    var groups = checked('group[]');
    var bs = checked('brand[]').map(low);
    var stock = checked('stock[]');
    var budget = form.elements.budget ? parseInt(form.elements.budget.value || '0', 10) : 0;
    var prov = (data.f && data.f.province) || '';
    var stockIdx = { 'new': 0, 'used': 1, 'demo': 2 };
    return dealers.filter(function (d) {
      var names = (d.b || []).map(function (i) { return low(brands[i]); });
      if (q.length) {
        var hay = low([d.n, d.gn, d.s, d.t, d.p, names.join(' ')].join(' '));
        for (var i = 0; i < q.length; i++) { if (hay.indexOf(q[i]) < 0) { return false; } }
      }
      if (prov && d.p !== prov) { return false; }
      if (town && low(d.t) !== town) { return false; }
      if (groups.length && groups.indexOf(d.gs) < 0) { return false; }
      if (bs.length && !bs.some(function (b) { return names.indexOf(b) >= 0; })) { return false; }
      if (stock.length && !stock.some(function (k) { return (d.k || [])[stockIdx[k]] > 0; })) { return false; }
      if (budget && (d.f === null || d.f > budget)) { return false; }
      return true;
    }).length;
  }

  function updateCount() {
    if (!apply) { return; }
    var n = liveCount();
    apply.textContent = 'Show ' + fmt(n) + ' ' + (n === 1 ? 'dealership' : 'dealerships');
  }

  function openSheet() {
    if (!sheet) { return; }
    lastFocus = document.activeElement;
    sheet.classList.add('is-open');
    sheet.setAttribute('role', 'dialog');
    sheet.setAttribute('aria-modal', 'true');
    if (scrim) { scrim.hidden = false; }
    if (openBtn) { openBtn.setAttribute('aria-expanded', 'true'); }
    document.body.classList.add('dl-sheet-open');
    updateCount();
    var close = sheet.querySelector('[data-dl-close]');
    if (close) { close.focus(); }
  }

  function closeSheet() {
    if (!sheetOpen()) { return; }
    sheet.classList.remove('is-open');
    sheet.removeAttribute('role');
    sheet.removeAttribute('aria-modal');
    if (scrim) { scrim.hidden = true; }
    if (openBtn) { openBtn.setAttribute('aria-expanded', 'false'); }
    document.body.classList.remove('dl-sheet-open');
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }

  if (openBtn) { openBtn.addEventListener('click', openSheet); }
  if (scrim) { scrim.addEventListener('click', closeSheet); }
  if (sheet) {
    var closeBtn = sheet.querySelector('[data-dl-close]');
    if (closeBtn) { closeBtn.addEventListener('click', closeSheet); }
    sheet.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape') { ev.preventDefault(); closeSheet(); return; }
      if (ev.key !== 'Tab' || !sheetOpen()) { return; }
      var f = Array.prototype.filter.call(sheet.querySelectorAll('a[href], button, input, select'), function (el) {
        return !el.disabled && el.offsetParent !== null;
      });
      if (!f.length) { return; }
      if (ev.shiftKey && document.activeElement === f[0]) { ev.preventDefault(); f[f.length - 1].focus(); }
      else if (!ev.shiftKey && document.activeElement === f[f.length - 1]) { ev.preventDefault(); f[0].focus(); }
    });
  }
  phone.addEventListener && phone.addEventListener('change', function () { if (!phone.matches) { closeSheet(); } });

  form.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t.hasAttribute('data-dl-sort')) {
      if (t.value === 'near' && !form.elements.near) { findMe(t); return; }
      submitClean(form);
      return;
    }
    if (!t.hasAttribute('data-dl-auto')) { return; }
    if (sheetOpen()) { updateCount(); return; }
    submitClean(form);
  });
  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    submitClean(form);
  });

  // ── Search suggestions ───────────────────────────────────────────────────
  var q    = root.querySelector('[data-dl-q]');
  var list = root.querySelector('[data-dl-sugg]');
  var items = [];
  var active = -1;

  function words(s) { return low(s).split(/[\s,\-]+/).filter(Boolean); }
  function matches(name, term) {
    var n = low(name);
    if (n.indexOf(term) === 0) { return 2; }
    return words(name).some(function (w) { return w.indexOf(term) === 0; }) || (term.length > 2 && n.indexOf(term) >= 0) ? 1 : 0;
  }

  function label(text, term) {
    var span = document.createElement('span');
    span.className = 'dl-sugg__label';
    var i = low(text).indexOf(term);
    if (i < 0) { span.textContent = text; return span; }
    span.appendChild(document.createTextNode(text.slice(0, i)));
    var m = document.createElement('mark');
    m.textContent = text.slice(i, i + term.length);
    span.appendChild(m);
    span.appendChild(document.createTextNode(text.slice(i + term.length)));
    return span;
  }

  function hideSugg() {
    if (!list) { return; }
    list.hidden = true;
    q.setAttribute('aria-expanded', 'false');
    q.removeAttribute('aria-activedescendant');
    active = -1;
  }

  function setActive(i) {
    items.forEach(function (el, k) { el.classList.toggle('is-active', k === i); el.setAttribute('aria-selected', k === i ? 'true' : 'false'); });
    active = i;
    if (i >= 0) { q.setAttribute('aria-activedescendant', items[i].id); items[i].scrollIntoView({ block: 'nearest' }); }
    else { q.removeAttribute('aria-activedescendant'); }
  }

  function rank(arr, term, name) {
    return arr.map(function (x) { return { x: x, s: matches(name(x), term) }; })
      .filter(function (r) { return r.s > 0; })
      .sort(function (a, b) { return b.s - a.s || (b.x.c || 0) - (a.x.c || 0); })
      .map(function (r) { return r.x; });
  }

  function showSugg() {
    var term = low(q.value).trim();
    if (!list || term.length < 2) { hideSugg(); return; }
    var rows = [];
    rank(data.groups || [], term, function (g) { return g.n; }).slice(0, 3).forEach(function (g) {
      rows.push({ kind: 'Group', text: g.n, hint: fmt(g.c) + ' ' + (g.c === 1 ? 'dealership' : 'dealerships'), url: g.u });
    });
    rank(data.towns || [], term, function (t) { return t.n; }).slice(0, 4).forEach(function (t) {
      rows.push({ kind: 'Town', text: t.n, hint: t.p + ' · ' + fmt(t.c), url: t.u });
    });
    rank(dealers, term, function (d) { return d.n; }).slice(0, 8 - rows.length).forEach(function (d) {
      rows.push({ kind: 'Dealership', text: d.n, hint: d.t || d.p, url: d.u });
    });
    list.textContent = '';
    items = rows.map(function (r, i) {
      var a = document.createElement('a');
      a.className = 'dl-sugg__item';
      a.id = 'dl-sugg-' + i;
      a.href = r.url;
      a.setAttribute('role', 'option');
      a.setAttribute('aria-selected', 'false');
      a.tabIndex = -1;
      var k = document.createElement('span');
      k.className = 'dl-sugg__kind';
      k.textContent = r.kind;
      var h = document.createElement('span');
      h.className = 'dl-sugg__hint';
      h.textContent = r.hint || '';
      a.appendChild(k);
      a.appendChild(label(r.text, term));
      a.appendChild(h);
      list.appendChild(a);
      return a;
    });
    if (!rows.length) {
      var p = document.createElement('p');
      p.className = 'dl-sugg__empty';
      p.textContent = 'No matches yet. Press Enter to search every dealership.';
      list.appendChild(p);
    }
    list.hidden = false;
    q.setAttribute('aria-expanded', 'true');
    active = -1;
  }

  if (q && list) {
    q.addEventListener('input', showSugg);
    q.addEventListener('focus', function () { if (q.value.trim().length >= 2) { showSugg(); } });
    q.addEventListener('keydown', function (ev) {
      if (list.hidden) { return; }
      if (ev.key === 'ArrowDown' && items.length) { ev.preventDefault(); setActive((active + 1) % items.length); }
      else if (ev.key === 'ArrowUp' && items.length) { ev.preventDefault(); setActive(active <= 0 ? items.length - 1 : active - 1); }
      else if (ev.key === 'Enter' && active >= 0) { ev.preventDefault(); window.location.href = items[active].href; }
      else if (ev.key === 'Escape') { ev.preventDefault(); hideSugg(); }
    });
    q.addEventListener('blur', function () { setTimeout(hideSugg, 150); });
    // A tap on a suggestion must land before the blur hides the list.
    list.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
  }

  // ── Near me ──────────────────────────────────────────────────────────────
  var nearBtn = root.querySelector('[data-dl-near]');
  var nearMsg = root.querySelector('[data-dl-near-msg]');

  function findMe(sortSel) {
    if (!navigator.geolocation) { return; }
    if (nearBtn) { nearBtn.setAttribute('aria-busy', 'true'); }
    if (nearMsg) { nearMsg.hidden = true; }
    navigator.geolocation.getCurrentPosition(function (pos) {
      var u = new URL(window.location.href);
      u.searchParams.set('near', pos.coords.latitude.toFixed(2) + ',' + pos.coords.longitude.toFixed(2));
      u.searchParams.delete('sort');
      u.searchParams.delete('page');
      window.location.href = u.pathname + u.search;
    }, function () {
      if (nearBtn) { nearBtn.removeAttribute('aria-busy'); }
      if (sortSel) { sortSel.value = 'most'; }
      if (nearMsg) {
        nearMsg.textContent = 'We couldn’t get your location. Allow location for this site in your browser, or pick a province or town.';
        nearMsg.hidden = false;
      }
    }, { enableHighAccuracy: false, timeout: 12000, maximumAge: 600000 });
  }

  if (nearBtn && navigator.geolocation) {
    nearBtn.hidden = false;
    nearBtn.addEventListener('click', function () {
      if (nearBtn.getAttribute('aria-pressed') === 'true') { window.location.href = nearBtn.getAttribute('data-off'); return; }
      findMe(null);
    });
  } else {
    var nearOpt = form.querySelector('[data-dl-sort] option[value="near"]');
    if (nearOpt && !form.elements.near) { nearOpt.remove(); }
  }

  // ── Show more ────────────────────────────────────────────────────────────
  var grid = root.querySelector('[data-dl-grid]');
  root.addEventListener('click', function (ev) {
    var more = ev.target.closest ? ev.target.closest('[data-dl-more]') : null;
    if (!more || !grid || !window.fetch || !window.DOMParser) { return; }
    ev.preventDefault();
    if (more.getAttribute('aria-busy') === 'true') { return; }
    more.setAttribute('aria-busy', 'true');
    var href = more.getAttribute('href');
    fetch(href, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); }).then(function (html) {
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var cards = doc.querySelectorAll('[data-dl-grid] [data-dl-card]');
      var have = grid.querySelectorAll('[data-dl-card]').length;
      var first = null;
      for (var i = have; i < cards.length; i++) {
        var c = document.importNode(cards[i], true);
        grid.appendChild(c);
        if (!first) { first = c; }
      }
      var next = doc.querySelector('[data-dl-more]');
      if (next) { more.setAttribute('href', next.getAttribute('href')); more.textContent = next.textContent; more.removeAttribute('aria-busy'); }
      else { more.parentNode.remove(); }
      if (history.replaceState) { history.replaceState(null, '', href); }
      var link = first && first.querySelector('a');
      if (link) { link.focus(); }
    }).catch(function () { window.location.href = href; });
  });
})();
