# SalesDesk public site: design system rules (Dec 2026)

Sfiso, 1 Dec 2026: "Absolute UX/UI refining. Not redesigning. Refining. User experience is king."
These rules govern every public page (everything on `views/layout-public.php`). The logged-in portal has its own
system (`docs/ux/brief.md`, `/app/admin/ui-kit`); both share the tokens in `assets/css/global.css`.
Where this file and older notes disagree, this file wins. Branch `claude/public-refine`.

## 0. Colour: charcoal and pure white (Sfiso, 8 Dec 2026)
- The public site is **charcoal and pure white**. `body.sd-public` (public and auth layouts) overrides the shared
  tokens in `public-shell.css` §1: `--ink` is charcoal `#222222` (`--ink-2` `#2b2b2b`, `--ink-3` `#383838`), `--on-ink`
  is pure white, text and greys are neutral (no blue tint), and the page background is `#ffffff`. The portal keeps
  `global.css`'s navy values.
- **Blue buttons stay blue** (`--p*`), orange stays the accent. The phone menu's "Browse all cars" button is charcoal.
- **Every colour gradient is `linear-gradient(180deg, …)`**: no radial glows, no angled washes. The hero, the /desks/
  hero, dark promo cards and CTA bands are charcoal top to bottom; the footer is flat charcoal. Left as they are:
  the range sliders' fill and the car page's price scale (they show a value left to right) and the loading shimmer.
- Overlays and scrims use `rgba(20, 20, 20, …)`, not the old navy.

## 1. One header, everywhere
- Every public page uses the same header: the one on the homepage, Cars for sale and car pages
  (Buy a car · Finance & tools · For brokers & dealers · search · saved cars · Sign in · account menu).
  The separate "pro" navigation of the how-it-works and pricing pages was retired; `$navMode` is ignored.
- The homepage hides the header search (`$hideNavSearch`) only because the hero search sits right under it.
- Menus open **on click**, never on hover. A second click, a click outside or Escape closes them
  (`assets/js/public-nav.js` v4).
- Open panels hang **flush from the header's bottom edge**: square top corners, no top border, no shadow above,
  so header and panel read as one surface (`public-shell.css` §4, FLUSH-1).
- Guests see **Sign in** and **Sign up** (account menu and phone menu). Never "Join as a broker or dealer".
- Sign-in, sign-up, password reset and email verification (`views/layout-auth.php`) have the same header (Sfiso,
  1 Dec 2026) and no logo inside the card. The header is one partial for both layouts:
  `views/partials/public-header.php` with its state in `views/partials/public-nav-state.php`.

## 2. One vehicle taxonomy
`includes/vehicle_taxonomy.php` is the only place public pages get vehicle lists and labels from. It sits on the
vehicle vocabulary (`includes/vehicle_vocab.php`, 0033), which decides what a make, model or body type *is*; the
taxonomy decides how it is *shown*.
- Body types: display order, singular label (filters, chips) and plural label (homepage tiles, menus):
  SUV / "SUVs & 4×4s", Bakkie / "Bakkies", Hatchback, Sedan, Crossover, MPV / "Family & MPV", Coupe,
  Station wagon / "Wagons", Convertible, Minibus, Van, Truck. A car saved with an old spelling ("Hatch") shows
  and counts as its canonical type.
- Conditions (Any · Used · New · Demo), the nine provinces, fuel / transmission / drivetrain lists, price steps
  (R50k … R2m) and mileage steps, with one formatter each (`sdTaxPriceLabel()` "R1.5m", `sdTaxKmLabel()` "30k km").
