# Speed audit, priority 2 (branch `claude/perf-p2`, 4 Dec 2026)

Built on `claude/perf-p1`: upload that branch first. **No migration. Nothing to delete.**

## Upload (same paths from the site root)

**New files**
| File | What it is |
|---|---|
| `assets/fonts/site/` (whole folder: 14 `.woff2` files + `OFL.txt`) | The site's fonts (DM Sans, Sora, Fraunces, DM Mono), self-hosted instead of Google Fonts |
| `assets/css/fonts.css` | The fonts for public and sign-in pages |
| `assets/css/fonts-app.css` | The fonts for the portal |
| `assets/js/share.js` | Share sheet, out of public.js (only pages with a Share button load it) |
| `assets/js/finance.js` | Finance widgets, out of public.js (homepage and car page) |
| `assets/js/car-request.js` | "Tell us what you want" form, out of public.js (pages that show it) |
| `includes/schema.php` | Which tables and columns exist, remembered for 10 minutes |
| `includes/inventory_list.php` | Dealer and exec Cars lists: pages of 48 |

**Changed**
| File | What changed |
|---|---|
| `includes/assets.php` | `sdCssBundle()`: each layout's stylesheets go out as one file |
| `views/layout-public.php`, `views/layout-auth.php`, `views/layout-app.php` | One CSS bundle each, self-hosted fonts (no Google), feature scripts only where used |
| `index.php`, `desks/index.php`, `cars-for-sale/car-detail/index.php` | The page's own stylesheets as one file |
| `assets/js/public.js` | Share, finance, car requests moved out; saved cars only checked for returning visitors |
| `includes/visitor.php` | `sdVisitorPeek()`: no database row or cookie for a first visit; "last seen" written at most every 15 minutes |
| `views/partials/public-nav-state.php`, `cars-for-sale/index.php`, `broker/index.php`, `broker/404.php`, `how-it-works/brokers.php`, `how-it-works/dealers.php`, `how-it-works/sales-exec.php`, `account/wishlist/index.php`, `account/recently-viewed/index.php`, `api/visitor/activity.php` | Use `sdVisitorPeek()` |
| `app/dealer/inventory.php`, `app/exec/inventory.php`, `views/partials/cars/car-grid.php` | 48 cars a page with page numbers; one form for all the card menus |
| `includes/exec_guard.php` | Self-hosted fonts |
| `includes/migrations.php`, `app/admin/migrations.php`, `app/admin/database.php` | Running a migration or the Database tool refreshes the remembered tables at once |
| `includes/billing.php`, `business.php`, `buyer_mail.php`, `car_listing.php`, `car_requests.php`, `credit.php`, `crm.php`, `cron.php`, `dealer_context.php`, `enquiry.php`, `entitlements.php`, `exec_placement.php`, `functions.php`, `imports.php`, `invoicing.php`, `money_controls.php`, `motus_weekly.php`, `network_dashboard.php`, `org_membership.php`, `plan_grace.php`, `popia.php`, `principal_controls.php`, `push_earnings.php`, `pushes.php`, `reach.php`, `stitch.php`, `stock_digest.php`, `superadmin.php`, `vehicle_vocab.php`, `vip_network.php`, `westvaal.php` (all in `includes/`), `sitemap/includes/sitemap-functions.php` | Readiness checks use `includes/schema.php` instead of asking the database on every page |
| `.gitignore` | Ignores the generated CSS bundles |
| `CLAUDE.md`, `docs/architecture.md`, `docs/decision-log.md`, `docs/open-items.md`, `docs/ux/public-design-system.md`, `docs/decisions/public-ux-system.md` | The changes, before/after numbers, what's left for P3 |
| `FILEPATHS-perf-p2.md` | This file |

## Delete on the server
Nothing.

## After uploading
1. Open the homepage, a car page, sign-in and your portal once each. The first visit to each kind of page writes its
   CSS bundle into `assets/css/` (files named `_bundle-…css`). Check that folder: if no `_bundle-` files appear, the
   folder isn't writable by PHP; pages still work (they fall back to the separate stylesheets) but tell me, or set
   `assets/css/` to 755 owned by your cPanel user.
2. Never upload or edit `_bundle-…css` files; they are rebuilt automatically whenever a stylesheet changes.
3. The fonts should look exactly as before (same families, from your own server now). In the browser's developer
   tools → Network, no request should go to `fonts.googleapis.com` or `fonts.gstatic.com` (except on Admin →
   Database, which moves in P3).
4. Dealer and exec Cars: 48 cars a page with page numbers at the bottom; Pause, Resume and Mark as sold work as before.
5. If you ever change the database by hand (phpMyAdmin), a feature that depends on the change can take up to 10
   minutes to notice. Migrations run from Admin → Database updates take effect at once.
