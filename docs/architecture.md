# SalesDesk — architecture notes

A map for finding your way around, compiled from the code as of 28 Nov 2026. When a file and this note disagree,
the file is right. Fix the note.

## Request flow

1. Apache + `.htaccess` (web root). Rule order matters:
   security → external redirects (legacy `/c/` → `/cars-for-sale/`, strip `index.php`, strip `.php` on GET/HEAD
   except `/api/`, drop trailing slash on pages) → real files/dirs pass through → named routes (sitemaps, car detail)
   → extensionless `{page}` → `{page}.php` → reserved top-level words 404 → `/{desk-slug}/` catch-all
   (`broker/index.php`).
2. POST/PUT/DELETE are **never** redirected (the browser would drop the form body).
3. `MultiViews` must stay off.
4. Reserved desk slugs: `SD_RESERVED_DESK_SLUGS` / `sdIsReservedDeskSlug()` in `includes/functions.php`. Keep it in step
   with the reserved-words rule in `.htaccess`.

Route shapes:

```
/cars-for-sale/                         browse
/cars-for-sale/car/{car-slug}/          platform-attributed car detail
/cars-for-sale/{desk-slug}/{car-slug}/  desk-attributed car detail (?ref= kept; who brought the buyer: decisions/broker-memory.md)
/desks/  /desks/{org-slug}/  /desks/independent/   directory + business hubs
/{desk-slug}/                           broker storefront (catch-all, last)
/pricing                                retired 9 Dec 2026: redirects to /how-it-works/brokers or /dealers
/sitemap.xml, /sitemap-*.xml            sitemap/*.php
```

## A typical portal page

```php
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/dealer_context.php';   // or exec_guard.php, superadmin.php …

applyCachePolicy('auth');
$ws = requireDealerWorkspace();                      // or requireLogin(); requireRole('broker');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    [$ok, $msg] = sdSomething(...);                  // logic lives in includes/
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect('/app/dealer/page');
}

$pageTitle = '…';
ob_start();
// … markup …
// then the page hands its buffer to views/layout-app.php (role-based nav, workspace banner, group switcher)
```

`Database::getInstance()` returns a PDO singleton (exceptions on, assoc fetch, real prepares, collation pinned to
utf8mb4_unicode_ci).

## Logged-in UI (UX campaign, `ux/brief.md`)

`views/layout-app.php` is the shell: a left sidebar on desktop (≥ 1024 px), a top bar plus a bottom tab bar and a
"More" sheet below that. Navigation per role: `includes/app_nav.php` (`sdAppNav()`, `sdNavItemActive()`). Design
system: `assets/css/tokens.css` (type scale, tap size, shell sizes), `assets/css/app-shell.css`, `assets/css/ui.css`,
`includes/ui.php` (`sdUi*` components) and `assets/js/app.js` (sheets, filters, confirm, toasts; everything works without
JavaScript). Success messages show as a toast, errors inline. Live reference: `/app/admin/ui-kit`.

Page-specific styles load through `$pageStyles` (and scripts through `$pageScripts`) only on their page: `today.css`,
`crm.css` (leads), `cars.css`, `car-upload.css` + `car-upload.js`, `team.css`, `settings.css`, `analytics.css`; for
brokers `broker-today.css`, `broker-market.css` + `broker-inventory.js`, `broker-leads.css`, `broker-earnings.css`,
`networks.css`, `plans.css`, `broker-settings.js`. The broker "What's new" feed is `includes/broker_today.php`
(`sdBrokerFeed()`, read-only).
`dealer.css` still loads for dealer and exec roles until the remaining older pages (Analytics, Import, Invitations)
are redone. Grids that hold one-line rows use `minmax(0, 1fr)` columns so long titles shorten with "…" instead of
widening the page.

## includes/ modules (main ones)

