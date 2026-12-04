/**
 * SalesDesk — logged-in app behaviour (UX campaign phase 1). Loaded by views/layout-app.php.
 * Replaces the inline script that lived in the layout. Everything here is an enhancement:
 * the shell and the components in includes/ui.php work without JavaScript.
 *
 *   • account menus (<details class="ui-account">): close on outside click and Escape
 *   • "More" sheet (#ui-more): open/close, focus handling, scroll lock
 *   • filter bar ([data-ui-filter]): search as you type, desktop panel applies on change,
 *     sheets close on backdrop tap and Escape
 *   • confirm sheet for forms (or one submit button) with data-ui-confirm
 *   • toasts: success auto-dismisses, close button
 *   • segmented control: brings the active view into sight
 */
(function () {
  'use strict';

  var doc = document;
  var wide = window.matchMedia('(min-width: 768px)');

  function lockScroll(on) { doc.documentElement.style.overflow = on ? 'hidden' : ''; }

  /* ── Account menus ───────────────────────────────────────── */
  var accounts = Array.prototype.slice.call(doc.querySelectorAll('details.ui-account, details[data-ui-menu]'));   // menus close on outside tap
  doc.addEventListener('click', function (e) {
    accounts.forEach(function (d) { if (d.open && !d.contains(e.target)) { d.open = false; } });
  });

  /* ── "More" sheet ────────────────────────────────────────── */
  var more = doc.getElementById('ui-more');
  var moreOpener = null;
  function openMore(opener) {
    if (!more) { return; }
    moreOpener = opener || null;
    more.classList.add('is-open');
    more.setAttribute('aria-hidden', 'false');
    if (opener) { opener.setAttribute('aria-expanded', 'true'); }
    lockScroll(true);
    var first = more.querySelector('.ui-more__sheet a, .ui-more__sheet button');
    if (first) { setTimeout(function () { first.focus(); }, 30); }
  }
  function closeMore() {
    if (!more || !more.classList.contains('is-open')) { return; }
    more.classList.remove('is-open');
    more.setAttribute('aria-hidden', 'true');
    lockScroll(false);
    if (moreOpener) { moreOpener.setAttribute('aria-expanded', 'false'); moreOpener.focus(); }
    if (location.hash === '#ui-more') { history.replaceState(null, '', location.pathname + location.search); }
  }
  doc.querySelectorAll('[data-ui-more-open]').forEach(function (a) {
    a.addEventListener('click', function (e) { e.preventDefault(); openMore(a); });
  });
  doc.querySelectorAll('[data-ui-more-close]').forEach(function (a) {
    a.addEventListener('click', function (e) { e.preventDefault(); closeMore(); });
  });
  if (more) {
    more.addEventListener('keydown', function (e) {   // keep Tab inside the sheet
      if (e.key !== 'Tab') { return; }
      var f = Array.prototype.slice.call(more.querySelectorAll('.ui-more__sheet a[href], .ui-more__sheet button:not([disabled])'));
      if (!f.length) { return; }
      if (e.shiftKey && doc.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && doc.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
    });
    if (location.hash === '#ui-more') { openMore(null); }
  }

  /* ── Filter bar ──────────────────────────────────────────── */
  var FOCUS_KEY = 'sd-ui-search-focus';
  // Leave empty fields out of the URL, so filtered links stay short and shareable.
  function submitFilter(form) {
    Array.prototype.forEach.call(form.elements, function (el) {
      if (el.name && !el.disabled && (el.value === '' || el.value == null)) { el.disabled = true; }
    });
    form.submit();
  }
  doc.querySelectorAll('form[data-ui-filter]').forEach(function (form) {
    form.addEventListener('submit', function (e) { e.preventDefault(); submitFilter(form); });
    var search = form.querySelector('[data-ui-search]');
    var timer = null;
    if (search) {
      var start = search.value;
      search.addEventListener('input', function () {
        clearTimeout(timer);
        var v = search.value.trim();
        if (v === start.trim() || (v.length > 0 && v.length < 2)) { return; }
        timer = setTimeout(function () {
          try { sessionStorage.setItem(FOCUS_KEY, search.name); } catch (err) { /* private mode */ }
          submitFilter(form);
        }, 550);
      });
      try {
        if (sessionStorage.getItem(FOCUS_KEY) === search.name) {
          sessionStorage.removeItem(FOCUS_KEY);
          search.focus();
          var n = search.value.length;
          search.setSelectionRange(n, n);
        }
      } catch (err) { /* private mode */ }
    }
    // Desktop: the panel applies each change at once. Phones: pick several, then "Show results".
    form.querySelectorAll('[data-ui-autosubmit]').forEach(function (el) {
      el.addEventListener('change', function () { if (wide.matches) { submitFilter(form); } });
    });
  });

  // Sheets inside <details data-ui-sheet>: tap the backdrop or press Escape to close.
  var sheets = Array.prototype.slice.call(doc.querySelectorAll('details[data-ui-sheet]'));
  sheets.forEach(function (d) {
    d.addEventListener('click', function (e) { if (e.target === d) { d.open = false; } });
    d.addEventListener('toggle', function () {
      if (!wide.matches) { lockScroll(d.open); }
      var bar = d.closest('.ui-actionbar');   // a sheet opened from the action bar sits above the tab bar
      if (bar) { bar.classList.toggle('is-raised', d.open); }
    });
  });
  doc.addEventListener('click', function (e) {
    if (!wide.matches) { return; }
    sheets.forEach(function (d) { if (d.open && !d.contains(e.target)) { d.open = false; } });
  });

  /* ── Confirm sheet ───────────────────────────────────────── */
  function esc(s) { var t = doc.createElement('span'); t.textContent = s || ''; return t.innerHTML; }
  doc.addEventListener('submit', function (e) {
    var form = e.target;
    var submitter = e.submitter || null;
    // The question sits on the form, or on one button when only that button needs asking (e.g. Save vs Pause).
    var src = submitter && submitter.hasAttribute && submitter.hasAttribute('data-ui-confirm') ? submitter
      : (form.matches && form.matches('form[data-ui-confirm]') ? form : null);
    if (!src || form.dataset.uiConfirmed === '1') { return; }
    e.preventDefault();
    var box = doc.createElement('div');
    box.className = 'ui-confirm';
    box.setAttribute('role', 'alertdialog');
    box.setAttribute('aria-modal', 'true');
    box.innerHTML =
      '<div class="ui-confirm__backdrop" data-x></div>' +
      '<div class="ui-confirm__box"><p class="ui-confirm__title" id="uiConfirmTitle">' + esc(src.dataset.uiConfirm) + '</p>' +
      (src.dataset.uiConfirmDetail ? '<p class="ui-confirm__detail">' + esc(src.dataset.uiConfirmDetail) + '</p>' : '') +
      '<div class="ui-confirm__actions"><button type="button" class="ui-btn ui-btn--secondary" data-x>Cancel</button>' +
      '<button type="button" class="ui-btn ' + (src.hasAttribute('data-ui-confirm-danger') ? 'ui-btn--danger-solid' : 'ui-btn--primary') + '" data-ok>' +
      esc(src.dataset.uiConfirmOk || 'Confirm') + '</button></div></div>';
    box.setAttribute('aria-labelledby', 'uiConfirmTitle');
    var opener = doc.activeElement;
    function close() { box.remove(); lockScroll(false); if (opener && opener.focus) { opener.focus(); } doc.removeEventListener('keydown', onKey); }
    function onKey(ev) { if (ev.key === 'Escape') { close(); } }
    box.querySelectorAll('[data-x]').forEach(function (b) { b.addEventListener('click', close); });
    box.querySelector('[data-ok]').addEventListener('click', function () {
      form.dataset.uiConfirmed = '1';
      box.remove(); lockScroll(false);
      if (form.requestSubmit) { form.requestSubmit(submitter && submitter.form === form ? submitter : undefined); } else { form.submit(); }
    });
    doc.addEventListener('keydown', onKey);
    doc.body.appendChild(box);
    lockScroll(true);
    box.querySelector('[data-ok]').focus();
  }, true);

  /* ── Toasts ──────────────────────────────────────────────── */
  function dismiss(t) {
    t.classList.add('is-leaving');
    setTimeout(function () { t.remove(); }, 260);
  }
  doc.querySelectorAll('.ui-toast').forEach(function (t) {
    var btn = t.querySelector('.ui-toast__close');
    if (btn) { btn.addEventListener('click', function () { dismiss(t); }); }
    if (t.dataset.autohide) { setTimeout(function () { if (t.isConnected) { dismiss(t); } }, parseInt(t.dataset.autohide, 10)); }
  });

  /* ── Escape closes whichever layer is open ───────────────── */
  doc.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') { return; }
    closeMore();
    accounts.concat(sheets).forEach(function (d) {
      if (d.open) { d.open = false; var s = d.querySelector('summary'); if (s) { s.focus(); } }
    });
  });

  /* ── Segmented control: show the active view ─────────────── */
  doc.querySelectorAll('.ui-seg .is-active').forEach(function (a) {   // scrolls the track only, never the page
    var track = a.parentElement;
    if (track && track.scrollWidth > track.clientWidth) {
      track.scrollLeft = Math.max(0, a.offsetLeft - (track.clientWidth - a.offsetWidth) / 2);
    }
  });
  /* ── Photo picker: preview the chosen picture before saving ── */
  doc.querySelectorAll('[data-photo-input]').forEach(function (input) {
    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      var box = doc.querySelector('[data-photo-preview="' + input.dataset.photoInput + '"]');
      if (!file || !box || !window.URL) { return; }
      var img = doc.createElement('img');
      img.alt = '';
      img.src = URL.createObjectURL(file);
      box.textContent = '';
      box.appendChild(img);
    });
  });

  /* ── File fields: show the chosen file's name in their label ── */
  doc.querySelectorAll('input[type="file"][data-ui-filename]').forEach(function (input) {
    var label = input.closest('label');
    var text = label && label.querySelector('[data-ui-filename-text]');
    if (!text) { return; }
    var original = text.textContent;
    input.addEventListener('change', function () {
      var f = input.files && input.files[0];
      text.textContent = f ? f.name : original;
      label.classList.toggle('has-file', !!f);
    });
  });

  /* ── Toast from script (same look as the layout's): window.sdToast(msg, {error, link:{href,text}}) ── */
  window.sdToast = function (msg, opts) {
    opts = opts || {};
    var box = doc.querySelector('.ui-toasts');
    if (!box) { box = doc.createElement('div'); box.className = 'ui-toasts'; doc.body.appendChild(box); }
    var t = doc.createElement('div');
    t.className = 'ui-toast' + (opts.error ? ' is-error' : '');
    t.setAttribute('role', opts.error ? 'alert' : 'status');
    var icon = doc.createElement('i');
    icon.className = 'fa-solid ' + (opts.error ? 'fa-circle-exclamation' : 'fa-circle-check');
    icon.setAttribute('aria-hidden', 'true');
    var text = doc.createElement('span');
    text.className = 'ui-toast__text';
    text.textContent = msg;
    t.appendChild(icon); t.appendChild(text);
    if (opts.link) {
      var a = doc.createElement('a'); a.className = 'ui-toast__link'; a.href = opts.link.href; a.textContent = opts.link.text; t.appendChild(a);
    }
    box.appendChild(t);
    setTimeout(function () { if (t.isConnected) { dismiss(t); } }, opts.duration || 4000);
  };

  /* ── Copy buttons (sdUiCopyButton): shown only where copying works ── */
  if (navigator.clipboard && window.isSecureContext !== false) {
    doc.querySelectorAll('[data-ui-copy]').forEach(function (btn) {
      btn.hidden = false;
      var label = btn.querySelector('span');
      var original = label ? label.textContent : '';
      btn.addEventListener('click', function () {
        navigator.clipboard.writeText(btn.dataset.uiCopy).then(function () {
          if (label) { label.textContent = 'Copied'; }
          btn.classList.add('is-done');
          setTimeout(function () { if (label) { label.textContent = original; } btn.classList.remove('is-done'); }, 2000);
        });
      });
    });
  }

  /* ── Save buttons: one tap only (no double submits) ──────── */
  doc.querySelectorAll('form[data-ui-once]').forEach(function (form) {
    form.addEventListener('submit', function () {
      var btns = Array.prototype.slice.call(form.querySelectorAll('button[type="submit"]'));
      if (form.id) { btns = btns.concat(Array.prototype.slice.call(doc.querySelectorAll('button[form="' + form.id + '"]'))); }
      setTimeout(function () { btns.forEach(function (b) { b.disabled = true; b.classList.add('is-busy'); }); }, 0);
    });
  });
  /* ── Data tables: label each cell from its column header, so rows stack readably on phones ── */
  Array.prototype.forEach.call(doc.querySelectorAll('table.ui-table'), function (t) {
    var heads = Array.prototype.map.call(t.querySelectorAll('thead th'), function (th) { return th.textContent.trim(); });
    if (!heads.length) { return; }
    Array.prototype.forEach.call(t.querySelectorAll('tbody tr'), function (tr) {
      Array.prototype.forEach.call(tr.children, function (td, i) {
        if (td.tagName === 'TD' && !td.hasAttribute('data-label') && i > 0 && heads[i] !== undefined) { td.setAttribute('data-label', heads[i]); }
        if (td.tagName === 'TD' && i === 0 && !td.hasAttribute('data-label') && !td.classList.contains('is-primary') && !td.classList.contains('adm-col-check')) { td.classList.add('is-primary'); }
      });
    });
  });
})();

/* Sizes known only at run time (strict CSP, Dec 2026 speed audit, P3): pages can't use style="", so a bar or meter
   carries data-sd-h="40" (height px), data-sd-w="35.5" (width %) or data-sd-bottom="43" (bottom px) and this sets
   them through element.style, which the CSP allows. Used by the dealer and exec analytics charts. */
(function () {
  'use strict';
  function num(v) { var n = parseFloat(v); return isFinite(n) ? n : 0; }
  document.querySelectorAll('[data-sd-h],[data-sd-w],[data-sd-bottom]').forEach(function (el) {
    if (el.hasAttribute('data-sd-h')) el.style.height = num(el.getAttribute('data-sd-h')) + 'px';
    if (el.hasAttribute('data-sd-w')) el.style.width = Math.max(0, Math.min(100, num(el.getAttribute('data-sd-w')))) + '%';
    if (el.hasAttribute('data-sd-bottom')) el.style.bottom = num(el.getAttribute('data-sd-bottom')) + 'px';
  });
})();
