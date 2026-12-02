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
      files), and make `.htaccess` block `*.log` (it doesn't yet).
- [ ] Non-admin sessions aren't re-checked on each request, so a suspended user stays signed in until their session
      expires.
- [ ] `reinstateDealer()` reactivates every paused car, including ones under a superadmin listing hold.

## Before going live with billing

- [x] PayFast tested and switched to live (Sfiso, 30 Nov 2026: "the PayFast payment works and is active").
- [ ] Check the `salesdesk_bank_*` platform config holds the real banking details (used on business and commission
      invoices).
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
- [ ] Emails already sent (new-lead, follow-up reminders) can't be recalled by the POPIA scrub. Keep this in mind for
      the privacy policy wording.

## Cleanup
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
      loads them; keep `MotusShowroomParser.php`, which Motus import needs). Old runs stay in the import history.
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
- [ ] **Westvaal: ask for a stock feed** once they're a customer (Keyloop already feeds cars.co.za / AutoTrader). Today
      it reads their public pages (Sfiso, 29 Nov 2026). See `decisions/brand-importers.md`.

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
