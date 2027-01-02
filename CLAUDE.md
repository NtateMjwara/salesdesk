# SalesDesk — Claude Code guide

SalesDesk (salesdesk.co.za) is a commission-based car sales distribution platform for South Africa.
Independent **brokers** run an online showroom (a "desk") and list dealership stock on it. Buyers enquire
through the desk, and the broker earns commission when the **dealership** closes the deal. Dealerships list
stock (uploads or importers), work leads, confirm sales and pay commission invoices. SalesDesk takes a platform
fee on the commission.

Owner: Sfiso (solo founder, user #13, the first superadmin). He makes the product decisions; you build.

**Read before working:** `docs/README.md` indexes everything. Before you touch an area, read its decision doc in
`docs/decisions/`. Those docs record decisions that are already made, so don't re-open them unless Sfiso asks.

---

## Stack

- PHP 8.2, PDO, MySQL/MariaDB (utf8mb4_unicode_ci). No framework. Plain PHP pages plus shared `includes/`.
- Apache 2.4 + mod_rewrite. All routing is in `.htaccess` (extensionless URLs, desk-slug catch-all last).
- Vanilla JS, no jQuery, no framework. CSS layered (see `docs/decisions/public-ux-system.md`).
- PHPMailer (SMTP) in `vendor/`. **Stitch** for payments (0043, `docs/decisions/payments-stitch.md`; PayFast only for
  subscribers who joined before Stitch). Cron scripts in `cron/` (CLI only).
- Hosting: shared hosting with a web application firewall (ModSecurity/Imunify360). Database migrations are run from
  **Admin → Database updates** (`/app/admin/migrations`), not pasted into a SQL tool (the firewall blocks it with 403).
- Deployment is manual: Sfiso uploads files to the server. GitHub (`NtateMjwara/salesdesk`, branch `main`) is the
  code record. There is no CI and no automated test suite.

## Layout

```
/                     public pages (index.php, pricing.php, brokers.php …)
.htaccess             all routing, see docs/architecture.md
app/admin/            admin + superadmin portal
app/broker/           broker portal (dashboard, inventory = Marketplace, leads, earnings, networks, plan)
app/dealer/           dealer portal (principal / admin workspace / group mode)
app/exec/             sales exec portal
app/billing/          Stitch / PayFast checkout, Pay now, printable invoices
api/                  JSON endpoints (exempt from the .php → clean URL redirect)
auth/                 login, registration wizard (auth/authentication.php has the handlers)
broker/index.php      public desk storefront /{desk-slug}/
cars-for-sale/        browse + car detail (platform and desk-attributed URLs)
desks/                desk / business-network directory and hubs
includes/             all shared logic (one module per domain, sd* functions)
views/                layout-app.php, layout-public.php, partials/
assets/css, assets/js shared and per-page CSS/JS
db/                   numbered SQL migrations (idempotent)
cron/                 billing-daily.php etc. (CLI only)
c/                    legacy /c/ redirect shims only
```

## Commands

- Lint a file: `php -l path/to/file.php`, and lint every PHP file you changed before finishing.
- Local database: `mysql -u salesdesk_user -p salesdesk_db < db/NNNN_name.sql`, in order, or use the in-app runner.
- `php -S` ignores `.htaccess`, so clean URLs and desk slugs won't route. Test through Apache (or a local
  Apache/MariaDB container) when routing matters.
- Cron: `php cron/crm-alerts.php` (every 15 minutes), `billing-daily.php` (daily 02:15), `nudge-check.php` (daily
  08:00), `popia-scrub.php` (Sundays 02:00), `motus-nightly.php` (daily 04:10), `westvaal-nightly.php` (daily 01:30), `broker-stock-weekly.php` (Mondays hourly 07:00–17:00), `car-requests.php` (daily 07:40), `reach-nightly.php` (daily 03:20), `pushes-hourly.php` (hourly at :07), `push-payouts-monthly.php` (1st of the month, 05:40), `car-thumbs.php` (daily 03:50), `hatfield-nightly.php` (daily 00:50), `cfao-nightly.php` (daily 23:10), `ntt-nightly.php` (daily 21:40), `cmh-nightly.php` (daily 22:20), `nmi-nightly.php` (daily 20:50), `alpine-nightly.php` (daily 00:20), `bb-nightly.php` (daily 19:50), `supergroup-nightly.php` (daily 02:40), `smg-nightly.php` (daily 03:10), `eastvaal-nightly.php` (daily 01:50), `rola-nightly.php` (daily 04:40), `comms-hourly.php` (hourly at :27), `private-sellers-daily.php` (daily 09:20). All run through `includes/cron.php`; Admin → Scheduled jobs shows their runs,
  the exact crontab lines, and has "Run now".

## Conventions (follow these)

