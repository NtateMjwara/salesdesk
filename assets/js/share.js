/**
 * SalesDesk — Share sheet  (assets/js/share.js)
 * [data-share-open] / [data-share-copy] / [data-share-close] and the #shareOverlay sheet in layout-public.php.
 * Split out of public.js in the Dec 2026 speed audit (finding 8): views/layout-public.php loads this file only on
 * pages whose HTML has the markup below. Needs public.js first (window.sdToast, window.sdFmt).
 */
(function () {
  'use strict';

  var root = document.documentElement;

  /* ═══════════════════════════════════════════
     SHARE
     ═══════════════════════════════════════════ */
  var shareOverlay = document.getElementById('shareOverlay');
  var shareOpener  = null;

  window.openShareSheet = function (opener) {
    if (!shareOverlay) return;
    shareOpener = opener || document.activeElement;
    shareOverlay.classList.add('open');
    root.classList.add('pub-scroll-lock');
    var first = shareOverlay.querySelector('a, button');
    if (first) setTimeout(function () { first.focus(); }, 60);
  };

  window.closeShareSheet = function () {
    if (!shareOverlay || !shareOverlay.classList.contains('open')) return;
    shareOverlay.classList.remove('open');
    root.classList.remove('pub-scroll-lock');
    if (shareOpener && shareOpener.focus) shareOpener.focus();
  };

  window.copyShareUrl = function (triggerEl) {
    var input = document.getElementById('shareUrlInput');
    if (!input) return;
    function done() {
      var t = triggerEl || document.querySelector('[data-share-copy]');
      if (t) {
        t.classList.add('is-copied');
        setTimeout(function () { t.classList.remove('is-copied'); }, 1800);
      }
      window.sdToast('Link copied', { icon: 'fa-link' });
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(input.value).then(done).catch(function () { input.select(); document.execCommand('copy'); done(); });
    } else {
      input.select(); document.execCommand('copy'); done();
    }
  };

  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-share-open], [data-share-copy], [data-share-close]');
    if (!el) return;
    e.preventDefault();

    if (el.hasAttribute('data-share-open')) {
      // Native share sheet on devices that have one (mostly mobile)
      var input = document.getElementById('shareUrlInput');
      var title = document.getElementById('shareSheetTitle');
      var coarse = window.matchMedia('(pointer: coarse)').matches;
      if (coarse && navigator.share && input) {
        navigator.share({ title: document.title, text: title ? title.nextElementSibling.textContent : '', url: input.value })
          .catch(function () { /* user cancelled */ });
      } else {
        window.openShareSheet(el);
      }
    }
    if (el.hasAttribute('data-share-copy'))  window.copyShareUrl(el);
    if (el.hasAttribute('data-share-close')) window.closeShareSheet();
  });

  if (shareOverlay) {
    shareOverlay.addEventListener('click', function (e) { if (e.target === shareOverlay) window.closeShareSheet(); });
  }


  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && shareOverlay && shareOverlay.classList.contains('open')) window.closeShareSheet();
  });

})();
