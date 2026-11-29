/**
 * SalesDesk — importer pages (UX phase 5). Replaces the inline scripts of the CSV and Motus import pages.
 *
 *   • forms with data-imp-overlay="<id>": show that waiting overlay on submit (the import runs inside
 *     the request, so this stops a second click while it works)
 *   • Motus: [data-imp-enrich] holds the enrichment API URL and how many cars are left; this keeps calling
 *     it, a batch at a time, until none are left, and moves the progress bar
 */
(function () {
  'use strict';

  var doc = document;

  /* ── Waiting overlay ─────────────────────────────────────── */
  Array.prototype.forEach.call(doc.querySelectorAll('form[data-imp-overlay]'), function (form) {
    form.addEventListener('submit', function () {
      var file = form.querySelector('input[type="file"]');
      if (file && !file.files.length) { return; }
      var btn = form.querySelector('[type="submit"]');
      if (btn) { btn.disabled = true; }
      var overlay = doc.getElementById(form.getAttribute('data-imp-overlay'));
      if (overlay) { overlay.hidden = false; }
    });
  });

  /* ── Motus enrichment loop ───────────────────────────────── */
  var bar = doc.querySelector('[data-imp-enrich]');
  if (!bar) { return; }

  var url      = bar.getAttribute('data-imp-enrich');
  var initial  = parseInt(bar.getAttribute('data-imp-remaining'), 10) || 0;
  var fill     = bar.querySelector('[data-imp-fill]');
  var statusEl = doc.querySelector('[data-imp-status]');
  var pctEl    = doc.querySelector('[data-imp-pct]');
  var spinner  = doc.querySelector('[data-imp-spinner]');
  var meta     = doc.querySelector('meta[name="csrf-token"]');
  var token    = meta ? meta.content : '';

  function setPct(pct) {
    fill.style.width = pct + '%';
    bar.setAttribute('aria-valuenow', String(pct));
    if (pctEl) { pctEl.textContent = pct + '%'; }
  }

  function done() {
    setPct(100);
    fill.classList.remove('is-running');
    fill.classList.add('is-done');
    if (pctEl) { pctEl.classList.add('is-done'); }
    if (spinner) {
      spinner.classList.remove('fa-spin', 'fa-gear');
      spinner.classList.add('fa-circle-check', 'is-done');
    }
    statusEl.textContent = 'All done. Every car now has full details.';
  }

  function poll() {
    fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': token },
      body: 'csrf_token=' + encodeURIComponent(token)
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.error) {
          statusEl.textContent = 'Paused: ' + data.error + ' Trying again shortly.';
          setTimeout(poll, 5000);
          return;
        }
        var remaining = data.remaining || 0;
        if (remaining <= 0) { done(); return; }
        var finished = Math.max(0, initial - remaining);
        setPct(initial > 0 ? Math.min(100, Math.round(finished / initial * 100)) : 100);
        statusEl.textContent = finished + ' of ' + initial + ' done, ' + remaining + ' to go…';
        setTimeout(poll, 800);
      })
      .catch(function () {
        statusEl.textContent = 'Connection hiccup. Trying again…';
        setTimeout(poll, 5000);
      });
  }

  poll();
})();
