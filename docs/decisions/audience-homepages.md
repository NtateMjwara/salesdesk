# Audience homepages: Buyers · Brokers · Dealerships

**Decided and built:** 21 December 2026 (Sfiso; approved mockup "SalesDesk audience homepages"). No migration.
Branch `claude/audience-homepages`.

## What Sfiso decided

- **An audience strip on top of the header** on every public page (sign-in and sign-up too), with three tabs on the
  right: **Buyers · Brokers · Dealerships**. No sales exec tab: execs join through their dealership. Nothing else
  in the strip (the mockup's "Contact us" was removed).
- **The strip stays pinned** with the header bar as you scroll, just as the header does.
- **Each tab is its own homepage with its own address:** Buyers is `/` (the homepage as it was), Brokers is
  `/brokers`, Dealerships is `/dealers`. Everyone lands on the buyer homepage; the site doesn't remember a choice or
  redirect anyone.
- **The menu is the same for all three audiences:** Buy a car and Finance & tools. "For brokers & dealers" is gone
  (the strip does its job). **Menu items have no icons** and a thin line between them, in the desktop panels and
  the phone menu.
- **Phones:** the strip isn't shown; its three items go to the top of the phone menu, in a lighter font on a grey band
  with lines between them, so they read apart from the menu items. A dot marks the page you're on.
- **The Brokers and Dealerships homepages replace the how-it-works pages.** `/how-it-works/brokers` → `/brokers` and
  `/how-it-works/dealers` → `/dealers` (301). `/how-it-works/sales-exec` → `/dealers` (301). `/pricing` → `/brokers` or
  `/dealers` (302, as before).
- **No commission and no pricing on public pages:** no prices, fees, plan cards, listing credit, calculators or
  commission figures on either page. That brokers earn commission is said in words only. Plans and prices are seen in
  the portal after sign-up.
- **Content:** the old pages' information, reorganised for an easier flow (Sfiso: "decent with information as they
  are, could do with improved designing for easier user flow").

## How the pages work

- **Section bar** under the header (sticky): links to each section, the section on screen highlighted, and the
  sign-up button beside it on desktop.
- **How it works** is one row of six steps with a switch between the two ways (Commission / Paid listings). Without
  JavaScript both rows show under their names.
- **Phones:** a sign-up bar stays at the bottom of the screen ("How it works" + the sign-up button).
- **Brokers** (`brokers.php`): hero with an illustrated desk · How you earn (commission in every tier, paid listings on
  Silver and Gold) · How it works · Your desk (workspace preview) · Tiers (Bronze, Silver, Gold, all free, described by
  what each unlocks) · Who it's for (ink band) · Questions · closing band.
- **Dealerships** (`dealers.php`): hero with an illustrated dealer portal · Two ways to distribute · Reach (your stock
  → creators, communities, brokers, marketplaces) · How it works · Your workspace (CRM preview) · Paid distribution
  (ink band) · Compare with classifieds · Questions · closing band.
- The FAQs also go out as FAQPage structured data.

## Built

- `views/partials/public-header.php`: the strip (`.pub-aud`) inside `.pub-nav`, so it's pinned with the bar; no
  icons in the Buy a car / Finance & tools panels or the phone menu; the phone menu's audience block
  (`.pub-mobile-aud`); "For brokers & dealers" removed.
- `views/partials/public-nav-state.php`: `$navAudiences` and `$navAudience` (Brokers on `/brokers`, Dealerships on
  `/dealers`, Buyers everywhere else; a page may set `$navAudience`). `$proLinks` is gone.
- `assets/css/global.css`: `--nav-h` is now the whole pinned header, `--bar-h` (68px; 56px on landscape phones) +
  `--aud-h` (40px; 0 at ≤ 1100px, where the menu button shows). Everything that measures against `--nav-h` (sticky bars,
  scroll offsets) follows on its own. Tier medal colours `--tier-*`.
- `assets/css/public-shell.css`: strip and phone-menu styles; menu items without icons, with lines.
- `brokers.php`, `dealers.php`, `includes/audience_ui.php` (`sdAu*` building blocks), `assets/css/audience.css`,
  `assets/js/audience.js`.
- Redirects: `how-it-works/brokers.php`, `how-it-works/dealers.php`, `how-it-works/sales-exec.php`, `pricing.php`.
- Links moved to the new addresses: footer (column now "Brokers & dealerships"), homepage, desk directory, contact page,
  static sitemap.
- Removed (no page used them any more): `includes/hiw_ui.php`, `assets/css/hw.css`, `assets/js/how-it-works.js`.

## Corrected on the way

- The old broker page said followers can move a desk up a tier. Since 9 Dec 2026 tiers follow unique desk visitors and
  confirmed leads only (`docs/decisions/pricing-model.md`), so neither page mentions followers as a way up.

## Open items

- None. If a sales exec page is ever wanted again, it would be a fourth tab and needs Sfiso's say-so.
