# SalesDesk — open items (30 Nov 2026)

Gathered from every decision doc. Tick items off here, and in the source doc, when they're done.

## Security (do first)

- [x] **Purged from git history (30 Nov 2026):** `includes/config1.php` (database and SMTP passwords) and
      `includes/payfast.config.php` (live PayFast merchant ID, key and passphrase) were removed from every commit on
      every branch and force-pushed. `.gitignore` now keeps them (and logs) out; `includes/payfast.config.example.php`
      is the blank template. `includes/config.php` in the repo holds placeholders only.
- [ ] **Rotate what was exposed** (the repo is public and both files were readable from 28 Nov): the database password,
      the SMTP mailbox password and the **PayFast passphrase** (PayFast → Settings → Developer settings), then update the
      server-only config files. Check whether either password is reused anywhere else.
- [ ] Ask GitHub Support to purge cached views of the old commits: the merged pull requests #1 and #2 still reference
      them (GitHub doesn't let anyone rewrite a merged PR's ref). Or make the repository private, which hides them.
- [ ] Anyone (or any Claude session) with an older clone must re-clone or hard-reset to the new history before
      pushing, or the files come back.
- [x] Debug scripts `app/dealer/test-fetch.php`, `app/dealer/verify-deployment.php` and the stray logs deleted from
      the repo (UX phase 1, 28 Nov 2026). **Still to do on the server:** delete them there too (the zip can't delete
      files), (`.htaccess` blocks `*.log` now).
- [x] Non-admin sessions are re-checked on each request (27 Dec 2026, `includes/session.php`): suspended means signed out.
- [x] `reinstateDealer()` reactivated every paused car, SalesDesk holds included. Fixed with 0075 (27 Dec 2026,
      `includes/dealer_offline.php`); taking an admin-managed dealership offline and back online had the same fault.
- [x] A suspended person (a removed admin too) could sign up again with the same email and be active. Closed 27 Dec 2026.
- [ ] **Safety release go-live (0075–0077):** upload the files, run all three, then check Users → Suspended still lists everyone
      Sfiso suspended (someone may have come back through sign-up before the fix).
- [x] A suspended broker's desk goes offline (Sfiso, 27 Dec 2026, 0076, `includes/desk_offline.php`).
- [x] Running paid listings on a suspended broker's desk end, and the unused days go back to the dealership as credit
      (Sfiso, 27 Dec 2026, 0077, `includes/push_credit_back.php`).

## Before going live with billing

- [x] PayFast tested and switched to live (Sfiso, 30 Nov 2026: "the PayFast payment works and is active").
- [x] Real banking details on invoices: built in since 28 Dec 2026 (`includes/bank.config.php`, server only), changed in
      Admin → Payments → Banking details.
- [ ] **Payments by EFT go-live (0079, 0080):** upload the files including the server-only `includes/bank.config.php`, run 0079
      then 0080, check the account under Banking details, and try a real Capitec CSV (`docs/decisions/manual-payments.md`, Open).
- [ ] **Paying brokers (0083):** upload, run 0083, Payouts → Turn on paying brokers, keep a copy of the key in a password
      manager, then delete database backups made before that (they hold plain account numbers). Delete
      `scripts/encrypt-bank-accounts.php` and `includes/encryption.php` on the server (`docs/decisions/broker-payouts.md`).
- [ ] **The server isn't starting scheduled jobs** (found 31 Dec 2026). Until it's fixed, press both buttons on Admin → Scheduled
      jobs once a day (`docs/decisions/scheduled-jobs.md`). Check the Cron Jobs page in the hosting control panel.