**Security**
- Prepared statements only. Never interpolate user input into SQL.
- Every POST calls `validateCSRF()`. Forms include `csrf_hidden_field()` or the token.
- Every page starts with the right guard: `requireLogin()` / `requireRole('broker'|'dealer'|'sales_exec')`,
  `requireDealerWorkspace()` for every `/app/dealer` page, `requireSuperadmin()` for platform-wide admin pages,
  `sdRequireStepUp()` for sensitive admin actions (admin accounts, payouts, the Database tool).
- `applyCachePolicy('auth')` on authenticated pages.
- Escape output with `htmlspecialchars()`.
- Secrets come from server-only config (`includes/config.php` on the server, `includes/stitch.config.php`,
  `includes/payfast.config.php`, `includes/bank.config.php`, `includes/bank-key.config.php`) or env vars
  (`BANK_ENCRYPTION_KEY`). Never commit real credentials.

**Code style**
- Domain logic goes in an `includes/<module>.php` file, as `sd`-prefixed functions. Pages stay thin.
- Mutating functions return `[bool $ok, string $message]`. The page puts the message in
  `$_SESSION['flash_ok' | 'flash_error']` and redirects (POST/redirect/GET).
- **Schema-readiness guards:** code must work before its migration has run on the server. Each module has an
  `sdXReady()` check (e.g. `sdBillingReady()`, `sdVipReady()`) that falls back gracefully. Write the check with
  `sdSchemaHas('table', 'column')` / `sdSchemaHasTables()` (`includes/schema.php`): never query `information_schema`
  per request (Dec 2026 audit). The schema map is remembered 10 minutes and cleared when a migration runs.
- **Audit everything that changes state:** `writeAuditLog(action, entity_type, entity_id, before, after, actorId)`.
  Actions are dotted (`plan.changed`, `org.broker_invited`). Admin actions inside a dealer workspace are stamped with
  `_workspace`.
- **Notify:** insert into `notifications` (user_id, type, title, body, meta JSON with a same-site `link`); email via
  `includes/mailer.php`.
- **Limits:** only through `includes/entitlements.php` (`entitlement()`, `canDo()`, `sdPlanLimit()`).
  NULL means unlimited, so never use `??` on a limit value.
- Constants are `SD_*`.

**Front end**
- **No inline CSS/JS, enforced:** the Content-Security-Policy (`includes/security.php`) has no `'unsafe-inline'` since
  Dec 2026, so a `<style>` or `<script>` block, a `style=""`, an `on*=""` or HTML built in JS with `style=""` simply
  doesn't work. Put CSS/JS in files (`$pageStyles` / `$pageScripts`, `$extraCss` / `$extraJs`); wire behaviour with
  data attributes; show/hide with the `hidden` attribute or a class; a size known only at run time goes in
  `data-sd-h` / `data-sd-w` / `data-sd-bottom` (set by `app.js`) or is set with `element.style` from a script. JSON-LD
  (`<script type="application/ld+json">`) is fine. Emails keep inline styles (the CSP is for pages). Anything blocked
  is logged by `/api/csp-report.php` as `[SalesDesk CSP]` in the PHP error log.
- **Logged-in pages use the design system** (`docs/ux/brief.md`, live at `/app/admin/ui-kit`): `includes/ui.php`
  (`sdUiPageHeader`, `sdUiButton`, `sdUiPill`, `sdUiSegmented`, `sdUiFilterBar`, `sdUiRow`, `sdUiStat`, `sdUiEmpty`,
  `sdUiField`, `sdUiActionBar`, `sdUiConfirmAttrs`) with `assets/css/tokens.css` + `ui.css`. Don't add new tab, badge,
  filter or empty-state styles; one primary button per screen; nothing under 12 px; tap targets at least 44 px.
  Navigation per role lives in `includes/app_nav.php` (sidebar on desktop, bottom tab bar + More sheet on phones).
- Extensionless internal links (`/app/dealer/leads`, not `.php`).
- **Every local CSS/JS URL goes through `sdAsset()`** (content hash), on every page and layout, public ones included. Never
  `?v=date(...)` or `$assetVersion`: `.htaccess` caches any `?v=` URL for a year, so a date reused all day served stale
  files. Public HTML is `applyCachePolicy('public')` = `private, no-cache` (revalidated on every visit, never stored by a
  CDN). If a CDN or LiteSpeed Cache is ever put in front of the site, keep HTML out of it.
- Orange buttons use ink text (WCAG AA).
- **Icons are self-hosted** (`assets/css/icons.css` + `assets/fonts/icons/`), cut down to the icons in use. Using a
  Font Awesome icon that's new to the site means re-running `python3 includes/build/build-icons.py <fa-6.5.0 package>`
  (`--check` lists any missing) and uploading the regenerated files. Write icon names out in full, never `'fa-' . $x`.
- **Vehicle names** go through `includes/vehicle_vocab.php` (`sdVocabNormalise()`, `sdVocabBodyType()`): importers via
  `vocabNames()` in `NormalizesVehicleFields`, the car form via `sdCarParseDetails()`. Never write a raw make/model.
