/**
 * SalesDesk — List your car (account/sell/, 0071, docs/decisions/private-sellers.md).
 *
 *   [data-sell]           the form's wrapper; data-start = the step to open (the server's error step)
 *   [data-sell-step=N]    the 4 steps; one shows at a time (without this script all four show)
 *   [data-sell-next/prev] move between steps; Next checks the step's required fields first
 *   [data-sell-file]      photos: each is made smaller here (longest side 1600 px, JPEG) so phone photos fit the
 *                         2 MB limit, then shown with a Remove button
 *   [data-sell-preview-*] step 4's card, filled from the fields
 *   [data-sell-single]    0085: the short trade-in form, everything on one screen (no steps); checked on Send
 *   [data-sell-worth]     0085: a line under the price with what similar cars ask (/api/private/worth)
 */
(function () {
  'use strict';
  var root = document.querySelector('[data-sell]');
  if (!root) return;
  var form = root.querySelector('[data-sell-form]');
  var steps = Array.prototype.slice.call(form.querySelectorAll('[data-sell-step]'));
  var names = ['The car', 'Photos', 'About the car', 'Check and send'];
  var nav = root.querySelector('[data-sell-nav]');
  var line = form.querySelector('[data-sell-line]');
  var errBox = form.querySelector('[data-sell-error]');
  var prev = form.querySelector('[data-sell-prev]');
  var next = form.querySelector('[data-sell-next]');
  var submit = form.querySelector('[data-sell-submit]');
  var current = parseInt(root.getAttribute('data-start'), 10) || 1;
  var reached = current;

  /* ── Model suggestions follow the make ─────────────────── */
  var make = form.querySelector('select[data-model-lists]');
  var list = document.getElementById('slModels');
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

  /* ── Photos ────────────────────────────────────────────── */
  var box = form.querySelector('[data-sell-photos]');
  var fileIn = form.querySelector('[data-sell-file]');
  var addTile = form.querySelector('[data-sell-add]');
  var countLine = form.querySelector('[data-sell-count]');
  var minPhotos = parseInt(box.getAttribute('data-min'), 10) || 4;
  var maxPhotos = parseInt(box.getAttribute('data-max'), 10) || 12;
  var added = [];   // { file, url }
  var canSetFiles = typeof DataTransfer !== 'undefined';

  function keptCount() {
    return Array.prototype.filter.call(box.querySelectorAll('[data-sell-remove]'), function (c) { return !c.checked; }).length;
  }
  function photoCount() { return keptCount() + (canSetFiles ? added.length : ((fileIn && fileIn.files) || []).length); }
  function syncFiles() {
    if (!canSetFiles) return;
    var dt = new DataTransfer();
    added.forEach(function (a) { dt.items.add(a.file); });
    fileIn.files = dt.files;
  }
  function updateCount() {
    var n = photoCount();
    countLine.textContent = n + ' photo' + (n === 1 ? '' : 's') + (n < minPhotos ? ' · at least ' + minPhotos + ' needed' : '');
    addTile.hidden = n >= maxPhotos;
  }
  function shrink(file) {
    return new Promise(function (resolve) {
      if (!/^image\//.test(file.type) || !window.createImageBitmap) { resolve(file); return; }
      createImageBitmap(file).then(function (bmp) {
        var max = 1600, w = bmp.width, h = bmp.height, k = Math.min(1, max / Math.max(w, h));
        if (k === 1 && file.size < 1900000 && file.type === 'image/jpeg') { resolve(file); return; }
        var c = document.createElement('canvas');
        c.width = Math.round(w * k); c.height = Math.round(h * k);
        c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
        c.toBlob(function (blob) {
          if (!blob) { resolve(file); return; }
          resolve(new File([blob], (file.name || 'photo').replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
        }, 'image/jpeg', 0.85);
      }).catch(function () { resolve(file); });
    });
  }
  function tile(a) {
    var d = document.createElement('div');
    d.className = 'sl-photo';
    var img = document.createElement('img');
    img.src = a.url; img.alt = 'New photo'; img.width = 200; img.height = 150;
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'sl-photo__remove'; b.textContent = 'Remove';
    b.addEventListener('click', function () {
      added = added.filter(function (x) { return x !== a; });
      URL.revokeObjectURL(a.url);
      d.remove(); syncFiles(); updateCount();
    });
    d.appendChild(img); d.appendChild(b);
    box.insertBefore(d, addTile);
  }
  if (fileIn && canSetFiles) {
    fileIn.addEventListener('change', function () {
      var files = Array.prototype.slice.call(fileIn.files || []);
      var room = maxPhotos - keptCount() - added.length;
      files = files.slice(0, Math.max(0, room));
      fileIn.disabled = true;
      Promise.all(files.map(shrink)).then(function (out) {
        out.forEach(function (f) { var a = { file: f, url: URL.createObjectURL(f) }; added.push(a); tile(a); });
        fileIn.disabled = false;
        syncFiles(); updateCount();
        if (photoCount() >= minPhotos) showError('');
      });
    });
  } else if (fileIn) {
    fileIn.addEventListener('change', function () { countLine.textContent = (fileIn.files || []).length + ' new photo(s) chosen'; });
  }
  box.addEventListener('change', function (e) {
    if (e.target.matches('[data-sell-remove]')) {
      e.target.closest('.sl-photo').classList.toggle('is-removed', e.target.checked);
      updateCount();
    }
  });
  updateCount();

  /* ── 0085: what similar cars ask, under the price ─────── */
  var worth = form.querySelector('[data-sell-worth]');
  if (worth && window.fetch) {
    var wTimer = null;
    var askWorth = function () {
      var g = function (n) { var el = form.querySelector('[name="' + n + '"]'); return el ? String(el.value || '').trim() : ''; };
      if (!g('make') || !g('model') || !g('year')) { worth.textContent = ''; return; }
      var q = new URLSearchParams({ make: g('make'), model: g('model'), year: g('year'), km: g('mileage') });
      fetch('/api/private/worth?' + q.toString(), { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) { worth.textContent = j && j.text ? j.text : ''; })
        .catch(function () { worth.textContent = ''; });
    };
    ['make', 'model', 'year', 'mileage'].forEach(function (n) {
      var el = form.querySelector('[name="' + n + '"]');
      if (el) el.addEventListener('change', function () { clearTimeout(wTimer); wTimer = setTimeout(askWorth, 250); });
    });
    askWorth();
  }

  /* ── Steps ─────────────────────────────────────────────── */
  function fieldOk(el) {
    if (el.disabled || !el.required) return true;
    if (el.type === 'checkbox') return el.checked;
    return String(el.value || '').trim() !== '';
  }
  function check(n) {
    var bad = null;
    var step = steps[n - 1];
    Array.prototype.forEach.call(step.querySelectorAll('input, select, textarea'), function (el) {
      if (el.type === 'file' || el.type === 'hidden') return;
      var ok = fieldOk(el);
      var field = el.closest('.pub-field');
      if (field) field.classList.toggle('has-error', !ok);
      if (!ok && !bad) bad = el;
    });
    if (bad) {
      var msg = bad.type === 'checkbox' ? 'Please tick the box to confirm the car is yours to sell.' : 'Please fill in the fields marked in red.';
      return { el: bad, msg: msg };
    }
    if (n === 1) {
      var reg = form.querySelector('[name="reg_number"]').value.replace(/[^A-Za-z0-9]/g, '');
      if (reg.length < 4 || reg.length > 10) return { el: form.querySelector('[name="reg_number"]'), msg: 'Please enter the registration number as it is on the number plate.' };
    }
    if (n === 2 && photoCount() < minPhotos) {
      return { el: fileIn, msg: 'Please add at least ' + minPhotos + ' photos: the front, the back, the inside and the dashboard.' };
    }
    return null;
  }
  function showError(msg) {
    errBox.textContent = msg || '';
    errBox.hidden = !msg;
  }
  function preview() {
    var v = function (n) { var el = form.querySelector('[name="' + n + '"]'); return el ? String(el.value || '').trim() : ''; };
    var km = v('mileage') ? Number(v('mileage')).toLocaleString('en-ZA').replace(/,/g, ' ') + ' km' : '';
    form.querySelector('[data-sell-preview-meta]').textContent = [v('year'), km, v('transmission'), v('town')].filter(Boolean).join(' · ');
    form.querySelector('[data-sell-preview-name]').textContent = [v('make'), v('model'), v('variant')].filter(Boolean).join(' ');
    form.querySelector('[data-sell-preview-price]').textContent = v('price') ? 'R ' + Number(v('price')).toLocaleString('en-ZA').replace(/,/g, ' ') : '';
    var ph = form.querySelector('[data-sell-preview-photo]');
    var first = added.length && !keptCount() ? added[0].url : null;
    var keptImg = Array.prototype.filter.call(box.querySelectorAll('[data-sell-kept]'), function (d) { return !d.querySelector('[data-sell-remove]').checked; })[0];
    var src = keptImg ? keptImg.querySelector('img').src : (first || (added[0] && added[0].url));
    ph.textContent = '';
    if (src) { var i = document.createElement('img'); i.src = src; i.alt = ''; ph.appendChild(i); }
    else { var ic = document.createElement('i'); ic.className = 'fa-solid fa-car-side'; ph.appendChild(ic); }
    // 0072: who sees it.
    var who = form.querySelector('[data-sell-preview-who]');
    var way = form.querySelector('[data-sell-way]:checked');
    if (who && way) { who.textContent = way.getAttribute('data-sell-way'); }
  }
  form.addEventListener('change', function (e) {
    if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-sell-way')) { preview(); }
  });
  function go(n) {
    current = Math.max(1, Math.min(4, n));
    reached = Math.max(reached, current);
    steps.forEach(function (s, i) { s.hidden = i + 1 !== current; });
    prev.hidden = current === 1;
    next.hidden = current === 4;
    submit.hidden = current !== 4;
    line.textContent = 'Step ' + current + ' of 4 · ' + names[current - 1];
    nav.querySelectorAll('[data-sell-goto]').forEach(function (b) {
      var k = parseInt(b.getAttribute('data-sell-goto'), 10);
      if (k === current) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current');
      b.classList.toggle('is-done', k < current);
      b.disabled = k > reached;
    });
    if (current === 4) preview();
  }
  function tryGo(n) {
    for (var k = current; k < n; k++) {
      var p = check(k);
      if (p) { if (k !== current) go(k); showError(p.msg); if (p.el && p.el.focus) p.el.focus(); return; }
    }
    showError('');
    go(n);
    var top = form.getBoundingClientRect().top + window.pageYOffset - 120;
    if (window.pageYOffset > top) window.scrollTo({ top: top, behavior: 'smooth' });
  }

  if (root.hasAttribute('data-sell-single')) {
    // 0085: one screen. Check everything on Send.
    form.addEventListener('submit', function (e) {
      var p = check(1);
      if (!p && photoCount() < minPhotos) {
        p = { el: fileIn, msg: 'Please add at least ' + minPhotos + ' photos: the front, the back, the side and the inside.' };
      }
      if (p) { e.preventDefault(); showError(p.msg); if (p.el && p.el.focus) p.el.focus(); errBox.scrollIntoView({ block: 'center' }); return; }
      submit.disabled = true;
      submit.textContent = 'Sending…';
    });
    return;
  }

  nav.hidden = false;
  line.hidden = false;
  next.addEventListener('click', function () { tryGo(current + 1); });
  prev.addEventListener('click', function () { showError(''); go(current - 1); });
  nav.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sell-goto]');
    if (!b || b.disabled) return;
    var n = parseInt(b.getAttribute('data-sell-goto'), 10);
    if (n < current) { showError(''); go(n); } else { tryGo(n); }
  });
  form.addEventListener('submit', function (e) {
    for (var k = 1; k <= 3; k++) {
      var p = check(k);
      if (p) { e.preventDefault(); go(k); showError(p.msg); if (p.el && p.el.focus) p.el.focus(); return; }
    }
    submit.disabled = true;
    submit.textContent = 'Sending…';
  });
  go(current);
})();
