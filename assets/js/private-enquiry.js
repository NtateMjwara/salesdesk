/**
 * SalesDesk — enquiry on a private seller's car (car page, 0071, docs/decisions/private-sellers.md).
 * [data-private-enquiry] posts to /api/private/enquire; on success [data-pe-success] shows in its place.
 * [data-enquiry-focus] (the phone's sticky bar) scrolls to the form.
 */
(function () {
  'use strict';
  var form = document.querySelector('[data-private-enquiry]');
  if (!form) return;
  var err = form.querySelector('[data-pe-error]');
  var done = document.querySelector('[data-pe-success]');
  var btn = form.querySelector('button[type="submit"]');
  var btnHtml = btn.innerHTML;

  function showErr(msg) { err.textContent = msg || ''; err.hidden = !msg; }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var name = form.querySelector('[name="name"]'), phone = form.querySelector('[name="phone"]');
    var consent = form.querySelector('[name="consent"]');
    if (!name.value.trim()) { showErr('Please enter your name.'); name.focus(); return; }
    if (phone.value.replace(/\D/g, '').length < 9) { showErr('Please enter a valid mobile number.'); phone.focus(); return; }
    if (!consent.checked) { showErr('Please tick the box to send your details to the seller.'); consent.focus(); return; }
    showErr('');
    btn.disabled = true;
    btn.textContent = 'Sending…';
    fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Something went wrong. Please try again.' }; }); })
      .then(function (res) {
        btn.disabled = false;
        btn.innerHTML = btnHtml;
        if (!res.ok) { showErr(res.message); return; }
        form.hidden = true;
        done.hidden = false;
        done.focus();
        document.querySelectorAll('[data-enquiry-hide-on-success]').forEach(function (b) { b.hidden = true; });
      })
      .catch(function () { btn.disabled = false; btn.innerHTML = btnHtml; showErr('Connection error. Please try again.'); });
  });

  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-enquiry-focus]');
    if (!t) return;
    e.preventDefault();
    var card = document.getElementById('enquiry');
    if (card) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
    var first = form.querySelector('input:not([type=hidden])');
    if (first && !form.hidden) setTimeout(function () { first.focus({ preventScroll: true }); }, 450);
  });
})();