- URL values never change (`body_type[]=SUV`, `condition=used`); only labels come from here.
- Phase 2 (2 Dec 2026) finished it: short province codes (`sdTaxProvinceShort()`, car cards), towns under the
  homepage province tiles, the plural inside sentences (`sdTaxBodyPhrase()`: "Used Toyota bakkies for sale",
  search labels), condition labels (`sdTaxConditionLabel()`), the car-request form (taxonomy body types,
  provinces and the filters' price steps), the car form's lists (`sdCarFieldOptions()`), `SD_REQ_PROVINCES` and the
  portal's push page all read the taxonomy. **"Used" everywhere** (Sfiso): never "Pre-owned".

## 3. One set of filter fields
`views/partials/filter-fields.php` renders every car-search control: keyword (with the shared typeahead),
condition, price, make, body type tiles, year, mileage, fuel, transmission, drivetrain, province.
- Used by the Cars for sale sidebar, the desk storefront sidebar and the homepage hero search, so they have the
  same labels, placeholders, options and look. Styles: `public.css` §19 "Filter fields"; the sidebar frame stays in
  `browse.css`, the hero card's layout in `hero-search.css`.
- Fields are 44 px tall (tap target) and use 16 px text on touch screens (no iOS zoom).

## 3b. The homepage hero (Sfiso, 8 Dec 2026: compact, after the Cars.co.za layout)
Replaces the 1 Dec 2026 hero (copy on the left, a fixed-height card with inner scrolling on the right).
- **One group:** the heading "New & used cars for sale" (`calc(var(--fs-4xl) * .56)`, 30% smaller than before,
  same weight and white/orange), then the tagline "You can always find something." (`--fs-lg`, `--on-ink-2`;
  `--fs-md` on phones; 6px under the heading) sit just above the search card, left-aligned with it (16px from the
  tagline, 14px on phones). On desktop the
  group is on the right, up to 144px (1.5in) in from the content's right edge: `margin-inline-end:
  clamp(0px, (100vw - 1000px) * .4, 144px)`, so it shrinks on smaller laptops. The card stays 480px wide.
- **Desktop photo** (Sfiso, 8 Dec 2026, screens wider than 1000px only): `assets/img/hero-desktop-rocket.webp`
  (a boy painting a cardboard rocket at sunset) covers the hero, `center 18% / cover`, so the boy and the rocket
  fill the left and the heading and card sit over the dark sky on the right. Charcoal shows until it loads; it's
  preloaded from `index.php` for the same screens only. Tablets and phones keep the plain charcoal hero and never
  download it. To change the photo, upload one under a new file name and change both the CSS and the preload.
- No live-count pill, no dealership count, no POPIA line, no budget pills, no description.
- **The card** (`views/partials/hero-search-widget.php`, `hero-search.css`): keyword, Min Price / Max Price,
  Min Year / Max Year, Make / Province on two equal columns (no titles above them; placeholders "Min Price", "Max Price", "Make",
  "Province", "Min Year", "Max Year"; screen readers still get each field's name), then "More filters" on the left and Clear on the right
  of one row, then the orange button. No Condition control, no "Verified dealers only". All fields 44px.
- **Spacing** (Sfiso, 8 Dec 2026): hero 36px above and below; card padding 24px; 16px between field rows, 12px
  between the two fields of a pair; 12px from the fields to the "More filters" row and from it to the button.
  Phones: hero 24px / 28px, card 20px, rows 14px, pairs 10px.
- **Height follows the content:** no fixed or locked height, no scrolling inside the card. Opening "More filters"
  makes the card and the hero taller.
- **Tablets and phones (≤1000px):** the group is centred and takes the available width (at most 640px on tablets,
  full width on phones); the heading stays left-aligned with the card.
- **"More filters" opens the Filters screen** (`.hs__sheet`, a `<dialog>` opened with `showModal()` by `home.js`),
  on every screen size: **full screen on phones** (fixed, `inset: 0`, `100dvh`, safe areas padded) and **a 520px
  panel from the right on tablets and desktop**, over the dimmed page. It holds every filter: the card's fields
  first, then (under a line) body type, mileage, fuel and transmission. A "Filters" header with X and the search
  button at the bottom stay put; only the fields between them scroll, with roomy spacing (24-28px around, 28px
  between groups). The page behind is locked. X, Escape or a click beside the panel closes it without searching
  and puts the page back where it was; the button searches. The fields are the card's own, moved in while it's open
  and back on close (values kept), so nothing is duplicated. Without JavaScript, "More filters" opens inside the card.
- The fields are still the shared ones (`views/partials/filter-fields.php`): the hero passes `bare` (no titles) and
  its own first-option text (`empty`, `empty_min`, `empty_max`). /cars-for-sale/ and desk sidebars are unchanged.

## 4. Components (use these, don't make new ones)
- Buttons: `.pub-btn` + `-primary` (blue) / `-accent` (orange, ink text) / `-ghost` / `-soft` / `-dark` /
  `-on-ink` / `-whatsapp`, sizes `-sm` / `-lg`, `-full`. One primary action per view.
- **Section "see all" links are always the ghost pill**: `pub-btn pub-btn-ghost pub-section__link`
  ("All 1 412 cars →", "View all", "All organisations"). No bare text links in section heads.
- Chips `.pub-chip`, segmented control `.pub-segment`, badges `.pub-badge`, vehicle card `sdVehicleCard()`,
  body type icon `sdBodyTypeIcon()`, empty state `.pub-empty`, pagination, sort control and active-filter chips
  (`public.css`).
- **FAQ:** `views/partials/faq.php` (`.pub-faq`, `public.css` §3b): set `$faqItems` ([question, answer] pairs),
  `$faqAnswerHtml` (true when the answers carry links) and `$faqOpenFirst`, then include it. Pricing and the three
  how-it-works pages use it (they had three copies before Dec 2026).
- No inline `<style>`, `<script>`, `style=""` or `on*=""`. The last public page with them, `/how-it-works/sales-exec`,
  was rebuilt in phase 4 (2 Dec 2026); no public page has any now.

- Fonts: Sora (headings, `--font-d`), DM Sans (text, `--sans`), DM Mono (labels, `--mono`) on every public page.

## 4b. How-it-works pages: shared components (Dec 2026)
- **Brokers and dealerships are built from Sfiso's mockups on one set of components** (branches `claude/broker-hiw`,
  `claude/dealer-hiw`): a light layout (soft grey and white sections, ink bands, cards with three ticks) on the site's
  orange and fonts, green for money and for the second branch of a two-way choice.
  - **Markup:** `includes/hiw_ui.php`, `sdHw*` helpers that return HTML. Pages are a list of helper calls; they
    never write `.hw-*` classes by hand except inside one-off illustrations (the broker storefront's cars).
    `sdHwHero`, `sdHwStrip`, `sdHwSection` (tone '' / soft / dark), `sdHwHead`, `sdHwIntro`, `sdHwSplit`,
    `sdHwGrid`, `sdHwCard` (tag, icon, title, text, ticks), `sdHwFeatures`, `sdHwProfiles`, `sdHwStepBox`,
    `sdHwConnector`, `sdHwSteps`, `sdHwNetwork`, `sdHwBrowser` + `sdHwMockHead`, `sdHwMetrics`, `sdHwChart`,
    `sdHwTable`, `sdHwToast`, `sdHwPlans` (live plan cards, buttons follow the visitor), `sdHwFaq`, `sdHwCta`,
    `sdHwNote`, `sdHwButton`. Titles take `*word*` for the orange highlight and `\n` for a line break.
  - **Styles:** `assets/css/hw.css` (`.hw-*`, inside `<div class="hw-page">`), tokens only.
  - **Calculators:** markup in the page, behaviour in `assets/js/how-it-works.js` (`data-hw-calc="earnings"` for
    brokers, `"distribution"` for dealerships; inputs `data-hw-in`, outputs `data-hw-out`).
  - The membership cards show three lines per plan, chosen with Sfiso; numbers come from the plan's limits.
- **Sales execs still use the dark theme**, `assets/css/hiw.css` (`.hiw-*`, inside `<div class="hiw-page">`), now cut
  down to that page's rules. When the sales exec page moves to the shared components, delete `hiw.css`.

## 5. Words and numbers
- Thousands are separated with a space, South African style: "1 412 cars", "R 349 900", "25 000"
  (`number_format($n, 0, '.', ' ')`).
- **Rands:** `sdRand()` (`includes/functions.php`, non-breaking spaces so a price never wraps); `formatZAR()` is
  `sdRand()` with two decimals (invoices, payouts, emails); `sdTaxPriceLabel()` for short filter labels ("R250k");
  `sdPriceText()` for plan prices ("R99"). In page scripts: `window.sdFmt.num()` / `window.sdFmt.rand()` (`public.js`).
- Body types, conditions and provinces use the taxonomy's labels; prices use `sdTaxPriceLabel()` in filters and
  chips.

## 5a. Tokens (phase 5, 2 Dec 2026)
- **Type:** every public font size is a step of the scale (`--fs-2xs` 11px … `--fs-4xl`). Raw px only for icon
  glyphs (`i`, `::before`, `*__icon`) and 16px form fields (below 16px iPhones zoom in on focus). Mapping used:
  ≤11.5 → 2xs, 12–12.5 → xs, 13–13.5 → sm, 14–15.5 → md, 16–18 → lg, 19–21 → xl, 22–28 → 2xl, 29–40 → 3xl.
- **Colour:** tokens only. The one-off hexes got names in `global.css` ("State colours"): `--saved*` (the heart),
  `--ev*`, `--vip*`, `--red-text`, `--amb-text`, `--green-bright`, `--green-on-ink`, `--gr-bg-hover`, `--border3`,
  `--ph-a/b` (photo placeholder), `--on-ink-link`, `--ink-0`, `--p-light-2`, `--p-b-2`. The second success green
  (`#0b6b3a` on `#e6f6ed`) became the one `--green` / `--gr-bg` / `--gr-b`. Exceptions: Facebook and X brand colours
  on the share sheet, the finance result gradients, the desk-mock window dots on how-it-works.
- **Radii:** `--r-xs` (6px, new) to `--r-full`; nothing raw.
- **Public UI kit:** Admin → Public UI kit (`/app/admin/public-ui-kit`, superadmins): every token and shared
  component, live, in the real public layout. Check a new page against it.

## 5b. Touch targets (TAP-1, 2 Dec 2026)
Every control is at least 44px to a finger. On touch screens (`@media (pointer: coarse)`) segments, price pills,
chips, the finance calculator's chips, tabs, toggles and sliders, and the how-it-works calculator grow to 44px;
desktop looks the same. Where growing would change the look, an invisible ring takes the tap: the save heart on car
cards (38px drawn, 44px to tap), the desk storefront's network tags. The show-password eye is a 44px button.

## 5c. Site name in Google (8 Dec 2026)
Google showed "salesdesk.co.za" above our results instead of the name. Sfiso wants **"Salesdesk"** there (one capital,
8 Dec 2026). Every public page names the site that way: the `WebSite` JSON-LD (`@id` `/#website`, `url` from `SITE_URL`,
never the request's own host or scheme, alternate names "SalesDesk", "Sales Desk" and "Salesdesk South Africa"),
`og:site_name` and `application-name`. The brand in page text, titles and the Organization schema stays "SalesDesk".
Google picks it up on its next crawl of the homepage (Search Console → URL inspection → Request indexing speeds that up).

The homepage's own Google result (Sfiso, 8 Dec 2026), set in `index.php`: title **"New & used cars for sale | South
Africa"** (also `og:title`), description **"We are building South Africa's largest automotive distribution network,
transforming how people explore, discover and shop for cars."** (also `og:description`). No car count in either: the
title is short so Google shows it as written rather than rewriting it. Google still chooses the final wording, so a
change can take a few days to a few weeks to show.

## 6. Accessibility (WCAG 2.1 AA)
- Text contrast at least 4.5:1. `--faint` is now `#5f6e85` (was `#7d8ba1`, 3.4:1); WhatsApp buttons are
  `#117a3b` with white text (was `#1fb855`, 2.6:1). Orange buttons use ink text.
- Links inside running text are underlined (consent lines in forms).
- Every control has a name: icon-only buttons and range sliders carry `aria-label`.
- After this pass every public page tested scores 100 for accessibility in Lighthouse.

## 7. Performance
- Phase 1 (2 Dec 2026): `browse.css` is **opt-in** (`$includeBrowseCss = true` on Cars for sale and the desk
  storefront only; it loaded unused on six pages). `how-it-works.css` (47 KB, no users), `browse-additions.css` and
  `public-fonts.css` were deleted, with the lean-up leftovers (see `docs/open-items.md`).
- Fonts: self-hosted since the Dec 2026 speed audit, no Google Fonts anywhere a buyer goes: `assets/css/fonts.css`
  (public and auth: DM Sans with optical size, Sora, Fraunces, DM Mono) and `assets/css/fonts-app.css` (portal: DM
  Sans weight-only, Fraunces, DM Mono), files in `assets/fonts/site/` (OFL). `layout-public.php` preloads the latin
  DM Sans and Sora files (`SD_FONT_DM_SANS` / `SD_FONT_SORA` in `includes/assets.php`).
- **One CSS file per layout** (Dec 2026 audit): each layout's shared stylesheets go out as one bundle,
  `sdCssBundle()` (`includes/assets.php`), written to `assets/css/_bundle-*.css` on first use (build output: never
  edit or upload). Public: fonts, icons, global, public-shell, public, cookie-consent (+ browse). The homepage,
  /desks/ and the car page bundle their own stylesheets too; in the portal, a page with several `$pageStyles` gets
  one bundle for them. To add a shared stylesheet to a layout, add it to that layout's list, in cascade order.
- **Feature scripts** (Dec 2026 audit): `share.js`, `finance.js` and `car-request.js` left `public.js`
  (42 KB → 33 KB); `layout-public.php` loads each only when the page's HTML has its marker (`data-share-open`,
  `data-finance`, `data-car-request-form`), and renders the share sheet only where something opens it.
- **Visitors** (Dec 2026 audit): pages that only read the visitor (everything but the car page) call
  `sdVisitorPeek()`: a first visit (and every bot) makes no `visitor_sessions` row and gets no cookie. A row is
  made when the visitor opens a car, saves one or makes a cookie choice. `<body data-visitor>` tells `public.js` to
  check saved cars; without it, no request.
- Every local CSS/JS URL through `sdAsset()`; public HTML `private, no-cache`; `.htaccess` compresses and caches
  assets for a year.
- Photos are the dealers' own (SalesDesk doesn't host them), so they can't be resized; cards set width/height,
  `loading="lazy"` and `decoding="async"`, and a car page's first photo is `fetchpriority="high"`. Layout shift is
  0 on every page tested.
