/**
 * SalesDesk — counts a visit to a broker's desk (new pricing, phase 3, 0053).
 * On the desk's own pages <body data-desk-visit="{desk id}"> (views/layout-public.php). Reported once per page, after
 * it has loaded; the answer is never used. See api/salesdesks/visit.php and includes/desk_visits.php.
 */
(function () {
  'use strict';
  var desk = document.body && document.body.getAttribute('data-desk-visit');
  if (!desk || !/^\d+$/.test(desk) || !window.fetch) {
    return;
  }
  var send = function () {
    var body = new URLSearchParams();
    body.append('desk', desk);
    body.append('from', window.sdArrivedFrom || '');   // 0074: where visits come from (car-activity.js)
    fetch('/api/salesdesks/visit.php', {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: body
    }).catch(function () {});
  };
  if (document.readyState === 'complete') {
    send();
  } else {
    window.addEventListener('load', send, { once: true });
  }
})();
