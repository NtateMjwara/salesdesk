/**
 * SalesDesk — reports a visit through a broker: to their desk (new pricing, phase 3, 0053), or to any page opened with
 * their ?ref= code (0081, the broker who brought the buyer).
 * On the desk's own pages <body data-desk-visit="{desk id}"> (views/layout-public.php). Reported once per page, as
 * soon as it's ready; the answer is never used. See api/salesdesks/visit.php, includes/desk_visits.php and
 * includes/broker_memory.php.
 */
(function () {
  'use strict';
  var desk = (document.body && document.body.getAttribute('data-desk-visit')) || '';
  var ref = new URLSearchParams(location.search).get('ref') || '';
  if (!/^\d+$/.test(desk)) desk = '';
  if (!/^[a-f0-9]{32}$/i.test(ref)) ref = '';
  if ((!desk && !ref) || !window.fetch) {
    return;
  }
  // How they arrived: worked out by car-activity.js (0074), or here when that isn't on the page.
  function arrivedFrom() {
    if (typeof window.sdArrivedFrom === 'string') return window.sdArrivedFrom;
    if (!document.referrer) return '';
    try {
      var host = new URL(document.referrer).hostname;
      return host === location.hostname ? 'internal' : host;
    } catch (err) { return ''; }
  }
  var send = function () {
    var body = new URLSearchParams();
    if (desk) body.append('desk', desk);
    if (ref) body.append('ref', ref);
    body.append('from', arrivedFrom());
    fetch('/api/salesdesks/visit.php', {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: body
    }).catch(function () {});
  };
  // As soon as the page is ready, not once every photo is in: a buyer who taps on straight away still counts.
  if (document.readyState === 'complete') {
    send();
  } else {
    document.addEventListener('DOMContentLoaded', send, { once: true });
  }
})();
