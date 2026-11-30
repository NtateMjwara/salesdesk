# Cars for sale on phones, "Back" link, and the caching fix — files (30 Nov 2026)

Upload each file to the same path on the server. No migration, no setup.

| File | Change |
|---|---|
| `includes/functions.php` | **Caching:** public pages are no longer kept by browsers for 5 minutes; every visit checks for the newest version |
| `index.php` | **Caching:** homepage styles get a content-hash address, so a change shows at once (this is why the homepage looked unchanged) |
| `cars-for-sale/car-detail/index.php` | **Caching:** same for the car page's styles |
| `broker/404.php` | **Caching:** same for the "page not found" page |
| `views/layout-auth.php` | **Caching:** same for the sign-in and registration pages |
| `views/layout-public.php` | Breadcrumb "Back" link (pages switch it on) |
| `assets/css/public-shell.css` | Styles for "Back" |
| `assets/js/public.js` | "Back" goes back within SalesDesk, otherwise up one level |
| `cars-for-sale/index.php` | "Back" switched on; "30 cars from verified dealerships" spacing fixed |
| `CLAUDE.md`, `docs/…` | Notes (not needed on the server) |

After uploading: nothing to clear on the server. If the site sits behind Cloudflare (or a host page cache such as
LiteSpeed Cache), purge it once; after that, new uploads show up straight away.
