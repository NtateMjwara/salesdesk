# Brand importers (Motus, Westvaal)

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
  it); cars that leave the source are marked **sold**, never deleted, and a car the dealership paused stays paused;
  photos are the source's own addresses (not copied to our server).
- **Website import is retired** (hidden; delete later, see `open-items.md`).

## Motus (0029)

Each Motus brand site has a showroom page whose embedded `VLPData` lists every branch's cars. The dealership gives its
showroom page and its exact branch name; discovery is one fetch, then photos and features are filled in a few cars at a
time (`enrichNextBatch`). Weekly refresh: `cron/motus-weekly.php`, Mondays 04:00. Details: `docs/architecture.md`.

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

## Open

- Westvaal branch dealerships each have their own business account; grouping them under one Westvaal Motor Group
  account is a later choice. The contact-page address list is a snapshot (30 Nov 2026): refresh it if Westvaal
  opens or moves sites.

- Ask Westvaal for a stock feed (Keyloop already sends one to cars.co.za / AutoTrader) once they're a customer, and
  switch the nightly job to it.
- Features go into the description as text. They could map onto the `car_features` catalogue for search filters later.
- The Westvaal site has no VIN on its pages, so cars are matched on Westvaal's stock id only.
