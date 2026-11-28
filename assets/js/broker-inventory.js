/**
 * SalesDesk — Broker Marketplace: "Add to desk" in place  (DESK-1, Nov 2026; UX phase 3)
 * assets/js/broker-inventory.js — loaded on /app/broker/inventory via $pageScripts.
 *
 * Forms with [data-add-to-desk] post with X-Requested-With and get JSON back
 * (app/broker/inventory.php), so the broker stays on the same Marketplace page:
 * the card's button becomes "On your desk" with Undo, the slot counter updates,
 * and when the desk fills every other Add button becomes "Desk full". One request
 * per click. If the request itself fails, the form falls back to a normal submit.
 *
 * Sharing (My desk) and confirmations are plain markup now: the share sheet is a
 * <details data-ui-sheet>, copying uses sdUiCopyButton, and removals use the app's
 * confirm sheet (assets/js/app.js) — so nothing else lives here.
 */
(function () {
  'use strict';

  var ENDPOINT = '/app/broker/inventory';
  var toast = function (msg, opts) { if (window.sdToast) { window.sdToast(msg, opts); } };

  function setBusy(btn, on, label) {
    var span = btn.querySelector('span');
    if (on) {
      btn.setAttribute('aria-busy', 'true');
      btn.disabled = true;
      if (span) { btn.setAttribute('data-label', span.textContent); span.textContent = label || 'Adding…'; }
    } else {
      btn.removeAttribute('aria-busy');
      btn.disabled = false;
      if (span && btn.hasAttribute('data-label')) { span.textContent = btn.getAttribute('data-label'); btn.removeAttribute('data-label'); }
    }
  }

  function updateSlots(data) {
    var box = document.querySelector('[data-slot-count]');
    if (!box) { return; }
    var used = box.querySelector('[data-slot-used]');
    var lim  = box.querySelector('[data-slot-limit]');
    if (used) { used.textContent = data.desk_count; }
    if (lim && data.limit_text) { lim.textContent = data.limit_text; }
    box.classList.toggle('is-full', !!data.at_limit);
  }

  /* When the desk is full, every remaining Add button becomes "Desk full" (and back after an Undo). */
  function setDeskFull(full, limitText) {
    document.querySelectorAll('form[data-add-to-desk]').forEach(function (form) {
      var btn = form.querySelector('button[type="submit"]');
      if (!btn || btn.hasAttribute('aria-busy') || form.hidden) { return; }
      var span = btn.querySelector('span');
      var icon = btn.querySelector('i');
      if (full && !btn.hasAttribute('data-full')) {
        btn.setAttribute('data-full', '');
        btn.classList.replace('ui-btn--primary', 'ui-btn--secondary');
        if (span) { span.textContent = 'Desk full'; }
        if (icon) { icon.className = 'fa-solid fa-lock'; }
        btn.title = 'Your desk is full (' + (limitText || '') + ' cars)';
        btn.disabled = true;
      } else if (!full && btn.hasAttribute('data-full')) {
        btn.removeAttribute('data-full');
        btn.classList.replace('ui-btn--secondary', 'ui-btn--primary');
        if (span) { span.textContent = 'Add to desk'; }
        if (icon) { icon.className = 'fa-solid fa-plus'; }
        btn.removeAttribute('title');
        btn.disabled = false;
      }
    });
  }

  function post(form, action) {
    var fd = new FormData(form);
    fd.set('action', action);
    return fetch(ENDPOINT, {
      method: 'POST', body: fd, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
    }).then(function (r) {
      var type = r.headers.get('Content-Type') || '';
      if (!r.ok || type.indexOf('application/json') === -1) { throw new Error('bad response ' + r.status); }
      return r.json();
    });
  }

  /* The card's button becomes "On your desk" + Undo; the form stays (hidden) so Undo can bring it back. */
  function markAdded(form) {
    var card = form.closest('.mk-card');
    if (card) { card.classList.add('is-added'); }
    form.hidden = true;
    var row = document.createElement('div');
    row.className = 'mk-added-row';
    row.innerHTML = '<a class="ui-btn ui-btn--secondary mk-added" href="?tab=desk"><i class="fa-solid fa-check" aria-hidden="true"></i><span>On your desk</span></a>'
      + '<button class="ui-btn ui-btn--ghost" type="button" data-undo><span>Undo</span></button>';
    form.insertAdjacentElement('afterend', row);

    row.querySelector('[data-undo]').addEventListener('click', function () {
      var undo = this;
      if (undo.hasAttribute('aria-busy')) { return; }
      setBusy(undo, true, 'Undoing…');
      post(form, 'remove_from_desk').then(function (data) {
        if (!data.ok) { setBusy(undo, false); toast(data.message, { error: true }); return; }
        row.remove();
        form.hidden = false;
        if (card) { card.classList.remove('is-added'); }
        updateSlots(data);
        setDeskFull(!!data.at_limit, data.limit_text);
        toast('Removed from your desk.');
      }).catch(function () {
        setBusy(undo, false);
        toast('Couldn’t undo that. Please try again.', { error: true });
      });
    });
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-add-to-desk')) { return; }
    if (!window.fetch || !window.FormData) { return; }          // very old browser: normal submit
    e.preventDefault();

    var btn = form.querySelector('button[type="submit"]');
    if (!btn || btn.hasAttribute('aria-busy') || btn.disabled) { return; }   // one request per click
    setBusy(btn, true);

    post(form, 'add_to_desk').then(function (data) {
      setBusy(btn, false);
      if (!data.ok) {
        toast(data.message, { error: true, duration: 6000 });
        if (data.at_limit) { updateSlots(data); setDeskFull(true, data.limit_text); }
        return;
      }
      markAdded(form);
      updateSlots(data);
      setDeskFull(!!data.at_limit, data.limit_text);
      toast(data.message, { link: { href: '?tab=desk', text: 'View desk' } });
    }).catch(function () {
      setBusy(btn, false);
      form.submit();   // network or server hiccup: a normal POST lands back on this Marketplace page
    });
  });
})();
