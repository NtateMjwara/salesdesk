/**
 * SalesDesk — broker Settings niceties (UX phase 3). assets/js/broker-settings.js
 * The page works without this file: it only shows the colour's hex code as you pick it, and checks
 * whether a new desk link is free while you type (the server checks again when you save).
 */
(function () {
  'use strict';

  var colour = document.querySelector('[data-colour-input]');
  var hex = document.querySelector('[data-colour-hex]');
  if (colour && hex) {
    colour.addEventListener('input', function () { hex.textContent = colour.value; });
  }

  var input = document.querySelector('[data-slug-input]');
  if (!input) { return; }
  var hint = document.querySelector('[data-slug-hint]');
  var btn = document.querySelector('[data-slug-submit]');
  var rule = hint ? hint.textContent : '';
  var timer = null;
  var say = function (text, tone) {
    if (!hint) { return; }
    hint.textContent = text;
    hint.classList.toggle('is-ok', tone === 'ok');
    hint.classList.toggle('is-bad', tone === 'bad');
  };

  input.addEventListener('input', function () {
    var val = input.value.toLowerCase().replace(/[^a-z0-9-]/g, '');
    if (val !== input.value) { input.value = val; }
    clearTimeout(timer);
    if (val.length < 2) { say(rule, ''); if (btn) { btn.disabled = false; } return; }
    say('Checking…', '');
    timer = setTimeout(function () {
      fetch('/api/salesdesks/check-slug?slug=' + encodeURIComponent(val), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (input.value !== val) { return; }
          if (d.available) { say('salesdesk.co.za/' + val + '/ is free', 'ok'); if (btn) { btn.disabled = false; } }
          else { say('That link is taken. Try another.', 'bad'); if (btn) { btn.disabled = true; } }
        })
        .catch(function () { say(rule, ''); if (btn) { btn.disabled = false; } });
    }, 350);
  });
})();
