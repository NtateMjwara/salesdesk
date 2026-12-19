# Dealerships directory and homepage dealer groups

**Status:** built 19 Dec 2026 on branch `claude/dealerships-directory` from Sfiso's approved mockup. No migration.

## What it is

- `/dealerships/` — every listed dealership, with search and filters. Phones first.
- `/dealerships/{province}/` — one province (e.g. `/dealerships/gauteng/`). Indexable landing pages.
- `/dealerships/group/{group}/` — one dealer group (e.g. `/dealerships/group/motus/`, `/dealerships/group/independent/`).
- `/dealerships/{dealer-slug}/` — one dealership's page.
- Homepage: the "New, used or demo" section is replaced by **Dealer groups**: six cards (3 + 3 on a computer, 2 columns
  on tablets, a sideways swipe on phones) for the six groups with the most cars, and a "View all" ghost pill to
  `/dealerships/`. Each card goes to `/cars-for-sale/?group={group}`.
- Header ("Buy a car" menu and the phone menu) and footer: "Find a dealership".
- `/cars-for-sale/?dealer={slug}` and `?group={group}`: a dealership's or group's cars on the normal browse page
  (`includes/buyer_search.php`, the same way as `model` / `gearbox`); the heading says "Cars for sale at Toyota Menlyn"
  or "Cars for sale from Motus dealerships", and a chip removes it.
- `/sitemap-dealerships.xml`: the directory, provinces, groups and dealerships.

Code: `includes/dealer_directory.php` (all logic, `sdDir*`), `dealerships/index.php` (directory, province and group
pages; hands a dealership slug to `dealerships/dealer.php`), `assets/css/dealerships.css`, `assets/js/dealerships.js`,
`sitemap/dealerships.php`, routes in `.htaccess` §5.

## Decisions (Sfiso, 19 Dec 2026)

1. **Who is listed:** an active dealership with at least one car buyers can see. A dealership that's offline
   (`dealers.is_active = 0`, e.g. an importer's dealerships before there's an agreement) is never shown, and its page
   is a 404. A dealership with no cars for sale is hidden too.
2. **Pages:** each dealership gets its own page and each group its own page.
3. **Dealership page shows:** name, dealer group, verified tick (only when the dealership is verified), street
   address with a Google Maps "Get directions" link (opens Google Maps; nothing of Google's loads on our page), what's in
   stock, its cars (sort, condition, model, price up to) and more dealerships of the same group (nearest first).
   **No phone number or WhatsApp**: buyers enquire on a car, and the note says the sales team replies and sets up a time.
4. **Group names as text** with an initials badge; no group logos. Dealerships also use initials badges.
5. **Enquiries** from the directory are SalesDesk's own leads (the existing platform rule: a car opened without a desk
   is SalesDesk's; client locks still apply).
6. **Homepage:** six group cards, not dealership cards.

## How it works

- A **dealer group** is the importer that brings a dealership's cars in (`dealer_importers.importer_key`): Motus,
  Westvaal, Hatfield, CFAO, NTT, CMH, NMI, Alpine, BB, Super Group, SMG, Eastvaal (`SD_DIR_GROUPS`). Dealerships added
  by hand or by spreadsheet are "Independent". A new importer needs a line in `SD_DIR_GROUPS` to become a group.
- Everything is public and non-personal: one cached list (`sdDirAll()`, `sdCache` 2 minutes) built from one grouped
  pass over the public cars, plus brands, group and the 3 newest photos per dealership. Filtering happens on that list.
- **Filters:** search (name, group, suburb, town, province, brands), province chips, Near me, town (from the
  province), dealer group, brands in stock, has new / used / demo, cars in my budget (at least one car at or under
  R150 000 / R250 000 / R400 000 / R600 000). Within a filter any tick matches; filters combine. Numbers beside each
  choice are what you'd get by ticking it. Sorts: most cars, A–Z, newest stock, nearest.
- Every filter is a plain GET form, so it works without JavaScript and each result has its own address. With
  JavaScript: suggestions (Group / Town / Dealership), filters apply as they change on a computer, the phone bottom
  sheet counts "Show N dealerships" as you tick, and "Show more" adds the next 24 without leaving the page.
- **Near me** asks the browser for the location, rounds it to 2 decimals (about a kilometre) and puts it in the page
  address only (`?near=`); it's never sent anywhere else or saved, and the page says so. Pages with `near` are
  noindex. The button only shows when the browser can share a location and some dealership has map coordinates.
- SEO: `/dealerships/`, province pages, group pages and dealership pages are indexable; any search, filter, sort,
  Near me or page 2+ is noindex with the plain page as canonical. Dealership pages carry AutoDealer and breadcrumb
  JSON-LD (no telephone).

## Open items

- Dealerships with no street address or coordinates show without the address line, and "Get directions" searches
  by name and town. Importers fill these in; hand-added dealerships may not have them.
- The homepage line says "from dealerships across the country" rather than the mockup's "from verified dealerships",
  because not every listed dealership is verified.
