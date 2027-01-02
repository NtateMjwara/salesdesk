# Brand importers (Motus Select, Westvaal, Hatfield, CFAO, NTT, CMH, NMI, Alpine, BB, Super Group, SMG, Eastvaal, Rola)

Decided with Sfiso, 29 Nov 2026. Code: `includes/imports.php` (the list and the switches), one importer class each in
`includes/importers/`, one page each in `app/dealer/import-<key>.php` and `app/exec/import-<key>.php`.

## What's decided

- **A brand importer is switched on per dealership by a superadmin** (Admin → Dealership → Platform controls → Brand
  importers, table `dealer_importers`, 0029). No automatic detection. Off = not on the Import hub, page refuses.
- **Verified sales execs** at a dealership with a brand importer switched on get that importer (brand importers only,
  no CSV). The principal is told about every exec import, and every import is in the audit log.
- **Adding a brand** is a class, a page pair and one `SD_IMPORTERS` entry; the switch, hub card, exec menu and history
  come for free. A brand needing its own stored data gets one migration.
- **Same rules for every brand importer:** commission is set once, on a car's first import (re-imports never change
  it); cars that leave the source are marked **sold**, never deleted, and go back on sale if they return ("Cars that come
  back", below); a car the dealership paused stays paused;
  photos are the source's own addresses (not copied to our server). **Imported cars keep up to 30 photos** (Sfiso,
  5 Dec 2026; `SD_IMPORT_MAX_PHOTOS`): brands often have 15–30 a car and they cost SalesDesk no storage. Hand uploads
  stay at the platform's 10 (`max_images_per_car`).
- **Long colour names are shortened** for every importer (10 Dec 2026, `fitColour()` in `NormalizesVehicleFields`):
  SalesDesk keeps 40 characters, and two-tone names ("Chronos Grey Metallic/Mythos Black Metallic Roof") made those
  cars fail to import (e.g. ~65 Hatfield cars). The body colour before the "/" is kept, else the name is cut at a word.
- **Website import is retired** (hidden; delete later, see `open-items.md`).

## Cars that come back (0086, 2 Jan 2027)

Sfiso saw the CFAO and Hatfield stock shrink. Part of it is real: between early December and 2 January the groups' own sites
went from 6 127 to about 5 940 (CFAO), 4 570 to 4 436 (Hatfield), 2 384 to 2 134 (NTT) and 1 875 to 1 780 (SMG); Alpine and
Eastvaal grew. The rest was ours, and is fixed:

- **A car an importer marked sold never came back**, for every group. Now it goes back on sale when it's on the group's site
  again (`includes/import_sold.php`: `sdImportMarkSold()`, `sdImportRelist()`; every importer uses them, and a new one must).
  `cars.import_sold_at` is set to the same time as `sold_at`, which is how an importer's sale is told from a person's.
  **It stays sold** when a person marked it sold, a lead on it was closed or an exec asked to close one as sold, it's on a
  SalesDesk hold, or the exec who listed it no longer works there. Commission and broker desks stay as they were; ended
  paid listings stay ended. Logged as `vehicle_import.relisted`; "N back on sale" in the job log and on the Import page.
- **Earlier mistakes:** running 0086 finds the cars importers marked sold (from the audit log); the next stock run puts back
  the ones still on the sites.
- **CFAO and NTT read new cars last.** Sold cars left straight away while new ones waited behind every re-read, so after the
  days the jobs weren't running the stock dipped (a test copy fell 18% below the site). New cars are now read first.
- **CFAO's sitemaps leave cars out** (see CFAO, below).

## Motus (0029; replaced by Motus Select in 0049, below)

Each Motus brand site has a showroom page whose embedded `VLPData` lists every branch's cars. The dealership gave its
showroom page and its exact branch name; discovery was one fetch, then photos and features were filled in a few cars at
a time (`enrichNextBatch`). Weekly refresh: `cron/motus-weekly.php`, Mondays 04:00. Details: `docs/architecture.md`.
Since 0049 this only runs until the migration has run on the server (`views/partials/import/motus-legacy-page.php`,
`includes/motus_weekly.php`, `MotusApiImporter`); after that those files can be deleted (`docs/open-items.md`).

## Westvaal Motor Group (0030)

**Source: public pages only, for now** (Sfiso, 29 Nov 2026). Asking Westvaal for a feed or permission to use their
search service is the cleaner long-term route; revisit once they're a customer.
**Stock: used and demo cars** (Sfiso, 29 Nov 2026). New-car stock is left out (it's priced against list prices and is a
different kind of sale).

How the site works (checked 29 Nov 2026): all ~40 branches share www.westvaal.co.za (NetDirector / Keyloop). The stock
pages `/used-cars/?page=N` and `/demo-cars/?page=N` list the whole group, 24 cars a page as schema.org data (712 used
over 30 pages, ~200 demo), but not the branch. Each car's own page has the branch (a NetDirector location id in the
`<body>` class, `location-<40 hex>`), the spec cells, the features list and the full gallery. Their search service and
API are off-limits by robots.txt, so we don't use them.

So:

- **One nightly job** (`cron/westvaal-nightly.php`, daily 01:30, `includes/westvaal.php`) keeps a single copy of the
  group's stock in `westvaal_stock`: it reads the stock lists, then the car pages it hasn't read (and each again after
  7 days). First run ~900 car pages (about 20–25 minutes, one request a second); after that only new cars. Cars that
  leave the site are marked gone only after a crawl that read every stock-list page, and never when a crawl finds
  fewer than half the cars of the last one.
- **A dealership picks its branch** and imports from that copy instantly (`WestvaalImporter`). One branch goes into
  one SalesDesk dealership (a second dealership picking the same branch is refused).
- **The same nightly job then refreshes** every dealership with Westvaal switched on, from its last import (branch,
  and the commission on its newest Westvaal car). Daily rather than weekly, because the refresh itself costs nothing
  once the copy is up to date. Cars are only marked sold when the copy is fresh (a complete crawl in the last 72 hours).
- **Descriptions:** lines that send the buyer straight to the dealership (phone numbers, email, "ask for …", "call …")
  are dropped on import, so enquiries come through the broker's desk. The feature list is added to the description.
- **Polite crawling:** one request at a time, a one-second pause, an honest user agent
  (`SalesDeskImporter/1.0`), only addresses robots.txt allows.

## Westvaal branches as SalesDesk dealerships (30 Nov 2026)

Sfiso: prepopulate SalesDesk with the Westvaal dealerships (except Westvaal Secunda, already on SalesDesk); they're
**run by the platform until a dealer principal joins**.

- **Admin → Dealerships → Westvaal branches** (`app/admin/westvaal-branches.php`, `includes/westvaal_branches.php`,
  superadmin + step-up). The branch list comes from the nightly stock copy, so the stock job must have run first.
- Each branch is shown as **new** (ticked), **looks like** an existing dealership by name (not ticked, e.g. Westvaal
  Secunda before its first Westvaal import), or **linked** (a dealership already imports it; can't be added again).
- Each ticked branch becomes a platform-managed dealership (`user_id` NULL, verified, its own business account, the
  superadmin as operating manager) with Westvaal switched on, linked to its branch by a first import with the
  commission set on the page (pre-filled from the newest Westvaal car on SalesDesk). The imports run after the page
  has answered.
- **Offline for now** is the default: cars are loaded and kept current but hidden (dealership `is_active` = 0) until a
  superadmin brings it online, because closing a deal sends a commission invoice and there's no agreement with
  Westvaal yet. "Live straight away" is the other option.
- So offline dealerships keep their branch and their nightly refresh while Westvaal is switched on for them (before
  this, only live dealerships did).
- Handover to a principal later works as for any admin-managed dealership (Platform controls → Handover).
- **Addresses** (30 Nov 2026, Sfiso asked). Each branch's address comes from its own used-car pages (the nightly job
  stores it in `westvaal_stock.branch_address`, a column added to 0030). For branches with only demo cars (demo pages
  show no address), it comes from Westvaal's contact page (`includes/data/westvaal-locations.php`, 39 sites, read
  30 Nov 2026), matched on the branch's name: "VW Westvaal Mashishing" gets "Westvaal VW Mashishing". New branch
  dealerships get their address when they're added; "Fill in missing addresses" on the page does the rest. An
  address someone already set is never changed. Branches that match neither (e.g. a brand site not on the contact
  page) are listed for a person to add.

