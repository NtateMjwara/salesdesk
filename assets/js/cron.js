/* SalesDesk: Admin → Scheduled jobs. Loaded by app/admin/cron.php only while a job is running in the
   background: reloads the page every 20 seconds so its progress and result appear, then stops (the page
   no longer loads this file once nothing is running). */
(function () {
  'use strict';
  if (!document.querySelector('[data-cj-running]')) { return; }
  function tick() {
    // Don't reload while someone is reading an open log.
    if (document.querySelector('.cj-log[open]')) { window.setTimeout(tick, 20000); return; }
    window.location.replace(window.location.pathname + window.location.hash);
  }
  window.setTimeout(tick, 20000);
})();
