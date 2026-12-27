/**
 * My SalesDesk, private sellers phase 3 (0073): Messages and My cars.
 *   [data-autosubmit]          the sold checklist saves as soon as a box is ticked (its Save button is hidden)
 *   .pmsg                      an open conversation scrolls to its latest message
 */
(function () {
  'use strict';

  document.querySelectorAll('form[data-autosubmit]').forEach(function (form) {
    var btn = form.querySelector('[data-autosubmit-button]');
    if (btn) btn.hidden = true;
    form.addEventListener('change', function (e) {
      if (e.target && e.target.type === 'checkbox') {
        if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();
      }
    });
  });

  var list = document.querySelector('.pmsg .pmsg__list');
  if (list) {
    list.scrollTop = list.scrollHeight;
    if (window.location.hash.indexOf('#car-') !== 0) {
      var box = list.closest('.pmsg');
      if (box && box.scrollIntoView) box.scrollIntoView({ block: 'nearest' });
    }
  }
})();