- **Speed** (30 Nov 2026, measured on ~6 600 cars): never count across a join of two growing tables (cars × leads ×
  execs multiplies rows); use one subquery per count. Never join the "first desk" derived table to list cars: fetch the
  page, then `sdAttachFirstDesks()` (`includes/listing-helpers.php`). Public, non-personal aggregates (facet counts,
  directory figures, filter options) go through `sdCache()` (`includes/cache.php`, 2 minutes).
- **Speed, part 2** (2 Dec 2026 audit, `docs/open-items.md`): a new file type served by Apache needs its MIME type in
  the `.htaccess` DEFLATE list (`.js` is `text/javascript`; it went uncompressed until Dec 2026). A car card's photo goes through `sdCarThumbUrl()`
  (`includes/car_thumbs.php`): the 640 px WebP copy of a hand-uploaded photo, or the photo itself (imports keep full
  size). In a card grid, the first 4 photos load straight away (the first with `fetchpriority="high"`) and the rest
  lazily. A page listing many businesses or accounts calls `sdPrimeAccounts()` (`includes/entitlements.php`) first, so
  plan and limit checks don't run 2 queries per row; batch helpers: `sdNetworkPerkSummaries()`,
  `sdResolveAdminDealerAccessMany()`.
- **Speed, part 3** (Dec 2026 audit, P2): each layout's shared CSS goes out as one file through `sdCssBundle()`
  (`includes/assets.php`; bundles are build output in `assets/css/_bundle-*`, gitignored, never uploaded); add a shared
  stylesheet to the layout's list, not as another `<link>`. Fonts are self-hosted (`fonts.css` public/auth,
  `fonts-app.css` portal): never link Google Fonts. Pages that only read the visitor use `sdVisitorPeek()`;
  `initVisitorSession()` (which makes a row and a cookie) only where the visitor does something (car page, saving a
  car, cookie choice). Long portal lists are paged (dealer/exec Cars: `includes/inventory_list.php`, 48 a page) and a
  card menu's actions are buttons of one shared form, not a form each.
- **Buyer search** (`q`) goes through `includes/buyer_search.php`: browse pages redirect with `sdSearchRedirectUrl()`,
  APIs use `sdSearchParse()` / `sdSearchWhere()`. A page with a car search must also honour `model`, `gearbox`, `drive`,
  `cab` (`sdSearchExtraParams()` / `sdSearchExtraWhere()`).
- **Public design system** (`docs/ux/public-design-system.md`, Dec 2026): one header on every public page (click-only
  menus, flush panels; `$navMode` is ignored), vehicle lists and labels only from `includes/vehicle_taxonomy.php`,
  car-search controls only from `views/partials/filter-fields.php`, section "see all" links as the ghost pill,
  thousands separated by a space, WCAG AA contrast. Every font size, colour and radius is a token (Admin → Public
  UI kit shows them all); FAQs through `views/partials/faq.php`; an audience strip on top of the header (Buyers · Brokers ·
  Dealerships, pinned with it; on phones in the menu) leads to three homepages, `/`, `/brokers` and `/dealers` (21 Dec
  2026, `docs/decisions/audience-homepages.md`: built from `includes/audience_ui.php`, `audience.css`, `audience.js`;
  they replaced the how-it-works pages, `/pricing` and the sales exec page, which all redirect; one menu for everyone,
  menu items without icons; **no prices, fees, plans or commission figures** on public pages); `--nav-h` is the whole
  pinned header (`--bar-h` + `--aud-h`); code one page uses lives in that page's file, not `public.js` / `public.css`; `browse.css` is opt-in
  (`$includeBrowseCss`).
- **What buyers see** (Sfiso, 2 Dec 2026): no commission on any public page or public API response (trade accounts
  only in `api/cars/search.php`); no broker phone or WhatsApp on desks (buyers enquire on a car, which makes the lead);
  no desk deals / enquiries / views figures; no public organisation layer (no org hubs, cards, tags or org in titles;
  `/desks/{org}/` 301s to `/desks/`). Business networks stay in the portal (`docs/decisions/desk-org-seo.md`).
- **Car enquiries by WhatsApp** are saved as leads first (`api/leads/submit.php`, `channel=whatsapp`) and go to the sales
  exec working the lead or the dealer (`includes/enquiry.php`), **never the broker**. Never put a dealer or exec number
  in a public page. Price context comes only from `sdPriceContext()` (`includes/price_context.php`): never label a car
  overpriced.

**Database**
- New migration = `db/00NN_name.sql`, idempotent (safe to re-run). Register it in `SD_MIGRATIONS` in
  `includes/migrations.php`, and in `SD_MIGRATION_POST` if it needs a PHP backfill step. Latest is **0086** (cars
  that come back). The next new one is 0087.
- Never drop tables holding real data without Sfiso's say-so. The October 2026 lean-up removed features but kept their tables.
- Never run anything against production. Use a local copy.