- Lab results (Lighthouse, mobile, local copy, 1 Dec 2026): see the handover. The biggest remaining wins are
  outside the pages: minified CSS/JS (no build step today) and the dealers' photo sizes.
- Phase 6 (2 Dec 2026): page-only code left the files every page downloads.
  - `public.js` → the car page's lightbox, carousel counter, enquiry form, sticky bar and section nav moved to
    `assets/js/car-detail.js` (car page only, `$extraJs`). `public.js` went from 64 KB to 41 KB.
  - `public.css` → the lightbox moved to `car-detail.css`, the finance estimator to `finance-estimator.css` (home
    and car page), the car request form to `browse.css` (Cars for sale and desk storefronts); the unused storefront
    hero block was removed. 57 KB → 46 KB.
  - The homepage loads `desk-card.css` (the desk and organisation cards, 5 KB) instead of all of `desks.css` (26 KB).
  - Rule: a module or section used by one page lives in that page's file; `public.js` / `public.css` hold only
    what several pages share.

## 8. What buyers see of brokers and money (Sfiso, 2 Dec 2026)
- **No commission on public pages**, for anyone (the car page's trade-only line is gone). The public search API
  (`api/cars/search.php`) returns commission fields, broker counts and the commission sorts / filter to signed-in
  trade accounts only.
- **No broker contact details on a desk:** no phone, WhatsApp or "Talk to" card. Buyers enquire on a car, which saves
  a lead (attribution, commission). The desk keeps its name, logo, location, live car count, "Verified dealer stock",
  "Share desk", and the broker's About text in the hero (three lines, "Read more").
- **No desk performance figures in public:** no deals closed, enquiries or views (desk page, car page seller card,
  /desks/ cards). Views still order the directory.
- **No public organisation layer** (`docs/decisions/desk-org-seo.md`).