## One Westvaal dealership per town (4 Dec 2026, 0045)

Sfiso: "hyundai westvaal secunda, foton westvaal secunda, isuzu westvaal secunda … that is the same dealership, just
different departments. We just need it to be Westvaal Secunda. The same thing is happening with other westvaal
dealerships." Westvaal's site lists each franchise department as its own NetDirector location, and the 30 Nov work
made each one its own SalesDesk dealership. Confirmed against Westvaal's contact page: about 40 sites in about 21 towns.

- **Decided:** one SalesDesk dealership per town, holding all of Westvaal's departments there. Secunda's departments
  merge into the existing **Westvaal Secunda** (it has its own dealer principal; the departments' cars go live under
  his dealership). Plans are unchanged: grouping every town under one Westvaal Motor Group business account is not
  part of this (see Open).
- **0045** adds `westvaal_dealer_branches` (branch id → dealership; a branch belongs to one dealership at most), filled
  from each dealership's last import. Before 0045 a dealership's one branch was worked out from its last import, and
  that still works until 0045 runs. It also adds the **commission for new cars** to `dealer_importers`
  (`default_commission_type/value`), filled from each dealership's newest Westvaal car. Without it, a merged
  dealership's new cars would take the commission of whichever department's car happened to be newest.
- **The importer** (`WestvaalImporter::sync`) takes a dealership's whole set of branches (comma-separated). The set
  it's given becomes the dealership's set; cars at a branch it lets go are marked sold (as switching branch did
  before). The nightly job refreshes each dealership's whole set, with its stored commission.
- **Town**: a branch's is the city of its address (its car pages, else the matching site on the contact page), else a
  town named in its name; a dealership's is the city of its address, else its branches' town, else its name. Places
  with two names are one town (Nelspruit = Mbombela, Mashishing = Lydenburg, Witbank = eMalahleni, Mafikeng =
  Mahikeng, Menlyn = Pretoria). The default name for a town's dealership is its plain site on the contact page
  ("Westvaal Nelspruit", "Westvaal Mashishing") when there's exactly one, else "Westvaal <Town>".