| Module | Responsibility |
|---|---|
| `config.php` | Constants. The template is in the repo; the real one is server-only. |
| `database.php` | PDO singleton |
| `security.php`, `session.php`, `csrf.php` | Headers and cache policy, sessions, CSRF |
| `functions.php` | Shared helpers: `redirect()`, `writeAuditLog()`, reserved slugs … |
| `authentication.php` (in `auth/`) | Registration wizard, login, rate limiting |
| `dealer_context.php` | `requireDealerWorkspace()`, workspace modes, group mode, switcher |
| `principal_controls.php` | Delegation grants, deal confirm/dispute, staff-changes feed |
| `superadmin.php` | `isSuperadmin()`, `requireSuperadmin()`, step-up codes |
| `admin_scope.php` | Admin scoping SQL, schema health (`adminSchemaProblems()`) |
| `user_admin.php` | Users page, bulk actions (`UA_BULK_ACTIONS`) |
| `entitlements.php` | Plans, limits, `entitlement()`, `canDo()`, `sdPlanChangedRecheck()` |
| `business.php` | Business orgs: ensure/sync from dealership, attach/detach (Enterprise), owner |
| `org_membership.php` | Networks: apply, invite, review (`sdNetworkReview` is the only place review rules live) |
| `billing.php` | PayFast checkout, ITN, cancel, lapse |
| `invoicing.php` | Enterprise invoices (EFT) |
| `plan_grace.php` | 7-day downgrade windows, parked cars, paused dealership listings |
| `vip_network.php` | Network-only stock, network bonus (`sdNetworkPerkSummaries()` for lists) |
| `car_thumbs.php` | 640 px WebP card copies of hand-uploaded car photos (`sdCarThumbUrl()`, Dec 2026) |
| `schema.php` | Which tables/columns exist, remembered 10 min (`sdSchemaHas()`, `sdSchemaHasTables()`); every `sdXReady()` uses it |
| `inventory_list.php` | Dealer and exec Cars lists: pages of 48 (`sdInventoryPage()`), the shared card-menu form |
| `assets.php` | `sdAsset()` content-hash URLs, `sdCssBundle()` one CSS file per layout |
| `security.php` | Security headers on every page: the strict CSP (reports to `api/csp-report.php`), HSTS, framing, referrer |
| `visitor.php` | Anonymous visitor (`sd_vid`): `sdVisitorPeek()` to read, `initVisitorSession()` to create; wishlist, views |
| `network_dashboard.php` | Business dashboard, announcements, badges |
| `pricing.php` | /pricing data |
| `desk-seo.php`, `desk-directory.php`, `structured-data.php` | Titles, canonicals, JSON-LD, directory |
| `mailer.php` | All outgoing email (PHPMailer) |
| `bank_accounts.php` | Brokers' bank accounts, encrypted (AES-256-GCM; key in the server-only `bank-key.config.php`), and whether brokers can be paid |
| `migrations.php` | In-app migration runner (`SD_MIGRATIONS`, `SD_MIGRATION_POST`) |
| `crm.php` | CRM (0027): timeline, follow-ups, assignment, alerts (`sdCrmReady()`) |
| `popia.php` | POPIA buyer-data clean-up and erase (`sdPopiaReady()`) |
| `cron.php` | Scheduled-job runner and registry (`sdCronReady()`, 0028); `sdCronWatchdog()` tells superadmins when a job stops |
| `photo_links.php` | Imported cars' photo links: renewed before they run out, checked every hour (`photo_checks`, 0086) |
| `nudges.php` | Daily lead nudges / 10-day admin flag |
| `importers/` | Stock importers (each `insertCar` calls `sdAssertDealerCanList()`) |
| `imports.php` | Which importers exist and who may use them: `SD_IMPORTERS`, brand importers per dealership (0029), exec access |
| `westvaal.php` | Westvaal Motor Group: the nightly stock copy (0030), the branch list, the nightly refresh job |
| `motus_select.php` | Motus Select: the nightly copy from Motus Select's vehicle sitemap and car pages (0049), the photo-token swap, linking old Motus dealerships by name, the nightly refresh job; `motus_select_dealerships.php` adds them as dealerships. `motus_weekly.php` is the old weekly showroom refresh, used only before 0049 |
| `alpine.php` | Alpine Motor Group: the nightly copy from iX's stock service (account 11546, like Hatfield's) (0059), the dealership list, the nightly refresh job; `alpine_dealerships.php` adds them as dealerships; cars with no photos aren't listed |
| `bb.php` | BB Motor Group: the nightly copy of the used cars on BB's ~58 dealership sites, read from each site's sitemap and car pages (0060), one owner branch per car, the branch list, the nightly refresh job; `bb_dealerships.php` adds the branches as dealerships; cars with no photos aren't listed |
| `supergroup.php` | Super Group Dealerships: the nightly copy of their stock list and car pages (0061), dealerships by name, photo links renewed as they expire, the dealership list, the nightly refresh job; `supergroup_dealerships.php` adds them as dealerships; cars with no photos aren't listed |
| `smg.php` | SMG: the nightly copy of WooCommerce's public product feed and each vehicle's page (0062), branches by SMG's id, cars only, the dealership list, the nightly refresh job; `smg_dealerships.php` adds them as dealerships; cars with no photos aren't listed |
| `eastvaal.php` | Eastvaal Motor Group: the nightly copy of WordPress's public car list and each car's page (0063), dealerships with addresses from their dealership pages, the dealership list, the nightly refresh job; `eastvaal_dealerships.php` adds them as dealerships; cars with no photos aren't listed |
| `rola.php` | Rola Motors: a copy of `supergroup.php` (same platform): the nightly copy of the /cars-for-sale/ stock list and car pages (0069), dealerships by name, photo links renewed as they expire, the nightly refresh job; `rola_dealerships.php` adds them as dealerships; cars with no photos aren't listed |
| `nmi.php` | NMI: the nightly copy from MyWheels (used) and NMI's brand sites (new), read from WordPress's public feeds and the car pages (0058), the nightly refresh job; `nmi_dealerships.php` adds them as dealerships |
| `cmh.php` | CMH Group: the nightly copy from WordPress's and WooCommerce's public feeds and the car pages (0050), the dealer list's addresses, the nightly refresh job; `cmh_dealerships.php` adds them as dealerships |
| `ntt.php` | NTT Motor Group: the nightly copy from WordPress's public feed and NTT's car pages (0048), dealership addresses, the nightly refresh job; `ntt_dealerships.php` adds them as dealerships |
| `cfao.php` | CFAO Mobility: the nightly copy read from CFAO's vehicle sitemaps and car pages (0047), the branch list, the nightly refresh job; `cfao_dealerships.php` adds them as dealerships (always offline) |
| `hatfield.php` | Hatfield Motor Group: the nightly stock copy from iX's stock service (0046), the dealership list, the nightly refresh job; `hatfield_dealerships.php` adds them as dealerships |

