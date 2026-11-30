/* SalesDesk: "List a car" step form niceties (UX phase 2). The form works without this file:
   it only adds the "3 photos chosen" label, the live commission preview, the cover-photo swap and the
   model suggestions for the chosen make. */
(function () {
  'use strict';

  // Step 3: show how many photos were picked, and make "Upload" the obvious next tap.
  var fileInput = document.querySelector('[data-file-input]');
  if (fileInput) {
    var label = document.querySelector('[data-file-label]');
    var drop = fileInput.closest('.wz-drop');
    var emptyText = label ? label.textContent : 'Choose photos';
    fileInput.addEventListener('change', function () {
      var n = fileInput.files ? fileInput.files.length : 0;
      if (label) label.textContent = n === 0 ? emptyText : n + (n === 1 ? ' photo chosen' : ' photos chosen');
      if (drop) drop.classList.toggle('has-files', n > 0);
      var btn = document.querySelector('[data-upload-btn]');
      if (btn) {
        btn.classList.toggle('ui-btn--secondary', n === 0);
        btn.classList.toggle('ui-btn--primary', n > 0);
      }
    });
  }

  // Step 5: commission preview, worked out from the asking price as the dealer types.
  // Edit car has the price field in the same form, so the preview follows it there.
  var commForm = document.querySelector('form[data-car-price]');
  if (commForm) {
    var price = parseFloat(commForm.getAttribute('data-car-price')) || 0;
    var priceInput = commForm.querySelector('input[name="price"]');
    var valueInput = commForm.querySelector('[data-comm-value]');
    var commLabel = commForm.querySelector('[data-comm-label]');
    var box = commForm.querySelector('[data-comm-preview]');
    var amount = commForm.querySelector('[data-comm-amount]');
    var note = commForm.querySelector('[data-comm-note]');
    var rand = function (v) { return 'R ' + Math.round(v).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };
    var type = function () {
      var checked = commForm.querySelector('[data-comm-type]:checked');
      return checked ? checked.value : 'fixed';
    };
    var update = function () {
      if (priceInput) price = parseFloat(priceInput.value) || 0;
      var t = type();
      var v = parseFloat(valueInput.value) || 0;
      if (commLabel && commLabel.firstChild) {
        commLabel.firstChild.nodeValue = (t === 'percentage' ? 'Commission percentage (%)' : 'Commission amount (R)') + ' ';
      }
      valueInput.placeholder = t === 'percentage' ? '2.5' : '8000';
      if (v <= 0) { box.hidden = true; return; }
      box.hidden = false;
      if (t === 'percentage') {
        amount.textContent = rand(price * v / 100);
        note.textContent = v + '% of ' + rand(price);
      } else {
        amount.textContent = rand(v);
        note.textContent = 'Fixed amount per sale';
      }
    };
    valueInput.addEventListener('input', update);
    if (priceInput) priceInput.addEventListener('input', update);
    commForm.querySelectorAll('[data-comm-type]').forEach(function (r) { r.addEventListener('change', update); });
  }

  // Step 1 / Edit car: the model field suggests the chosen make's models (the vehicle vocabulary).
  var makeSelect = document.querySelector('select[data-model-lists]');
  var modelList = document.getElementById('model-suggestions');
  if (makeSelect && modelList) {
    var lists = {};
    try { lists = JSON.parse(makeSelect.getAttribute('data-model-lists')) || {}; } catch (e) { lists = {}; }
    makeSelect.addEventListener('change', function () {
      modelList.textContent = '';
      (lists[makeSelect.value] || []).forEach(function (m) {
        var o = document.createElement('option');
        o.value = m;
        modelList.appendChild(o);
      });
    });
  }

  // Step 6: the big cover image follows the chosen thumbnail.
  var preview = document.querySelector('[data-cover-preview]');
  if (preview) {
    document.querySelectorAll('[data-cover-choice]').forEach(function (r) {
      r.addEventListener('change', function () {
        if (r.checked) preview.src = r.getAttribute('data-src');
      });
    });
  }
})();
