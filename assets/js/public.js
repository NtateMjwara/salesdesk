/**
 * SalesDesk — Public Pages JavaScript  (v3)
 * assets/js/public.js
 *
 * Shared behaviour for every public page. Everything is opt-in through
 * data attributes, so a module does nothing on pages without its markup.
 *
 * Modules:
 *   1.  Toasts            window.sdToast(msg, {icon, href, linkText, action})
 *   1b. Click guard       window.sdBusy — no double clicks / double submits (ONCE-1)
 *   0.  Numbers           window.sdFmt.num(1412) → "1 412", window.sdFmt.rand(349900) → "R 349 900"
 *                         (Dec 2026: the one number format for page scripts; non-breaking spaces)
 *   2.  Wishlist          [data-wishlist="carId"] (+ legacy window.toggleWishlist)
 *                         v2: state hydration, exact counts, saved-page undo
 *   3.  Share             [data-share-open] / [data-share-copy] / [data-share-close]
 *   4–6. Lightbox, carousel counter, enquiry form → assets/js/car-detail.js (Dec 2026, phase 6)
 *   7.  Read-more clamp   [data-clamp] + [data-clamp-toggle]
 *   8.  Finance           [data-finance] (mode: "repay" | "afford")
 *   9.  Tabs              [data-tabs] > [role=tab] + [role=tabpanel]
 *  10.  Rails             [data-rail-prev="id"] / [data-rail-next="id"]
 *  11–12. Sticky CTA, section nav → assets/js/car-detail.js (only the car page uses them)
 *  13.  Scroll reveal     .pub-reveal
 *  13b. GET forms        [data-autosubmit], [data-clean-submit], .sort-form
 *  14.  Back link        [data-history-back] — breadcrumb "Back" (30 Nov 2026)
 *
 * v3 (public UX/UI overhaul): rewritten around data attributes; no more
 * inline onclick handlers or inline style writes. Loaded with `defer`
 * from layout-public.php after global.js (CSRF interceptor).
 */