## Core tables (not exhaustive)

`users` (role: broker | dealer | sales_exec | admin; status; `is_superadmin`) · `profiles` · `addresses` ·
`salesdesks` (desks) · `dealers` (`user_id` = principal, UNIQUE, nullable; `organization_id`) · `sales_executives` ·
`cars` · `broker_inventory` / `broker_inventory_parked` · `car_views` · `leads` · `commissions` · `payouts` ·
`bank_accounts` · `organizations` · `organization_members` · `dealer_managers` / `organization_managers` ·
`dealer_delegations` · `exec_invitations` · `plans` / `plan_limits` / `subscriptions` / `account_limit_overrides` ·
`billing_checkouts` / `billing_events` · `business_invoices` · `plan_grace` · `network_announcements` ·
`notifications` · `audit_logs` · `schema_migrations` · `platform_config`.

### leads (relevant to the CRM work)

Known columns: `id, uuid, car_id, dealer_id, broker_id, salesdesk_id, organization_id, buyer_name, buyer_phone,
buyer_email, buyer_intent (within_30d | one_to_3mo | browsing…), buyer_message, status (new | contacted | test_drive |
negotiation | closed | lost), dealer_notes (one text field), consent_given, consent_at, attribution_locked,
attributed_at, status_updated_at, network_bonus_type, network_bonus_value, created_at, updated_at`.
`attribution_type` (broker | platform) is written by `api/leads/submit.php` and created by 0027 when missing. 0027 also
makes `broker_id` / `salesdesk_id` nullable (platform leads) and `buyer_name` / `buyer_phone` nullable (POPIA scrub).

