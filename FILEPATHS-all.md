# Everything since main, in one upload (1 Dec 2026)

**This zip replaces the three earlier ones** (push-copy, public-refine, public-refine-2): upload all 50 files,
each to the same path from the site root. No migration.

Why: the live homepage still shows "All 1,412 cars" (comma, plain link), so the new `index.php` never reached the
server, while the new hero widget did. Uploading everything in one go makes sure no file is missed.

| # | File |
|---|---|
| 1 | `CLAUDE.md` |
| 2 | `app/admin/stitch.php` |
| 3 | `assets/css/auth.css` |
| 4 | `assets/css/browse.css` |
| 5 | `assets/css/cookie-consent.css` **(new)** |
| 6 | `assets/css/finance-calculator.css` **(new)** |
| 7 | `assets/css/global.css` |
| 8 | `assets/css/hero-search.css` |
| 9 | `assets/css/home.css` |
| 10 | `assets/css/how-it-works-brokers.css` **(new)** |
| 11 | `assets/css/how-it-works-dealers.css` **(new)** |
| 12 | `assets/css/public-shell.css` |
| 13 | `assets/css/public.css` |
| 14 | `assets/js/auth-loading.js` **(new)** |
| 15 | `assets/js/cookie-consent.js` **(new)** |
| 16 | `assets/js/finance-calculator.js` **(new)** |
| 17 | `assets/js/home.js` |
| 18 | `assets/js/how-it-works-brokers.js` **(new)** |
| 19 | `assets/js/public-nav.js` |
| 20 | `broker/index.php` |
| 21 | `cars-for-sale/car-detail/index.php` |
| 22 | `cars-for-sale/index.php` |
| 23 | `desks/index.php` |
| 24 | `desks/org.php` |
| 25 | `docs/README.md` |
| 26 | `docs/decisions/buyer-experience.md` |
| 27 | `docs/decisions/paid-distribution.md` |
| 28 | `docs/decisions/payments-stitch.md` |
| 29 | `docs/decisions/public-ux-system.md` |
| 30 | `docs/ux/public-design-system.md` **(new)** |
| 31 | `how-it-works/brokers.php` |
| 32 | `how-it-works/dealers.php` |
| 33 | `how-it-works/sales-exec.php` |
| 34 | `includes/exec_guard.php` |
| 35 | `includes/functions.php` |
| 36 | `includes/pricing.php` |
| 37 | `includes/vehicle_taxonomy.php` **(new)** |
| 38 | `index.php` |
| 39 | `pricing.php` |
| 40 | `sitemap/static.php` |
| 41 | `tools/finance-calculator/index.php` |
| 42 | `views/layout-app.php` |
| 43 | `views/layout-auth.php` |
| 44 | `views/layout-public.php` |
| 45 | `views/partials/cookie-consent-banner.php` |
| 46 | `views/partials/dealer-network-dashboard.php` |
| 47 | `views/partials/filter-fields.php` **(new)** |
| 48 | `views/partials/hero-search-widget.php` |
| 49 | `views/partials/public-header.php` **(new)** |
| 50 | `views/partials/public-nav-state.php` **(new)** |

## Check after uploading (hard-refresh)
1. Homepage: "All 1 412 cars →" is a pill and the live count reads "1 412 cars live right now" (space, not comma).
2. Homepage hero: scrolling over the search card scrolls the page; open "More filters" and the card scrolls inside, the hero keeps its height.
3. /auth/login has the site header and no logo in the card.
4. /pricing and /how-it-works/brokers have the same header as the homepage; menus open on click.
5. Admin → Stitch shows times two hours later than before (South African time).
6. Ticking "Offered" on Elite (when you launch) switches on the push copy on /pricing and how-it-works.