## Non-negotiable business rules

- **Lead attribution** (order: client lock, then the broker who brought them, then the page). **The first broker whose link or
  desk brought the buyer to SalesDesk gets their enquiries** on any car and page (0081, `docs/decisions/broker-memory.md`,
  `includes/broker_memory.php`): 30 days against another broker, 90 days against SalesDesk, on unless the buyer switches it
  off. **Never ask the buyer who sent them** (Sfiso): a browser nobody is remembered on is matched by internet connection
  (0082, `sdMemMatch()`), only when it points to one broker and isn't shared by a crowd; a broker's own link always wins. Moving around SalesDesk is never an arrival; a
  car link in an email to buyers needs `?via=salesdesk`. Proof per lead: Admin → Lead credit. Nobody known: the desk in the URL,
  or a valid `?ref=`, gets the lead, **unless the buyer is a broker's client**
  (0067, Sfiso 13 Dec 2026, `docs/decisions/client-locks.md`): a buyer who confirmed an enquiry through a broker is that
  broker's client for 6 months from their latest enquiry, and their commission enquiries through any other desk or
  straight on SalesDesk go to that broker (not paid listings; SalesDesk never locks a client). Recognised by phone or
  email, hashes only. `leads.organization_id` is snapshotted at submission. Attribution is locked once set and shown as
  immutable.
- **Four-eyes on money:** whoever closed a commission can't approve, schedule, process or pay it, superadmins included.
- **Commission is always paid to the broker's own bank account**, and only once the dealership has paid SalesDesk for it
  (0083). The business network takes no cut.
- **Commission is locked on the lead** (0032): the broker earns the commission showing when the buyer enquired. Close a
  lead with `sdLeadCommissionSql()` / `sdCommissionGross()` (`includes/car_listing.php`), never from the car directly.
- **Importer refreshes never change a car's commission**, only its first import sets it. An importer marks cars sold only
  through `sdImportMarkSold()` and puts returning ones back with `sdImportRelist()` (0086, `includes/import_sold.php`); a car
  a person marked sold stays sold.
- **Brokers never own or create organisations.** The org is the business account (one per business).
- **Open marketplace:** joining a network adds access and perks. It never restricts what a broker can list.
- **Dealer workspace:** access comes from a person's relationship to a dealership (principal / operator / delegate /
  viewer), not their rank. See `docs/decisions/dealer-workspace.md`.
- **A plan starts when its money arrives**, and an account number (0079) is the reference on every payment.
- Prices exclude VAT (no VAT line) until SalesDesk has to register for VAT.
- POPIA applies to every piece of buyer and user personal data.

## How Sfiso works

- He's the decision-maker, not a code reviewer. Explain changes in plain language: what changed for which user.
- When a choice is genuinely his (pricing, who can see what, money rules), ask before building. Don't guess.
- Work on a branch per feature (`claude/<feature>`), with one migration per feature where needed. Don't push to `main`
  unless he asks.
- Finish every feature with a short handover: files changed (full paths), migrations to run, and setup steps on the server.
  He deploys by uploading files, so list every file that changed.
- Test the way earlier phases were tested: local MariaDB, real page loads in a browser, and a sweep of the affected pages
  in each state (before the migration, plan off/on, each role).
- When a feature is done, update the matching doc in `docs/` (status, decisions, open items) in the same branch.

## Current state (30 Nov 2026)

Built and shipped through migration 0026: dealer workspace (0015–0018), plans and entitlements (0019), business orgs and
networks (0020–0021), PayFast billing for brokers and Business Pro (0022, 0026), downgrade grace (0023), all four VIP
perks (0024–0025), Enterprise invoicing (0026), and the dynamic /pricing page.

