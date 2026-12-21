/**
 * SalesDesk — the Brokers and Dealerships homepages (/brokers, /dealers), Dec 2026.
 * Markup: brokers.php, dealers.php, includes/audience_ui.php · Styles: assets/css/audience.css.
 *
 *  - "How it works": a switch between the two ways ([data-au-ways]); without JavaScript both rows show.
 *  - The section bar ([data-au-jumpbar]) marks the section on screen, and its links scroll below the header.
 */
(function () {
  'use strict';

  // ── How it works: one way at a time ─────────────────────────
  Array.prototype.forEach.call(document.querySelectorAll('[data-au-ways]'), function (box) {
    var sw = box.querySelector('[data-au-switch]');
    var buttons = box.querySelectorAll('[data-au-way]');
    var rows = box.querySelectorAll('[data-au-way-steps]');
    var names = box.querySelectorAll('[data-au-way-name]');
    if (!sw || !rows.length) return;

    function show(way) {
      Array.prototype.forEach.call(buttons, function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-au-way') === way)); });
      Array.prototype.forEach.call(rows, function (r) { r.hidden = r.getAttribute('data-au-way-steps') !== way; });
    }
    Array.prototype.forEach.call(names, function (n) { n.hidden = true; });
    sw.hidden = false;
    Array.prototype.forEach.call(buttons, function (b) {
      b.addEventListener('click', function () { show(b.getAttribute('data-au-way')); });
    });
    show('0');
  });

  // ── Section bar: highlight the section on screen ────────────
  var bar = document.querySelector('[data-au-jumpbar]');
  if (!bar) return;
  var links = Array.prototype.slice.call(bar.querySelectorAll('[data-au-jump]'));
  var targets = links.map(function (a) { return document.getElementById(a.getAttribute('href').slice(1)); });
  var ticking = false;

  function mark() {
    ticking = false;
    var line = bar.getBoundingClientRect().bottom + 120;
    var current = null;
    targets.forEach(function (t, i) { if (t && t.getBoundingClientRect().top <= line) current = links[i]; });
    links.forEach(function (a) {
      var on = a === current;
      a.classList.toggle('is-on', on);
      if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
    });
    if (current && current.scrollIntoView && bar.querySelector('.au-jump__links').scrollWidth > bar.clientWidth) {
      var list = bar.querySelector('.au-jump__links');
      var left = current.offsetLeft - 16;
      if (left < list.scrollLeft || current.offsetLeft + current.offsetWidth > list.scrollLeft + list.clientWidth) {
        list.scrollLeft = left;
      }
    }
  }
  window.addEventListener('scroll', function () {
    if (!ticking) { ticking = true; window.requestAnimationFrame(mark); }
  }, { passive: true });
  mark();
})();
