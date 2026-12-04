/**
 * SalesDesk — Notifications page (app/notifications.php)
 * Moved out of the page's inline <script> for the strict CSP (Dec 2026 speed audit, P3). Same behaviour:
 * "Mark all read" clears the unread look without a reload; page 1 marks everything read when it opens.
 * The CSRF header is added to same-site fetches by global.js.
 */
(function () {
  'use strict';
  function markRead() {
    return fetch('/api/notifications/mark-read.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }
    }).then(function (r) { return r.json(); });
  }

  var btn = document.getElementById('markAllReadBtn');
  if (btn) {
    btn.addEventListener('click', function () {
      markRead().then(function (data) {
        if (!data || !data.success) return;
        document.querySelectorAll('.notif-unread').forEach(function (row) {
          row.classList.remove('notif-unread');
          var dot = row.querySelector('.notif-dot');
          if (dot) dot.remove();
        });
        var badge = document.querySelector('.notif-badge');
        if (badge) badge.remove();
      }).catch(function () { /* the next load shows the right state */ });
    });
  }

  // Page 1 only, so paging through older notifications doesn't change what's unread.
  if (document.querySelector('[data-mark-read-on-load]')) {
    markRead().catch(function () {});
  }
})();
