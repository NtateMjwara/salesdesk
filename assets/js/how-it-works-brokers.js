/**
 * SalesDesk — How it works for brokers: earnings calculator (Dec 2026, branch claude/broker-hiw).
 * Page: how-it-works/brokers.php. The page renders the default figures, so it reads correctly without JS.
 *
 * The card carries the live numbers as data attributes:
 *   data-fee          platform fee % on commission
 *   data-listing-net  what the broker keeps of one paid listing per 30 days, in cents (price less SalesDesk's fee)
 * Modes: listing (paid listings less membership), commission (net commission; Free plan, no membership), both.
 */
(function () {
  'use strict';

  var card = document.querySelector('[data-hwb-calc]');
  if (!card) return;

  function $(id) { return document.getElementById(id); }
  function num(n)  { return window.sdFmt ? window.sdFmt.num(n) : Math.round(n).toLocaleString('en-ZA'); }
  function rand(n) { return window.sdFmt ? window.sdFmt.rand(n) : 'R ' + num(n); }

  var fee        = parseFloat(card.getAttribute('data-fee')) || 0;
  var listingNet = (parseFloat(card.getAttribute('data-listing-net')) || 0) / 100;
  var mode       = 'both';
  var buttons    = card.querySelectorAll('[data-mode]');
  var groups     = card.querySelectorAll('[data-hwb-group]');

  var cars = $('hwbCars'), plan = $('hwbPlan'), deals = $('hwbDeals'), comm = $('hwbComm');

  function update() {
    var c = +cars.value, d = +deals.value, k = +comm.value;
    var p = Math.max(0, +plan.value || 0);
    var l = mode === 'commission' ? 0 : c * listingNet;
    var s = mode === 'listing' ? 0 : d * k * (100 - fee) / 100;
    var m = mode === 'commission' ? 0 : p;
    var total = l + s - m;

    $('hwbCarsOut').textContent  = num(c);
    $('hwbDealsOut').textContent = d;
    $('hwbCommOut').textContent  = rand(k);
    $('hwbTotal').textContent    = (total < 0 ? '− ' : '') + rand(Math.abs(total));
    $('hwbListingTotal').textContent = rand(l);
    $('hwbSalesTotal').textContent   = rand(s);
    $('hwbPlanTotal').textContent    = '− ' + rand(m);

    var sum = Math.max(1, l + s);
    $('hwbListingBar').style.width = (l / sum * 100) + '%';
    $('hwbSalesBar').style.width   = (s / sum * 100) + '%';

    for (var i = 0; i < groups.length; i++) {
      var g = groups[i].getAttribute('data-hwb-group');
      groups[i].hidden = (g === 'listing' && mode === 'commission') || (g === 'commission' && mode === 'listing');
    }
  }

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
  [cars, plan, deals, comm].forEach(function (el) { el.addEventListener('input', update); });
  update();
})();
