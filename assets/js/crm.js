/* SalesDesk — CRM in the portal (0027). Dealer and exec leads pages. */
(function () {
  'use strict';

  // Rows that open a lead.
  document.querySelectorAll('[data-href]').forEach(function (row) {
    row.addEventListener('click', function (e) {
      if (e.target.closest('a, button, input, select, label')) return;
      window.location = row.getAttribute('data-href');
    });
    row.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') window.location = row.getAttribute('data-href');
    });
  });

  // Modals.
  function closeModals() {
    document.querySelectorAll('.modal-bg.open').forEach(function (m) { m.classList.remove('open'); });
  }
  document.querySelectorAll('[data-modal-open]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var m = document.getElementById(btn.getAttribute('data-modal-open'));
      var sheet = btn.closest('details[open]');   // the Move stage sheet makes way for the dialog
      if (sheet) sheet.open = false;
      if (m) {
        m.classList.add('open');
        var f = m.querySelector('select, input:not([type=hidden]), button[type=submit]');
        if (f) setTimeout(function () { f.focus(); }, 30);
      }
    });
  });

  // "Log update" jumps to the log form and puts the cursor in the note.
  document.querySelectorAll('a[href="#crm-log"]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      var box = document.getElementById('crm-log');
      if (!box) return;
      e.preventDefault();
      box.scrollIntoView({ behavior: 'smooth', block: 'start' });
      var t = box.querySelector('textarea');
      if (t) setTimeout(function () { t.focus({ preventScroll: true }); }, 350);
    });
  });
  document.querySelectorAll('[data-modal-close]').forEach(function (btn) {
    btn.addEventListener('click', closeModals);
  });
  document.querySelectorAll('.modal-bg').forEach(function (bg) {
    bg.addEventListener('click', function (e) { if (e.target === bg) closeModals(); });
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModals(); });

  // "Are you sure?" on destructive buttons.
  document.querySelectorAll('[data-confirm]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      if (!window.confirm(btn.getAttribute('data-confirm'))) e.preventDefault();
    });
  });

  // Log form: the call outcome only applies to calls.
  document.querySelectorAll('[data-crm-log-form]').forEach(function (form) {
    var type = form.querySelector('[data-crm-log-type]');
    var outcome = form.querySelector('[data-crm-log-outcome]');
    if (!type || !outcome) return;
    function sync() { outcome.hidden = type.value !== 'call'; }
    type.addEventListener('change', sync);
    sync();
  });

  // Contact buttons: the app opens as normal; the contact is logged alongside,
  // then we ask how it went.
  document.querySelectorAll('[data-crm-contact-log]').forEach(function (box) {
    var url = box.getAttribute('data-crm-contact-log');
    var form = box.querySelector('[data-crm-outcome-form]');
    var labels = { whatsapp: 'WhatsApp', call: 'Call', email: 'Email' };

    box.querySelectorAll('[data-crm-contact]').forEach(function (link) {
      link.addEventListener('click', function () {
        var type = link.getAttribute('data-crm-contact');
        var body = new FormData();
        body.append('csrf_token', box.getAttribute('data-csrf'));
        body.append('action', 'crm_log');
        body.append('ajax', '1');
        body.append('lead_id', box.getAttribute('data-lead'));
        body.append('type', type);
        fetch(url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true })
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (res) {
            if (!res || !res.ok || !form) return;
            form.querySelector('[data-crm-outcome-id]').value = res.activity_id;
            form.querySelector('[data-crm-outcome-title]').textContent =
              (labels[type] || 'Contact') + ' logged. How did it go?';
            form.querySelector('[data-crm-outcome-call]').hidden = type !== 'call';
            form.hidden = false;
          })
          .catch(function () { /* logging must never get in the way of contacting the buyer */ });
      });
    });

    if (form) {
      var skip = form.querySelector('[data-crm-outcome-skip]');
      if (skip) {
        skip.addEventListener('click', function () { window.location.reload(); });
      }
    }
  });
})();