CRM (0027, `includes/crm.php`, guard `sdCrmReady()`): `leads.assigned_user_id`, `assigned_at`, `assigned_by_user_id`,
`first_contact_at`, `last_activity_at`, plus `lead_activities` (timeline), `lead_tasks` and `lead_alerts`. See
`crm/spec.md`.

Lead screens: `app/dealer/leads.php` (full pipeline, close → commission modal, confirm/dispute),
`app/exec/leads.php` (exec moves pre-close stages only), `app/broker/leads.php` (status only for the broker's desk: first
name, stage, dates, stage history, commission; never buyer contact details). Every status change writes `lead.status_changed` to the audit log.

## Migrations

- `db/` holds numbered SQL files. The in-app runner covers **0012–0032**. A fresh local database builds cleanly
  (checked 28 Nov 2026 on MariaDB 10.11): pipe 0002–0009 into the database in order (there is no 0010 or 0011;
  both 0009 files), add a user #13 (0012+ audit as that user), then run 0012–0032 through the runner. A repo-built database also lacks the 0010 vehicle-detail columns on `cars` (see open items); add them from `schema_consolidated.sql`.
  `db/seed.sql` is stale: it fails partway on the organisations insert, because it predates 0013.
- All are idempotent. The runner stops at the first failure, because later migrations depend on earlier ones.
- PHP backfills run straight after their SQL via `SD_MIGRATION_POST` (e.g. 0020 → `sdBackfillBusinessOrgs`).
- Some admin pages call `adminRequireSchema()` and show a "run database updates" screen when the schema is behind.

## Cron

Every job runs through `sdCronRun()` in `includes/cron.php` (registry `SD_CRON_JOBS`): the scripts in `cron/` are thin
CLI wrappers (`sdCronCli()`), and superadmin **Admin → Scheduled jobs** (`app/admin/cron.php`) can "Run now" (step-up,
audited `cron.run_now`). Each job takes a MySQL `GET_LOCK` so runs never overlap (a second one is recorded as
skipped), and every run is recorded in `cron_runs` (0028; pruned after 90 days). The page shows the crontab lines for
this server and warns when a job hasn't been started by cron within 2.5× its schedule, or when its last run was ended
part-way ("Stopped before finishing"). `sdCronWatchdog()` (0086, run by `crm_alerts` and `photo_links`) tells superadmins
about such jobs by notification and email, at most once a day, and the admin dashboard lists them under Needs you.

**Long jobs run in the background** (`'long' => true`: the Motus, Westvaal, Hatfield, CFAO, NTT, CMH, NMI, Alpine, BB, Super Group, SMG, Eastvaal and Rola nightly jobs; 30 Nov 2026). The host cuts web
requests off after about a minute, so "Run now" for these doesn't run them inside the request. `sdCronStartBackground()`
first starts the job's own `cron/` script as a separate command-line process (`exec`, `--run-now=<user id>`, recorded as
that superadmin's Run now). If `exec` or a command-line PHP isn't available, `sdCronRunDetached()` answers the browser
straight away (`fastcgi_finish_request` / `litespeed_finish_request`, or `Connection: close`) and carries on in the same
web process with a 25-minute budget. The page shows "Running now" while the job's lock is held, reloads itself every
20 seconds (`assets/js/cron.js`), and marks a run whose lock was let go without finishing as "Stopped before finishing".
`sdCronCli()` also accepts the CGI build of PHP that many cPanel hosts run cron commands with, and the crontab lines
use the full path of this site's command-line PHP (`sdCronPhpBinary()`), since a plain `php` there is often older.

