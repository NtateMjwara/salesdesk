/**
 * SalesDesk — Finance widgets  (assets/js/finance.js)
 * [data-finance] widgets on the homepage ("afford") and the car page ("repay").
 * Split out of public.js in the Dec 2026 speed audit (finding 8): views/layout-public.php loads this file only on
 * pages whose HTML has the markup below. Needs public.js first (window.sdToast, window.sdFmt).
 */
(function () {
  'use strict';

  function rand(n) { return window.sdFmt ? window.sdFmt.rand(n) : 'R ' + Math.round(n); }

  /* ═══════════════════════════════════════════
     FINANCE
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


  initFinance();

})();
