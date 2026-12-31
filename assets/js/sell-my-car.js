/**
 * SalesDesk — Sell your car (/sell-my-car): the model suggestions follow the chosen make, and kilometres are shown
 * with a space between thousands. The form works without this.
 */
(function () {
  'use strict';
  var form = document.querySelector('[data-sm-worth]');
  if (!form) { return; }
  var make = form.querySelector('select[data-model-lists]');
  var list = document.getElementById('smModels');
  if (make && list) {
    var lists = {};
    try { lists = JSON.parse(make.getAttribute('data-model-lists')) || {}; } catch (e) { lists = {}; }
    make.addEventListener('change', function () {
      list.textContent = '';
      (lists[make.value] || []).forEach(function (m) {
        var o = document.createElement('option'); o.value = m; list.appendChild(o);
      });
    });
  }
  var km = document.getElementById('smKm');
  if (km) {
    km.addEventListener('blur', function () {
      var n = km.value.replace(/\D/g, '');
      km.value = n ? Number(n).toLocaleString('en-ZA').replace(/[\u00a0,]/g, ' ') : '';
    });
  }
})();
