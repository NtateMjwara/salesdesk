/**
 * SalesDesk — Contact us (/contact, contact.php; 18 Dec 2026).
 * The page works without this. With it:
 *   - the "What's it about?" list shows only the subjects for the "I am" choice (the server sends them all, grouped);
 *   - the "enquire on the car's page" note and the visit time field show when they apply;
 *   - the message's character count updates as you type;
 *   - "Book a visit" on this page picks Something else → Book an office visit and moves to the form.
 */
(function () {
  'use strict';

  var form = document.querySelector('[data-ct-form]');
  if (!form) { return; }

  var select = form.querySelector('[data-ct-subject]');
  var nudge  = form.querySelector('[data-ct-nudge]');
  var visit  = form.querySelector('[data-ct-visit]');
  var body   = form.querySelector('[data-ct-body]');
  var count  = form.querySelector('[data-ct-count]');
  var roles  = Array.prototype.slice.call(form.querySelectorAll('[data-ct-role]'));
  var CAR    = 'A car I’m interested in';
  var VISIT  = 'Book an office visit';

  // Every subject, by role, as the server sent them (optgroups), kept before the list is narrowed.
  var subjects = {};
  Array.prototype.forEach.call(select.querySelectorAll('optgroup'), function (g) {
    subjects[g.getAttribute('data-role')] = Array.prototype.map.call(g.querySelectorAll('option'), function (o) { return o.value; });
  });

  function role() {
    var on = roles.filter(function (r) { return r.checked; })[0];
    return on ? on.value : 'buyer';
  }

  function fill(r, keep) {
    var list = subjects[r] || [];
    var pick = list.indexOf(keep) >= 0 ? keep : list[0];
    select.textContent = '';
    list.forEach(function (s) {
      var o = document.createElement('option');
      o.value = s;
      o.textContent = s;
      if (s === pick) { o.selected = true; }
      select.appendChild(o);
    });
  }

  function sync() {
    var r = role();
    var s = select.value;
    if (nudge) { nudge.hidden = !(r === 'buyer' && s === CAR); }
    if (visit) { visit.hidden = s !== VISIT; }
  }

  fill(role(), select.value);
  sync();

  roles.forEach(function (r) {
    r.addEventListener('change', function () { fill(role(), ''); sync(); });
  });
  select.addEventListener('change', sync);

  if (body && count) {
    var show = function () { count.textContent = String(body.value.length).replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };
    body.addEventListener('input', show);
    show();
  }

  // "Book a visit" links on this page: set the form up instead of reloading.
  Array.prototype.forEach.call(document.querySelectorAll('[data-ct-visit-link]'), function (a) {
    a.addEventListener('click', function (ev) {
      var other = roles.filter(function (r) { return r.value === 'other'; })[0];
      if (!other) { return; }
      ev.preventDefault();
      other.checked = true;
      fill('other', VISIT);
      sync();
      var target = document.getElementById('message-form');
      var smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      target.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
      var when = document.getElementById('ct-when');
      if (when) { when.focus({ preventScroll: true }); }
      if (history.replaceState) { history.replaceState(null, '', '/contact?topic=visit#message-form'); }
    });
  });

  // Back from a failed send: put the cursor in the first field with a problem. After load, because the browser moves
  // focus to the #message-form target once the page has loaded.
  var bad = form.querySelector('[aria-invalid="true"]');
  if (bad) {
    var focusBad = function () { setTimeout(function () { bad.focus({ preventScroll: true }); }, 0); };
    if (document.readyState === 'complete') { focusBad(); } else { window.addEventListener('load', focusBad); }
  }
})();