- [ ] **Cars that come back (0086):** upload, run 0086, then press Run stock jobs (`docs/decisions/brand-importers.md`, "Cars that
      come back"). CFAO catches up over a few runs. Brokers whose desk goes over its limit get the usual 7-day notice.
- [ ] **Ask CFAO for a stock feed** (or to fix their sitemaps): a new car missing from the sitemaps can't be found.
- [ ] **Dealership status and principals (0084):** upload, run 0084 (`docs/decisions/superadmin.md`).
- [ ] **Broker memory (0081, 0082):** ask an attorney to confirm that remembering the broker without asking first (on unless
      switched off), and matching by internet connection, is fine under POPIA (`docs/decisions/broker-memory.md`).
- [ ] Check no live desk already uses a newly reserved slug (`pricing`, `plans`, `billing`, `salesdesk`, …):
      `SELECT slug FROM salesdesks WHERE slug IN (…)`.
- [ ] Plan taglines are free text. After changing a limit in Admin → Plans, update any tagline that quotes a number.

## Database hygiene

- [x] `leads.attribution_type`: 0027 creates it when it's missing, and also makes `broker_id` / `salesdesk_id` and
      `buyer_name` / `buyer_phone` nullable, so platform leads and the POPIA scrub work on a repo-built database.
- [x] Platform leads: 0027 makes `commissions.broker_id` and `leads.source_tracking_code` nullable, the leads pages
      show platform leads, and closing one invoices the full commission (see `decision-log.md`).
- [ ] Other screens still join `users` on the broker with an inner join and so leave platform leads/commissions out
      (dealer analytics counts, admin scheduled/paid payout lists, which only hold broker payouts anyway). The dealer
      and exec dashboards' recent leads were fixed with My day, and the exec dashboard's lead KPI cards now count the
      leads assigned to the exec once 0027 has run.
      Review when those screens are next touched.
- [ ] `commissions.dealer_notes` isn't in the repo schema (`suspendDealer()` now skips it). Decide: add it by migration
      or remove the references.
- [ ] Drop the unused `organizations.brands` and `organizations.agent_car_limit`.
- [ ] Build a reproducible local database: the migration chain is confirmed (see `architecture.md` → Migrations).
      Still needed: a dev seed that matches the current model (`db/seed.sql` fails partway).

- [x] Older `lead.status_changed` audit entries hold the dealer's note text: decided 28 Nov 2026 that the POPIA
      clean-up blanks just that `notes` field. From 0027 on, new entries only record that a note was written.
- [x] Emails already sent (new-lead, follow-up reminders) can't be recalled by the POPIA scrub. Keep this in mind for
      the privacy policy wording. Done 13 Dec 2026: `/privacy` says so (`docs/decisions/legal-pages.md`).

## Cleanup
- [ ] Brokers and Dealers pages after 9 Dec 2026 (left unedited on Sfiso's word): `/how-it-works/brokers` still says
      50 000+ / 100 000+ verified followers qualify for Silver / Gold (FAQ and tiers section), which is no longer true,
      and both pages still have a "… on the pricing page" link: `/pricing` now redirects (brokers to the Brokers page,
      everyone else to the Dealers page), so the broker link lands back on the page it came from. When Sfiso is ready,
      drop the followers wording and the two pricing-page links.
- [ ] Committed sitemap cache files (`sitemap/cache/*.xml`, `.lock`) are build output and shouldn't be in git; the
      cached static sitemap on the server lists `/pricing` and the sales exec page until it refreshes (6 hours) or
      `sitemap/cache/sitemap-static.xml` is deleted.
- [ ] One address for the site (8 Dec 2026, from the Google site-name fix): the https and "drop www." redirects in
      `.htaccess` §2 are still commented out. If the hosting panel doesn't already force `https://salesdesk.co.za`,
      Google can see several copies of the homepage, which also weakens the site name. Check
      `http://salesdesk.co.za` and `https://www.salesdesk.co.za` both 301 to `https://salesdesk.co.za/`.
- [ ] `sendEmail()` in `includes/mailer.php` uses `PHPMailer::ENCRYPTION_SMIME`, which doesn't exist: with
      `SMTP_SECURE = 'ssl'` every email would fail. Fine while the server uses `'tls'`. Should be `ENCRYPTION_SMTPS`
      (the weekly stock email already uses that).

- [x] Duplicate copies removed (UX phase 1): `app/exec/*(001).php`, `settings002.php`, `dashboard1.php`,
      `api/leads/submit1.php`. Delete them on the server too.
- [x] Done 2 Dec 2026 (Sfiso: delete): `careers.php`, `careers/`, `news/`, `outreach/`, `newsletter/`, `public/`,
      `vehicle/`, `broker/brokers.php`, `includes/careers.php`, `includes/outreach.php`, `includes/newsletter.php`,
      `api/outreach/`, `api/newsletter/`, `sitemap/news.php` deleted; their URLs answer 410 Gone (`.htaccess`).
      Their database tables are kept.
- [ ] `includes/cache.php` and `includes/cache-reset.php` aren't used anywhere. Keep for the public-site work or remove.
- [ ] Migration 0010 (cars `variant`, `vin`, `mm_code` and the other vehicle-detail columns) isn't in `db/`, so a
      database built from the repo lacks those columns and the broker "My desk" page fails on it. Recover 0010 from the
      server schema or write an idempotent replacement.
- [ ] Rewrite the stale `README.md` setup section.
- [ ] Confirm `browse-additions.css` and `mobile-hero-nav-fix.css` are merged and deleted, and that nothing references them.
- [ ] Move inline styles out of portal pages as you touch them. The three leads pages are done (CRM); the broker
      dashboard and earnings pages still have plenty.
- [x] The missing `broker.css` link was dropped from `views/layout-app.php` (UX phase 1).
- [ ] Pages not yet redone still show their own message banners or native `confirm()` boxes (e.g. broker inventory);
      they move to the toast and confirm sheet in phases 3–4. Admin pages are done (phase 4), except the Users bulk
      confirmation and the Add dealership / Invite admin forms, which still use the older dialog.
- [x] `app/admin/database.php` (the raw database tool): **kept as it is** (Sfiso, 29 Nov 2026), with its own styling,
      as an emergency tool. Not in the menu.
- [ ] Dealer and exec pages are done (phase 2), except Analytics and the exec Invitations page, which still use their
      older styles. Import was redone in phase 5 (29 Nov 2026).
- [ ] **Website import is retired** (Sfiso, 29 Nov 2026): hidden from every page, and `/app/dealer/import-website`
      now just opens the Import hub. Delete later: `app/dealer/import-website.php`,
      `includes/importers/WebsiteImporter.php` and `includes/importers/SchemaOrgVehicleParser.php` (only website import
      loads them; keep `MotusShowroomParser.php` until the old Motus importer goes, below). Old runs stay in the import history.
- [x] The four dealer patch stylesheets were deleted (UX phase 2, 28 Nov 2026): `dealer-dashboard-patch.css`,
      `dealer-analytics-patch.css`, `dealer-settings-leads-team-patch.css`, `exec-leads-patch.css`. **Delete them on
      the server too.** One of them hid anything wider than the screen; with it gone, two phone layouts that were too
      wide (Leads, Today) were found and fixed properly.
- [x] The broker Settings page was wider than a phone screen: rebuilt in UX phase 3.
- [x] UX phase 3 deleted `assets/css/broker-inventory.css` and `assets/css/desk-org.css`. **Delete them on the server too.**
- [ ] Broker Settings says the desk link "can only be changed once", but nothing enforces it (the rename can be repeated).
      Decide: enforce it (e.g. refuse when an audit `salesdesk.slug_renamed` entry exists) or change the wording.
- [ ] Cars listed through the step form before 28 Nov 2026 have web addresses missing every capital letter
      (e.g. `2022-oyota-orolla`): the letters were stripped before lowercasing. Fixed for new cars. The old addresses
      still work, so they're left alone (renaming would break links brokers have shared).
- [ ] Notifications (every role) still has its old look and small text; it's in the phase 5 sweep.
- [x] **Edit a car** after it's listed: built 30 Nov 2026 (`claude/edit-car`, 0032, `decisions/car-editing.md`).
- [ ] When the importer branches merge, keep commission out of the CSV importer's refresh (see `decisions/car-editing.md`).

- [x] **Motus import failed with "no stock list" (mid-Nov to 29 Nov 2026).** Cause: our request carried a Range header, and
      Motus started answering it with "206 Partial Content" containing the gzip-compressed page (about 25 KB), which curl
      didn't unpack. Fixed by dropping the Range header and letting curl negotiate and unpack compression
      (`CURLOPT_ENCODING`), with a gzdecode fallback. The importer also now reports what each fetch got back.
- [x] **Motus import: photos/features missing on some cars, progress bar stuck (29 Nov 2026).** Cause: a car only counted
      as "done" once it had an engine size, and the detail-page queue always started from the lowest car id. Cars whose
      page failed or showed no engine size stayed at the front of every batch, so the queue never reached the rest.
      Now a car is done once its detail page is applied, failures go to the back and are set aside after 3 tries, and
      a re-import keeps each car's progress.
- [ ] **Westvaal import go-live (0030):** run 0030, add the `westvaal-nightly.php` cron line from Admin → Scheduled
      jobs, then either wait for the 01:30 run or press Run now (it runs in the background; the page shows progress and
      the result). If the 01:30 run doesn't appear, check the set-up notes on that page (full PHP path, logs folder). Switch Westvaal on per dealership in Platform controls. Built against the site as it was on
      29 Nov 2026 and tested locally with a stand-in site (the build machine can't reach westvaal.co.za), so watch the
      first real run's log in Scheduled jobs.
- [ ] **Westvaal branch dealerships:** after the first full Westvaal crawl, open Admin → Dealerships → Westvaal
      branches, check the names, add them (offline by default). Re-run 0030 first (it adds the address column), let
      one nightly run pass, then press "Fill in missing addresses" and add any it couldn't match by hand. Bring them online once there's an
      agreement with Westvaal.
- [ ] **Westvaal: one dealership per town (0045, 4 Dec 2026):** upload the files, run **0045** in Admin → Database
      updates *before* merging (it records each dealership's branch and its commission for new cars), then open Admin →
      Dealerships → Westvaal branches → One dealership per town, check each town's main dealership and name, untick
      any to keep apart, and Merge. Then add any branches still listed (they join their town). Next morning, check the
      Westvaal job's log in Scheduled jobs: each town's dealership should show all its departments' cars, none
      wrongly marked sold. Open question for Sfiso: merged departments' cars keep the commission they had.
- [ ] **Hatfield import go-live (0046, 4 Dec 2026):** upload the files, run **0046** in Admin → Database updates, add
      the `hatfield-nightly.php` cron line from Admin → Scheduled jobs (daily 00:50), then press Run now on "Hatfield
      stock" (about 4 minutes). Then Admin → Dealerships → Hatfield dealerships: check the names, type both commissions
      for each (no default), leave them offline, Add. Add the 5 addresses Hatfield's contact pages don't show (OMODA
      JAECOO N1 City and Amanzimtoti; Jetour Menlyn, Cape Gate and Silver Lakes). Bring them online once there's an
      agreement with Hatfield. The server must be able to reach `engineapi.e5.ix.co.za` (the job's log says so if not).
- [ ] **Hatfield: ask for a stock feed** (or iX's permission) once they're a customer. Today it reads the stock service
      their website uses (Sfiso, 4 Dec 2026). See `decisions/brand-importers.md`.
- [ ] **CFAO import go-live (0047, 5 Dec 2026):** upload the files, run **0047** in Admin → Database updates, add the
      `cfao-nightly.php` cron line from Admin → Scheduled jobs (daily 23:10). The first complete read of CFAO's ~6 100
      car pages takes about 5–6 nights (press Run now on "CFAO stock" during the day to speed it up). Branches appear in
      Admin → Dealerships → CFAO dealerships as their cars are read: type both commissions and Add (always offline).
      Bring them online only after speaking to CFAO (their robots.txt reserves their rights against wholesale copying).
      The server must reach `www.cfaomobility.co.za`.
- [ ] **NTT import go-live (0048, 6 Dec 2026):** upload the files, run **0048** in Admin → Database updates, add the
      `ntt-nightly.php` cron line from Admin → Scheduled jobs (daily 21:40). The first complete read of NTT's ~2 400 car
      pages takes 2–3 nights (Run now on "NTT stock" speeds it up). Then Admin → Dealerships → NTT dealerships: type both
      commissions for each and Add (offline by default). Bring them online once there's an agreement with NTT. The server
      must reach `www.nttgroup.co.za`.
- [ ] **Motus Select go-live (0049, 6 Dec 2026):** upload the files, run **0049** in Admin → Database updates, and in
      the crontab replace the old `motus-weekly.php` line with the `motus-nightly.php` line from Admin → Scheduled jobs
      (daily 04:10). The first complete read of Motus Select's ~6 400 car pages takes several nights (Run now on "Motus
      stock" during the day speeds it up). Existing Motus dealerships are linked by name (when the job runs or Admin →
      Dealerships → Motus dealerships opens) and keep today's commission; check that list for any left "Not linked yet".
      Their old cars carry over; old VW new cars are marked sold once every page has been read. New Motus dealerships:
      type both commissions and Add (offline by default). The server must reach `www.motusselect.co.za` and
      `motusselectprodzrs.blob.core.windows.net`.
- [ ] **Motus: after 0049 has run on the server,** delete the old showroom importer: `views/partials/import/motus-legacy-page.php`,
      `includes/motus_weekly.php`, `cron/motus-weekly.php` (once the crontab line is gone),
      `includes/importers/MotusApiImporter.php`, `includes/importers/MotusShowroomParser.php` and
      `app/dealer/api/motus-enrich-batch.php` (check nothing else loads them first).
- [ ] **Motus: decide on getWorth** (Motus's car-buying arm), listed on Motus Select as a dealership with about a fifth of
      the cars. See `decisions/brand-importers.md`, "Motus Select".
- [ ] **CMH import go-live (0050, 6 Dec 2026):** upload the files, run **0050** in Admin → Database updates, add the
      `cmh-nightly.php` cron line from Admin → Scheduled jobs (daily 22:20). The first complete read of CMH's ~1 900 car
      pages takes two or three nights (Run now on "CMH stock" speeds it up). Then Admin → Dealerships → CMH dealerships:
      type both commissions for each and Add (offline by default); add the address on the dealership for the three not
      on CMH's dealer list. Bring them online once there's an agreement with CMH. The server must reach `cmh.co.za` and
      `www.carshophub.co.za`.
- [ ] **NMI import go-live (0058, 10 Dec 2026):** upload the files, run **0058** in Admin → Database updates, add the
      `nmi-nightly.php` cron line from Admin → Scheduled jobs (daily 20:50). The first complete read of ~1 500 car pages
      takes a night or two (Run now on "NMI stock" speeds it up). Then Admin → Dealerships → NMI dealerships: type both
      commissions for each and Add (offline by default). Bring them online once there's an agreement with NMI. The server
      must reach `mywheels.co.za`, `content.nmi.co.za`, `nmi.co.za` and NMI's brand sites (audicity.co.za,
      audicenturycity.co.za, nmitoyota.co.za, nmiford.co.za, baronsvw.co.za, nmigwm.co.za, nmichery.co.za,
      nmigeely.co.za, nmimg.co.za, nmiomodajaecoo.co.za, www.nmihino.co.za, www.lexuscenturion.co.za, nmicommercial.co.za).
- [ ] **Alpine import go-live (0059, 10 Dec 2026):** upload the files, run **0059** in Admin → Database updates, add the
      `alpine-nightly.php` cron line from Admin → Scheduled jobs (daily 00:20); Run now on "Alpine stock" fills the copy
      in under a minute. Then Admin → Dealerships → Alpine dealerships: type both commissions and Add (offline by
      default); add each dealership's street address. The server must reach `engineapi.e5.ix.co.za` and
      `image.blob.ix.co.za` (already used by Hatfield).
- [ ] **BB import go-live (0060, 10 Dec 2026):** upload the files, run **0060** in Admin → Database updates, add the
      `bb-nightly.php` cron line from Admin → Scheduled jobs (daily 19:50). Run now on "BB stock" (or the first night)
      reads the 76 sites in ~8 minutes and then the ~520 car pages one at a time (about 6 seconds each, so the first full read takes two nights; a web "Run now" stops
      after ~17 minutes, so the rest comes the next night). Then Admin → Dealerships → BB dealerships: type each branch's
      commission and Add (offline by default); add each dealership's address. The server must reach `bbgroup.co.za` and
      BB's dealership sites (every site linked from bbgroup.co.za/branches/; 58 with used cars on 10 Dec 2026, e.g.
      bbsinoville.co.za, bbgwmmontana.co.za, bbhatfieldnissan.co.za, bydpolokwane.co.za, galacticauto.co.za).
- [ ] **BB: ask for a stock feed** once they're a customer. See `decisions/brand-importers.md`.
- [ ] **Super Group import go-live (0061, 11 Dec 2026):** upload the files, run **0061** in Admin → Database updates,
      add the `supergroup-nightly.php` cron line from Admin → Scheduled jobs (daily 02:40). Run now on "Super Group stock"
      (or the first night) reads the stock list at once; the ~2 200 car pages take two to three nights (until then cars
      show one photo, without VIN or description). Then Admin → Dealerships → Super Group dealerships: type both
      commissions and Add (offline by default); check addresses without a town. The server must reach
      `www.supergroupdealerships.co.za`, and buyers' browsers load the photos from `d2kns8mn2a7yzy.cloudfront.net`.
- [ ] **SMG import go-live (0062, 11 Dec 2026):** upload the files, run **0062** in Admin → Database updates, add the
      `smg-nightly.php` cron line from Admin → Scheduled jobs (daily 03:10). The first full read of ~1 875 car pages takes
      about a week (SMG's server is slow; Run now during the day speeds it up); SMG's branches appear in Admin → Dealerships → SMG dealerships as their cars' pages are read.
      Type both commissions and Add (offline by default); add each dealership's street address. The server must reach
      `smg.co.za` (photos load from there too).
- [ ] **SMG: ask for a stock feed** once they're a customer. See `decisions/brand-importers.md`.
- [ ] **Eastvaal import go-live (0063, 11 Dec 2026):** upload the files, run **0063** in Admin → Database updates, add
      the `eastvaal-nightly.php` cron line from Admin → Scheduled jobs (daily 01:50). Run now on "Eastvaal stock" (or the
      first night) reads the car list and the ~650 car pages in about half an hour. Then Admin → Dealerships → Eastvaal
      dealerships: type both commissions and Add (offline by default). The server must reach `www.eastvaal.co.za`, and
      buyers' browsers load the photos from `cdn.cmscloud.co.za`.
- [ ] **Eastvaal: ask for a stock feed** once they're a customer. See `decisions/brand-importers.md`.
- [ ] **Rola import go-live (0069, 22 Dec 2026):** upload the files, run **0069** in Admin → Database updates, add the
      `rola-nightly.php` cron line from Admin → Scheduled jobs (daily 04:40). Run now on "Rola stock" (or the first
      night) reads the stock list at once and the ~1 060 car pages in about 40 minutes (until a car's page is read it
      shows one photo, without VIN). Then Admin → Dealerships → Rola dealerships: type both commissions and Add (offline by
      default). The server must reach `www.rola.co.za`; buyers' browsers load the photos from `d2kns8mn2a7yzy.cloudfront.net`
      (already used by Super Group).
- [ ] **Rola: watch the photos** in the first weeks, and ask for a stock feed once they're a customer.
- [ ] **Super Group: watch the photos** in the first weeks (signed links renewed as they expire; see
      `decisions/brand-importers.md`), and ask for a stock feed once they're a customer.
- [ ] **Hatfield: run the Hatfield refresh once** after uploading the colour fix (`NormalizesVehicleFields.php`): ~65 cars
      with long two-tone colour names failed to import before and come in then.
- [ ] **NMI: ask for a stock feed** once they're a customer. See `decisions/brand-importers.md`.
- [ ] **CMH: ask for a CarShopHub stock feed** once they're a customer. See `decisions/brand-importers.md`.
- [ ] **CFAO: speak to CFAO** about listing their stock, or ask for a feed. See `decisions/brand-importers.md`.
- [ ] **Westvaal: ask for a stock feed** once they're a customer (Keyloop already feeds cars.co.za / AutoTrader). Today
      it reads their public pages (Sfiso, 29 Nov 2026). See `decisions/brand-importers.md`.

- [ ] **Analytics go-live (0074, 27 Dec 2026):** upload the files, run **0074** in Admin → Database updates (traffic counts
      from that day), and tell brokers with an announcement that dealerships and sales execs can see their desk's figures
      (the privacy policy promises notice). See `decisions/analytics.md`.
- [ ] **Admin analytics go-live (0078, 28 Dec 2026):** upload the files and run **0078** in Admin → Database updates, after
      0074–0077. Visits to SalesDesk as a whole count from that day. Confirm who sees what (`decisions/analytics.md`, "Admin").
- [ ] **Analytics: confirm the other defaults** (earnings hidden, other dealerships not named). Free on every plan: confirmed
      by Sfiso, 27 Dec 2026.

## Product backlog (not urgent)

- [ ] Broker over the **network** limit: let them pick memberships to keep (today they just can't apply or accept).
- [ ] Let brokers pick which network names their desk (today: the first one joined).
- [ ] Email invitations for people not yet on SalesDesk (token sign-up into a network).
- [ ] Group overview for Enterprise owners (combined stock and leads across dealerships).
- [ ] Slug history + 301s when a business is renamed. (Single-dealership slugs are fixed today; check whether renames still
      break hub URLs.)
- [ ] Replace "first-listed desk" linking on /cars-for-sale/ and in sitemap-cars.
- [ ] Buyer stickiness across desks (deferred by decision).
- [ ] Impersonation ("view as"): deferred.
- [ ] Launch offer for existing brokers: undecided.

## Speed pass (30 Nov 2026, branch `claude/variant-and-speed`, migration 0034)

Measured locally with ~6 600 cars and ~6 000 desk listings (the server has far more cars since the Motus and Westvaal
imports). Before → after (median page time, warm):

| Page | Before | After |
|---|---|---|
| Homepage | 170 ms | ~20 ms |
| Cars for sale | 94 ms | ~40 ms |
| Car page | 35 ms | ~10 ms |
| Desk directory | 85 ms | ~30 ms |
| Dealer dashboard | 147 ms | ~20 ms |

Causes found: count queries that joined cars × leads × sales execs (rows multiply as stock grows) on the dealer
dashboard, dealer analytics and car page; the "first desk" derived table built from every desk listing on the
homepage, Cars for sale and car page; the same facet counts recomputed on every visit. Phases 1 and 2 made no
measurable difference. Also fixed: "Revenue attributed" on the dealer dashboard and analytics was inflated by those
joins. Not measurable locally: car photos served full size from the feeds' hosts, and the server's own load (Monday's
hourly broker stock email job, the nightly Westvaal import). Still to do: a PageSpeed Insights run on the live site.

## Front-end and speed audit (2 Dec 2026)

Full report: the "SalesDesk front-end and performance audit" doc (Claude Docs, 2 Dec 2026); summary in the project doc
`claude/audit-2026-12-02.md`. Measured locally with 60 dealerships, 300 desks, 6 600 cars, 40 000 desk listings and
250 000 car views (Lighthouse 12, mobile). Fixes go in three branches, in order.

**Priority 1, branch `claude/perf-p1` (done).** Before → after, measured on the same data:

| Page | Before | After |
|---|---|---|
| Homepage (Lighthouse mobile) | score 74, 1.9 MB, LCP 11.3 s | score 96, 241 KB, LCP 2.6 s |
| Cars for sale | 74, 3.8 MB, LCP 13.4 s | 97, 368 KB, LCP 2.5 s |
| A desk's storefront | 74, 2.7 MB, LCP 12.8 s | 97, 291 KB, LCP 2.5 s |
| Desk directory | 7.7 MB of photos, 142 ms warm | 616 KB, 4 ms warm |
| Broker Marketplace | 75, 3.7 MB, LCP 14.9 s | 98, 332 KB, LCP 2.3 s |
| Dealer Inventory | 74, 3.2 MB, LCP 13.9 s | 98, 299 KB, LCP 2.3 s |
| Broker Networks | 319 queries, 72 ms | 23 queries, 25 ms |
| Admin → Dealerships | 198 queries, 39 ms | 21 queries, 8 ms |

(The photo figures use 400 KB test photos; dealers' phone photos are up to 2 MB, so the live gain is larger.)

- Card photos: hand-uploaded photos get a 640 px WebP copy (`includes/car_thumbs.php`) used by every card and list;
  the car page keeps the full photo. Imports keep full size (Sfiso: "only for uploads"). Existing uploads: Admin →
  Scheduled jobs → Photo thumbnails → Run now, until it says every photo is done.
- Card grids: first 4 photos eager (the first `fetchpriority="high"`), the rest lazy.
- JavaScript is compressed: Apache serves `.js` as `text/javascript`, which the `.htaccess` DEFLATE list lacked
  (public.js 42 KB → 12 KB on the wire). Icons and the manifest added too.
- Desk directory listing and province counts cached (2 and 5 minutes; searches aren't cached), and the stats strip.
- Car search API: the count is cached for a minute, and the live "Show N cars" counter asks for the count only
  (`count_only=1`). **Bug fixed:** a filtered search returned the right total but no cars (parameters in the wrong
  order). The site itself only uses the API's count, so nothing visible broke, but any other caller would have.
- N+1 queries: plan and limit lookups cached per request and loaded in one go for lists (`sdPrimeAccounts()`); network
  perks (`sdNetworkPerkSummaries()`) and Admin → Dealerships access (`sdResolveAdminDealerAccessMany()`) batched.

**Priority 2, branch `claude/perf-p2` (done).**

| What | Before | After |
|---|---|---|
| Stylesheets that hold up the first paint | public 7–9, portal 8–11, auth 7 | 1–2 everywhere |
| Connections to Google before text shows | 2 (fonts.googleapis.com, fonts.gstatic.com) | none |
| Login / broker dashboard, first paint (Lighthouse, real throttling) | 2.1 s | 1.6 s |
| `public.js` | 42 KB | 33 KB (share, finance, car request load only where used) |
| A first visit or bot hit on any page but a car | a `visitor_sessions` row + a cookie + a saved-cars request | nothing |
| A returning visitor's page view | a `visitor_sessions` UPDATE every time | at most every 15 minutes |
| Dealer Cars page | 100 cars, 264 KB, 201 forms | 48 a page, 112 KB, 2 forms |
| `information_schema` queries per page | 2–7 | 0 (one query every 10 minutes) |

Caveat on the numbers: the test machine can't reach Google, so the "before" pages ran without web fonts at all; on
the live site they also downloaded the same fonts, from Google, after two extra connections. The homepage's
Lighthouse score there (≈90) includes the fonts; it was 96 only because the fonts never arrived.

- `sdCssBundle()` (`includes/assets.php`) writes `assets/css/_bundle-*.css` on first use; if `assets/css/` isn't
  writable it falls back to the separate links. Fonts: `assets/css/fonts.css`, `fonts-app.css`, `assets/fonts/site/`.
- Dealer and exec Cars lists: `includes/inventory_list.php` (pages of 48; counts by subquery instead of a
  broker_inventory × leads join).
- Readiness checks: `includes/schema.php`; every `sdXReady()` now asks it. Admin → Database updates and the Database
  tool clear it, so a feature switches on as soon as its migration runs.
- Admin → Database kept Google Fonts until P3 (now gone; see below).

**Priority 3, branch `claude/perf-p3` (done, 4 Dec 2026).**

- **Strict Content-Security-Policy** (`includes/security.php`): `script-src 'self'`, `style-src 'self'`, no
  `'unsafe-inline'`, no cdnjs, no Google; plus `object-src 'none'`, `base-uri 'self'` and `report-uri
  /api/csp-report.php` (anything a browser blocks is written to the PHP error log as `[SalesDesk CSP] …`, at most 20
  lines a minute). Every page was swept in every role with the policy on: 0 violations. Escape hatch while fixing a
  page: `define('SD_CSP_STRICT', false);` in `includes/config.php` puts back the old inline-allowed policy.
- Inline code moved out: sign-in, sign-up (every step), reset password and verify email → `assets/js/auth-pages.js`
  and classes in `auth.css` (OTP boxes start from `form[data-otp-hidden]` in `global.js`); Notifications →
  `notifications.css` / `notifications.js` (and the design-system pager); dealer and exec analytics bars →
  `data-sd-h` / `data-sd-w` / `data-sd-bottom`, sized by `app.js`; exec status page → `exec-guard.css`; Admin →
  Database → `admin-database.css`, `admin-database-login.css`, `admin-database.js` (DM Sans / DM Mono instead of
  Google's IBM Plex; also fixed: its overview crashed with "renderOverview(): Argument #3 must be of type PDO"); the
  retired website-import page is now just its redirect.
- Deleted: `assets/js/home1.js`, `assets/js/dealer-search.js` (the sign-up page had its own copy), old logos in
  `assets/img/` (`favicon.png`, `icon.png`, `icon1.png`, `logo.png`, `logo1.png`, `logo-icon.png`, `logo-mark.png`)
  and a 1-byte `assets/img/jpg`, `app/visitor/visitor.php`, and empty stray files named `app` in `api/dealers/`,
  `api/salesdesks/`, `app/visitor/`, `cars-for-sale/car-detail/`, `desks/`. The brand pack (`assets/img/brand/`) stays:
  most of it isn't used by the site, but it is the brand kit.
- Caching: images with `?v=` and car photos under `/uploads/cars/` (never rewritten in place) are cached for a year.
- HSTS: `Strict-Transport-Security: max-age=31536000` on HTTPS responses (no subdomains, no preload).
- `og:image` is always a full address (`layout-public.php`); Cars for sale's fallback pointed at a missing
  `og-default.jpg`, now `hero.jpg`.
- Accessibility: Previous / Next page links named on Cars for sale, desks and /desks/ (they lost their text on phones);
  nothing under 12 px on the sign-up pages. Heading order passed Lighthouse on every page checked.
- Migration **0044** (`db/0044_vehicle_detail_columns.sql`): the vehicle detail and import columns (and
  `vehicle_imports`) that migrations 0010–0011 added on the server but were never committed. A no-op on the live
  database; a database built from the repo now matches it.

Left from the audit, not done (low value, or Sfiso's call): one tokens file instead of two, `dealer.css`'s 20
`!important`, raw colours in `invoice.css`; deleting the retired website importer
(`includes/importers/WebsiteImporter.php`, `SchemaOrgVehicleParser.php`, `app/dealer/import-website.php`).
