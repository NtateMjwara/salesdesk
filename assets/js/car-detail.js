/**
 * SalesDesk — Car page scripts (public phase 6, Dec 2026)
 * assets/js/car-detail.js · loaded by cars-for-sale/car-detail/index.php only ($extraJs), after public.js.
 *
 * Moved out of public.js, which every public page downloads, because only the car page uses them:
 *   4.  Lightbox          [data-lightbox-images='[…]'] + [data-lightbox-open="i"]
 *   5.  Carousel counter  [data-carousel] > [data-carousel-track] + [data-carousel-count]
 *   6.  Enquiry form      #enquiryForm
 *  11.  Sticky CTA        [data-sticky-cta][data-sticky-cta-target="#id"]
 *  12.  Section nav       [data-scrollspy] a[href^="#"] (click + spy)
 * Section numbers are public.js's, so the docs that cite them still match. Shared helpers (window.sdToast,
 * window.sdBusy, window.sdFmt) come from public.js.
 */
(function () {
  'use strict';

  var root    = document.documentElement;
  var REDUCED = window.matchMedia('(prefers-reduced-motion: reduce)');

  /* The click guard (no double submits) is public.js's window.sdBusy. When these scripts moved out of public.js its
     private lock()/unlock() stayed behind, so "Send enquiry" threw "lock is not defined" (fixed 7 Dec 2026). */
  function lock(el, opts) { return window.sdBusy ? window.sdBusy.lock(el, opts) : true; }
  function unlock(el) { if (window.sdBusy) window.sdBusy.unlock(el); }

  function esc(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /* ═══════════════════════════════════════════
     4. LIGHTBOX
     Root: [data-lightbox-images='["url",…]'] [data-lightbox-title="…"]
     Openers inside root: [data-lightbox-open="index"]
     ═══════════════════════════════════════════ */
  function initLightbox() {
    var host = document.querySelector('[data-lightbox-images]');
    if (!host) return;

    var images;
    try { images = JSON.parse(host.getAttribute('data-lightbox-images')) || []; } catch (err) { images = []; }
    if (!images.length) return;

    var title = host.getAttribute('data-lightbox-title') || '';
    var idx = 0, opener = null, touchX = null;

    var lb = document.createElement('div');
    lb.className = 'pub-lightbox';
    lb.setAttribute('role', 'dialog');
    lb.setAttribute('aria-modal', 'true');
    lb.setAttribute('aria-label', 'Photo viewer');
    lb.innerHTML =
      '<div class="pub-lightbox__bar">'
      + '<span class="pub-lightbox__count" aria-live="polite"></span>'
      + '<span class="pub-lightbox__title">' + esc(title) + '</span>'
      + '<button class="pub-lightbox__btn" type="button" data-lb-close aria-label="Close photos"><i class="fa-solid fa-xmark"></i></button>'
      + '</div>'
      + '<div class="pub-lightbox__stage">'
      + '<button class="pub-lightbox__btn pub-lightbox__prev" type="button" data-lb-prev aria-label="Previous photo"><i class="fa-solid fa-chevron-left"></i></button>'
      + '<img class="pub-lightbox__img" alt="">'
      + '<button class="pub-lightbox__btn pub-lightbox__next" type="button" data-lb-next aria-label="Next photo"><i class="fa-solid fa-chevron-right"></i></button>'
      + '</div>'
      + '<div class="pub-lightbox__thumbs">'
      + images.map(function (src, i) {
          return '<button class="pub-lightbox__thumb" type="button" data-lb-go="' + i + '" aria-label="Photo ' + (i + 1) + '"><img src="' + esc(src) + '" alt="" loading="lazy"></button>';
        }).join('')
      + '</div>';
    document.body.appendChild(lb);

    var img    = lb.querySelector('.pub-lightbox__img');
    var count  = lb.querySelector('.pub-lightbox__count');
    var thumbs = lb.querySelectorAll('.pub-lightbox__thumb');

    function show(i) {
      idx = (i + images.length) % images.length;
      img.classList.add('is-loading');
      img.onload = function () { img.classList.remove('is-loading'); };
      img.src = images[idx];
      img.alt = title + ' — photo ' + (idx + 1);
      count.textContent = (idx + 1) + ' / ' + images.length;
      thumbs.forEach(function (t, k) { t.classList.toggle('active', k === idx); });
      if (thumbs[idx]) keepInViewX(lb.querySelector('.pub-lightbox__thumbs'), thumbs[idx]);
      // Preload neighbours
      [idx + 1, idx - 1].forEach(function (n) { var p = new Image(); p.src = images[(n + images.length) % images.length]; });
    }

    function open(i, from) {
      opener = from || null;
      lb.classList.add('open');
      root.classList.add('pub-scroll-lock');
      show(i);
      lb.querySelector('[data-lb-close]').focus();
    }

    function close() {
      lb.classList.remove('open');
      root.classList.remove('pub-scroll-lock');
      if (opener) opener.focus();
    }

    host.addEventListener('click', function (e) {
      var o = e.target.closest('[data-lightbox-open]');
      if (!o) return;
      e.preventDefault();
      open(parseInt(o.getAttribute('data-lightbox-open'), 10) || 0, o);
    });

    lb.addEventListener('click', function (e) {
      if (e.target.closest('[data-lb-close]') || e.target.classList.contains('pub-lightbox__stage')) { close(); return; }
      if (e.target.closest('[data-lb-prev]')) show(idx - 1);
      if (e.target.closest('[data-lb-next]')) show(idx + 1);
      var go = e.target.closest('[data-lb-go]');
      if (go) show(parseInt(go.getAttribute('data-lb-go'), 10));
    });

    lb.addEventListener('touchstart', function (e) { touchX = e.touches[0].clientX; }, { passive: true });
    lb.addEventListener('touchend', function (e) {
      if (touchX === null) return;
      var d = touchX - e.changedTouches[0].clientX;
      if (Math.abs(d) > 40) show(d > 0 ? idx + 1 : idx - 1);
      touchX = null;
    }, { passive: true });

    document.addEventListener('keydown', function (e) {
      if (!lb.classList.contains('open')) return;
      if (e.key === 'Escape')     close();
      if (e.key === 'ArrowRight') show(idx + 1);
      if (e.key === 'ArrowLeft')  show(idx - 1);
      if (e.key === 'Tab') {
        var f = lb.querySelectorAll('button');
        if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
        else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
      }
    });
  }


  /* ═══════════════════════════════════════════
     5. CAROUSEL COUNTER (native scroll-snap)
     ═══════════════════════════════════════════ */
  function initCarousels() {
    document.querySelectorAll('[data-carousel]').forEach(function (c) {
      var track = c.querySelector('[data-carousel-track]');
      var count = c.querySelector('[data-carousel-count]');
      if (!track) return;
      var slides = track.children.length;

      function update() {
        var i = Math.round(track.scrollLeft / Math.max(1, track.clientWidth));
        if (count) count.textContent = (i + 1) + ' / ' + slides;
      }
      track.addEventListener('scroll', function () { window.requestAnimationFrame(update); }, { passive: true });

      c.addEventListener('click', function (e) {
        var dir = e.target.closest('[data-carousel-prev]') ? -1 : e.target.closest('[data-carousel-next]') ? 1 : 0;
        if (!dir) return;
        e.preventDefault();
        track.scrollBy({ left: dir * track.clientWidth, behavior: 'smooth' });
      });
      update();
    });
  }


  /* ═══════════════════════════════════════════
     6. ENQUIRY FORM
     ═══════════════════════════════════════════ */
  // 0073: after an enquiry on a dealership's car, offer to put the buyer's own car up for offers (a trade-in).
  function showTradeIn(url) {
    var box = document.querySelector('[data-trade-box]');
    if (!box || typeof url !== 'string' || url.indexOf('/account/sell/?trade=') !== 0) return;
    var link = box.querySelector('[data-trade-link]');
    if (link) link.setAttribute('href', url);
    var no = box.querySelector('[data-trade-no]');
    if (no) no.addEventListener('click', function () { box.hidden = true; });
    box.hidden = false;
  }

  function initEnquiryForm() {
    var form = document.getElementById('enquiryForm');
    if (!form) return;

    var submitBtn = document.getElementById('enquirySubmit');
    var successEl = document.getElementById('enquirySuccess');
    var globalErr = document.getElementById('enquiryGlobalError');
    var btnHtml   = submitBtn ? submitBtn.innerHTML : '';

    function fieldError(input, msg) {
      if (!input) return;
      var err = document.getElementById(input.getAttribute('aria-describedby') || '') ||
                (input.parentElement && input.parentElement.querySelector('.pub-form-error'));
      if (err) err.textContent = msg;
      input.setAttribute('aria-invalid', 'true');
      input.addEventListener('input', function () {
        input.removeAttribute('aria-invalid');
        if (err) err.textContent = '';
      }, { once: true });
    }

    function showGlobal(msg) {
      if (!globalErr) return;
      globalErr.querySelector('span').textContent = msg;
      globalErr.hidden = false;
    }

    function resetBtn() {
      unlock(form);
      if (!submitBtn) return;
      submitBtn.disabled = false;
      unlock(submitBtn);
      if (!submitBtn.hasAttribute('data-busy-html')) submitBtn.innerHTML = btnHtml;
    }

    /* Phase 3: remember the buyer's details on this device only (localStorage), never on SalesDesk. */
    var REMEMBER_KEY = 'sd_buyer_details';
    var remembered = form.querySelector('[data-remembered]');
    var rememberBox = form.querySelector('[data-remember-me]');
    function readRemembered() {
      try { return JSON.parse(window.localStorage.getItem(REMEMBER_KEY) || 'null'); } catch (err) { return null; }
    }
    (function fillRemembered() {
      var saved = readRemembered();
      if (!saved || !saved.name) return;
      ['name', 'phone', 'email'].forEach(function (k) {
        var input = form.querySelector('[name="buyer_' + k + '"]');
        if (input && !input.value && saved[k]) input.value = saved[k];
      });
      if (remembered) remembered.hidden = false;
    })();
    form.addEventListener('click', function (e) {
      if (!e.target.closest('[data-remembered-clear]')) return;
      try { window.localStorage.removeItem(REMEMBER_KEY); } catch (err) { /* private mode */ }
      ['name', 'phone', 'email'].forEach(function (k) {
        var input = form.querySelector('[name="buyer_' + k + '"]');
        if (input) input.value = '';
      });
      if (remembered) remembered.hidden = true;
      if (rememberBox) rememberBox.checked = false;
      var first = form.querySelector('[name="buyer_name"]');
      if (first) first.focus();
    });
    function rememberDetails() {
      try {
        if (rememberBox && rememberBox.checked) {
          window.localStorage.setItem(REMEMBER_KEY, JSON.stringify({
            name:  (form.querySelector('[name="buyer_name"]') || {}).value || '',
            phone: (form.querySelector('[name="buyer_phone"]') || {}).value || '',
            email: (form.querySelector('[name="buyer_email"]') || {}).value || ''
          }));
        } else {
          window.localStorage.removeItem(REMEMBER_KEY);
        }
      } catch (err) { /* storage unavailable: nothing to remember */ }
    }

    /* Phase 3: WhatsApp enquiries are saved first, then WhatsApp opens (to the dealership side). */
    var channelInput = form.querySelector('[data-enquiry-channel]');
    var lastSubmitter = null;
    form.addEventListener('click', function (e) {
      var b = e.target.closest('button[type="submit"]');
      if (b) lastSubmitter = b;
    });
    function openWhatsApp(url, win) {
      var link = successEl ? successEl.querySelector('[data-success-wa-link]') : null;
      if (link) link.href = url;
      if (win && !win.closed) { win.location.href = url; return; }
      window.location.href = url;                      // phones: opens the WhatsApp app
    }

    /* New pricing phase 4 (0054): the buyer confirms their email with the code we sent (api/leads/confirm.php). */
    function showConfirm(leadId, maskedEmail) {
      var box = successEl ? successEl.querySelector('[data-confirm-box]') : null;
      if (!box || !leadId) return;
      var cForm = box.querySelector('[data-confirm-form]');
      var input = box.querySelector('input[name="code"]');
      var go    = box.querySelector('[data-confirm-go]');
      var again = box.querySelector('[data-confirm-resend]');
      var msg   = box.querySelector('[data-confirm-msg]');
      var mail  = box.querySelector('[data-confirm-email]');
      var token = (form.querySelector('[name="csrf_token"]') || {}).value || '';
      if (mail) mail.textContent = maskedEmail || 'your email address';
      box.hidden = false;
      function say(text, ok) {
        msg.textContent = text;
        msg.classList.toggle('is-ok', !!ok);
        msg.classList.toggle('is-error', !ok);
      }
      function send(action, extra) {
        var body = new FormData();
        body.append('csrf_token', token);
        body.append('action', action);
        body.append('lead_id', String(leadId));
        Object.keys(extra || {}).forEach(function (k) { body.append(k, extra[k]); });
        return fetch('/api/leads/confirm.php', { method: 'POST', body: body, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .catch(function () { return { ok: false, message: 'Connection error. Please try again.' }; });
      }
      cForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var code = (input.value || '').replace(/\D/g, '');
        if (code.length !== 6) { say('The code is the 6 numbers in the email.', false); input.focus(); return; }
        go.disabled = true;
        send('code', { code: code }).then(function (res) {
          go.disabled = false;
          say(res.message || '', res.ok);
          if (res.ok) { cForm.hidden = true; again.hidden = true; }
        });
      });
      again.addEventListener('click', function () {
        again.disabled = true;
        send('resend').then(function (res) {
          say(res.message || '', res.ok);
          setTimeout(function () { again.disabled = false; }, 60000);
        });
      });
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (globalErr) globalErr.hidden = true;
      var submitter = e.submitter || lastSubmitter;
      var viaWhatsApp = !!(submitter && submitter.getAttribute('data-channel') === 'whatsapp');
      if (channelInput) channelInput.value = viaWhatsApp ? 'whatsapp' : 'form';
      if (submitter && !submitter.disabled) {          // the spinner goes on the button that was pressed
        submitBtn = submitter;
        if (!submitBtn.hasAttribute('data-busy-html')) btnHtml = submitBtn.innerHTML;
      }
      form.querySelectorAll('.pub-form-error').forEach(function (el) { el.textContent = ''; });

      var name    = form.querySelector('[name="buyer_name"]');
      var phone   = form.querySelector('[name="buyer_phone"]');
      var email   = form.querySelector('[name="buyer_email"]');
      var consent = form.querySelector('[name="consent_given"]');
      var firstBad = null;

      if (!name || name.value.trim().length < 2) { fieldError(name, 'Please enter your name.'); firstBad = firstBad || name; }
      var digits = phone ? phone.value.replace(/\D/g, '') : '';
      if (digits.length < 9) { fieldError(phone, 'Please enter a valid phone number.'); firstBad = firstBad || phone; }
      if (email && email.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        fieldError(email, 'That email address doesn’t look right.'); firstBad = firstBad || email;
      }
      if (!consent || !consent.checked) {
        var ce = document.getElementById('consentError');
        if (ce) ce.textContent = 'Please accept to send your enquiry.';
        firstBad = firstBad || consent;
      }
      if (firstBad) { firstBad.focus(); return; }

      // On a computer, open the WhatsApp tab now (still inside the click, so it isn't blocked) and point it at
      // the chat once the enquiry is saved. Phones go to the app in this tab instead.
      var waWin = null;
      if (viaWhatsApp && !window.matchMedia('(pointer: coarse)').matches) {
        try { waWin = window.open('', '_blank'); } catch (err) { waWin = null; }
      }

      lock(form);                                  // ONCE-1: blocks re-submit until done
      if (submitBtn) lock(submitBtn, { spinner: true, label: viaWhatsApp ? 'Saving…' : 'Sending…' });

      fetch('/api/leads/submit.php', { method: 'POST', body: new FormData(form) })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res.success) {
            rememberDetails();
            form.hidden = true;
            var waText = successEl ? successEl.querySelector('[data-success-wa]') : null;
            var formText = successEl ? successEl.querySelector('[data-success-form]') : null;
            if (res.whatsapp_url && waText) { waText.hidden = false; if (formText) formText.hidden = true; }
            if (successEl) { successEl.hidden = false; successEl.focus(); }
            if (res.confirm) showConfirm(res.lead_id, res.confirm.email || '');
            showTradeIn(res.trade_in);
            document.querySelectorAll('[data-enquiry-hide-on-success]').forEach(function (el) { el.hidden = true; });
            if (res.whatsapp_url) openWhatsApp(res.whatsapp_url, waWin);
            else if (waWin) waWin.close();
            return;
          }
          if (res.duplicate && res.whatsapp_url) {     // already enquired: still open the chat
            rememberDetails();
            resetBtn();
            showGlobal('You’ve already enquired about this car. Opening WhatsApp…');
            openWhatsApp(res.whatsapp_url, waWin);
            return;
          }
          if (waWin) waWin.close();
          resetBtn();
          if (res.duplicate)      showGlobal('You’ve already enquired about this car — the seller will be in touch shortly.');
          else if (res.stale)     showGlobal('This listing is no longer available (' + (res.car_status || 'sold') + ').');
          else if (res.not_found) showGlobal('This tracking link has expired. Please find the car directly.');
          else                    showGlobal(res.error || 'Something went wrong. Please try again.');
        })
        .catch(function () {
          if (waWin) waWin.close();
          resetBtn();
          showGlobal('Connection error. Please check your internet and try again.');
        });
    });

    // Intent chips (radio group) – nothing to do; native radios.
    // Focus the form from any [data-enquiry-focus] trigger (e.g. sticky mobile bar)
    document.addEventListener('click', function (e) {
      var t = e.target.closest('[data-enquiry-focus]');
      if (!t) return;
      e.preventDefault();
      var card = document.getElementById('enquiry');
      if (card) {
        var navEl = document.querySelector('.pub-nav');
        var top = window.scrollY + card.getBoundingClientRect().top - ((navEl ? navEl.getBoundingClientRect().height : 0) + 12);
        window.scrollTo({ top: Math.max(0, top), behavior: REDUCED.matches ? 'auto' : 'smooth' });
      }
      var first = form.querySelector('input:not([type=hidden])');
      if (first && !form.hidden) setTimeout(function () { first.focus({ preventScroll: true }); }, 450);
    });
  }


  /* ═══════════════════════════════════════════
     11. STICKY CTA (mobile)
     Shows the bar while its target (e.g. the enquiry card) is off screen.
     ═══════════════════════════════════════════ */
  function initStickyCta() {
    var bar = document.querySelector('[data-sticky-cta]');
    if (!bar || !('IntersectionObserver' in window)) return;
    var target = document.querySelector(bar.getAttribute('data-sticky-cta-target'));
    var hero   = document.querySelector(bar.getAttribute('data-sticky-cta-after') || 'null');
    var targetVisible = false, heroVisible = !!hero;

    function sync() {
      var show = !targetVisible && !heroVisible;
      bar.classList.toggle('is-visible', show);
      root.classList.toggle('has-sticky-cta', show);
    }

    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.target === target) targetVisible = en.isIntersecting;
        if (en.target === hero)   heroVisible   = en.isIntersecting;
      });
      sync();
    }, { threshold: 0.05 });

    if (target) io.observe(target);
    if (hero) io.observe(hero);
  }


  /* ═══════════════════════════════════════════
     12. SECTION NAV + SCROLLSPY  (car detail)
     FIX (v3.1): the previous version called
     link.scrollIntoView({block:'nearest'}) every time a section became
     current. .cd-subnav is a sticky horizontal scroller, so that call
     also scrolled the DOCUMENT — and because html has
     scroll-behavior:smooth, each observer callback started a new
     animation that fought the user's own scroll. Result: clicking a
     section scrolled past it and snapped back, and plain wheel/touch
     scrolling stalled around the nav.
     Now: the strip is scrolled horizontally by hand (scrollLeft only,
     never scrollIntoView), clicks are handled here with an offset that
     clears both sticky bars, and the observer is muted while a
     programmatic scroll is running.
     ═══════════════════════════════════════════ */
  /* Scroll a horizontal strip so `el` is visible — without ever
     touching the page's own scroll position. */
  function keepInViewX(container, el) {
    if (!container || !el) return;
    if (container.scrollWidth <= container.clientWidth + 1) return;
    var cRect = container.getBoundingClientRect();
    var eRect = el.getBoundingClientRect();
    var pad = 16;
    var delta = 0;
    if (eRect.left < cRect.left + pad)        delta = eRect.left - cRect.left - pad;
    else if (eRect.right > cRect.right - pad) delta = eRect.right - cRect.right + pad;
    if (!delta) return;
    if (container.scrollBy) container.scrollBy({ left: delta, behavior: REDUCED.matches ? 'auto' : 'smooth' });
    else container.scrollLeft += delta;
  }

  function stickyOffset() {
    var nav = document.querySelector('.pub-nav');
    var sub = document.querySelector('[data-scrollspy]');
    var navH = nav ? nav.getBoundingClientRect().height : 0;
    var subH = 0;
    if (sub && getComputedStyle(sub).position === 'sticky') subH = sub.getBoundingClientRect().height;
    return navH + subH + 10;
  }

  function initScrollspy() {
    var spy = document.querySelector('[data-scrollspy]');
    if (!spy) return;

    var links = Array.prototype.slice.call(spy.querySelectorAll('a[href^="#"]'));
    if (!links.length) return;

    var map = {};
    links.forEach(function (a) {
      var s = document.getElementById(a.getAttribute('href').slice(1));
      if (s) map[s.id] = a;
    });

    var muted = false, muteTimer = null;

    function setCurrent(id, scrollStrip) {
      links.forEach(function (a) { a.removeAttribute('aria-current'); });
      var a = map[id];
      if (!a) return;
      a.setAttribute('aria-current', 'true');
      if (scrollStrip) keepInViewX(spy, a);
    }

    /* Click: one controlled scroll, observer muted until it settles. */
    spy.addEventListener('click', function (e) {
      var a = e.target.closest('a[href^="#"]');
      if (!a) return;
      var id = a.getAttribute('href').slice(1);
      var section = document.getElementById(id);
      if (!section) return;

      e.preventDefault();
      muted = true;
      clearTimeout(muteTimer);
      setCurrent(id, true);

      var top = Math.max(0, window.scrollY + section.getBoundingClientRect().top - stickyOffset());
      window.scrollTo({ top: top, behavior: REDUCED.matches ? 'auto' : 'smooth' });

      if (history.replaceState) history.replaceState(null, '', '#' + id);

      // Un-mute once the scroll has settled (scrollend where supported).
      var done = function () { muted = false; window.removeEventListener('scrollend', done); };
      if ('onscrollend' in window) {
        window.addEventListener('scrollend', done, { once: true });
        muteTimer = setTimeout(done, 1200);          // safety net
      } else {
        muteTimer = setTimeout(done, 700);
      }
    });

    if (!('IntersectionObserver' in window)) return;

    var io = new IntersectionObserver(function (entries) {
      if (muted) return;
      // Pick the entry closest to the top of the reading area.
      var best = null;
      entries.forEach(function (en) {
        if (!en.isIntersecting) return;
        if (!best || en.boundingClientRect.top < best.boundingClientRect.top) best = en;
      });
      if (best) setCurrent(best.target.id, true);
    }, { rootMargin: '-35% 0px -55% 0px', threshold: 0 });

    Object.keys(map).forEach(function (id) { io.observe(document.getElementById(id)); });

    // Deep link (/…/#finance): land below the sticky bars.
    if (location.hash && map[location.hash.slice(1)]) {
      var id = location.hash.slice(1);
      setTimeout(function () {
        var section = document.getElementById(id);
        if (!section) return;
        window.scrollTo({ top: Math.max(0, window.scrollY + section.getBoundingClientRect().top - stickyOffset()), behavior: 'auto' });
        setCurrent(id, true);
      }, 60);
    }
  }



  initLightbox();
  initCarousels();
  initEnquiryForm();
  initStickyCta();
  initScrollspy();

})();