(function () {
  'use strict';

  var root    = document.documentElement;
  var ZAR     = new Intl.NumberFormat('en-ZA', { maximumFractionDigits: 0 });
  var REDUCED = window.matchMedia('(prefers-reduced-motion: reduce)');

  // Thousands and the gap after R are non-breaking spaces, so a price never wraps.
  function num(n)  { return ZAR.format(Math.round(n)).replace(/[,\s\u202f]/g, '\u00a0'); }
  function rand(n) { return 'R\u00a0' + num(n); }
  window.sdFmt = { num: num, rand: rand };

  function isTypingTarget(el) {
    if (!el) return false;
    var tag = el.tagName;
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable;
  }

  function esc(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }


  /* ═══════════════════════════════════════════
     1. TOASTS
     ═══════════════════════════════════════════ */
  var toastRegion = document.getElementById('pubToasts');

  window.sdToast = function (msg, opts) {
    if (!toastRegion) return;
    opts = opts || {};
    var el = document.createElement('div');
    el.className = 'pub-toast';
    el.innerHTML = (opts.icon ? '<i class="fa-solid ' + esc(opts.icon) + '" aria-hidden="true"></i>' : '')
      + '<span>' + esc(msg) + '</span>'
      + (opts.href ? '<a href="' + esc(opts.href) + '">' + esc(opts.linkText || 'View') + '</a>' : '');

    var timer;
    function dismiss() {
      clearTimeout(timer);
      if (el.classList.contains('is-leaving')) return;
      el.classList.add('is-leaving');
      setTimeout(function () { el.remove(); }, 260);
    }

    // WISH-1: optional action button, e.g. { label: 'Undo', onClick: fn }
    if (opts.action && typeof opts.action.onClick === 'function') {
      var act = document.createElement('button');
      act.type = 'button';
      act.className = 'pub-toast__action';
      act.textContent = opts.action.label || 'Undo';
      act.addEventListener('click', function () {
        if (act.disabled) return;
        act.disabled = true;                 // ONCE-1: an Undo runs once
        dismiss();
        opts.action.onClick();
      });
      el.appendChild(act);
    }

    toastRegion.appendChild(el);
    timer = setTimeout(dismiss, opts.duration || 3200);
    return el;
  };


  /* ═══════════════════════════════════════════
     1b. CLICK GUARD — one action at a time   (ONCE-1, Nov 2026)
     ───────────────────────────────────────────
     Stops double / repeated clicks from firing an action twice.

       • Anything busy ([data-busy], or inside a busy element) ignores
         clicks and submits until its action finishes.
       • Double-clicks (the 2nd click of a dblclick, e.detail > 1) on
         links and buttons are swallowed. Controls meant to be clicked
         repeatedly are exempt: REPEAT_OK below, or [data-allow-repeat].
       • Same-tab link navigation locks that link and shows a thin
         progress bar until the next page arrives.
       • A form that really submits (not prevented by a script) locks
         itself and its submit button (spinner) until the page changes.
       • Scripts doing async work wrap it: sdBusy.run(el, fn) or
         sdBusy.lock(el) / sdBusy.unlock(el).

     Everything unlocks when a page is restored from the back/forward
     cache, and after a safety timeout (downloads, 204s, etc.).
     ═══════════════════════════════════════════ */
  var ACTIONABLE = 'a[href], button, [role="button"], input[type="submit"], input[type="button"], input[type="reset"], summary';
  var REPEAT_OK  = '[data-allow-repeat], [data-rail-prev], [data-rail-next], [data-carousel-prev], [data-carousel-next], '
                 + '[data-lb-prev], [data-lb-next], [data-lb-go], .pub-lightbox__thumb';
  var NAV_SAFETY_MS  = 10000;
  var FORM_SAFETY_MS = 15000;
  var progressBar    = null;

  function busyRoot(el) { return el && el.closest ? el.closest('[data-busy]') : null; }

  function lock(el, opts) {
    if (!el || el.hasAttribute('data-busy')) return false;
    opts = opts || {};
    el.setAttribute('data-busy', '');
    el.setAttribute('aria-busy', 'true');
    el.classList.add('is-busy');

    // Spinner for real buttons when asked (keeps the button's width steady)
    if (opts.spinner && el.matches('button, .pub-btn')) {
      el.style.minWidth = el.getBoundingClientRect().width + 'px';
      el.setAttribute('data-busy-html', el.innerHTML);
      el.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin" aria-hidden="true"></i> '
        + esc(opts.label || el.getAttribute('data-busy-label') || el.textContent.trim() || 'Please wait');
    }
    if (opts.timeout) {
      el._sdBusyTimer = setTimeout(function () { unlock(el); }, opts.timeout);
    }
    return true;
  }

  function unlock(el) {
    if (!el || !el.hasAttribute('data-busy')) return;
    clearTimeout(el._sdBusyTimer);
    el.removeAttribute('data-busy');
    el.removeAttribute('aria-busy');
    el.classList.remove('is-busy');
    if (el.hasAttribute('data-busy-html')) {
      el.innerHTML = el.getAttribute('data-busy-html');
      el.removeAttribute('data-busy-html');
      el.style.minWidth = '';
    }
  }

  function unlockAll() {
    document.querySelectorAll('[data-busy]').forEach(unlock);
    showProgress(false);
  }

  function showProgress(on) {
    if (on) {
      if (!progressBar) {
        progressBar = document.createElement('div');
        progressBar.className = 'sd-nav-progress';
        progressBar.setAttribute('aria-hidden', 'true');
        document.body.appendChild(progressBar);
      }
      progressBar.classList.remove('is-on'); void progressBar.offsetWidth;
      progressBar.classList.add('is-on');
    } else if (progressBar) {
      progressBar.classList.remove('is-on');
    }
  }

  window.sdBusy = {
    lock: lock,
    unlock: unlock,
    isBusy: function (el) { return !!busyRoot(el); },
    /** Run fn() (may return a promise) with el locked; resolves with fn's result. */
    run: function (el, fn, opts) {
      if (!lock(el, opts)) return Promise.resolve(undefined);
      var out;
      try { out = fn(); } catch (err) { unlock(el); return Promise.reject(err); }
      return Promise.resolve(out).then(
        function (v) { unlock(el); return v; },
        function (err) { unlock(el); throw err; });
    }
  };

  function isSameTabNavigation(a, e) {
    if (!a.matches('a[href]')) return false;
    if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return false;
    if (a.hasAttribute('download')) return false;
    var target = (a.getAttribute('target') || '').toLowerCase();
    if (target && target !== '_self') return false;
    var href = a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#' || /^(javascript|mailto|tel|sms|whatsapp):/i.test(href)) return false;
    try {
      var url = new URL(a.href, location.href);
      // Same page, only the hash changes → no navigation
      if (url.origin === location.origin && url.pathname === location.pathname
          && url.search === location.search && url.hash) return false;
    } catch (err) { return false; }
    return true;
  }

  // Capture phase: runs before every page/module click handler.
  document.addEventListener('click', function (e) {
    var el = e.target.closest ? e.target.closest(ACTIONABLE) : null;
    if (!el) return;

    if (busyRoot(el)) {                                   // action already running
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }
    if (e.detail > 1 && !el.matches(REPEAT_OK)) {          // 2nd click of a double-click
      e.preventDefault();
      e.stopImmediatePropagation();
      return;
    }

    // After every handler has had its say: if the link still navigates, lock it.
    if (isSameTabNavigation(el, e)) {
      setTimeout(function () {
        if (e.defaultPrevented) return;
        lock(el, { timeout: NAV_SAFETY_MS });
        showProgress(true);
        setTimeout(function () { showProgress(false); }, NAV_SAFETY_MS);
      }, 0);
    }
  }, true);

  // A busy form can't be submitted again (Enter key included).
  document.addEventListener('submit', function (e) {
    if (busyRoot(e.target)) {
      e.preventDefault();
      e.stopImmediatePropagation();
    }
  }, true);

  // A form that really submits locks itself + its submit button.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    var submitter = e.submitter || form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
    setTimeout(function () {
      if (e.defaultPrevented) return;                     // a script owns this submit
      if (form.target && form.target !== '_self') return; // opens elsewhere, page stays
      lock(form, { timeout: FORM_SAFETY_MS });
      if (submitter) lock(submitter, { spinner: true, timeout: FORM_SAFETY_MS });
      showProgress(true);
    }, 0);
  });

  window.addEventListener('pageshow', function (e) { if (e.persisted) unlockAll(); });


  /* ═══════════════════════════════════════════
     2. WISHLIST   (v2 — WISH-1, Nov 2026)
     ───────────────────────────────────────────
     Hearts:      [data-wishlist="carId"]  (aria-pressed carries state)
     Nav badge:   [data-wishlist-count]    (+ [data-wishlist-link] label)
     Inline num:  [data-wishlist-inline]   "(3)" in the mobile drawer
     Saved page:  [data-wishlist-grid] [data-wish-item] [data-wishlist-total]
                  [data-wishlist-empty]  [data-wishlist-fresh]

     Public pages are browser-cached for 5 min, so the heart states and
     the count PHP printed can be stale. hydrateWishlist() asks
     /api/visitor/wishlist.php (never cached) and repaints on load and
     when a page is restored from the back/forward cache.
     ═══════════════════════════════════════════ */
  var WISH_TOGGLE_URL = '/api/visitor/wishlist-toggle.php';
  var WISH_STATE_URL  = '/api/visitor/wishlist.php';
  var SAVED_URL       = '/account/wishlist/';
  var pendingWish     = {};
  var touchedWish     = {};   // ids toggled while a hydrate request is in flight

  function setWishState(carId, on) {
    document.querySelectorAll('[data-wishlist="' + carId + '"]').forEach(function (btn) {
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      btn.classList.toggle('wishlisted', on);
      var icon = btn.querySelector('i');
      if (icon) icon.className = (on ? 'fa-solid' : 'fa-regular') + ' fa-heart';
      var label = btn.querySelector('[data-wishlist-label]');
      if (label) label.textContent = on ? 'Saved' : 'Save';
      var aria = btn.getAttribute('aria-label') || '';
      if (aria) {
        btn.setAttribute('aria-label', on
          ? aria.replace(/^Save /, 'Remove ').replace(/(?: from saved cars)?$/, ' from saved cars')
          : aria.replace(/^Remove /, 'Save ').replace(/ from saved cars$/, ''));
      }
    });
  }

  function currentNavCount() {
    var el = document.querySelector('[data-wishlist-count]');
    return el ? (parseInt(el.textContent, 10) || 0) : 0;
  }

  function setNavCount(n, bump) {
    n = Math.max(0, n | 0);
    document.querySelectorAll('[data-wishlist-count]').forEach(function (el) {
      var changed = (parseInt(el.textContent, 10) || 0) !== n;
      el.textContent = n;
      el.hidden = n === 0;
      if (bump && changed) {
        el.classList.remove('is-bump');
        void el.offsetWidth;
        el.classList.add('is-bump');
      }
    });
    document.querySelectorAll('[data-wishlist-link]').forEach(function (link) {
      link.setAttribute('aria-label', 'Saved cars (' + n + ')');
      link.classList.toggle('has-saved', n > 0);
      var icon = link.querySelector('i');
      if (icon) icon.className = (n > 0 ? 'fa-solid' : 'fa-regular') + ' fa-heart';
    });
    document.querySelectorAll('[data-wishlist-inline]').forEach(function (el) {
      el.textContent = n ? '(' + n + ')' : '';
    });
  }

  function pageRef() {
    try { return new URLSearchParams(window.location.search).get('ref') || ''; }
    catch (err) { return ''; }
  }

  function postToggle(carId) {
    var body = 'car_id=' + encodeURIComponent(carId);
    var ref  = pageRef();
    if (/^[a-f0-9]{32}$/i.test(ref)) body += '&ref=' + encodeURIComponent(ref);
    return fetch(WISH_TOGGLE_URL, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
      body: body
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (data) {
        if (!r.ok || typeof data.wishlisted !== 'boolean') {
          var err = new Error(data.error || 'Failed'); err.status = r.status; throw err;
        }
        return data;
      });
    });
  }

  /* ── Saved cars page: take a card out of the grid, with Undo ── */
  function savedPageCount() {
    return document.querySelectorAll('[data-wishlist-grid] [data-wish-item]').length;
  }

  function syncSavedPage() {
    var n = savedPageCount();
    document.querySelectorAll('[data-wishlist-total]').forEach(function (el) {
      el.textContent = n === 1 ? '1 car' : n + ' cars';
    });
    document.querySelectorAll('[data-wishlist-group]').forEach(function (g) {
      g.hidden = !g.querySelector('[data-wish-item]');
    });
    var empty = document.querySelector('[data-wishlist-empty]');
    if (empty) empty.hidden = n > 0;
  }

  function removeFromSavedPage(item, carId) {
    var parent = item.parentNode, next = item.nextSibling;
    var canUndo = !item.hasAttribute('data-wish-noundo');
    item.classList.add('is-removing');
    var removeTimer = setTimeout(function () {
      item.remove();
      syncSavedPage();
    }, REDUCED.matches ? 0 : 220);

    window.sdToast('Removed from saved cars', {
      icon: 'fa-heart-crack',
      duration: 5000,
      action: canUndo ? {
        label: 'Undo',
        onClick: function () {
          postToggle(carId).then(function (data) {
            if (!data.wishlisted) return;
            clearTimeout(removeTimer);
            item.classList.remove('is-removing');
            if (!item.isConnected) parent.insertBefore(item, next && next.parentNode === parent ? next : null);
            setWishState(carId, true);
            setNavCount(typeof data.count === 'number' ? data.count : currentNavCount() + 1, true);
            syncSavedPage();
          }).catch(function () {
            window.sdToast("Couldn't restore that car. It may no longer be available.", { icon: 'fa-circle-exclamation' });
          });
        }
      } : null
    });
  }

  function toggleWish(btn, carId) {
    if (!carId || pendingWish[carId]) return;
    pendingWish[carId] = true;
    touchedWish[carId] = true;

    lock(btn);                                   // ONCE-1
    var wasOn = btn.getAttribute('aria-pressed') === 'true' || btn.classList.contains('wishlisted');
    setWishState(carId, !wasOn);                 // optimistic
    btn.classList.remove('is-pop'); void btn.offsetWidth; btn.classList.add('is-pop');

    postToggle(carId)
      .then(function (data) {
        setWishState(carId, data.wishlisted);
        setNavCount(typeof data.count === 'number'
          ? data.count
          : currentNavCount() + (data.wishlisted === wasOn ? 0 : (data.wishlisted ? 1 : -1)), true);

        var item = btn.closest('[data-wishlist-grid] [data-wish-item]');
        if (item && !data.wishlisted) { removeFromSavedPage(item, carId); return; }

        window.sdToast(data.wishlisted ? 'Saved to your cars' : 'Removed from saved cars', {
          icon: data.wishlisted ? 'fa-heart' : 'fa-heart-crack',
          href: data.wishlisted ? SAVED_URL : null,
          linkText: 'View saved'
        });
      })
      .catch(function (err) {
        setWishState(carId, wasOn);              // roll back
        window.sdToast(err && err.status === 404
          ? 'This car is no longer available to save.'
          : (err && err.status === 429 ? 'Slow down a little, then try again.' : "Couldn't update saved cars. Please try again."),
          { icon: 'fa-circle-exclamation' });
      })
      .finally(function () { delete pendingWish[carId]; unlock(btn); });
  }

  function hydrateWishlist() {
    touchedWish = {};
    fetch(WISH_STATE_URL, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || !Array.isArray(data.ids)) return;
        var saved = {};
        data.ids.forEach(function (id) { saved[String(id)] = true; });
        var seen = {};
        document.querySelectorAll('[data-wishlist]').forEach(function (btn) {
          var id = btn.getAttribute('data-wishlist');
          if (!id || seen[id] || pendingWish[id] || touchedWish[id]) return;
          seen[id] = true;
          setWishState(id, !!saved[id]);
        });
        setNavCount(typeof data.count === 'number' ? data.count : data.ids.length, false);
      })
      .catch(function () { /* keep the server-rendered state */ });
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-wishlist]');
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    toggleWish(btn, btn.getAttribute('data-wishlist'));
  });

  // Fresh (no-store) pages like the Saved cars page already render the
  // true state; everything else re-syncs once on load.
  if (!document.querySelector('[data-wishlist-fresh]')) hydrateWishlist();
  window.addEventListener('pageshow', function (e) { if (e.persisted) hydrateWishlist(); });

  // Legacy API (broker storefront markup still calls this)
  window.toggleWishlist = function (btn, carId) { if (btn) toggleWish(btn, String(carId)); };


  /* ═══════════════════════════════════════════
     3. SHARE
     ═══════════════════════════════════════════ */
  var shareOverlay = document.getElementById('shareOverlay');
  var shareOpener  = null;

  window.openShareSheet = function (opener) {
    if (!shareOverlay) return;
    shareOpener = opener || document.activeElement;
    shareOverlay.classList.add('open');
    root.classList.add('pub-scroll-lock');
    var first = shareOverlay.querySelector('a, button');
    if (first) setTimeout(function () { first.focus(); }, 60);
  };

  window.closeShareSheet = function () {
    if (!shareOverlay || !shareOverlay.classList.contains('open')) return;
    shareOverlay.classList.remove('open');
    root.classList.remove('pub-scroll-lock');
    if (shareOpener && shareOpener.focus) shareOpener.focus();
  };

  window.copyShareUrl = function (triggerEl) {
    var input = document.getElementById('shareUrlInput');
    if (!input) return;
    function done() {
      var t = triggerEl || document.querySelector('[data-share-copy]');
      if (t) {
        t.classList.add('is-copied');
        setTimeout(function () { t.classList.remove('is-copied'); }, 1800);
      }
      window.sdToast('Link copied', { icon: 'fa-link' });
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(input.value).then(done).catch(function () { input.select(); document.execCommand('copy'); done(); });
    } else {
      input.select(); document.execCommand('copy'); done();
    }
  };

  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-share-open], [data-share-copy], [data-share-close]');
    if (!el) return;
    e.preventDefault();

    if (el.hasAttribute('data-share-open')) {
      // Native share sheet on devices that have one (mostly mobile)
      var input = document.getElementById('shareUrlInput');
      var title = document.getElementById('shareSheetTitle');
      var coarse = window.matchMedia('(pointer: coarse)').matches;
      if (coarse && navigator.share && input) {
        navigator.share({ title: document.title, text: title ? title.nextElementSibling.textContent : '', url: input.value })
          .catch(function () { /* user cancelled */ });
      } else {
        window.openShareSheet(el);
      }
    }
    if (el.hasAttribute('data-share-copy'))  window.copyShareUrl(el);
    if (el.hasAttribute('data-share-close')) window.closeShareSheet();
  });

  if (shareOverlay) {
    shareOverlay.addEventListener('click', function (e) { if (e.target === shareOverlay) window.closeShareSheet(); });
  }


  /* ═══════════════════════════════════════════
     COMPARE (buyer experience phase 4)
     Toggles: [data-compare="carId"] (+ data-compare-desk="slug") on cards and car pages.
     The list (up to 3) lives in this browser only: localStorage "sd_compare" = [{id, desk}].
     Tray: #compareTray. The compare page ([data-compare-page]) is the source of truth when open.
     ═══════════════════════════════════════════ */
  function initCompare() {
    var KEY = 'sd_compare', MAX = 3;
    var tray = document.getElementById('compareTray');
    function read() {
      try { var v = JSON.parse(window.localStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v.slice(0, MAX) : []; }
      catch (e) { return []; }
    }
    function write(list) {
      try { window.localStorage.setItem(KEY, JSON.stringify(list.slice(0, MAX))); } catch (e) { /* private mode: page-only */ }
    }
    function ids(list) {   // "12,47-sipho-d": encodeURIComponent below keeps the commas readable
      return list.map(function (c) { return c.id + (c.desk ? '-' + c.desk : ''); }).join(',');
    }
    function enc(s) { return encodeURIComponent(s).replace(/%2C/g, ','); }
    function paint() {
      var list = read();
      var on = {};
      list.forEach(function (c) { on[String(c.id)] = true; });
      document.querySelectorAll('[data-compare]').forEach(function (b) {
        var pressed = !!on[b.getAttribute('data-compare')];
        b.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        var label = b.querySelector('[data-compare-label]');
        if (label) label.textContent = pressed ? 'In comparison' : 'Compare';
      });
      if (!tray) return;
      var onPage = !!document.querySelector('[data-compare-page]');
      tray.hidden = list.length === 0 || onPage;
      var count = tray.querySelector('[data-compare-count]');
      var go = tray.querySelector('[data-compare-go]');
      if (count) count.textContent = list.length + (list.length === 1 ? ' car to compare' : ' cars to compare');
      if (go) {
        go.href = '/tools/compare/?ids=' + enc(ids(list));
        go.textContent = list.length < 2 ? 'Add one more' : 'Compare now';
        if (list.length < 2) go.href = '/cars-for-sale/';
      }
    }

    // On the compare page, the address decides what's in the comparison.
    var page = document.querySelector('[data-compare-page]');
    if (page) {
      var fromPage = (page.getAttribute('data-compare-ids') || '').split(',').filter(Boolean).map(function (p) {
        var m = p.match(/^(\d+)(?:-(.+))?$/);
        return m ? { id: m[1], desk: m[2] || '' } : null;
      }).filter(Boolean);
      write(fromPage);
      var diff = page.querySelector('[data-compare-diff]');
      var scroll = page.querySelector('.cmp-scroll');
      if (diff && scroll) diff.addEventListener('change', function () { scroll.classList.toggle('is-diff-only', diff.checked); });
    }

    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-compare]');
      if (b) {
        e.preventDefault();
        var id = b.getAttribute('data-compare');
        var list = read();
        var at = -1;
        list.forEach(function (c, i) { if (String(c.id) === id) at = i; });
        if (at >= 0) {
          list.splice(at, 1);
        } else if (list.length >= MAX) {
          if (window.sdToast) window.sdToast('You can compare up to ' + MAX + ' cars. Remove one first.', { icon: 'fa-scale-balanced', href: '/tools/compare/?ids=' + enc(ids(list)), linkText: 'Open comparison' });
          return;
        } else {
          list.push({ id: id, desk: b.getAttribute('data-compare-desk') || '' });
        }
        write(list);
        paint();
        return;
      }
      if (e.target.closest('[data-compare-clear]')) {
        write([]);
        paint();
      }
    });
    window.addEventListener('storage', function (e) { if (e.key === KEY) paint(); });   // other tabs
    paint();
  }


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
            if (res.ok) { var box = form.closest('.creq-form'); if (box) box.classList.add('is-done'); }
            else if (btn) btn.disabled = false;
          })
          .catch(function () { say('Connection error. Please try again.', false); if (btn) btn.disabled = false; });
      });
    });
  }


  /* ═══════════════════════════════════════════
     7. READ-MORE CLAMP
     ═══════════════════════════════════════════ */
  function initClamp() {
    document.querySelectorAll('[data-clamp]').forEach(function (text) {
      var toggle = document.querySelector('[data-clamp-toggle="' + text.id + '"]');
      if (!toggle) return;
      // Hide toggle when the text isn't actually overflowing
      if (text.scrollHeight <= text.clientHeight + 4) { toggle.hidden = true; text.classList.remove('is-clamped'); return; }
      toggle.addEventListener('click', function () {
        var expanded = text.classList.toggle('is-clamped') === false;
        toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        toggle.querySelector('span').textContent = expanded ? 'Show less' : 'Read more';
      });
    });
  }


  /* ═══════════════════════════════════════════
     8. FINANCE
     mode "repay":  price fixed → monthly instalment
     mode "afford": monthly budget → max car price (+ browse link)
     ═══════════════════════════════════════════ */
  function pmt(principal, ratePct, months, balloon) {
    var r = ratePct / 100 / 12;
    balloon = balloon || 0;
    if (r <= 0) return (principal - balloon) / months;
    var f = Math.pow(1 + r, months);
    return (principal - balloon / f) * r / (1 - 1 / f);
  }

  function presentValue(monthly, ratePct, months, balloonPctOfPrice, depositPct) {
    // Solve price P: pmt(P*(1-d), rate, n, P*b) = monthly  → linear in P
    var unit = pmt(1 - depositPct / 100, ratePct, months, balloonPctOfPrice / 100);
    return unit > 0 ? monthly / unit : 0;
  }

  function paintRange(el) {
    var min = parseFloat(el.min) || 0, max = parseFloat(el.max) || 100;
    el.style.setProperty('--fill', ((parseFloat(el.value) - min) / (max - min) * 100) + '%');
  }

  function initFinance() {
    document.querySelectorAll('[data-finance]').forEach(function (w) {
      var mode    = w.getAttribute('data-finance') || 'repay';
      var price   = parseFloat(w.getAttribute('data-price') || '0');
      var q       = function (s) { return w.querySelector(s); };
      var dep     = q('[data-fin-deposit]');
      var bal     = q('[data-fin-balloon]');
      var rate    = q('[data-fin-rate]');
      var budget  = q('[data-fin-budget]');
      var link    = q('[data-fin-link]');

      function term() {
        var t = w.querySelector('[data-fin-term]:checked');
        return t ? parseInt(t.value, 10) : 60;
      }

      function set(sel, text) { var el = q(sel); if (el) el.textContent = text; }

      function compute() {
        var d = dep ? parseFloat(dep.value) : 10;
        var b = bal ? parseFloat(bal.value) : 0;
        var r = rate ? parseFloat(rate.value) : 13.25;
        var n = term();
        w.querySelectorAll('input[type=range]').forEach(paintRange);

        set('[data-fin-rate-out]', r.toFixed(2).replace(/\.?0+$/, '') + '%');

        if (mode === 'afford') {
          var m = budget ? parseFloat(budget.value) : 6000;
          var maxPrice = presentValue(m, r, n, b, d);
          maxPrice = Math.floor(maxPrice / 5000) * 5000;
          set('[data-fin-budget-out]', rand(m) + ' p/m');
          set('[data-fin-deposit-out]', d + '%');
          set('[data-fin-balloon-out]', b + '%');
          set('[data-fin-result]', rand(maxPrice));
          if (link) {
            link.href = '/cars-for-sale/?price_max=' + maxPrice + '&sort=price_desc';
            var lbl = link.querySelector('span');
            if (lbl) lbl.textContent = 'Show cars under ' + rand(maxPrice);
          }
          return;
        }

        var deposit = price * d / 100;
        var balloon = price * b / 100;
        var loan    = price - deposit;
        var monthly = pmt(loan, r, n, balloon);
        set('[data-fin-deposit-out]', d + '% · ' + rand(deposit));
        set('[data-fin-balloon-out]', b ? b + '% · ' + rand(balloon) : 'None');
        set('[data-fin-result]', rand(monthly));
        set('[data-fin-loan]', rand(loan));
        set('[data-fin-total]', rand(monthly * n + deposit + balloon));
        document.querySelectorAll('[data-fin-mirror]').forEach(function (el) { el.textContent = rand(monthly); });
      }

      w.addEventListener('input', compute);
      w.addEventListener('change', compute);
      compute();
    });
  }


  /* ═══════════════════════════════════════════
     9. TABS (ARIA tablist)
     ═══════════════════════════════════════════ */
  function initTabs() {
    document.querySelectorAll('[data-tabs]').forEach(function (group) {
      var tabs = Array.prototype.slice.call(group.querySelectorAll('[role="tab"]'));
      function activate(tab, focus) {
        tabs.forEach(function (t) {
          var on = t === tab;
          t.setAttribute('aria-selected', on ? 'true' : 'false');
          t.tabIndex = on ? 0 : -1;
          var panel = document.getElementById(t.getAttribute('aria-controls'));
          if (panel) panel.hidden = !on;
        });
        if (focus) tab.focus();
      }
      tabs.forEach(function (t, i) {
        t.addEventListener('click', function () { activate(t); });
        t.addEventListener('keydown', function (e) {
          var n = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
          if (!n) return;
          e.preventDefault();
          activate(tabs[(i + n + tabs.length) % tabs.length], true);
        });
      });
    });
  }


  /* ═══════════════════════════════════════════
     10. RAIL BUTTONS
     ═══════════════════════════════════════════ */
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-rail-prev], [data-rail-next]');
    if (!b) return;
    var id = b.getAttribute('data-rail-prev') || b.getAttribute('data-rail-next');
    var rail = document.getElementById(id);
    if (!rail) return;
    var dir = b.hasAttribute('data-rail-prev') ? -1 : 1;
    rail.scrollBy({ left: dir * rail.clientWidth * .85, behavior: 'smooth' });
  });


  /* ═══════════════════════════════════════════
     13b. GET FORMS — clean submit + auto-apply
     Shared by /cars-for-sale/, the broker storefront and /desks/.
     A form marked [data-autosubmit-suspended] (browse.js sets this
     while the mobile filter sheet is open) is left alone so the sheet
     can show a live count and apply on tap instead.
     ═══════════════════════════════════════════ */
  window.sdSubmitClean = function (form) {
    if (!form || form.hasAttribute('data-busy')) return;   // ONCE-1: already submitting
    lock(form, { timeout: FORM_SAFETY_MS });
    showProgress(true);
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name || el.type === 'submit' || el.type === 'button') return;
      if ((el.type === 'radio' || el.type === 'checkbox') && !el.checked) return;
      if (String(el.value).trim() === '') el.disabled = true;
    });
    form.submit();
    setTimeout(function () {
      Array.prototype.forEach.call(form.elements, function (el) { el.disabled = false; });
    }, 1000);
  };

  function initGetForms() {
    document.addEventListener('submit', function (e) {
      var form = e.target;
      if (!(form instanceof HTMLFormElement)) return;
      if ((form.method || 'get').toLowerCase() !== 'get') return;
      if (!form.matches('[data-clean-submit], [data-browse-filters], .sort-form')) return;
      e.preventDefault();
      window.sdSubmitClean(form);
    });

    document.addEventListener('change', function (e) {
      var el = e.target;
      if (!el || !el.hasAttribute || !el.hasAttribute('data-autosubmit') || !el.form) return;

      // Keep chip / tile state in sync for browsers without :has()
      var chip = el.closest('.filter-chip, .body-tile, .pub-chip');
      if (chip && (el.type === 'checkbox' || el.type === 'radio')) chip.classList.toggle('active', el.checked);

      if (el.form.hasAttribute('data-autosubmit-suspended')) return;   // browse.js owns it
      window.sdSubmitClean(el.form);
    });
  }


  /* ═══════════════════════════════════════════
     13. SCROLL REVEAL
     ═══════════════════════════════════════════ */
  function initScrollReveal() {
    if (!('IntersectionObserver' in window)) return;
    var els = document.querySelectorAll('.pub-reveal');
    if (!els.length) return;
    var obs = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('pub-revealed');
          obs.unobserve(entry.target);
        }
      });
    }, { threshold: 0.08, rootMargin: '0px 0px -40px 0px' });
    root.classList.add('pub-reveal-ready');
    els.forEach(function (el) { obs.observe(el); });
  }


  /* ═══════════════════════════════════════════
     GLOBAL KEYS
     ═══════════════════════════════════════════ */
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && shareOverlay && shareOverlay.classList.contains('open')) window.closeShareSheet();
    if (e.key === '/' && !isTypingTarget(e.target)) {
      var s = document.getElementById('navSearch') || document.getElementById('hq');
      if (s && s.offsetParent !== null) { e.preventDefault(); s.focus(); }
    }
  });


  /* ══════════════════════════════════════
     14. BACK LINK  [data-history-back]
     The breadcrumb's "Back": when the visitor came from another SalesDesk page, go back there (their
     filters and scroll position come back with it). Arriving from Google, a shared link or a new tab,
     the link's own href (one breadcrumb level up) is followed instead, so "Back" never leaves the site.
     ══════════════════════════════════════ */
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-history-back]');
    if (!a || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
    var sameSite = false;
    try { sameSite = !!document.referrer && new URL(document.referrer).origin === window.location.origin; } catch (err) { sameSite = false; }
    if (sameSite && window.history.length > 1) {
      e.preventDefault();
      window.history.back();
    }
  });


  /* BOOT (deferred — DOM is parsed) */
  initCompare();
  initCarRequests();
  initClamp();
  initFinance();
  initTabs();
  initGetForms();
  initScrollReveal();

})();
