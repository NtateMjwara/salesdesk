# Speed audit, priority 3 (branch `claude/perf-p3`, 4 Dec 2026)

Built on `claude/perf-p2`: upload that branch first. **One migration: 0044** (changes nothing on the live database).

## Upload (same paths from the site root)

**New files**
| File | What it is |
|---|---|
| `api/csp-report.php` | Browsers report anything the security policy blocks here; one line goes to the PHP error log |
| `assets/js/auth-pages.js` | Sign-in, sign-up, reset password: show password, password rules, find your dealership, desk address check, address dropdowns |
| `assets/js/notifications.js`, `assets/css/notifications.css` | Notifications page |
| `assets/js/admin-database.js`, `assets/css/admin-database.css`, `assets/css/admin-database-login.css` | Admin → Database tool |
| `assets/css/exec-guard.css` | The sales exec "pending / suspended" page |
| `db/0044_vehicle_detail_columns.sql` | Migration 0044 |

**Changed**
| File | What changed |
|---|---|
| `includes/security.php` | **Strict security policy**: no inline scripts or styles allowed, no outside scripts; HTTPS-only header (HSTS) |
| `.htaccess` | Versioned images and car photos cached for a year |
| `auth/login.php`, `auth/register.php`, `auth/reset_password.php`, `auth/verify_email.php`, `views/layout-auth.php`, `assets/css/auth.css`, `assets/js/global.js` | No inline code; small text raised to 12 px |
| `app/notifications.php` | No inline code; page numbers use the portal's pager |
| `app/dealer/analytics.php`, `app/exec/analytics.php`, `assets/css/analytics.css`, `assets/js/app.js` | Chart bars sized without inline styles |
| `includes/exec_guard.php` | No inline styles |
| `app/admin/database.php` | No inline code, no Google Fonts; **fixed**: the overview page crashed |
| `app/dealer/import-website.php` | Retired page reduced to its redirect |
| `views/layout-public.php`, `cars-for-sale/index.php` | Share images always a full address; Cars for sale's default share image fixed |
| `cars-for-sale/index.php`, `broker/index.php`, `views/partials/desk-card.php` | "Previous page" / "Next page" links named for screen readers |
| `includes/migrations.php` | 0044 listed in Admin → Database updates |
| `CLAUDE.md`, `docs/architecture.md`, `docs/decision-log.md`, `docs/open-items.md` | What changed and why |
| `FILEPATHS-perf-p3.md` | This file |

## Delete on the server
```
assets/js/home1.js
assets/js/dealer-search.js
assets/img/favicon.png
assets/img/icon.png
assets/img/icon1.png
assets/img/logo.png
assets/img/logo1.png
assets/img/logo-icon.png
assets/img/logo-mark.png
assets/img/jpg
app/visitor/visitor.php
app/visitor/app
api/dealers/app
api/salesdesks/app
cars-for-sale/car-detail/app
desks/app
```
(then the empty `app/visitor/` folder). Nothing uses any of them. The brand pack in `assets/img/brand/` stays.

## After uploading
1. **Admin → Database updates → run 0044.** On the live site it finds everything already there and changes nothing;
   it's for databases built from the code.
2. Click through the site once: sign in, sign up (a step or two), reset password, Notifications, Analytics, Admin →
   Database. Everything should look and work as before.
3. **If something on a page stops working** (a button does nothing, a part loses its styling): check cPanel →
   Errors (or the PHP error log) for lines starting `[SalesDesk CSP]`, which name the page; send me that line. While
   I fix it, you can put the old, looser policy back by adding this line to `includes/config.php` on the server:
   `define('SD_CSP_STRICT', false);` (remove it again once fixed).
4. The site now tells browsers to use HTTPS only, for a year. Keep the SSL certificate renewing (cPanel AutoSSL);
   subdomains (mail, cPanel) aren't affected.