Live: the **CRM in the portal** v1 (`docs/crm/spec.md`) and Admin → Scheduled jobs (0028), and PayFast billing (live
mode). Also on `main`: **editing a listed car** (`docs/decisions/car-editing.md`, 0032), sold cars hidden across the
portal, the broker My desk / Marketplace alignment, and the public mobile pass (`docs/decisions/public-ux-system.md`).
Buyer experience plan (`docs/decisions/buyer-experience.md`): phase 1 (one vehicle vocabulary, 0033, Admin → Vehicle
names, self-hosted icons), phase 2 (buyer search in `includes/buyer_search.php`, separate buyer and pro navigation) and
phase 3 (price context, WhatsApp-first enquiry, 0035) and phase 4 (Compare up to 3 cars, emailed comparisons, car requests
with a daily digest, 0036) are built, plus **buyer demand** for dealers and brokers (`includes/buyer_demand.php`, 0037:
Free sees the top 3 groups, paid plans the full report, groups under 3 buyers never shown).
**Paid distribution** (`docs/decisions/paid-distribution.md`): decided; **people see "paid listings", never "pushes"**
(listing fees, listing credit, listing price; code and URLs keep `push`); step 1 built (0038: Elite plan, not offered until
launch; push plan settings; Enterprise R4 500) and step 2 (0039: reach badges, `includes/reach.php`, Admin → Reach
checks, nightly job) and step 3 (0040: push credit, `includes/credit.php`, EFT top-up invoices, exec limits,
Admin → Push credit) and step 4 (0041: pushing, `includes/pushes.php`, Push cars / Pushed cars pages, hourly renewals,
no commission on pushed placements) and step 5 (0042: push earnings, `includes/push_earnings.php`, R500 monthly payouts
in Admin → Payouts). Paid distribution can launch.
**Payments on Stitch Express** (0043, `docs/decisions/payments-stitch.md`, built 1 Dec 2026, rebuilt the same day for
Stitch Express's REST API): Pay now on top-ups and Enterprise and commission invoices (payment links), monthly plans by
card subscription once Stitch enables recurring payments (`STITCH_SUBSCRIPTIONS`), one `payment.paid` webhook plus a
daily read-back; broker payouts stay EFT (Express can't pay third parties); PayFast kept for existing subscribers.
Admin → Stitch: Check connection, Connect to Stitch. Buyer emails go through `includes/buyer_mail.php` (hourly limit per IP, unsubscribe headers).
In progress: the **logged-in UX campaign** (`docs/ux/brief.md`, branch `claude/ux`). Phases 1 (design system, new app
shell, UI kit), 2 (dealer and exec screens) and 3 (broker screens) are built. Phase 4 (admin) ships in two parts: part one
(lists and detail pages, branch `claude/ux-admin`) and part two (Payouts, Plans, Dashboard, Audit, system pages and an
accessibility pass, branch `claude/ux-admin-2`) are built. Phase 5 (the sweep) part one, the Import hub with Motus-only import
(0029), is built; part two (the rest of the sweep) is next. The **Westvaal importer** (0030,
`docs/decisions/brand-importers.md`) is built on top of it, and the **Hatfield Motor Group importer** (0046, 4 Dec 2026:
new, used and demo cars from the iX stock service their website uses; one dealership and business account per Hatfield
dealership, offline until there's an agreement; Admin → Dealerships → Hatfield dealerships), the **CFAO Mobility importer**
(0047, 5 Dec 2026: cars and bakkies read from CFAO's sitemaps and car pages; one dealership per brand branch, always
created offline until Sfiso has spoken to CFAO; Admin → Dealerships → CFAO dealerships), the **NTT Motor Group importer**
(0048, 6 Dec 2026: new, used and demo cars from WordPress's public feed and NTT's car pages; one dealership per NTT
dealership, offline until there's an agreement; Admin → Dealerships → NTT dealerships), **Motus from Motus Select** (0049,
6 Dec 2026: replaces the showroom-address importer; used and demo cars of every Motus dealership from motusselect.co.za, one
dealership per Motus Select dealership, existing ones linked by name with today's commission, new ones offline by default;
Admin → Dealerships → Motus dealerships), the **CMH Group importer** (0050, 6 Dec 2026: used and demo cars from cmh.co.za's
public feeds and car pages, prices refreshed nightly; one dealership per CMH dealership, offline by default; Admin →
Dealerships → CMH dealerships), the **NMI importer** (0058, 10 Dec 2026: used cars from MyWheels and new cars from NMI's
brand sites, read from their public feeds and car pages; one dealership per NMI dealership, offline by default; Admin →
Dealerships → NMI dealerships), the **Alpine Motor Group importer** (0059, 10 Dec 2026: a copy of the Hatfield importer
for Alpine's iX account, new, used and demo cars, cars with no photos not listed; one dealership per Alpine dealership,
offline by default; Admin → Dealerships → Alpine dealerships), the **BB Motor Group importer** (0060, 10 Dec 2026: used
cars read from the sitemaps and car pages of BB's dealership sites; one dealership per BB branch, each car listed once,
one commission, cars with no photos not listed, offline by default; Admin → Dealerships → BB dealerships; **Sfiso, 10 Dec 2026: never use BB as a reference or copy it
for another dealership integration**), the **Super Group Dealerships importer** (0061, 11 Dec 2026: built from the
Alpine importer; new, used and demo cars from their /showroom/ stock list and car pages; photo links are signed and
renewed as they expire; one dealership per Super Group dealership with its street address, offline by default; Admin →
Dealerships → Super Group dealerships), the **SMG importer** (0062, 11 Dec 2026: built from the Super Group importer;
new and used cars, no boats or motorbikes, from WooCommerce's public product feed and each car's page; one dealership per
SMG branch, offline by default; Admin → Dealerships → SMG dealerships), the **Eastvaal Motor Group importer** (0063, 11 Dec
2026: built from the SMG importer with NTT's way of reading a webeng site; new, used and demo cars from WordPress's public
car list and each car's page; one dealership per Eastvaal dealership with its street address, offline by default; Admin →
Dealerships → Eastvaal dealerships), the **Rola Motors importer** (0069, 22 Dec 2026: a copy of the Super Group importer,
same platform; new, used and demo cars from rola.co.za's /cars-for-sale/ stock list and car pages; one dealership per Rola
dealership with its street address, offline by default; Admin → Dealerships → Rola dealerships), and the **weekly broker stock email** (0031, `docs/decisions/broker-stock-emails.md`) on top of that.
All of these were merged into `main` on 30 Nov 2026 (they were already on the server).
The **Dec 2026 pricing model** (`docs/decisions/pricing-model.md`, 0051–0056: free broker tiers Bronze / Silver / Gold,
dealer Free / Pro / Elite with listing credit, networks and VIP perks retired) is built behind one switch, Admin → Plans →
New pricing (`sdNewPricingLive()`; going live and back in `includes/pricing_golive.php`). Switched on (live) by 9 Dec 2026. Since 9 Dec 2026 tiers follow unique desk visitors and confirmed leads
only: followers never move a tier and are shown only to dealers and execs (paid listings desk picker, dealer Brokers page).
Brokers can sign in to YouTube, TikTok, X, Facebook or Instagram to count followers (`includes/social_signin.php`, 0056),
once each platform's app is in `includes/social.config.php` (server only).
The **roles alignment** (0057, 7 Dec 2026, `docs/audits/2026-12-roles-alignment.md`) makes brokers, dealers and execs
line up: one moment of sale (`includes/lead_outcomes.php`: closing a lead sells the car and closes its other leads;
marking a car sold asks who bought it), an exec's cars come off desks whenever the exec stops working and come back
with them (`includes/exec_lifecycle.php`), Leave / Remove from team, Ready to close, broker questions on a lead
(`includes/lead_queries.php`), the dealer Brokers page, and the Platform's leads (D4: an unowned lead on a dealership
SalesDesk runs is the "SalesDesk team's", never one admin's; buyers with no broker are SalesDesk's; Admin → SalesDesk
leads, `includes/platform_leads.php`).
**Communications** (0064, 12 Dec 2026, `docs/decisions/communications.md`): Admin → Communications for superadmins and
admins a superadmin gives it to (Admins → Account). Part 1 is built: invite prospective brokers by name, email and where
the address came from, at most 10 a day, each address once ever, with a permanent do-not-contact list (hashes only);
the email comes from "SalesDesk Team", signed by Sfiso, Founder, Salesdesk, replies to support@ (`includes/comms.php`).
13 Dec 2026 (0065): superadmins edit the invite's wording and the signature (Communications → Email wording); invite details
are cleared after 7 days (the do-not-contact list is kept forever); part 2, **announcements** (`includes/announcements.php`):
to brokers, dealer principals and/or execs as a portal banner, a notification and optionally an email (queued, 80 an hour,
own unsubscribe), sent now or scheduled, run by `cron/comms-hourly.php`. Part 3, **messages** (0066, `includes/messages.php`):
two-way conversations between a broker, dealer principal or sales exec and one shared SalesDesk team inbox (Communications
→ Messages); either side can start; dealerships by named person; non-super admins only their portfolio
(`adminUserScopeSql()`); one email at a time each way (the team's go to support@); replies in the portal only; text only; a conversation is
deleted 2 years after its last message (hourly job).
**Client locks** (0067, 13 Dec 2026, `docs/decisions/client-locks.md`, `includes/client_locks.php`): a buyer stays with the
broker who brought them for 6 months (see Lead attribution above); the broker sees "Your client" on the lead. Admin →
Client locks (superadmins only) finds a buyer's lock by phone or email and ends one early with a reason the broker is told.
**Privacy policy and terms** (13 Dec 2026, `docs/decisions/legal-pages.md`): `/privacy` (POPIA section at `#popia`; `/popia`
redirects) and `/terms`. Business details and "Last updated" in `includes/legal.php` (`SD_LEGAL`, `SD_LEGAL_UPDATED`);
retention periods read live through `sdLegalFacts()`. When behaviour the policy describes changes, change the page too.
Cookie choices are Strictly necessary and Functional (the broker who brought them, on unless switched off) only (no analytics or advertising trackers).
**Contact page** (0068, 18 Dec 2026, `docs/decisions/contact-page.md`, `includes/contact.php`): `/contact` with WhatsApp,
email and the Midrand office (by appointment only; also the registered address in `SD_LEGAL`), hours with a live
open/closed line (SA public holidays worked out in code), and a message form saved in Admin → Communications → Contact
form and emailed to support@; messages kept 12 months (hourly job). Footer Help column on every public page.
**Audience homepages** (21 Dec 2026, `docs/decisions/audience-homepages.md`, no migration): the Buyers · Brokers ·
Dealerships strip on top of the header, and the Brokers (`/brokers`) and Dealerships (`/dealers`) homepages in place of
the how-it-works pages (see the public design system line above).
**Buyer accounts, My SalesDesk** (0070, 23 Dec 2026, `docs/decisions/buyer-accounts.md`, `includes/buyer_accounts.php`):
a free personal account for buyers, signed in by a 6-digit emailed code (no password; own cookie `SD_BUYER`, 180 days);
saved cars (all wishlist functions follow the account when signed in), alerts (car requests, pause/start) and their
enquiries (car, dealership, date, Still for sale / Sold only) at `/account/`. **Signing up on a broker's desk or link
locks the buyer to that broker for 6 months** (`client_locks.started_via = 'signup'`; first broker keeps them; straight
on SalesDesk locks nobody). A signed-in buyer's enquiry with their account email is confirmed without a code. Sign in
page: "Buying a car" / "Selling a car" tabs (since 0071). Accounts unused 24 months are deleted (weekly POPIA job).
Enquiring never needs an account.
**Private sellers, phase 1** (0071, 23 Dec 2026, `docs/decisions/private-sellers.md`, `includes/private_sellers.php`): a
buyer account can sell up to 2 of its own cars, free, no commission (`/account/sell/`, My SalesDesk → My cars). "Create a
selling account" offers Private seller / Broker / Sales executive / Dealership. A private car is a `cars` row with
`source_platform = 'private'` on a hidden `dealers` row (`private_account_id`); **never on desks, in the Marketplace, the
dealerships directory or Admin → Dealerships** (use `sdNotPrivateCarSql()` / `sdNotPrivateDealerSql()` in any new list of
cars brokers can add or of dealerships). No SMS: the seller's email is confirmed by the sign-in code, and their
mobile number (asked once, unchecked) is for SalesDesk only; every car checked in Admin → Private cars (superadmins); registration number
never shown; enquiries (`/api/private/enquire`, never a lead) go to the seller by email and My SalesDesk, the seller's
number never shown; Sold by filter (`seller=private|dealer`) on the cars page; deposit warning on the car page.
**Private sellers, phase 2** (0072, 25 Dec 2026, same doc, `includes/private_offers.php`): sellers choose who sees the car
(buyers and dealership offers / buyers only / dealership offers only; an offers-only car stays `paused`, never public);
"still for sale?" every 14 days by email (one-click links, `/account/sell/still`) and in My cars, no answer in 7 days
hides the car (`hidden`), removed after 60; per-car figures and a price hint; **Private cars** in the dealer and exec
portal (Buy → Private cars): every dealership can make one offer per car (1/3/7 days, raise only, up to the asking price);
accepting shares the seller's first name, mobile and registration number with that dealership only (car `reserved`, other
offers end), then bought / fell through; seller details cleared 30 days after the outcome; daily email of new cars in the
dealership's province (switch on the page). No fee, no brokers, no boosts (Sfiso).
**Private sellers, phase 3** (0073, 27 Dec 2026, same doc, `includes/private_messages.php`, `includes/private_tools.php`):
buyers signed in to My SalesDesk message the seller (My SalesDesk → Messages; sellers answer in My cars); **neither
sees the other's number until they press "Share my number"**; scam words flagged with a warning; Report this car /
Report this buyer go to Admin → Private cars → Reports; conversations deleted 30 days after the car comes off. The
seller can counter a dealership's offer once (the dealership accepts it or offers between the two), lower the price
without a new check (savers and matching alerts emailed, "was R …" for 30 days), and tick the sold checklist (a guide,
no agreement of sale). Trade-ins: after a dealership enquiry, "Got a car to trade in?" lists the buyer's car for
dealership offers only; **that dealership sees it alone for 48 hours from SalesDesk's check**, then everyone.
**Private sellers, phase 4** (0085, 31 Dec 2026, same doc, `includes/car_worth.php`, `includes/private_viewings.php`,
`includes/private_checks.php`): `/sell-my-car` with **What's my car worth?** (no sign-in; the middle half of the asking
prices of 5+ similar cars on SalesDesk, else "Too few to compare"; a guide, never an offer); a **Sell a car** header menu
and footer column (footer: Buy a car, Sell a car, Help); **viewings** booked in the conversation (up to 3 times, the other
side picks one, .ics and Google Calendar, a reminder that morning from the hourly comms job; **SalesDesk never holds an
address**); a one-screen trade-in form; **Did it sell on SalesDesk?** when a seller takes a car off (`sold_via`, for
SalesDesk only); Admin → Private cars **warning signs, flag only** (same mobile on other accounts, 3+ sold in 90 days,
a photo matching another car: photo fingerprints in `photo_prints`, made by the nightly photo_thumbs job), "Suggest a
dealership account" (one email) and a Did it sell? tab. Still on hold: boosts, fees, brokers, SMS, ID badge, agreement of sale.
**Analytics** (0074, 27 Dec 2026, `docs/decisions/analytics.md`, `includes/analytics.php`): traffic, taps, enquiries and sales
for brokers, dealerships and execs over a day / week / month / 90 days / 6 months / year / all time (`/app/{role}/analytics`).
**Dealerships and execs see all of any broker's analytics** (`/app/{dealer,exec}/brokers`, `/broker?desk=`), never earnings or
buyers; free on every plan (Sfiso). Counting is our own (`car-activity.js` → `api/cars/activity.php`): each person once a day, totals only, no bots or
signed-in staff, no private cars. A new public car card must keep `.vc[data-car-id]` with a `.vc__link`; a new share link to
WhatsApp gets `via=whatsapp`. Time-period buttons come from `sdAnPeriodTabs()`; a single day's
period key is its date, so test for it with `sdAnIsDay()`.
**Admins** (0078, 28 Dec 2026, `includes/analytics_admin.php`, `/app/admin/analytics`): superadmins see all of SalesDesk, with who
joined, money and dealer groups; other admins only the dealerships they manage. A dealer group is `SD_DIR_GROUPS`.
**Payments by EFT** (0079, 0080, 28 Dec 2026, `docs/decisions/manual-payments.md`, `includes/account_payments.php`): no payment
company has accepted SalesDesk, so customers pay invoices by EFT and superadmins record them (Admin → Payments, or a bank
statement CSV). Every business, exec and broker has an account number (`sdPayReference()`, DL / SE / BR); money goes to invoices
only through `sdPaymentRecord()` / `sdAccountApply()`, never by marking an invoice paid directly. Plans are ordered on the
Plan page and start when paid (`starts_on_payment`). **Pro R10 000 / 10 000 credits, Elite R20 000 / 20 000 credits.** Online
payment is behind `sdOnlinePaymentsOn()` (off). Our bank account: `sdBankDetails()`, built in through the server-only
`includes/bank.config.php` (**never commit it: the repo is public**), changed in Admin → Payments → Banking details.
**Paying brokers** (0083, 28 Dec 2026, `docs/decisions/broker-payouts.md`, `includes/bank_accounts.php`): brokers' account numbers are
encrypted; the key is in the server-only `includes/bank-key.config.php` (**never commit, print or `include` it**: opcache can serve a stale
one). Turned on in Admin → Payouts (`sdPayoutsOffReason()`); a full number comes only from `sdBankNumber()`, for the Pay page.
`bank_accounts.account_number` is masked: never write a full number to it, save through `sdBankAccountSave()`.
**Safety release** (0075–0077, 27 Dec 2026, `docs/decisions/superadmin.md`, "Suspensions"): `includes/session.php` checks the signed-in
account on every request (suspended or changed role = signed out). A dealership going offline and coming back goes through
`sdDealerCarsOff()` / `sdDealerCarsBack()` (`includes/dealer_offline.php`): never reactivate a dealership's paused cars any
other way. A suspended broker's desk is offline (`includes/desk_offline.php`): anything that names or credits a car's desk
joins `salesdesks` with `is_active = 1`. Paid listings running on it end and their unused days are credited back
(`includes/push_credit_back.php`), the only refund on paid listings.
**A dealership's status and principal** (0084, 29 Dec 2026, `docs/decisions/superadmin.md`): Admin → Dealerships → Status &
principal. **Deactivated** (superadmins, `includes/dealer_status.php`) is separate from offline: cars off and nobody works in it;
activating puts it back as it was. Show a dealership's status only with `sdDealerStatePill()`; anything that sets
`dealers.is_active = 1` adds `sdDealerNotDeactivatedSql()`. Changing `dealers.user_id` goes only through
`sdPrincipalApply()` (`includes/dealer_principal.php`: install, replace, move, remove, with a review and a code).
**Scheduled jobs by hand** (31 Dec 2026, `docs/decisions/scheduled-jobs.md`, `includes/cron_groups.php`): the server isn't starting cron
jobs, so Sfiso runs them daily with two buttons on Admin → Scheduled jobs (stock / everything else); only due jobs run. A new job
must also be added to a group in `SD_CRON_GROUPS`. Imported photos stay on the dealer groups' servers, and Motus, Rola and Super
Group links run out unless their stock job runs.
**Dealerships directory** (19 Dec 2026, `docs/decisions/dealerships-directory.md`, `includes/dealer_directory.php`, no
migration): `/dealerships/` (search with suggestions, province chips, Near me, town / dealer group / brands / stock /
budget filters, phone bottom sheet), `/dealerships/{province}/`, `/dealerships/group/{group}/` and one page per dealership
(`/dealerships/{slug}/`: address, Google Maps directions, its cars; never a phone number). Only active dealerships with
cars for sale are listed; offline ones 404. A dealer group is the importer (`SD_DIR_GROUPS`; a new importer needs a line
there); others are Independent. `/cars-for-sale/?dealer=` / `?group=` filter the cars page. The homepage's "New, used or
demo" section is now Dealer groups (six group cards).
Before going live, see `docs/open-items.md`. Secrets were purged from git history on 30 Nov 2026; rotating the exposed
passwords and the PayFast passphrase is still outstanding.
