/**
 * SalesDesk — the Analytics chart's pop-up (0074): point at or tap a column to see its days and its number.
 * Without it (and for screen readers) the same figures are in "Show as a table". Bar heights: app.js (data-sd-h).
 */
(function () {
  'use strict';
  document.querySelectorAll('[data-an-chart]').forEach(function (chart) {
    var tip = document.createElement('div');
    tip.className = 'an-tip';
    tip.hidden = true;
    chart.appendChild(tip);
    var on = null;

    function show(col) {
      if (col === on) return;
      if (on) on.classList.remove('is-on');
      on = col;
      if (!col) { tip.hidden = true; return; }
      col.classList.add('is-on');
      var b = document.createElement('strong');
      b.textContent = col.getAttribute('data-an-value');
      tip.textContent = '';
      tip.appendChild(b);
      tip.appendChild(document.createTextNode(col.getAttribute('data-an-tip')));
      tip.hidden = false;
      var c = chart.getBoundingClientRect(), r = col.getBoundingClientRect(), w = tip.offsetWidth;
      var x = r.right - c.left + 8;                       // beside the column, never over it
      if (x + w > c.width) x = r.left - c.left - w - 8;
      tip.style.left = Math.max(0, Math.min(c.width - w, x)) + 'px';
    }
    chart.addEventListener('pointermove', function (e) { show(e.target.closest('.an-col')); });
    chart.addEventListener('pointerdown', function (e) { show(e.target.closest('.an-col')); });
    chart.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') show(null); });
    document.addEventListener('pointerdown', function (e) { if (!chart.contains(e.target)) show(null); });
  });
})();