`cron/billing-daily.php` (CLI only, daily 02:15): PayFast lapse, expired checkouts, grace windows (`sdGraceDaily`), invoices
(`sdInvoiceDaily`), VIP repair (`sdVipDaily`). Access to paid features also stops on its own at
`current_period_end` via `sdSubscriptionGrants()`, even if cron doesn't run.

`cron/crm-alerts.php` (CLI only, **every 15 minutes**, 0027): untouched / escalated / stale lead alerts, follow-up
reminders (`sdCrmAlertsRun`) and the 08:00 morning summary (`sdCrmDigestRun`). Each alert fires once per quiet period
(`lead_alerts`, `lead_tasks.reminded_at`). Once 0027 is installed, `cron/nudge-check.php` (daily 08:00,
`sdNudgeCheckRun()` in `includes/nudges.php`) keeps only its 10-day admin flag.

`cron/popia-scrub.php` (weekly, Sundays 02:00): clears buyer personal data on leads past `popia_retention_days`
through `sdPopiaWeeklyJob()` in `includes/popia.php`, the same clean-up as superadmin Admin → Buyer data → "Erase buyer
data", including the `notes` field of old `lead.status_changed` audit entries. Refuses to run if the retention setting
is under 30 days. Logs each run in `popia_audit`.

`cron/motus-nightly.php` (daily 04:10, 0049): `sdMotusSelectNightlyRun()` in `includes/motus_select.php`. It reads
Motus Select's vehicle sitemap, then the car pages never read and those not read for 5 days, into `motus_stock` (logged
in `motus_crawls`, which also keeps the photo store's signed token; a new token is swapped into every stored Motus photo
address). Then it links old Motus dealerships to their Motus Select dealership by name (`sdMotusSelectAutoLink()`,
today's commission for both amounts) and re-imports every dealership with Motus switched on from its Motus Select
dealership (`motus_dealer_branches`) and its two commissions. Cars imported before 0049 are matched by the stock number
at the end of their old address. Before 0049 has run, the same job runs the old weekly refresh instead, on Mondays
(`sdMotusWeeklyRun()` in `includes/motus_weekly.php`, from each dealership's last showroom import). `cron/motus-weekly.php`
now runs this job too, for a crontab that still has the old line.

`cron/westvaal-nightly.php` (daily 01:30): `sdWestvaalNightlyRun()` in `includes/westvaal.php`. First it updates the
shared copy of Westvaal Motor Group's used and demo stock (`westvaal_stock`, 0030): every stock-list page, then the car
pages not read yet (branch, photos, features). Then it re-imports every dealership with Westvaal switched on from that
copy, with all its branches (`westvaal_dealer_branches`, 0045: one dealership per town holds its departments; before
0045, its last import's branch) and its commission for new cars (`dealer_importers.default_commission_value`, else
the one on its newest Westvaal car). Each crawl is logged in `westvaal_crawls`. The run is reported failed when the Westvaal site
couldn't be read at all. See `docs/decisions/brand-importers.md`.

`cron/hatfield-nightly.php` (daily 00:50): `sdHatfieldNightlyRun()` in `includes/hatfield.php`. It reads Hatfield Motor
Group's new, used and demo stock from the stock service their website uses (about 25 requests of 200 cars) into
`hatfield_stock` (0046; logged in `hatfield_crawls`), then re-imports every dealership with Hatfield switched on from
its Hatfield dealership (`hatfield_dealer_branches`) and its two commissions (`dealer_importers.new_commission_*` for
new cars, `default_commission_*` for used and demo). A car counts as gone after two complete reads without it. The run
is reported failed when the stock couldn't be read at all.

`cron/cfao-nightly.php` (daily 23:10): `sdCfaoNightlyRun()` in `includes/cfao.php`. It reads CFAO Mobility's vehicle
sitemaps, then the car pages that are new or changed (one at a time, until its time is up; the first complete read of
~6 100 pages takes several nights) into `cfao_stock` (0047; logged in `cfao_crawls`), then re-imports every dealership
with CFAO switched on from its branch (`cfao_dealer_branches`) and its two commissions. A car counts as gone after two
complete sitemap reads without it.

`cron/ntt-nightly.php` (daily 21:40): `sdNttNightlyRun()` in `includes/ntt.php`. It reads NTT Motor Group's car list
from WordPress's public feed, then the car pages that are new or changed and dealership addresses, into `ntt_stock` and
`ntt_dealers` (0048; logged in `ntt_crawls`), then re-imports every dealership with NTT switched on from its NTT
dealership (`ntt_dealer_branches`) and its two commissions. A car counts as gone after two complete car-list reads
without it.

`cron/cmh-nightly.php` (daily 22:20): `sdCmhNightlyRun()` in `includes/cmh.php`. It reads CMH Group's dealers and car
list from WordPress's public feed and every car's price from WooCommerce's store feed, then the car pages that are new
or changed and, every 30 days, the dealer list's addresses, into `cmh_stock` and `cmh_dealers` (0050; logged in
`cmh_crawls`), then re-imports every dealership with CMH switched on from its CMH dealership (`cmh_dealer_branches`) and
its two commissions. A car counts as gone after two complete car-list reads without it.

`cron/nmi-nightly.php` (daily 20:50): `sdNmiNightlyRun()` in `includes/nmi.php`. It reads the car lists of MyWheels
(NMI's used cars) and NMI's brand sites (new cars) from WordPress's public feeds, then the car pages never read and those
not read for 3 days, into `nmi_stock` and `nmi_dealers` (0058; logged in `nmi_crawls`; each car page names its selling
dealership), then re-imports every dealership with NMI switched on from its NMI dealership (`nmi_dealer_branches`) and its
two commissions. A car counts as gone after two complete reads of its site's list without it.

`cron/alpine-nightly.php` (daily 00:20): `sdAlpineNightlyRun()` in `includes/alpine.php`, a copy of the Hatfield job
pointed at Alpine Motor Group's iX account: ~3 requests into `alpine_stock` (0059; logged in `alpine_crawls`), then every
dealership with Alpine switched on is refreshed from its Alpine dealership (`alpine_dealer_branches`) and two commissions.
Cars with no photos aren't listed, and a listed one that lost its photos is deleted unless it has a lead or a paid listing.

`cron/bb-nightly.php` (daily 19:50): `sdBbNightlyRun()` in `includes/bb.php`. Reads BB Motor Group's branches page, every
dealership site's used-car sitemap into `bb_listings`, then the car pages that are new or changed (one at a time with a
pause, up to ~55 minutes) into `bb_stock` (0060; logged in `bb_crawls`). Sites that show the same cars share a BB branch;
each car belongs to the branch whose sites show it most. Then every dealership with BB switched on is refreshed from its
branch (`bb_dealer_branches`) and its one commission (every BB car is used). Same no-photo rule as Alpine.

`cron/supergroup-nightly.php` (daily 02:40): `sdSupergroupNightlyRun()` in `includes/supergroup.php`. Reads Super Group
Dealerships' stock list (`/showroom/`, one request, ~2 200 cars) into `supergroup_stock` (0061; dealerships by name in
`supergroup_dealers`; logged in `supergroup_crawls`), then car pages one at a time (new cars, photo links due for renewal,
pages not read for 10 days) for VIN, M&M code, description and photos. Super Group's photo links are signed and expire,
so the refresh puts each car's newest links on its listings. Then every dealership with Super Group switched on is
refreshed from its dealership (`supergroup_dealer_branches`) and two commissions. Same no-photo rule as Alpine.

