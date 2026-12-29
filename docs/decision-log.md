# SalesDesk — decision log

Decisions Sfiso made in planning sessions (Sep–Nov 2026) that aren't already spelled out in `decisions/`. Newest
decisions win. Undecided items are marked **(undecided)**: ask before building on them.

## Front end and URLs
- Systematic front-end UX/UI cleanup. All CSS and JS in external files, using shared resources as much as possible.
- Cleanup order: layout-public header nav → homepage → cars-for-sale index → car detail → the rest.
- `browse-additions.css` was meant to be merged into `browse.css`, and `mobile-hero-nav-fix.css` into another
  stylesheet. Check they're merged and gone.
- Extensionless URLs site-wide. Legacy `/c/` URLs 301 to `/cars-for-sale/`.

## Lean MVP (Oct 2026)
- Working toward a market-ready MVP focused only on operations.
- Removed entirely (pages, admin screens, code): News & Reviews, Our Outreach, Our Story, Careers, Help Center,
  Contact Us, newsletter. **Database tables kept, not dropped.**
- Broker-facing copy rewritten. Positioning: the desk is the broker's showroom, not "sharing links".

## Admins and superadmin
- Admins can create dealerships with no principal (waiting for principals was costing them), and approve or decline
  sales exec applicants. Each admin is scoped to what they manage.
- Superadmins can deactivate users (Suspend / Reactivate), and import or refresh inventory on principal-owned
  dealerships even while the principal is active (dealers don't always refresh stock).
- Full user deletion: **(undecided)**. The proposal is permanent delete for accounts with no history, and erasing
  personal data for the rest.
- Settled by the dealer workspace model: admins are read-only on principal-owned dealerships unless the principal
  delegates. They operate fully only on no-principal dealerships.

## Pricing model (Dec 2026)
- Full model in `decisions/pricing-model.md` (decided 6–7 Dec 2026, **not built**). Brokers pay nothing: Bronze /
  Silver / Gold tiers by verified audience or results on Salesdesk (followers don't necessarily equal outcomes).
  Dealers: Free (1 exec, no paid listings), Pro R3 000 (15 execs, R1 500 kept, 3 000 credits), Elite R4 500 (30 execs,
  R2 000 kept, 5 000 credits); one dealership per account; top-up fee 20% Pro / 10% Elite, the only cut on credit;
  brokers keep the full listing fee. A single Westvaal Motor Group account is parked.
- **9 Dec 2026 (Sfiso):** the new pricing is live. **Followers are no longer a tier route**: every broker starts on
  Bronze and moves up automatically, with no admin check, on unique desk visitors or confirmed leads only (Silver 1 000 /
  10, Gold 5 000 / 50, last 90 days). Connecting social accounts is optional, and verified followers are extra
  information shown **only to dealerships and sales execs** (the paid listings desk picker and the dealer Brokers
  page), never to buyers. Details in `decisions/pricing-model.md` §"Followers are information, not a route".
- **9 Dec 2026 (Sfiso):** the public site keeps only the **Brokers and Dealers** pages. `/pricing` and
  `/how-it-works/sales-exec` are gone from the header, footer and sitemap: `/pricing` sends brokers to the Brokers
  page and everyone else to the Dealers page (302, it depends on the visitor); `/how-it-works/sales-exec` 301s to the
  Dealers page. The Brokers and Dealers pages themselves were left as they are, on Sfiso's word; see open items.

## Organisations, networks and attribution
- September's "desk organisation" model (admin-run online dealerships with a 3-brand rule) was **replaced** in November by
  the business-org model: the org is the business account, brokers never create orgs, open marketplace with VIP networks.
  The two production orgs were deleted (0020).
- Organic search: whichever desk (or the platform) a Google result lands the buyer on gets the lead. Marketing a desk
  is the broker's own job.
- Last-click attribution kept. Buyer stickiness across desks is deferred.
- **13 Dec 2026 (Sfiso): client locks replace last click for repeat buyers.** A buyer who confirmed an enquiry through a
  broker is that broker's client for 6 months from their latest enquiry, through a sale or a lost lead; commission
  enquiries only; SalesDesk never locks a client. See `decisions/client-locks.md`.

## Plans and billing (Nov 2026)
- Full model in `decisions/plans-and-billing.md`. Key points: two paying account types (Broker, Business);
  broker Free/Pro only (Enterprise dropped); Business Free/Pro/Enterprise; PayFast for online payment; Business Pro pays
  online and Enterprise is invoiced (EFT); VIP perks shipped one by one; prices exclude VAT.
- Launch offer for existing brokers: **(undecided)**.

## Leads and buyer data
- Brokers see **status only, no buyer contact details** (decided 28 Nov 2026): the buyer's first name, the car, the stage
  and key dates. No phone, email, message, notes or activity, on the page or in emails. Reasoning: enquiries also go
  directly to the dealership, and brokers don't have to engage the buyer.
- CRM v1 (28 Nov 2026), full detail in `crm/spec.md`: for dealerships and execs first; manual assignment with an
  automatic default (the uploading exec) and an Unassigned queue; execs see only their assigned leads; the core CRM is
  free on every plan, and advanced parts will be Business Pro / Enterprise; click-to-WhatsApp/call/email with
  automatic logging (SalesDesk sends nothing to buyers); alerts at 2 business hours untouched and 5 days stale.

- **Platform sales** (decided 28 Nov 2026): a lead that came in with no broker (platform car page) is worked by the
  dealership like any other, and closing it still invoices the dealer the **full commission**, all of it to SalesDesk.
  The commission row has no broker and keeps the usual fee/net split (the database requires net > 0), but it can't
  enter the payout pipeline: it goes approved → paid when the dealer's invoice is settled (Admin → Payouts →
  Platform sales). The invoice shows a single "Commission (platform sale)" line. No network bonus applies.

- **CRM go-live answers** (28 Nov 2026): business hours Mon–Fri 08:00–17:00 and Sat 08:00–13:00; only the principal
  assigns leads; no explanation on the broker leads page about the missing contact details; the POPIA clean-up may
  blank the buyer `notes` in old `lead.status_changed` audit entries (the only change ever made to audit entries;
  nothing is deleted).
- **Scheduled jobs page** (28 Nov 2026): the server's cron still starts every job, and Admin → Scheduled jobs (0028)
  shows each job's runs, warns when cron stops, gives the crontab lines and has "Run now" (superadmin, step-up).

- **Logged-in UX campaign** (28 Nov 2026, `ux/brief.md`): bottom tab bar on phones; left sidebar on desktop for every
  role; the serif italic page title for every role; order: foundation → dealer/exec → broker → admin. The public
  website comes later. Phase 2 (dealer and exec screens) and phase 3 (broker screens) built 28 Nov 2026 within those
  decisions; no pricing, visibility or money rules changed.

- **Importers** (29 Nov 2026, UX phase 5): Import is a hub (`app/dealer/import`) with importers for every dealership
  (CSV) and brand importers (Motus first). A superadmin switches a brand importer on per dealership in Admin →
  Dealership → Platform controls (0029); there's no automatic detection. Verified sales execs at that dealership get
  the brand importer too (Motus only, not CSV); the principal is told about every exec import and every import is
  audited. **Website import is retired**: hidden from every page and marked for deletion later.
- **One Westvaal dealership per town** (4 Dec 2026, 0045): Westvaal's departments (Hyundai, Isuzu, Foton … Westvaal
  Secunda) are one SalesDesk dealership per town, not one each. Secunda's merge into the principal's Westvaal Secunda.
  No group business account for now. Details: `decisions/brand-importers.md`.