- **Admin → Westvaal branches → One dealership per town** shows every town with more than one Westvaal dealership:
  the main one (the one with a dealer principal, else the one with most cars, else the oldest), the others ticked to
  merge, and the name after merging (editable; a principal's dealership keeps its name). Confirm merges each town in
  one transaction: cars, import history, enquiries (leads, their activity, tasks and nudges) and branches move to the
  main dealership; the emptied dealership is deleted, and its business account too if it was the account's only
  dealership. Car IDs and web addresses don't change, so desk listings keep working. Each step is audited
  (`dealer.merged_in`, `dealer.merged_away`, `dealer.westvaal_branches`), and a principal is notified.
- **Only safe merges**: a dealership with its own principal, commission records, sales execs, delegates, paid listings,
  open exec invitations, or (when its business account goes with it) network brokers, invoices, a bank account,
  payouts, a paid plan or listing credit is shown with the reason and left alone. Same for VIN or stock number clashes.
- **Live or offline**: a main dealership that's offline stays offline; cars moved into a live one go live with it.
  Merged cars keep the commission they had (refreshes never change it); new cars get the main dealership's own.
- **Adding branches** now works by town: a branch whose town has a Westvaal dealership **joins** it (ticked); new
  branches in the same town become **one** new dealership, with one name field per town.
- **Dealer and exec Import page**: a dealership's branches are ticks, with "Add another branch" below. Unticking one
  stops listing it (its cars are marked sold). The default commission there is now remembered for the nightly job.

## Open

- Merged departments' cars keep the commission they were imported with (e.g. R5 000 set by SalesDesk) even where the
  principal's own is different. Changing them is a money rule for Sfiso: ask before building it.
- Westvaal branch dealerships each have their own business account; grouping them under one Westvaal Motor Group
  account is a later choice. The contact-page address list is a snapshot (30 Nov 2026): refresh it if Westvaal
  opens or moves sites.

- Ask Westvaal for a stock feed (Keyloop already sends one to cars.co.za / AutoTrader) once they're a customer, and
  switch the nightly job to it.
- Features go into the description as text. They could map onto the `car_features` catalogue for search filters later.
- The Westvaal site has no VIN on its pages, so cars are matched on Westvaal's stock id only.

## Hatfield Motor Group (0046, 4 Dec 2026)

Sfiso: "integrate hatfield motor group (https://www.hatfieldgroup.co.za/), their dealerships, and all cars."

How the site works (checked 4 Dec 2026): Hatfield's website is built by iX (ix.co.za). Its stock page
(`/all-cars-for-sale`) loads the group's cars from iX's stock service (`engineapi.e5.ix.co.za`,
`/api/v1.0/vehiclestocksearch/filter`), which answers with every car's dealership, VIN, stock number, specs, extras and
photos (on `image.blob.ix.co.za`). 4 570 cars (2 571 new, 1 024 used, 975 demo) at 67 dealerships in Gauteng, KZN and
the Western Cape. Each dealership has its own contact page with its address. Hatfield's robots.txt allows everything.
The service also returns Hatfield's cost price, trade-in ("stand-in") value, registration and engine numbers.

**Decided with Sfiso (4 Dec 2026):**

- **Source: the stock service their website uses**, read once a night (about 25 requests, one at a time with a pause),
  asking for exactly what Hatfield's own stock page shows (the same dealerships, makes and "with photos only"). It isn't
  a published API, so iX can change it without warning; the job then reports failed and listings stay as they were.
  Ask Hatfield for an official feed once they're a customer.
- **Stock: new, used and demo** (all of it; unlike Westvaal).
- **One SalesDesk dealership per Hatfield dealership, each with its own business account** ("Separate the dealerships
  then, each dealership should have its own account"). Hatfield's are separate franchise showrooms (VW, Audi, BYD and
  MG in Rivonia are four dealerships), so Westvaal's "one per town" doesn't apply.
- **Commission set per dealership, two amounts:** one for new cars, one for used and demo cars
  (`dealer_importers.new_commission_*` and `default_commission_*`). **No default is filled in**: the admin types both
  for each dealership (an optional "same amounts for several" fills the rows left empty). Set once on each car's first
  import, as always.
- **Offline until there's an agreement** with Hatfield (closing a deal sends a commission invoice).
- **Never stored:** cost price, stand-in value, registration number, engine number.

**How it's built:**

- `cron/hatfield-nightly.php` (job `hatfield_nightly`, daily 00:50, `includes/hatfield.php`) keeps one copy of the
  stock in `hatfield_stock` (logged in `hatfield_crawls`), then refreshes every dealership with Hatfield switched on.
  A full read takes about 4 minutes. A car is marked gone only after **two complete reads in a row** without it (a car
  can slip between pages when stock changes during a read), so a sold car leaves SalesDesk a day or two after it
  leaves Hatfield's site. A read that fails partway, or finds under 90% of what the service reports, marks nothing.
- **Admin → Dealerships → Hatfield dealerships** (`app/admin/hatfield-dealerships.php`,
  `includes/hatfield_dealerships.php`; superadmin + step-up) lists every Hatfield dealership as **new** (ticked),
  **same name** as a dealership already on SalesDesk (not ticked; ticking links it), or **linked**. Each added one is
  platform-run, verified, with its own business account, Hatfield import on, its address from Hatfield's contact page
  (`includes/data/hatfield-locations.php`, read 4 Dec 2026) and its map position from the stock. Five dealerships had
  no address on their contact page (OMODA JAECOO N1 City and Amanzimtoti; Jetour Menlyn, Cape Gate and Silver Lakes):
  add those by hand. Also "Bring online" (one or all) and "Fill in missing addresses".
- **Link:** `hatfield_dealer_branches` (iX dealership id ↔ SalesDesk dealership, one each way). The Import page for
  dealers and verified execs (`/app/dealer/import-hatfield`, `/app/exec/import-hatfield`) picks the Hatfield
  dealership and both commissions; picking another one lets the first go (its cars are marked sold).
- **A car is keyed by its iX stock id and its Hatfield dealership** (`cars.source_external_id = '<stock id>:<dealership
  id>'`). A car Hatfield moves to another of its dealerships leaves the first one's listings (marked sold) and is
  listed afresh at the second, with the second's commission. VIN and stock number fill `cars.vin` /
  `dealer_stock_no` (left empty when another car at the dealership already has them).
- **Descriptions:** Hatfield's comments, then its extras (as a list) unless the comments already list them. Sentences
  with a phone number, email, web address, "contact", "call us", "WhatsApp" are dropped, so enquiries come through the
  broker's desk.
- **Cars with one photo are listed as they are** (Sfiso, 5 Dec 2026). Many Hatfield cars, mostly new cars at the GWM
  Haval dealerships (Woodmead, Midrand, Sandton), have a single photo on Hatfield's own site (checked 5 Dec 2026);
  the nightly refresh picks up more as Hatfield adds them.
- Hatfield sometimes lists one vehicle twice under the same VIN (as new and as demo, at different prices). Both are
  listed, as on Hatfield's site.

**Open:**

- Ask Hatfield for a stock feed (or iX's permission) once they're a customer, and switch the nightly job to it.
- Whether Hatfield's dealerships should later be grouped under one Hatfield Motor Group business account (decided
  against for now: one account each).
- The contact-page address list is a snapshot (4 Dec 2026): refresh it if Hatfield opens or moves dealerships.

## CFAO Mobility (0047, 5 Dec 2026; built, offline until Sfiso has spoken to CFAO)

Sfiso: "Let's look at integrating CFAO (https://www.cfaomobility.co.za/)."

How the site works (checked 5 Dec 2026): a Next.js site. About **6 100 vehicles** (5 941 cars and bakkies, 137
motorbikes, 49 trucks; in a sample of 40 car pages about 40% used, 40% new, 20% demo) at **213 brand branches on 157
sites** (32 sites hold several brands, e.g. CFAO Randfontein: Ford, Chery, GWM, Mahindra, Tank, WEY). Listing and
find-a-dealer pages load their data from CFAO's API, which robots.txt closes to automated visitors (`Disallow:
/api/`). Open to them: the **sitemaps** (`/sitemap/vehicles/1–5.xml`: every car page, each with a real last-changed
date; `/sitemap/dealers.xml`: 214 dealer pages) and **each car page**, whose embedded data has the VIN, stock number,
new/used/demo, price, mileage, specs, features, ~20 photos (CloudFront, an original and an AI-edited "showroom"
version) and its branch (name, code, address, map position). Each dealer page has its address and map position
(schema.org AutoDealer). A car page is ~85 KB compressed: a first full read is ~6 100 pages (~5 hours at a polite
pace, so over the first 5–6 nights), then only cars changed that day (~25 minutes a night).

**robots.txt also carries a rights reservation:** `Content-Signal: search=yes, ai-train=no, use=reference` ("AI systems
may reference, not ingest wholesale"), stated as a text-and-data-mining opt-out under EU Directive 2019/790 Article 4.
Hatfield and Westvaal had nothing like it.

**Decided with Sfiso (5 Dec 2026):**

- ~~Ask CFAO first~~ (first answer). Then, the same day: **"Build it anyway, we will keep the cars offline, and only go
  live after communicating with CFAO."** So it's built, and every CFAO dealership is created offline (the admin page
  has no "live straight away" option); Sfiso brings them online after speaking to CFAO.
- **Stock: cars and bakkies, new, used and demo.** Motorbikes and trucks left out.
- **One SalesDesk dealership per CFAO brand branch** (about 213), like Hatfield, not one per site.
- **Same rules as Hatfield:** each dealership its own business account; two commissions typed in per dealership (new
  cars; used and demo cars), no default; offline until there's an agreement.
- Not to be stored (as with Hatfield): registration numbers, the dealerships' phone numbers, CFAO's AI "market
  analysis". Use the original photos, not CFAO's AI-edited versions.

**How it's built (0047):**

- `cron/cfao-nightly.php` (job `cfao_nightly`, daily 23:10, `includes/cfao.php`). Each run reads the sitemap index and
  the 5 vehicle sitemaps (only `/used-cars/` pages: cars and bakkies; the bike and truck sitemaps' pages are skipped),
  then the car pages that are new, changed since last read (the sitemap's last-changed date is newer) or not read for
  14 days, one at a time with a 1-second pause, until its time is up (~40 minutes of reading on the server's cron, about
  1 100 pages; the rest carry over). Then it refreshes every dealership with CFAO switched on. The first complete read
  (~6 100 pages) takes about 5–6 nights; Run now in Scheduled jobs speeds it up. Reads logged in `cfao_crawls`.
- `cfao_stock` is keyed by the **stock number at the end of the car's address** (unique across all 6 127 on 5 Dec 2026),
  which stays the same when CFAO changes the make, model or year in the address. A car missing from **two complete
  sitemap reads** has its own page checked each run, and is gone only when that page is (a page of a car that left redirects
  to the model's page). On 2 Jan 2027 the sitemaps stopped at 5 760 addresses (4 files of 1 440) while the site had about
  5 940, and cars still for sale were missing. A new car that's never in the sitemaps still can't be found. Cars counted as
  gone on the sitemaps alone in the 45 days before the fix are checked once, when a run has time left. Only cars whose
  page is read, with vehicle type Car or LCV, are imported.
- **The page parser** (`sdCfaoParseCarPage`) reads the car record from the page's embedded Next.js data (`{"id":…,
  "stockNumber":…}`), and the description from its schema.org Car. CFAO sends some yes/no fields as the text
  "True"/"False" (`sdCfaoYes`): reading "False" as yes wiped prices before this was handled.
- **Photos:** the original photos (`images[].url`), never CFAO's AI-edited `processedUrl`. Toyota cars' originals are on
  Toyota's stock server (`fileone.e-toyota.co.za`), the rest on CFAO's CloudFront; both serve photos to other sites
  (checked 5 Dec 2026). Up to 30 a car. They're full size (0.7–1.4 MB), see Open.
- **Admin → Dealerships → CFAO dealerships** (`app/admin/cfao-dealerships.php`, `includes/cfao_dealerships.php`): as for
  Hatfield (new / same name / linked; both commissions per branch; "same amounts for several"), but always offline.
  Branches appear as their cars are read. Addresses and map positions come from the car pages (no separate list): CFAO's
  "1 Voortrekker Rd, Bellville, Cape Town, 7535" with city Bellville is stored as street, suburb Bellville, city Cape Town.
- `cars.source_external_id = '<stock key>:<branch id>'` (a car that moves branch is sold at the first and listed afresh
  at the second). The dealer and exec Import page (`/app/dealer/import-cfao`, `/app/exec/import-cfao`) picks the branch
  and both commissions. Descriptions go through the shared `CleansSourceText` (also Hatfield's), then CFAO's feature list.

**Open:**

- Speak to CFAO, then bring the dealerships online (one at a time or all, on the CFAO dealerships page). If CFAO sends a
  feed, switch the nightly job to it.
- CFAO's photos are full size (0.7–1.4 MB each) and shown as they are, card grids included (imports keep full size). If
  browse pages with many CFAO cars feel slow, make card-size copies of imported photos too.
- Motorbikes and trucks are left out (decided); `vehicle_type` is stored, so they could be added later.

## NTT Motor Group (0048, 6 Dec 2026)

Sfiso: "We can move on to NTT Group now."

How the site works (checked 6 Dec 2026): NTT Motor Group's group site, www.nttgroup.co.za, is WordPress (a theme by
webeng). Its robots.txt allows everything and has no rights notice. About **2 384 cars** (955 used, 768 demo, 661 new) at
**61 dealerships with stock**, all in South Africa (64 listed; NTT's Botswana and Eswatini sites are separate and left
out): mostly single-brand (Toyota, VW, Nissan, Isuzu, BYD, Suzuki, Ford, Audi), a few combined ("NTT Mahindra and Suzuki
Mokopane") and two used-car outlets ("NTT Pre-Owned Plus"). WordPress's standard public feed lists every car with its
dealership, condition and last change (`/wp-json/wp/v2/used-cars`, 100 a request) and the dealerships
(`/wp/v2/dealer`, `/wp/v2/dealerships`). Each car page has the price, mileage (schema.org Car), the specifications table,
the "Detailed specifications" text and ~12 photos; each dealership page its address and map position (schema.org
AutomotiveBusiness). NTT's own endpoint `/wp-json/webeng/v1/used-car/{stockno}` needs an API key: never used. No VINs on
the pages.

**Decided with Sfiso (6 Dec 2026):** build it now (as Hatfield: ask for a feed once they're a customer); new, used and
demo; one SalesDesk dealership per NTT dealership, each with its own business account; two commissions typed in per
dealership (new; used and demo) with no default; offline by default until there's an agreement (the admin page offers
"Live straight away", as Hatfield's does).

**How it's built (0048):**

- `cron/ntt-nightly.php` (job `ntt_nightly`, daily 21:40, `includes/ntt.php`). Each run reads the condition and dealer
  terms, the dealership pages' list and the car list from WordPress's feed (~30 requests), then the car pages that are
  new, changed (the feed's `modified_gmt` is newer than when the page was last read) or not read for 14 days, one at a
  time with a 1-second pause, until its time is up (~1 100 pages; the first complete read of ~2 400 takes 2–3 nights),
  then dealership addresses not read for 30 days. Then it refreshes every dealership with NTT switched on.
- `ntt_stock` is keyed by **NTT's stock number** (the end of the car's address, e.g. `16viv00004`); `ntt_dealers` holds
  each dealership's name and address. The car's condition comes from the feed (the page only knows new or used, not
  demo). A car is gone after two complete car-list reads without it.
- **Photos:** NTT's pages show them through `images.webeng.co`, whose address carries the original's address; SalesDesk
  uses the original on `services.nttgroup.co.za` (only this car's photos, by stock number; ~115 KB each). Up to 30.
- **Admin → Dealerships → NTT dealerships** (`app/admin/ntt-dealerships.php`, `includes/ntt_dealerships.php`): as for
  Hatfield (new / same name / linked; both commissions; "same amounts for several"; offline or live, offline by default).
  Addresses from the dealership pages ("Cnr Crown & General Street, Barberton, 1300, Mpumalanga" → street, town, postal
  code, province, map position).
- `cars.source_external_id = '<stock number>:<dealer term id>'`; `dealer_stock_no` = NTT's stock number (no VIN). The
  dealer and exec Import page: `/app/dealer/import-ntt`, `/app/exec/import-ntt`. Descriptions go through the shared
  `CleansSourceText`; "the price advertised is only valid for in-house finance transactions" stays (buyers should know).
- Body types: NTT writes "Cross Over 5-door 4X2", "Double Cab 0-door"; the part before the door count is kept and the
  vehicle names map it (Crossover, Bakkie).

**Open:**

- NTT abbreviates some model names ("L/CRUISER FJ" for Land Cruiser FJ). Add the spellings in Admin → Vehicle names as
  they show up.
- Ask NTT for a stock feed once they're a customer (their webeng platform has one behind an API key).

## Motus Select (0049, 6 Dec 2026)

Sfiso: "Motus VW is the only one configured that way where users have to manually type in url to import cars. Let's
configure the way we have configured other dealerships."

How the site works (checked 6 Dec 2026): Motus Select (www.motusselect.co.za; motus.cars now goes there) is the Motus
group's used and demo marketplace: about **6 400 cars** at Motus dealerships across all brands (Motus VW, Toyota, Kia,
Ford, Hyundai, Mercedes-Benz and others, Motus Select used-car centres, and getWorth, Motus's car-buying arm, which shows
as a dealership of its own). No new cars. It is a Next.js site: the vehicle sitemap lists every car page (used and demo),
and each car page carries the car's full record in its embedded data (dealership id, name, address and map position,
make, model, variant, year, price, mileage, colour, VIN, stock number, M&M code, specifications, features, description
and ~15 photos). The sitemap's change dates aren't meaningful, so pages are re-read on a timer. Photos are on Motus's
Azure photo store and only open with the signed token in their address (one token for the whole store, valid until
31 Dec 2026 when checked).

**Decided with Sfiso (6 Dec 2026):**

- Source: **Motus Select (all brands)**, used and demo.
- The Motus dealerships SalesDesk already had (from the showroom-address importer) are **linked automatically by name**.
- **Two commissions per dealership** (new; used and demo), as for the other brands. **Existing Motus dealerships start
  with today's commission for both** (the commission on their newest Motus car); new ones are typed in, no default.
- New dealerships are **offline by default**, with a "Live straight away" choice as for Hatfield and NTT.

**How it's built (0049):**

- `cron/motus-nightly.php` (job `motus_nightly`, daily 04:10, `includes/motus_select.php`) replaces the weekly Motus job.
  Each run reads the vehicle sitemap, then the car pages never read (first) and those not read for 5 days, one at a time
  with a 1-second pause, for up to ~55 minutes (the first complete read of ~6 400 pages takes several nights). A car is
  gone after two complete sitemap reads without it. It keeps to the sitemap and car pages (never search, filter or data
  addresses). Then it links any old Motus dealership not linked yet, and refreshes every dealership with Motus import on.
- `motus_stock` is keyed by the car's **VIN** (the end of its address), else the address. `motus_crawls.photo_token`
  keeps the photo token last seen; when Motus changes it, the job swaps the new token into every stored Motus photo
  address (the copy and listed cars) in one go, so photos don't break.
- `motus_dealer_branches` links one SalesDesk dealership to one Motus Select dealership.
  `cars.source_external_id = '<VIN or address>:<dealership id>'`; VIN, stock number and M&M code are kept. Cars keep
  `source_platform = 'motus'`.
- **Carry-over of cars imported before 0049:** the stock number at the end of an old car's address
  (`…/showroom/625-vwmvusc898208/1/`) is its Motus Select stock number (checked on 13 of 13 cars), so the same car is
  updated in place: its commission, status, leads and broker shares stay. Until every car page has been read once, an
  old car that hasn't been matched yet is never marked sold (it may simply not have been read). Old VW **new** cars (the
  showroom importer brought new cars too) aren't on Motus Select, so they're marked sold once every page has been read.
- **Admin → Dealerships → Motus dealerships** (`app/admin/motus-dealerships.php`, `includes/motus_select_dealerships.php`):
  as for Hatfield and NTT (new / same name / linked; both commissions; "same amounts for several"; offline or live,
  offline by default; Bring online / Bring offline). Opening it also links old Motus dealerships by name. Addresses come
  from Motus Select ("Cnr Zastron &, Aliwal St, Bloemfontein, 9301" → street, town, postal code; province and map
  position stored separately).
- Dealer and exec Import page (`/app/dealer/import-motus`, `/app/exec/import-motus`, `views/partials/import/motus-page.php`):
  pick the Motus Select dealership and the two commissions. Before 0049 has run it shows the old showroom form.
- Features are added to the description as a list. Descriptions go through the shared `CleansSourceText`.
- **Cars without photos aren't listed** (Sfiso, 6 Dec 2026, after seeing getWorth cars with none: "instead of wasting
  resources checking cars without photos, we delete them"). About 3% of Motus Select cars have no photos on Motus Select
  itself (its page shows a placeholder), mostly getWorth and some Motus Ford George demo bakkies. The importer skips them
  (counted as "not listed" on the Import page and in the job's log), and a Motus car already listed without photos is
  **deleted**, unless it has a lead or a paid listing (then it stays as it is). Brokers' desk shares and buyers' saves of
  it go with it. Audited as `vehicle_import.deleted_no_photos`. Their pages are re-read every 5 days like any car, so a
  car is listed once its photos are up. Cars with one photo or more are listed as they are, as for Hatfield.

**Open:**

- Prices and photos can lag Motus Select by up to ~5–6 days (each page is re-read every 5 days, because the sitemap's
  change dates can't be trusted). Shorten `SD_MS_RECHECK_DAYS` if that matters once the first full read is done.
- getWorth (Motus's buying arm) is listed as a dealership, about a fifth of the cars. Whether SalesDesk lists its cars is
  Sfiso's call; it isn't ticked any differently from the others today.
- The photo token ran out on 31 Dec 2026 while the server wasn't starting the nightly job, so every Motus photo broke until the
  job was run by hand (`decisions/scheduled-jobs.md`). The new token is valid until 31 Dec 2027. The job picks up a new one
  automatically; if Motus moves to per-photo tokens, the photos would need copying instead.
- Ask Motus for a stock feed once they're a customer.

## CMH Group (0050, 6 Dec 2026)

Sfiso: "Let's move on to integrating CMH Group."

How the site works (checked 6 Dec 2026): CMH Group's site, cmh.co.za ("CMH Pre-Owned Cars"), is WordPress with
WooCommerce, and its robots.txt allows the car pages. About **1 886 cars**, all used and demo (one marked new), at **32
CMH dealerships with stock** in Gauteng and KwaZulu-Natal (Ford/Kempster Ford, Honda, Nissan, Mazda, Haval, Toyota,
Volvo, Jaguar Land Rover, Isuzu, Suzuki, Jeep, Mitsubishi and a multi-franchise site). New cars are only on CMH's
separate brand websites (cmhford.co.za, cmhfoton.co.za, …), each built differently. WordPress's public feed lists every
car with its dealership, CMH's label, province and last change; WooCommerce's public store feed gives every car's price
and stock code; each car page has make, model, year, mileage, a specifications list, the description and ~10–20 photos,
which are on **CarShopHub** (www.carshophub.co.za), the stock service CMH uses (it already sends CMH's stock out as a
feed). The dealers' addresses are in a script on the "Find a dealer" page. No VIN or colour on the pages.

**Decided with Sfiso (6 Dec 2026):** build it now from the public site (ask CMH for a CarShopHub feed once they're a
customer); used and demo cars only (new cars from the brand sites could be a later step); same as NTT: one SalesDesk
dealership per CMH dealership, each with its own business account; two commissions typed in per dealership (new; used
and demo) with no default; offline by default with a "Live straight away" choice.

**How it's built (0050):**

- `cron/cmh-nightly.php` (job `cmh_nightly`, daily 22:20, `includes/cmh.php`). Each run reads the dealers and the car
  list from WordPress's feed (~20 requests) and **every car's price from the store feed (~19 requests), so prices are
  never more than a day old**; then the car pages that are new, changed (the feed's `modified_gmt` is newer than when the
  page was last read) or not read for 14 days, one at a time with a 1-second pause, until its time is up (pages are big,
  ~4 seconds each: the first complete read of ~1 900 takes two or three nights); and the dealer list's addresses every
  30 days. Then it refreshes every dealership with CMH switched on. A car is gone after two complete car-list reads
  without it.
- `cmh_stock` is keyed by **CMH's stock code** (the car's SKU, the end of its address, e.g. `10bmdemu04555`);
  `cars.source_external_id = '<stock code>:<dealer term id>'`, `dealer_stock_no` = the stock code.
- **Used or demo:** CMH's own labels mix them ("retail" holds both). `special-demo` is demo; `used-special` and
  `retail-2` are used; `special-new` is new; anything else is **demo when it has at most 15 000 km and is no more than a
  year old**, else used (`sdCmhCondition()`, `SD_CMH_DEMO_MAX_KM`).
- **Photos:** CarShopHub's addresses, from the page's main gallery (the thumbnail strip can hold broken ones), in CMH's
  order, except that "extras" banners (a photo with CMH's branding and a list of fitted extras) go last so a plain photo
  leads. Up to 30.
- **Addresses:** matched from CMH's dealer list by name, ignoring "Kempster" and "and", else by brand and the town in
  the address ("CMH Ford Gezina" is "CMH Kempster Ford Pretoria North, 610 Steve Biko Road, Gezina"). The province comes
  from CMH's cars (the dealer list has at least one wrong). Not on the list (6 Dec 2026): CMH Ford Steyns, CMH Multi
  Franchise Pinetown, CMH Jaguar and Land Rover Menlyn: add those on the dealership.
- **Admin → Dealerships → CMH dealerships** (`app/admin/cmh-dealerships.php`, `includes/cmh_dealerships.php`): as for
  NTT (new / same name / linked; both commissions; "same amounts for several"; offline or live, offline by default;
  Bring online / Bring offline). Dealer and exec Import page: `/app/dealer/import-cmh`, `/app/exec/import-cmh`.
- The specifications list's equipment (Navigation, Park Distance Control, …) is added to the description as "Features";
  descriptions go through the shared `CleansSourceText`. "**SUBJECT TO FINANCE THROUGH FORD CREDIT …**" notes stay
  (buyers should know). "4×4" is written "4x4".

**Open:**

- Ask CMH for a CarShopHub stock feed once they're a customer, and switch the nightly job to it.
- New cars: only on CMH's brand websites; a later step if Sfiso wants them.
- Some CMH dealerships list other brands' used cars (e.g. Mitsubishis at CMH Honda The Glen); that's how CMH lists them.

## McCarthy Motor Group (not built, 10 Dec 2026)

Looked at on 10 Dec 2026 and **skipped** (Sfiso: move to a different dealership group). Why: McCarthy's website
(www.mccarthy.co.za, which now sends visitors to ai.mccarthy.co.za) is a single-page app. Every address returns the same
empty page, and the cars, specs, photos and dealerships are all loaded from one data address, `/api2016/api.cfm`. Their
robots.txt shuts `/api2016/` to every crawler it names (Google, Bing, OpenAI and others) and asks every reader for a
10-second pause between requests. So there are no ordinary car pages to read, and the only source is the data address
McCarthy keeps crawlers off. No request was made to it. If McCarthy is wanted later, ask them for permission or a stock
feed first.

## NMI (0058, 10 Dec 2026)

Sfiso: "Let's move on to NMI."

How the sites work (checked 10 Dec 2026): NMI (NMI Durban South Motors, nmi.co.za) lists 64 sites: car dealerships in
South Africa and Botswana, plus parts and service-only sites. Its **used cars are on MyWheels** (mywheels.co.za, NMI's
used-car site): **~1 444 cars** at NMI dealerships (Barons VW, NMI Ford, NMI Toyota, NMI MG, NMI GWM, NMI Chery, the
Audi dealerships, Mercedes-Benz Umhlanga, Garden City Motors and others), mostly in the Western Cape, KwaZulu-Natal and
Gauteng. NMI's **brand dealership websites** (audicity.co.za, audicenturycity.co.za, nmitoyota.co.za, nmiford.co.za,
baronsvw.co.za, nmigwm.co.za, nmichery.co.za, nmigeely.co.za, nmimg.co.za, nmiomodajaecoo.co.za, nmihino.co.za,
lexuscenturion.co.za, nmicommercial.co.za) run the same WordPress system as MyWheels, with a "new vehicle listing" for new
stock. On 10 Dec 2026 only the two Audi dealerships use it (26 new Audis, shared by both sites); the other brand sites
show catalogue models (no VIN or stock), not cars. The Mercedes-Benz dealerships' new cars are on Mercedes-Benz's
national site, not NMI's. All the sites' robots.txt files allow the car pages and ask for no pause. Each car page has a
schema.org Vehicle with the VIN, make, model, year, price, mileage, colour, gearbox, fuel, body, doors, **the selling
dealership with its address**, and its photos (on content.nmi.co.za, filed by VIN). The feeds carry no dealership,
and they touch every car every night, so their change dates can't say which cars changed.

**Decided with Sfiso (10 Dec 2026):** build it now from the public sites (ask NMI for a feed once they're a customer);
MyWheels **and new cars**; **every MyWheels car labelled used**, as MyWheels does (even 2026 cars with a few hundred km);
same as CMH and NTT: one SalesDesk dealership per NMI dealership, each with its own business account; two commissions
typed in per dealership (new; used and demo) with no default; offline by default with a "Live straight away" choice.

**How it's built (0058):**

- `cron/nmi-nightly.php` (job `nmi_nightly`, daily 20:50, `includes/nmi.php`). Each run reads MyWheels' car list
  (~15 requests) and each brand site's new-car list (one request each: a brand that starts listing new stock comes in by
  itself), then the car pages never read first (new cars before used) and each again after 3 days (`SD_NMI_RECHECK_DAYS`), one at a time with a
  1-second pause, until its time is up (the first complete read of ~1 500 takes a night or two), and the provinces from
  NMI's dealership list (one request). A car is gone after two complete reads of its site's list without it.
- `nmi_stock` holds one row per site entry (`mw:77694`, `audicity:4071`); `nmi_dealers` the selling dealerships as the
  car pages name them, matched ignoring "VW" and "Centre" ("Barons Woodmead" = "Barons VW Woodmead"; "Audi Century City"
  on new cars = "Audi Centre Century City" on MyWheels), with the first name and address seen.
- `cars.source_external_id = '<vin>:<nmi dealer id>'` (the site entry when a page has no VIN), so the same car on two
  sites is listed once; `dealer_stock_no` = NMI's vehicle id. Condition: new-car listings are new, MyWheels cars used.
  Service history "Full" is kept.
- **Admin → Dealerships → NMI dealerships** (`app/admin/nmi-dealerships.php`, `includes/nmi_dealerships.php`): as for
  CMH and NTT. Dealer and exec Import page: `/app/dealer/import-nmi`, `/app/exec/import-nmi`.
- Prices can lag NMI's sites by up to ~3 days (each page is re-read every 3 days).

**Open:**

- Ask NMI for a stock feed once they're a customer.
- New cars beyond Audi: only once NMI's brand sites list new stock (picked up automatically). Mercedes-Benz new cars
  would need Mercedes-Benz's own site.
- Botswana dealerships: their used cars aren't on MyWheels; not imported.

## Alpine Motor Group (0059, 10 Dec 2026)

Sfiso: "Let's move on to integrate Alpine Motor Group" (website: alpinemotors.co.za).

How the site works (checked 10 Dec 2026): Alpine Motor Group's website (www.alpinemotors.co.za) is built by **iX**, like
Hatfield's, and its stock pages load the group's cars from the same iX stock service (account 11546). Its robots.txt
allows everything. **509 cars at 13 Alpine dealerships, all in KwaZulu-Natal** (Alpine Volkswagen Pinetown and
Hillcrest, Audi Centre Pinetown and Umhlanga, BYD Hillcrest and Pietermaritzburg, Chery Pinetown and Durban, Alpine GWM
Haval Hillcrest, Alpine Renault Hillcrest, Alpine JAC Pinetown, BAIC Ballito, Alpine Cars Ballito): 259 used, 172 demo,
78 new; every car with its dealership, price, specs, description and ~20 photos; 384 with a VIN; 27 with no photos.
iX gives each dealership's town, province and map position, but no street address. Some brands linked from Alpine's
site (Jetour, Omoda, Lepas, iCaur, BAIC Pinetown and Umhlanga, BYD Ballito) aren't in this iX account.

**Decided with Sfiso (10 Dec 2026):** build it now (ask Alpine for a feed once they're a customer); new, used and demo;
**cars with no photos aren't listed** (as for Motus); same as Hatfield: one SalesDesk dealership per Alpine dealership,
each with its own business account; two commissions typed in per dealership (new; used and demo) with no default;
offline by default with a "Live straight away" choice.

**How it's built (0059):** a copy of the Hatfield importer pointed at Alpine's iX account.

- `cron/alpine-nightly.php` (job `alpine_nightly`, daily 00:20, `includes/alpine.php`): ~3 requests of 200 cars, then
  every dealership with Alpine switched on is refreshed. A car is gone after two complete reads without it.
- `alpine_stock` (keyed by iX's stock id, with the dealership's town), `alpine_crawls`, `alpine_dealer_branches`.
  `cars.source_external_id = '<stock id>:<iX dealership id>'`; car pages on alpinemotors.co.za use iX's usual address.
- **No photos:** the importer skips them (counted as "not listed" on the Import page and in the job's log), and deletes
  an Alpine car already listed without photos unless it has a lead or a paid listing (Motus's rule, `deletePhotolessCar`).
- **Admin → Dealerships → Alpine dealerships** (`app/admin/alpine-dealerships.php`, `includes/alpine_dealerships.php`):
  as for Hatfield. New dealerships get the town, province and map position from the stock; add the street address on
  each dealership. Suggested names put "Alpine" in front when it's missing ("Alpine Audi Centre Umhlanga").
  Dealer and exec Import page: `/app/dealer/import-alpine`, `/app/exec/import-alpine`.

**Open:**

- Ask Alpine for a stock feed once they're a customer.
- Street addresses for the 13 dealerships (iX gives only the town).
- The brands not in Alpine's iX account (Jetour, Omoda, Lepas, iCaur, BAIC Pinetown and Umhlanga, BYD Ballito): only if
  Sfiso wants them; each would need its own account or site checked.

## BB Motor Group (0060, 10 Dec 2026)

Sfiso: "Let's move on to integrate BB Motor group" (website: bbgroup.co.za).

**Not a template (Sfiso, 10 Dec 2026):** BB is not to be used as a reference for any future dealership integration, and
its code (`includes/bb.php`, `BbImporter`, `bb_dealerships.php`, the BB pages) is not to be copied for another group.
Start a new integration from the other importers (Hatfield, Alpine, CMH and the rest), not from BB.

How the sites work (checked 10 Dec 2026): BB Motor Group (Gauteng, Limpopo, the Free State and the Northern Cape) has no
group-wide stock list. Its branches page (bbgroup.co.za/branches/) links to **~76 dealership websites**
(bbsinoville.co.za, bbgwmmontana.co.za, …; hyundai.co.za is left out). **58 have a used-car section** under `/used/`
(WordPress with the "Motors" listings theme); the truck, UD and parts sites have none. Their robots.txt allows the car
pages; the sites refuse requests without ordinary browser headers, so SalesDesk sends them with its own name. Each
section has a sitemap of its cars (with last-change dates) and a "branch" code: neighbouring sites belong to one BB
branch and show the same used cars (the four Hatfield sites, GAC, Mahindra, Renault and Suzuki, are all branch 6210).
**~1 050 listings, ~520 different cars, 30 branches**; 88 cars show under two branches. Each car page has the price,
a details list (body, mileage, fuel, year, gearbox, colour, M&M code, service history, stock number, VIN), notes and
~15 photos. No street addresses, no new or demo cars in these sections.

**Decided with Sfiso (10 Dec 2026):** build it now from the dealership sites; **every car labelled used**; **cars with no
photos aren't listed** (as for Motus and Alpine); **one SalesDesk dealership per BB branch** (not per site), each with
its own business account, **each car listed once**: a car shown under two branches goes to the branch whose sites show
it most (ties: the lowest branch code). Offline by default with a "Live straight away" choice. Every BB car is used, so
there's **one commission** per dealership (typed in, no default), not two.

**How it's built (0060):**

- `cron/bb-nightly.php` (job `bb_nightly`, daily 19:50, `includes/bb.php`): reads the branches page, every site's
  used-car sitemap (sites with no used-car section are checked again weekly, branch codes re-read weekly), then the
  car pages that are new, changed or not read for 14 days, one at a time with a one-second pause, for up to ~55
  minutes. Then every dealership with BB switched on is refreshed. A listing is gone after two complete reads of its site
  without it; a car is gone when no site lists it. Cars are marked sold only when a complete read is under 72 hours old.
  A site that fails (bbtatamokopane.co.za answered "500" on 10 Dec 2026) keeps its cars and doesn't stop the read being
  complete; more than a tenth of the sites failing does (that looks like our side). A reply that isn't a car list (a
  maintenance page) counts as a failure, never as "no cars". The first full read of ~520 pages (about 6 seconds each)
  takes two nights.
- `bb_sites`, `bb_listings` (one row per car per site), `bb_stock` (one row per car, keyed by the end of its page
  address, which is the same on every site, with its owner branch), `bb_crawls`, `bb_dealer_branches`.
  `cars.source_external_id = '<car key>:<branch code>'`; `vehicle_imports.source_ref = 'bb:<branch code>'`.
- The title holds make, model and variant together ("FORD FIESTA 1.0 ECOBOOST AMBIENTE 2017"): the make is matched against
  the vehicle names, the rest is split into model and variant by `sdVocabNormalise()` on import; a model the vehicle
  names don't know takes the first word ("Tekton", variant "1.0T VISIA MT"). The VIN is kept only when
  it's 17 characters. Photos are BB's own addresses (`/wp-content/uploads/`), up to 30.
- **No photos:** skipped (counted as "not listed"), and a BB car already listed without photos is deleted unless it has a
  lead or a paid listing (`deletePhotolessCar`, as for Alpine).
- **Admin → Dealerships → BB dealerships** (`app/admin/bb-dealerships.php`, `includes/bb_dealerships.php`): one row per
  branch with its sites' names and car count; the suggested name is "BB" and the words its sites' names share
  ("BB Sinoville", "BB Menlyn"); when two branches would share a name, the other words of their sites' names are added
  ("BB Hatfield (GAC, Renault, Suzuki)" and "BB Hatfield (BYD, Nissan)"). No address from the sites: add it on each
  dealership.
  Dealer and exec Import page: `/app/dealer/import-bb`, `/app/exec/import-bb` (pick the branch, one commission).

**Open:**

- Ask BB for a stock feed once they're a customer (the sites are read one page at a time).
- Street addresses for the branches.
- New and demo cars: BB's brand sites show them elsewhere (not under `/used/`); only if Sfiso wants them.

## Super Group Dealerships (0061, 11 Dec 2026)

Sfiso: "Let's move on to integrate Super Group dealerships" (website: supergroupdealerships.co.za). Built from the
Alpine importer (not BB: see above).

How the site works (checked 11 Dec 2026): one page, **/showroom/**, lists every car (its script holds a list with
each car's make, model, variant, year, price, mileage, colour, gearbox, fuel, body, condition, stock number, first photo
and dealership name and street address): **2 206 cars at 66 dealerships** in Gauteng, North West, Mpumalanga, Limpopo
and the Western Cape (Toyota, VW, Ford, Mercedes-Benz, GWM, Chery, Suzuki, Nissan, Jetour and more): 823 new, 882 used
and 501 "CPO", of which 475 have "DEM" in their stock number (Super Group's demos). Each car's page adds its VIN, M&M
code, description and up to 30 photos. robots.txt allows these pages; `/api/`, `/search/` and filtered or paged lists
are off-limits and aren't used. The number at the start of a car's address isn't one per dealership (645 is used by three),
so dealerships are known by name. **Photos** only load through signed CloudFront links (without the signature the photo
host answers 403). Super Group renews each car's links itself, about every 30 days, each car on its own cycle; reading a
page sooner gives the same links.

**Decided with Sfiso (11 Dec 2026):** build it now (ask Super Group for a feed once they're a customer); new, used and
demo; **renew the photo links** (photos stay on Super Group's servers, as for every group; copying 2–3 GB of photos to
our shared hosting was the other choice); same as Alpine: one SalesDesk dealership per Super Group dealership, each with
its own business account and street address, two commissions typed in per dealership (new; used and demo), offline by
default with a "Live straight away" choice, cars with no photos not listed. "CPO" with "DEM" in the stock number is
labelled demo, other "CPO" used.

**How it's built (0061):**

- `cron/supergroup-nightly.php` (job `supergroup_nightly`, daily 02:40, `includes/supergroup.php`): the stock list (one
  request), then car pages one at a time with a one-second pause (~2.4 s each, ~1 000 a night; `sdSupergroupReadPages()`):
  **cars at dealerships on SalesDesk first**, and in each group new cars, then cars whose photo links expire within 24
  hours (or have), then pages not read for 10 days. **Adding dealerships** in Admin reads their cars' pages first (up to
  10 minutes, in the background) before their first import. The first full read of ~2 200
  pages takes two to three nights; after that ~220 a night. Then every dealership with Super Group switched on is
  refreshed, which also puts the renewed photo links on its listings. A car is gone after two complete reads of the list
  without it; a list with under 200 cars counts as a broken page (nothing marked gone).
- `supergroup_dealers` (one row per dealership name, with the list's street address and the postal code from a car page),
  `supergroup_stock` (keyed by Super Group's stockId), `supergroup_crawls`, `supergroup_dealer_branches`.
  `cars.source_external_id = '<stock id>:<dealership id>'`.
- **Photos on a listing** (`SupergroupImporter::photosFor()`): the car page's photos while their links work, else the
  list's first photo if its link works (a car whose page isn't read yet shows that one photo, without VIN or
  description, until its page is read), else whatever links there are: a listing never loses its photos just because a
  link expired (the no-photo rule would delete it); the next read renews them.
- **Admin → Dealerships → Super Group dealerships** (`app/admin/supergroup-dealerships.php`,
  `includes/supergroup_dealerships.php`): as for Alpine, grouped by province (worked out from the towns in each
  dealership's name and address), with the street address split into street, suburb and town, and the postal code when
  a car page has given it. Dealer and exec Import page: `/app/dealer/import-supergroup`, `/app/exec/import-supergroup`.

**Fixed, 11 Dec 2026 ("some of the cars only have one photo"):** checked against Super Group's site: those cars'
pages had 20–30 photos and the reader picks them all up. They showed one photo because their pages hadn't been read yet:
the first read went through all ~2 200 pages in no particular order, so dealerships on SalesDesk waited days. Now their
pages are read first (nightly and when they're added). Tested locally: one-photo listings went from 86 to 3 in one short
run (the 3 were sold cars whose pages had gone), and a newly added dealership got 53 of its 57 pages read before import.

**Open:**

- Ask Super Group for a stock feed once they're a customer.
- If Super Group renews a car's photo links later than they expire, its photos can be broken for up to a day until the
  next nightly read. Watch for broken photos in the first weeks.
- Two list addresses have no town (Jaguar Land Rover East Rand: "Bentel Road"; Rand Stadium Toyota The Glen: "4a Amanda
  Avenue Gleneagles"): add it on those dealerships. Addresses without commas take a known town from the address or the
  dealership's name ("Jetour Midrand").

## SMG (0062, 11 Dec 2026)

Sfiso: "Let's move on to integrate SMG next" (website: smg.co.za). Built from the Super Group importer (itself built
from Alpine's; not BB).

How the site works (checked 11 Dec 2026): WordPress with WooCommerce; robots.txt allows everything but admin and cart
pages. **WooCommerce's public product feed** (`/wp-json/wc/store/v1/products`, 100 a request, ~19 requests, ~3–4 minutes
because SMG's server is slow) lists **1 875 vehicles** with their price and photos (on smg.co.za itself: permanent
addresses, ~20 a car). WordPress's branch feed (`/wp-json/wp/v2/branch`) lists **36 branches** with SMG's own ids (BMW,
MINI, Toyota, Lexus, Jaguar Land Rover, Ineos Grenadier, Chery, Jetour, Lepas, iCAUR, BMW Motorrad, Yamaha; KwaZulu-Natal,
the Western Cape and Gauteng). Each vehicle's page (~950 KB) adds its branch (`data-branch_id`), New/Used, make, model,
year, mileage, colour, body, fuel, gearbox, M&M code, service history, features, comments, stock number and
classification (car, bike, boat). A sample of 40: 31 used, 9 new; 37 cars, 2 boats, 1 motorbike. No VIN, no street
addresses. The site once answered with a "please wait" check page after a burst of requests.

**Decided with Sfiso (11 Dec 2026):** build it now (ask SMG for a feed once they're a customer); new and used; **cars
only** (no boats or motorbikes: SMG Yamaha and the BMW Motorrad branches have nothing to add); same as Alpine: one
SalesDesk dealership per SMG branch, each with its own business account, two commissions typed in per dealership (new;
used and demo), offline by default with a "Live straight away" choice, cars with no photos not listed.

**How it's built (0062):**

- `cron/smg-nightly.php` (job `smg_nightly`, daily 03:10, `includes/smg.php`): the branch feed, the product feed (prices
  and photos every night; a feed page that fails is retried once, then skipped so the rest still update, and that read
  doesn't count as complete), then car pages one at a time with a two-second pause (~7.6 s each, as SMG's server is slow:
  ~280 a night): new vehicles first, then pages not read for 14 days. **A car is only imported once its page has been
  read** (that's where its branch is), so the first full read of ~1 875 pages takes about a week and branches fill in as
  it goes; after that ~150 pages a night. A "please wait" check page counts as a failed read, never as data; after three
  in a row the car pages stop for the night. A vehicle is gone after two complete reads of the product feed without it.
- `smg_branches`, `smg_stock` (keyed by the WooCommerce product id; boats and motorbikes are kept in the copy but never
  imported: `SD_SMG_CAR_CLASSES`), `smg_crawls`, `smg_dealer_branches`. `cars.source_external_id = '<product id>:<branch
  id>'`. Vehicles with no price (price on application) aren't listed.
- Model text holds model and variant ("Cayenne Cayenne Platinum Edition"): a repeated first word is dropped, the vehicle
  names split known models, and an unknown model takes the first word. Comments go into the description, with
  "Features: …" after them; the "Stock No" line is dropped.
- **Admin → Dealerships → SMG dealerships** (`app/admin/smg-dealerships.php`, `includes/smg_dealerships.php`): as for
  Alpine. New dealerships get their town and province from the branch name ("BMW Umhlanga" → Umhlanga, KwaZulu-Natal);
  add the street address on each. Suggested names put "SMG" in front when it's missing ("SMG BMW Umhlanga").
  Dealer and exec Import page: `/app/dealer/import-smg`, `/app/exec/import-smg`.

**Open:**

- Ask SMG for a stock feed once they're a customer (the first read takes about a week).
- Street addresses for the dealerships (SMG's site gives none).
- If SMG's "please wait" check starts blocking the nightly read, the job's log says so; ask SMG to allow SalesDesk.

## Eastvaal Motor Group (0063, 11 Dec 2026)

Sfiso: "Let's move on to integrate Eastvaal Motor Group" (website: eastvaal.co.za). Built from the SMG importer's
structure (Alpine's line; not BB), with NTT's way of reading a webeng site.

How the site works (checked 11 Dec 2026): WordPress built by webeng, like NTT's; robots.txt allows everything.
WordPress's public feed lists **654 cars** (`used-cars`, 100 a request) with each car's dealership ("dealer" term),
condition (158 new, 213 demo, 283 used) and last change, **13 dealerships** (Eastvaal Motor City, Middelburg, Secunda,
Witbank Ford, Middelburg Ford, Auto Italia Middelburg, Eastvaal Automotive, Köhler Auto, Emalahleni Multi, Toyota and
Renault Potchefstroom, Bethal, Middelburg Honda; Mpumalanga, North West and an Edenvale/Germiston site), and 54 brand
dealership pages (each under one dealership) with their street address and map position. Each car's page has its price,
year, mileage, specs, features, dealer comments, stock number and photos (on `cdn.cmscloud.co.za`). No VIN. 26 cars have
no dealership on the site and aren't imported.

**Decided with Sfiso (11 Dec 2026):** build it now (ask Eastvaal for a feed once they're a customer); new, used and demo;
same as Alpine: one SalesDesk dealership per Eastvaal dealership, each with its own business account and the street
address of one of its dealership pages, two commissions typed in per dealership (new; used and demo), offline by default
with a "Live straight away" choice, cars with no photos not listed.

**How it's built (0063):**

- `cron/eastvaal-nightly.php` (job `eastvaal_nightly`, daily 01:50, `includes/eastvaal.php`): the dealer and condition
  terms, the dealership pages list and the car list (~10 requests), then car pages one at a time with a one-second pause
  (~2.8 s each; the first full read of ~650 pages takes about half an hour): **cars at dealerships on SalesDesk first**,
  new cars, then cars changed since their page was read, then pages not read for 14 days; then one dealership page per
  dealership for its address (monthly). A car is imported once its page has been read. **Adding dealerships** in Admin
  reads their cars' pages first (up to 10 minutes, in the background) before their first import. A car is gone after two
  complete reads of the car list without it.
- `eastvaal_branches` (the dealer terms, with an address), `eastvaal_stock` (keyed by the WordPress id), `eastvaal_crawls`,
  `eastvaal_dealer_branches`. `cars.source_external_id = '<post id>:<dealer term id>'`.
- The variant line repeats the model ("2 MAZDA2 1.5 INDIVIDUAL PLUS / HAZUMI A/T 5DR", "H2/JOLION JOLION 1.5T CITY PLUS
  7DCT"): those leading words are dropped. **A "demo" with more than 30 000 km is imported as used** (a 2020 car with
  146 808 km was labelled demo). Dealer comments go into the description, with "Features: …" after them.
- **Admin → Dealerships → Eastvaal dealerships** (`app/admin/eastvaal-dealerships.php`, `includes/eastvaal_dealerships.php`):
  as for Alpine, with the street address and map position from a dealership page. Dealer and exec Import page:
  `/app/dealer/import-eastvaal`, `/app/exec/import-eastvaal`.

**Open:**

- Ask Eastvaal for a stock feed once they're a customer.
- The 26 cars with no dealership on Eastvaal's site: only if Eastvaal fixes them on their side.

## Rola Motors (0069, 22 Dec 2026)

Sfiso: "Let's move on to integrate the next dealer group Rola Motors" (website: rola.co.za). **A copy of the Super Group
importer**: Rola's site runs on the same platform (not BB).

How the site works (checked 22 Dec 2026): the same platform as Super Group's (Hugo, CloudFront photos, the same
robots.txt allowing everything but `/api/`, `/search/` and filtered or paged lists). One page, **/cars-for-sale/**, lists
every car (the same embedded list as Super Group's /showroom/, with quoted field names): **1 063 cars at 29 dealerships,
all in the Western Cape** (Toyota, VW, Ford, Mercedes-Benz, GWM Haval, BYD, Mahindra, Volvo, Stellantis, Mazda, Jetour,
Mitsubishi, Honda, Omoda & Jaecoo; Somerset West, Stellenbosch, Hermanus, Malmesbury, Vredenburg, Bredasdorp, Caledon,
Robertson, Riversdale): 446 new, 440 used and 177 "CPO" (53 with "DEM" in the stock number), each with its price, specs,
description, first photo and dealership name and street address. Each car's page adds its VIN and all its photos; no
M&M code. Photos are the same signed CloudFront links as Super Group's. Rola's stockId is rounded on its site
("1.533499e+06"), so cars are keyed by the end of their address ("668-41d0064402").

**Decided with Sfiso (22 Dec 2026):** build it now (ask Rola for a feed once they're a customer); new, used and demo;
renew the photo links (as for Super Group); same as Super Group: one SalesDesk dealership per Rola dealership, each with
its own business account and street address, two commissions typed in per dealership (new; used and demo), offline by
default with a "Live straight away" choice, cars with no photos not listed. "CPO" with "DEM" in the stock number is
demo, other "CPO" used (Super Group's rule).

**How it's built (0069):** `includes/rola.php`, `RolaImporter`, `includes/rola_dealerships.php`,
`app/admin/rola-dealerships.php`, the Import pages `/app/dealer/import-rola` and `/app/exec/import-rola`, and
`cron/rola-nightly.php` (job `rola_nightly`, daily 04:40): copies of Super Group's, with the stock list at
`/cars-for-sale/`, quoted field names, the address key, the list's description kept (a page's description only
replaces it when it has one), the province always Western Cape, and Rola's own address split: Rola writes
addresses freely ("Somerset Crossing, 20 Pacific Close", "Somerset Mall, Activity, Spline Road, Somerset West"), so the town
is the known Rola town among the parts (else the one in the dealership's name) and the rest stays together as the street
line. Car pages at ~2 s each: the first full read of
~1 060 pages takes about 40 minutes (up to two nights); cars at dealerships on SalesDesk are read first, and adding
dealerships reads their pages first. Tables `rola_dealers`, `rola_stock`, `rola_crawls`, `rola_dealer_branches`;
`cars.source_external_id = '<address key>:<dealership id>'`. Rola is in the dealerships directory's groups
(`SD_DIR_GROUPS`, `includes/dealer_directory.php`).

Tested locally (22 Dec 2026): the full read took about 40 minutes (1 063 pages, no failures; every car has a VIN and a
description, ~23 photos on average); 5 cars have no gallery on Rola's site (only "coming soon") and are listed with the
stock list's one photo, as on Rola's own site.

**Open:**

- Ask Rola for a stock feed once they're a customer.
- Watch the photos in the first weeks, as for Super Group (signed links renewed as they expire).