`cron/smg-nightly.php` (daily 03:10): `sdSmgNightlyRun()` in `includes/smg.php`. Reads SMG's branch feed and WooCommerce's
public product feed (prices and photos, ~19 requests) into `smg_stock` (0062; branches in `smg_branches`; logged in
`smg_crawls`), then car pages one at a time (new vehicles, then every 14 days) for branch, condition, specs and
comments. Only cars are imported (no boats or motorbikes), and only once their page is read. Then every dealership with
SMG switched on is refreshed from its branch (`smg_dealer_branches`) and two commissions. Same no-photo rule as Alpine.

`cron/eastvaal-nightly.php` (daily 01:50): `sdEastvaalNightlyRun()` in `includes/eastvaal.php`. Reads Eastvaal Motor
Group's dealer and condition terms and car list from WordPress's public feed into `eastvaal_stock` (0063; dealerships in
`eastvaal_branches` with an address from a dealership page; logged in `eastvaal_crawls`), then car pages one at a time
(cars at dealerships on SalesDesk first) for price, specs, comments and photos. Then every dealership with Eastvaal
switched on is refreshed from its dealership (`eastvaal_dealer_branches`) and two commissions. Same no-photo rule as Alpine.

`cron/rola-nightly.php` (daily 04:40): `sdRolaNightlyRun()` in `includes/rola.php`, a copy of the Super Group job for Rola
Motors (same platform): the stock list (`/cars-for-sale/`, one request, ~1 060 cars) into `rola_stock` (0069; dealerships
by name in `rola_dealers`; logged in `rola_crawls`), then car pages (cars at dealerships on SalesDesk first) for VIN and
photos, renewing the signed photo links as they expire. Then every dealership with Rola switched on is refreshed from
its dealership (`rola_dealer_branches`) and two commissions. Same no-photo rule as Alpine.