## Editing cars (30 Nov 2026)
- Full detail in `decisions/car-editing.md`. **Commission is locked on the lead**: a broker earns the commission showing
  when the buyer enquired, so editing a car only changes it for new enquiries (0032). **Imported cars:** the stock feed
  owns price, details and photos (read-only on the edit page); commission, features and network-only stay editable, and
  refreshes never overwrite commission.
- **Sold cars leave the portal** (30 Nov 2026): marking a car sold takes it off SalesDesk, so it also leaves the dealer and
  exec Cars pages, their counts and the dashboards' car lists, and from brokers' My desk (including the paused-cars
  section) and every "cars on desk" count (business network roster, Find brokers, admin views). The rows stay in the
  database (leads, commissions, views and tracking links need them), and leads on it still show in Leads and the
  broker's activity feed. Analytics still counts it in its period's top cars and deals.

## Broker portal uniformity (30 Nov 2026)
- **My desk works like the Marketplace:** the same filter bar (search, make, commission, networks, plus Status and a
  desk sort: recently added, highest commission, most leads, most views, price), the same 12-per-page pager, and one car
  card for both (`views/partials/broker/car-card.php`). Desk-slot counts are live cars, the same count the limit enforces.
- **Share links** now use the desk address (`/cars-for-sale/{desk}/{car}/?ref=`). The old `/c/{car}/?ref=` links that
  brokers already sent returned 404; `.htaccess` now sends them to the platform car page with `?ref=` kept, so the
  broker still gets the lead.

