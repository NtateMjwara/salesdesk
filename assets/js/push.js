/* Push cars (views/partials/push/page.php): "Select all" and a live count on the step button. No inline JS. */
(function () {
  'use strict';
  document.querySelectorAll('[data-push-cars], [data-push-desks]').forEach(function (form) {
    var boxes = Array.prototype.slice.call(form.querySelectorAll('input[data-push-car]:not([disabled])'));
    var all   = form.querySelector('[data-push-all]');
    var btn   = form.querySelector('[data-push-count]');
    if (!btn) { return; }
    var base  = btn.textContent.trim();
    var noun  = form.hasAttribute('data-push-desks') ? ['desk', 'desks'] : ['car', 'cars'];
    function sync() {
      var n = boxes.filter(function (b) { return b.checked; }).length;
      btn.disabled = n === 0;
      var label = btn.querySelector('span') || btn;
      label.textContent = n ? base + ' (' + n + ' ' + (n === 1 ? noun[0] : noun[1]) + ')' : base;
      if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
    }
    boxes.forEach(function (b) { b.addEventListener('change', sync); });
    if (all) {
      all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); sync(); });
    }
    sync();
  });
})();
