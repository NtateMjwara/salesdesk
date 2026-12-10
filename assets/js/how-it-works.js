/**
 * SalesDesk — how-it-works calculators (Dec 2026, branch claude/dealer-hiw). One script for every how-it-works page.
 * The page renders the default figures, so it reads correctly without JavaScript.
 *
 * <div data-hw-calc="earnings" data-fee="10" data-listing-net="45">   brokers: paid listings + commission
 *   modes [data-mode="listing|commission|both"], inputs [data-hw-in="cars|plan|deals|comm"] (new pricing: no "plan",
 *   and an optional [data-hw-in="price"] in rand per listing, shown in [data-hw-out="price"]),
 *   outputs [data-hw-out="cars|deals|comm|total|listing|sales|plan"], bars [data-hw-bar="a|b"],
 *   groups [data-hw-group="listing|commission"] hide with the mode.
 * <div data-hw-calc="distribution" data-price="50">                    dealerships: paid listing cost
 *   inputs [data-hw-in="vehicles|desks"], outputs [data-hw-out="vehicles|desks|cost|placements|pervehicle"].
 * Prices are in cents.
 */
(function () {
  'use strict';

  function num(n)  { return window.sdFmt ? window.sdFmt.num(n) : Math.round(n).toLocaleString('en-ZA'); }
  function rand(n) { return window.sdFmt ? window.sdFmt.rand(n) : 'R ' + num(n); }
  /** Rands with cents when there are cents: R 0.50, R 10, R 1 000. */
  function randc(n) {
    var cents = Math.round(n * 100) % 100;
    return cents ? rand(Math.floor(n)).replace(/\s*$/, '') + '.' + (cents < 10 ? '0' : '') + cents : rand(n);
  }

  function setup(card) {
    function input(k)  { return card.querySelector('[data-hw-in="' + k + '"]'); }
    function out(k, v) { var el = card.querySelector('[data-hw-out="' + k + '"]'); if (el) el.textContent = v; }
    var inputs = card.querySelectorAll('[data-hw-in]');
    var update;

    if (card.getAttribute('data-hw-calc') === 'earnings') {
      var fee  = parseFloat(card.getAttribute('data-fee')) || 0;
      var net  = (parseFloat(card.getAttribute('data-listing-net')) || 0) / 100;
      var mode = 'both';
      var buttons = card.querySelectorAll('[data-mode]');
      var groups  = card.querySelectorAll('[data-hw-group]');
      update = function () {
        var c = +input('cars').value, d = +input('deals').value, k = +input('comm').value;
        var pi = input('plan'), pr = input('price');   // new pricing: no membership cost, and a price per listing (Gold)
        var p = pi ? Math.max(0, +pi.value || 0) : 0;
        var each = pr ? (+pr.value || 0) : net;
        if (pr) out('price', randc(each));
        var l = mode === 'commission' ? 0 : c * each;
        var s = mode === 'listing' ? 0 : d * k * (100 - fee) / 100;
        var m = mode === 'commission' ? 0 : p;
        var total = l + s - m;
        out('cars', num(c)); out('deals', d); out('comm', rand(k));
        out('total', (total < 0 ? '− ' : '') + rand(Math.abs(total)));
        out('listing', rand(l)); out('sales', rand(s)); out('plan', '− ' + rand(m));
        var sum = Math.max(1, l + s);
        card.querySelector('[data-hw-bar="a"]').style.width = (l / sum * 100) + '%';
        card.querySelector('[data-hw-bar="b"]').style.width = (s / sum * 100) + '%';
        for (var i = 0; i < groups.length; i++) {
          var g = groups[i].getAttribute('data-hw-group');
          groups[i].hidden = (g === 'listing' && mode === 'commission') || (g === 'commission' && mode === 'listing');
        }
      };
      for (var b = 0; b < buttons.length; b++) {
        buttons[b].addEventListener('click', function () {
          mode = this.getAttribute('data-mode');
          for (var j = 0; j < buttons.length; j++) {
            var on = buttons[j] === this;
            buttons[j].classList.toggle('is-active', on);
            buttons[j].setAttribute('aria-pressed', on ? 'true' : 'false');
          }
          update();
        });
      }
    } else if (card.getAttribute('data-hw-calc') === 'distribution') {
      var price = (parseFloat(card.getAttribute('data-price')) || 0) / 100;
      update = function () {
        var v = +input('vehicles').value, d = +input('desks').value, placements = v * d;
        out('vehicles', num(v)); out('desks', num(d));
        out('placements', num(placements));
        out('cost', randc(placements * price));
        out('pervehicle', randc(d * price));
      };
    }
    if (!update) return;
    for (var i = 0; i < inputs.length; i++) inputs[i].addEventListener('input', update);
    update();
  }

  var cards = document.querySelectorAll('[data-hw-calc]');
  for (var c = 0; c < cards.length; c++) setup(cards[c]);
})();