`cron/photo-links-hourly.php` (hourly at :47, job `photo_links`, 0086): `sdPhotoLinksRun()` in `includes/photo_links.php`.
Renews imported photo links that have run out or are about to (Motus's token; Rola's and Super Group's signed links), then
opens the main photo of 15 cars per source, going round all cars (`photo_checks`), has broken ones repaired or their page
read again, and tells superadmins when a source stays broken. About 7 minutes at most. See `decisions/photo-links.md`.

`cron/car-thumbs.php` (daily 03:50, job `photo_thumbs`, Dec 2026): `sdCarThumbsBackfill()` in `includes/car_thumbs.php`
makes the 640 px WebP card copy (`/uploads/cars/thumbs/<name>.webp`) of every hand-uploaded photo that hasn't one yet.
New uploads get theirs at upload (`sdCarSaveUploads()`), so this catches photos from before Dec 2026 and any copy that
failed. Photos the importers re-host (`/uploads/cars/<car uuid>/…`) and linked photos are left alone. Each run stops
after about 50 seconds and says how many are left; after the first upload of this change, "Run now" until it reports
every photo done.

## Legacy and stale things to know about

- `README.md` (setup) is out of date: old `.htaccess` snippet, "broker (org owner)" seed account. Trust `CLAUDE.md`
  and these docs instead, and update the README when you do the local setup.
- `T1`–`T4 owns this file` comments come from an earlier team split. Ignore them: it's one codebase, one owner.
- Duplicate copies such as `app/exec/leads(001).php` and `includes/config1.php` are leftovers. See `open-items.md`.
- Old desk-org columns `organizations.brands` and `agent_car_limit` are unused and still to be dropped.
- `profiles.car_limit` is legacy (read only before 0019).
- News, outreach, newsletter, careers and contact code was removed in October 2026. Their tables were kept.
