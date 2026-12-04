# SalesDesk public UX/UI system (v3 overhaul — Sep 2026)

Scope done: layout-public shell (nav, drawer, search sheet, footer), homepage, /cars-for-sale/ browse,
car detail, /desks/ directory, broker storefront (/{desk-slug}/), sitewide 404 (broker/404.php), /pricing (Nov 2026).
Next in page order: how-it-works pages, vehicle/index.php, broker/brokers.php. (Careers and newsletter pages were
removed in the Oct 2026 lean-up.)

## Rules kept
- No inline <style>/<script>/style=""/on*="" in pages; CSS/JS in external files, shared where possible.
- Extensionless internal links; .htaccess 301s .php GETs (api/ excluded).

## CSS layers (load order)
1. assets/css/global.css — tokens (accent orange #f26b1d, --accent-text/--on-accent for AA contrast, ink #0a1628, --container 1360px, --page-gutter, type scale, motion), .sd-container
2. assets/css/public-shell.css — nav / mega panels / search sheet / drawer / breadcrumb / footer (only layout-public.php)
3. assets/css/public.css — shared components: .pub-btn(-primary|-accent|-ghost|-dark|-soft|-on-ink|-whatsapp), .pub-chip, .pub-segment, .pub-badge, .pub-section scaffold, .pub-rail, .vc vehicle card, .vc-grid, .typeahead-box, .pub-empty, .pub-faq (§3b), form kit, share sheet, toasts, §16 pagination, §17 sort control + active-filter chips, §19 filter fields (Dec 2026: the finance widget, lightbox and car request form moved to page files, see docs/ux/public-design-system.md §7)
4. page CSS: home.css + hero-search.css, browse.css (sidebar/filter sheet/results grid, car request form; keeps the legacy class contract), car-detail.css (+ lightbox), finance-estimator.css (home + car page), desks.css (directory, storefront .ds-*, error page .err-*), desk-card.css (desk and org cards: home, directory, org hubs), hiw.css (the three how-it-works pages)

## PHP partials
- views/partials/vehicle-card.php → sdVehicleCard($car, ['wishlisted','ref','variant'=>'compact','eager','heading'])
- views/partials/body-type-icon.php → sdBodyTypeIcon($bodyType, $class)
- views/partials/faq.php → the shared FAQ ($faqItems, $faqAnswerHtml, $faqOpenFirst)
- layout-public.php optional vars: $hideNavSearch, $includeBrowseCss (opt-in), $bodyClass, $extraJs,
  $navMode (ignored since Dec 2026: one header everywhere)
- views/partials/filter-fields.php → sdFfKeyword/Condition/Price/Make/BodyTypes/Year/Mileage/Fuel/Transmission/
  Drivetrain/Province/Select: the one set of car-search controls (Cars for sale, desk storefront, hero)
- includes/vehicle_taxonomy.php → body type order and labels, conditions, provinces, price/mileage steps

## Refining pass (Dec 2026, branch `claude/public-refine`)
The rules now live in `docs/ux/public-design-system.md`. Done: "Sign up" replaces "Join as a broker or dealer";
one header on every public page; menus open on click and hang flush from the header; section "see all" links are
pills; the hero search is built from the same filter fields as Cars for sale; one vehicle taxonomy; filter field
styles moved from browse.css to public.css §19; the cookie banner and finance calculator lost their inline
style/script; Google Fonts @import removed from global.css; contrast fixes (--faint, WhatsApp green, how-it-works
greys and greens); thousands separated by a space.

## JS (data-attribute driven, public.js)
[data-wishlist], [data-clamp], [data-tabs], compare, .pub-reveal, window.sdToast(), and the shared GET-form module:
window.sdSubmitClean(form) + [data-autosubmit] / [data-clean-submit] / .sort-form.
public-nav.js initialises every input[data-typeahead-box].
Split out in the Dec 2026 speed audit, loaded by layout-public.php only when the page has the marker: share.js
([data-share-open|copy|close] + the share sheet), finance.js ([data-finance="repay|afford"]), car-request.js
([data-car-request-form]). [data-rail-prev|next] was removed (no page used it).
car-detail.js (car page only, Dec 2026): [data-lightbox-images]+[data-lightbox-open], [data-carousel], #enquiryForm,
[data-sticky-cta], [data-scrollspy].
browse.js: filter sheet (≤1024px) + grid/list toggle; while the sheet is open it sets
[data-autosubmit-suspended] on [data-browse-filters] and shows a live count from /api/cars/search.php
(a form marked [data-desk-scoped] shows "Show results" instead — the API can't filter by desk).

## Mobile alignment pass (Nov 2026, Sfiso: "keep the design, fix the alignment on phones")
Desktop stays as designed; each fix is a phone-only rule (≤560px) in the page's own CSS. Done so far:
- **Desk storefront hero** (desks.css): avatar beside the name only, tags across the full width under them, WhatsApp
  full width with Call and Share side by side (44px tall), 2×2 stats.
- **Results toolbar** (browse.css, shared by /cars-for-sale/ and desks): Filters and Sort in equal halves, the count on
  its own line; the sort icon is hidden on phones so labels like "Newest on desk" aren't cut off.
- **Network hubs** `/desks/{org}/` and `/desks/independent/` had no route and returned 404 (live too): added to
  `.htaccess` §5, with a 301 to the trailing-slash form.
- desks.css now loads through `sdAsset()` (content hash), so CSS changes reach phones at once.
- **Homepage** (home.css): the body-type and deal-type swipe rows snap to the page gutter instead of the screen edge
  (`scroll-padding-inline`, as `.home-recent` already had); budget tiles and provinces keep the tablet's two columns on
  phones; on phones a province tile shows its name and count only (cities and the "—" of an empty province are hidden).
  "Just listed" stays a stacked 4-card teaser by choice. Desktop is pixel-identical.
- **Cars for sale** (browse.css, cars-for-sale/index.php): shares the toolbar fix above; the "30 cars from verified
  dealerships" line no longer has a flex gap inside it. Filter sheet and pager checked on phones.
- **Breadcrumb "Back"** (`$breadcrumbBack = true`, layout-public.php + public-shell.css + public.js §14): a "Back" link
  before "Home". It goes back when the visitor came from another SalesDesk page, otherwise (Google, a shared link,
  no JavaScript) up one breadcrumb. On: /cars-for-sale/ and car detail.
- **Car detail** (car-detail.css, public.css): on phones Save and Share are round icon buttons over the photo's top-right
  corner, so the condition / availability / verified badges fit on one line; overview tiles put the icon beside the
  label and give the value the full width (no more "28 000 k…"); the finance figures line up left under the monthly
  amount. Desktop unchanged.
- **Caching (CACHE-2):** the last date-versioned asset links (homepage, car detail, 404, auth layout) now use
  `sdAsset()`, and public pages are sent `private, no-cache` instead of `public, max-age=300`. See CLAUDE.md.
Next: the rest of the public pages (how-it-works, pricing, brokers/dealers pages, auth screens), in that order.

## Decisions taken
- Broker commission shown on car detail only to signed-in trade roles (broker, sales_exec, dealer, admin).
- Orange buttons use ink text (white on orange fails WCAG AA); small orange text uses --accent-text.
- Placeholder social links (#) removed from footer until real profiles exist.
- Desk directory: no filter drawer (only name + province); both live in the hero/toolbar.
- Desk storefront cards omit desk_name so the seller line shows the dealership (the desk is implied).
- desks/index.php card photo previews use ROW_NUMBER() in one grouped query, wrapped in try/catch.
