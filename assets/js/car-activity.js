/**
 * SalesDesk — counts what buyers do, as totals (0074). See includes/analytics.php and api/cars/activity.php.
 * On every public page once 0074 has run (views/layout-public.php):
 *   - cars that were really on screen (half the card, for a second) in any list of cards (.vc[data-car-id]);
 *   - a car page opened: <body data-car-view="{car id}" data-car-desk="{desk id or 0}">;
 *   - taps on WhatsApp, Enquire, Share, Save and the photos;
 *   - an arrival on any page, and which outside site it came from (only its name, never the address of the page).
 * Nothing is stored in the browser and the answer is never used.
 */
(function () {
  'use strict';
  if (!window.fetch || !window.URLSearchParams) return;

  var body   = document.body;
  var carId  = body.getAttribute('data-car-view') || '';
  var deskId = body.getAttribute('data-car-desk') || '0';

  function arrivedFrom() {
    var via = new URLSearchParams(location.search).get('via');
    if (via && /^[a-z]{1,12}$/.test(via)) return via;
    if (!document.referrer) return '';
    try {
      var host = new URL(document.referrer).hostname;
      return host === location.hostname ? 'internal' : host;
    } catch (err) { return ''; }
  }
  var from = arrivedFrom();
  window.sdArrivedFrom = from;   // desk-visit.js sends it too

  function send(fields) {
    fetch('/api/cars/activity.php', {
      method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: new URLSearchParams(fields)
    }).catch(function () {});
  }

  /* ── The page itself: a car opened, or an arrival from another site ── */
  function opened() {
    if (carId) send({ view: carId, desk: deskId, from: from });
    else if (from !== 'internal' && !body.hasAttribute('data-desk-visit')) send({ from: from });   // 0078: '' too, a visit to SalesDesk
  }
  if (document.readyState === 'complete') opened();
  else window.addEventListener('load', opened, { once: true });

  /* ── Cars shown in lists ── */
  function cardKey(card) {
    var link = card.querySelector('a.vc__link');
    var m = link && /^\/cars-for-sale\/([a-z0-9][a-z0-9\-]*)\/[^/]+\//.exec(link.getAttribute('href') || '');
    var id = card.getAttribute('data-car-id');
    return id && id !== '0' ? { id: id, slug: m && m[1] !== 'car' ? m[1] : '' } : null;
  }
  var sent = {}, queue = [], timer = null;
  function flush() {
    clearTimeout(timer); timer = null;
    while (queue.length) send({ shown: queue.splice(0, 50).join(',') });
  }
  function seen(card) {
    var k = cardKey(card);
    if (!k) return;
    var key = k.id + ':' + k.slug;
    if (sent[key]) return;
    sent[key] = true;
    queue.push(key);
    if (!timer) timer = setTimeout(flush, 4000);   // a few cars at a time, not a request each
  }
  if ('IntersectionObserver' in window) {
    var waiting = new Map();
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        var card = en.target;
        if (en.isIntersecting && !waiting.has(card)) {
          waiting.set(card, setTimeout(function () { io.unobserve(card); waiting.delete(card); seen(card); }, 1000));
        } else if (!en.isIntersecting && waiting.has(card)) {
          clearTimeout(waiting.get(card)); waiting.delete(card);
        }
      });
    }, { threshold: 0.5 });
    var watch = function (root) {
      (root.querySelectorAll ? root.querySelectorAll('.vc[data-car-id]') : []).forEach(function (c) { io.observe(c); });
    };
    watch(document);
    new MutationObserver(function (list) {   // cards added later (Pick up where you left off, filters)
      list.forEach(function (m) {
        m.addedNodes.forEach(function (n) {
          if (n.nodeType !== 1) return;
          if (n.matches('.vc[data-car-id]')) io.observe(n);
          watch(n);
        });
      });
    }).observe(body, { childList: true, subtree: true });
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') flush(); });
    window.addEventListener('pagehide', flush);
  }

  /* ── Taps ── (capture: before the buttons' own scripts change them) */
  var done = {};
  function act(what, id, desk) {
    var f = { act: what, car: id };
    if (desk.slug) f.slug = desk.slug; else f.desk = desk.id || '0';
    var key = what + id;
    if (done[key]) return;
    done[key] = true;
    send(f);
  }
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('button, a, [data-lightbox-open]');
    if (!t) return;
    var here = { id: deskId };
    if (t.hasAttribute('data-wishlist')) {
      if (t.getAttribute('aria-pressed') === 'true') return;   // taking it off the list
      var card = t.closest('.vc[data-car-id]');
      var k = card && cardKey(card);
      if (k) act('saves', k.id, { slug: k.slug });
      else if (carId) act('saves', carId, here);
      return;
    }
    if (!carId) return;
    if (t.hasAttribute('data-share-open')) act('shares', carId, here);
    else if (t.hasAttribute('data-lightbox-open')) act('photos', carId, here);
    else if (t.getAttribute('data-channel') === 'whatsapp' || (t.hasAttribute('data-enquiry-focus') && t.classList.contains('pub-btn-whatsapp'))) act('whatsapp', carId, here);
    else if (t.getAttribute('data-channel') === 'form' || t.hasAttribute('data-enquiry-focus')) act('enquire', carId, here);
  }, true);
})();
