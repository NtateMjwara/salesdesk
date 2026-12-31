/**
 * SalesDesk — a car photo that doesn't load shows "Photo coming soon" instead of the browser's broken-picture icon
 * (0086, docs/decisions/photo-links.md). Loaded by the public and portal layouts.
 *
 * Car photos come from the dealer groups' own servers, so one can stop working at any time; the hourly photo links job
 * repairs it. Covers photos on the page, photos that failed before this script ran, and ones added later (galleries).
 */
(function () {
  'use strict';

  var FALLBACK = '/assets/img/photo-coming-soon.svg';

  /** A car photo: from another server, or uploaded to /uploads/cars/. Logos and icons of our own are left alone. */
  function isCarPhoto(img) {
    var src = img.currentSrc || img.src || '';
    if (!/^https?:/.test(src) || src.indexOf(FALLBACK) !== -1) return false;
    var url;
    try { url = new URL(src); } catch (e) { return false; }
    return url.origin !== window.location.origin || url.pathname.indexOf('/uploads/cars/') === 0;
  }

  function replace(img) {
    if (!isCarPhoto(img)) return;
    img.removeAttribute('srcset');
    img.src = FALLBACK;
    img.classList.add('is-photo-missing');
  }

  // "error" doesn't bubble, so listen on the way down.
  document.addEventListener('error', function (e) {
    if (e.target && e.target.tagName === 'IMG') replace(e.target);
  }, true);

  // Photos that had already failed when this script started.
  Array.prototype.forEach.call(document.images, function (img) {
    if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) replace(img);
  });
})();
