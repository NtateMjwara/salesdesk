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

  var card = document.querySelector('[data-hiw-calc]');
  if (!card) return;

  function $(id) { return document.getElementById(id); }
  // The site's number format (public.js window.sdFmt), with a fallback if it hasn't loaded.
  function num(n)   { return window.sdFmt ? window.sdFmt.num(n) : Math.round(n).toLocaleString('en-ZA'); }
  function rands(n) { return 'R\u00a0' + num(n); }

  // ── Commission ──────────────────────────────────────────────
  var fee         = parseFloat(card.getAttribute('data-fee')) || 0;
  var priceEl     = $('hiwCalcPrice');
  var commEl      = $('hiwCalcComm');
  var dealsEl     = $('hiwCalcDeals');
  var monthlyWrap = $('hiwMonthlySliderWrap');
  var typeRadios  = card.querySelectorAll('input[name="hiwCalcType"]');

  function calcCommission() {
    var price = parseFloat(priceEl.value);
    var comm  = parseFloat(commEl.value);
    var typed = card.querySelector('input[name="hiwCalcType"]:checked');
    var deals = parseInt(dealsEl.value, 10);
    var mult  = typed && typed.value === 'monthly' ? deals : 1;

    var gross  = price * (comm / 100) * mult;
    var feeAmt = gross * (fee / 100);

    $('hiwCalcPriceDisplay').textContent = rands(price);
    $('hiwCalcCommDisplay').textContent  = comm.toFixed(1) + '%';
    $('hiwDealsPerMonth').textContent    = deals;
    $('hiwCalcGross').textContent        = rands(gross);
    $('hiwCalcFee').textContent          = '− ' + rands(feeAmt);
    $('hiwCalcNet').textContent          = rands(gross - feeAmt);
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
  var carsEl    = $('hiwPushCars');
  if (!carsEl || !pushPrice) return;

  var priceText = pushPrice < 100 ? pushPrice + 'c' : 'R ' + (pushPrice / 100).toFixed(2);

  function calcPush() {
    var cars     = parseInt(carsEl.value, 10);
    var grossC   = cars * pushPrice;
    var feeC     = cars * Math.round(pushPrice * pushFee / 100);   // the fee is rounded per car, as in the payout
    $('hiwPushCarsDisplay').textContent = num(cars) + ' cars at ' + priceText;
    $('hiwPushGross').textContent       = rands(grossC / 100);
    $('hiwPushFee').textContent         = '− ' + rands(feeC / 100);
    $('hiwPushNet').textContent         = rands((grossC - feeC) / 100);
  }
  carsEl.addEventListener('input', calcPush);
  calcPush();

  // ── Commission | Push fees switch ───────────────────────────
  var panels = card.querySelectorAll('[data-hiw-panel]');
  Array.prototype.forEach.call(card.querySelectorAll('input[name="hiwCalcMode"]'), function (r) {
    r.addEventListener('change', function () {
      Array.prototype.forEach.call(panels, function (p) {
        p.hidden = p.getAttribute('data-hiw-panel') !== r.value;
      });
    });
  });
})();
