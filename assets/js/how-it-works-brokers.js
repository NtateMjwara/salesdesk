/**
 * SalesDesk — How it works for brokers: earnings calculator.
 * Page: how-it-works/brokers.php (moved out of an inline <script>, Dec 2026).
 *
 * The card carries the numbers as data attributes:
 *   data-fee          platform fee % on commission
 *   data-push-fee     platform fee % on push fees     (only once paid distribution is live)
 *   data-push-price   Pro push price per car, in cents (only once paid distribution is live)
 * Without the push attributes the card is commission-only.
 */
(function () {
  'use strict';

  var card = document.querySelector('[data-bpv2-calc]');
  if (!card) return;

  function $(id) { return document.getElementById(id); }
  // The site's number format (public.js window.sdFmt), with a fallback if it hasn't loaded.
  function num(n)   { return window.sdFmt ? window.sdFmt.num(n) : Math.round(n).toLocaleString('en-ZA'); }
  function rands(n) { return 'R\u00a0' + num(n); }

  // ── Commission ──────────────────────────────────────────────
  var fee         = parseFloat(card.getAttribute('data-fee')) || 0;
  var priceEl     = $('bpv2CalcPrice');
  var commEl      = $('bpv2CalcComm');
  var dealsEl     = $('bpv2CalcDeals');
  var monthlyWrap = $('bpv2MonthlySliderWrap');
  var typeRadios  = card.querySelectorAll('input[name="bpv2CalcType"]');

  function calcCommission() {
    var price = parseFloat(priceEl.value);
    var comm  = parseFloat(commEl.value);
    var typed = card.querySelector('input[name="bpv2CalcType"]:checked');
    var deals = parseInt(dealsEl.value, 10);
    var mult  = typed && typed.value === 'monthly' ? deals : 1;

    var gross  = price * (comm / 100) * mult;
    var feeAmt = gross * (fee / 100);

    $('bpv2CalcPriceDisplay').textContent = rands(price);
    $('bpv2CalcCommDisplay').textContent  = comm.toFixed(1) + '%';
    $('bpv2DealsPerMonth').textContent    = deals;
    $('bpv2CalcGross').textContent        = rands(gross);
    $('bpv2CalcFee').textContent          = '− ' + rands(feeAmt);
    $('bpv2CalcNet').textContent          = rands(gross - feeAmt);
  }

  if (priceEl && commEl && dealsEl) {
    [priceEl, commEl, dealsEl].forEach(function (el) { el.addEventListener('input', calcCommission); });
    Array.prototype.forEach.call(typeRadios, function (r) {
      r.addEventListener('change', function () {
        monthlyWrap.hidden = r.value !== 'monthly';
        calcCommission();
      });
    });
    calcCommission();
  }

  // ── Push fees (paid distribution) ───────────────────────────
  var pushPrice = parseInt(card.getAttribute('data-push-price'), 10);   // cents per car per 30 days
  var pushFee   = parseFloat(card.getAttribute('data-push-fee'));
  var carsEl    = $('bpv2PushCars');
  if (!carsEl || !pushPrice) return;

  var priceText = pushPrice < 100 ? pushPrice + 'c' : 'R ' + (pushPrice / 100).toFixed(2);

  function calcPush() {
    var cars     = parseInt(carsEl.value, 10);
    var grossC   = cars * pushPrice;
    var feeC     = cars * Math.round(pushPrice * pushFee / 100);   // the fee is rounded per car, as in the payout
    $('bpv2PushCarsDisplay').textContent = num(cars) + ' cars at ' + priceText;
    $('bpv2PushGross').textContent       = rands(grossC / 100);
    $('bpv2PushFee').textContent         = '− ' + rands(feeC / 100);
    $('bpv2PushNet').textContent         = rands((grossC - feeC) / 100);
  }
  carsEl.addEventListener('input', calcPush);
  calcPush();

  // ── Commission | Push fees switch ───────────────────────────
  var panels = card.querySelectorAll('[data-bpv2-panel]');
  Array.prototype.forEach.call(card.querySelectorAll('input[name="bpv2CalcMode"]'), function (r) {
    r.addEventListener('change', function () {
      Array.prototype.forEach.call(panels, function (p) {
        p.hidden = p.getAttribute('data-bpv2-panel') !== r.value;
      });
    });
  });
})();