## Public site, mobile (30 Nov 2026)
- Keep the public design as it is; fix alignment on phones, page by page (desks first). Details in
  `decisions/public-ux-system.md`.
- The desk storefront's "Cars on this desk" counts exactly the cars it lists (live cars from active dealerships). It
  used to count every desk row, sold and dealer-paused included; its "Listing views" was also multiplied by the number
  of enquiries (fixed).

## Speed audit (2 Dec 2026)
- Fix the audit's findings in its order, one branch per priority (`claude/perf-p1`, `-p2`, `-p3`). Details and
  numbers in `open-items.md`.
- Small card photos **only for photos uploaded by hand**. Imported and linked photos stay as they are. The copies are
  640 px wide WebP (the audit suggested 480; 640 stays sharp on phone screens at about 25–40 KB).
- Priority 2 (4 Dec 2026): fonts self-hosted with the same families and axes each layout asked Google for (public and
  auth: DM Sans with optical size; portal: DM Sans weight-only), so the site looks the same. Dealer and exec Cars:
  48 cars a page (the audit said 24–48).
- Priority 3 (4 Dec 2026): strict CSP on every page (no inline scripts or styles), with violation reports to the PHP
  error log and an `SD_CSP_STRICT` escape hatch in config. HSTS for a year without subdomains (mail / cPanel hosts may
  lack certificates). Admin → Database uses the portal's fonts instead of IBM Plex. Unused old logos deleted; the brand
  pack kept. Migration 0044 restores 0010–0011's columns for databases built from the repo (no-op on live).

## Analytics (27 Dec 2026)
- Brokers, dealerships and execs each get an Analytics page with week, month, 90 days, 6 months, year and all time.
- **Dealerships and execs see all of any broker's analytics**, to decide which desks to place cars on. Earnings and buyers'
  details stay private. Details in `decisions/analytics.md`.
- Analytics is **free on every plan**, seeing brokers' analytics included.
- 28 Dec 2026: **admins get Analytics too** (0078). Superadmins see all of SalesDesk, money and dealer groups included; other
  admins the dealerships they manage. Visits to SalesDesk as a whole are counted from the day 0078 runs.

## Safety release (27 Dec 2026)
- Suspending anyone signs them out straight away, and signing up again can't lift a suspension.
- A suspended dealership is offline, and only the cars that were on sale come back with it (0075).
- A suspended broker's desk goes offline, and comes back when they are reactivated (0076).
- Paid listings running on that desk end, and **the dealership gets credit back for the unused days** (0077), because it did
  nothing wrong. The broker keeps the fee for the days shown (Claude's default, told to Sfiso 28 Dec 2026). Details in
  `decisions/superadmin.md`, "Suspensions".

## Payments by EFT and dealer prices (28 Dec 2026)
- No payment company has accepted SalesDesk: customers pay invoices by EFT, with an account number as the reference (0079).
- Pro R10 000 with 10 000 credits, Elite R20 000 with 20 000 credits (0080). SalesDesk keeps R5 000 and R10 000. The 100 / 200
  desks are what the credits can buy, not a cap.
- SalesDesk's bank account is built in, and superadmins can change it. Details in `decisions/manual-payments.md`.

## The broker who brought the buyer (28 Dec 2026)
- A buyer belongs to the first broker whose link or desk brought them to SalesDesk, on any car and page, until they enquire or
  sign up (0081). **30 days** against other brokers (Sfiso's choice over 90), 90 days against SalesDesk.
- **The buyer is never asked** (Sfiso, later the same day, 0082): a buyer who changes browser or device is matched to the broker
  by internet connection, only when it points to one broker and isn't shared by a crowd. A broker's own link always wins.
- On unless the buyer switches it off. Details in `decisions/broker-memory.md`.

## Paying brokers (28 Dec 2026)
- Brokers' account numbers are encrypted (0083); superadmins see one in full only to pay it.
- A broker is paid a commission only once the dealership has paid SalesDesk for it: already in the terms, now enforced.
- Details in `decisions/broker-payouts.md`.

## A dealership's status and principal (29 Dec 2026)
- Superadmins can deactivate and activate any dealership, separate from online / offline, and install, replace, move or remove
  its principal. Details in `decisions/superadmin.md`.

## Content admin
- Whether content pages stay open to all admins: **(undecided)**. Most content features were removed in October,
  so this may be moot.
