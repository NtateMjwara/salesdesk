# Public site refining pass (branch `claude/public-refine`, 1 Dec 2026)

No migration. **Builds on `claude/push-copy`: upload the push-copy zip first, then this one.** This zip's
`pricing.php` and how-it-works pages need the push-copy `includes/pricing.php`, so this zip alone would break them.
Upload each file to the same path from the site root.

| File | What changed |
|---|---|
| `views/layout-public.php` | One header on every public page (pro navigation retired); "Sign up" for guests (menu and phone menu); cookie banner script/style as files |
| `assets/js/public-nav.js` | Menus open on click only |
| `assets/css/public-shell.css` | Open menus hang flush from the header (no top corners or border); pro-nav styles removed |
| `index.php` | Section "see all" links are pills; body type tiles from the taxonomy; year range for the hero; numbers with a space |
| `views/partials/hero-search-widget.php` | Hero search built from the same fields as Cars for sale |
| `assets/css/hero-search.css` | Hero card layout only (its own field styles removed) |
| `assets/js/home.js` | Hero: works with the shared fields, counts "More filters", keeps mileage min ≤ max |
| `cars-for-sale/index.php` | Sidebar from the shared filter fields; taxonomy labels in filter chips; numbers with a space |
| `broker/index.php` | Desk storefront sidebar from the shared filter fields; same label fixes |
| `cars-for-sale/car-detail/index.php` | "View all" pill; verified icon readable by screen readers; numbers with a space |
| `views/partials/filter-fields.php` | **New**: the one set of car-search fields |
| `includes/vehicle_taxonomy.php` | **New**: the one list of body types (with labels), conditions, provinces, fuel, gearbox, drivetrain, price and mileage steps |
| `assets/css/public.css` | §19 Filter fields (moved from browse.css, 44px fields, 16px text on phones); section links; underlined consent links |
| `assets/css/browse.css` | Keeps only the sidebar frame for the fields |
| `assets/css/global.css` | Render-blocking font @import removed; `--faint` and WhatsApp green darkened for contrast |
| `views/layout-app.php`, `views/layout-auth.php`, `includes/exec_guard.php` | Link their fonts directly (replaces the @import) |
| `views/partials/cookie-consent-banner.php` | Inline style and script moved out |
| `assets/css/cookie-consent.css`, `assets/js/cookie-consent.js` | **New**: the cookie banner's style and script |
| `tools/finance-calculator/index.php` | Inline style and script moved out; tab and slider names; `/c/` links now `/cars-for-sale/` |
| `assets/css/finance-calculator.css`, `assets/js/finance-calculator.js` | **New**: the calculator's style and script |
| `pricing.php` | Pro navigation flag removed; plan switch accessible to screen readers |
| `how-it-works/brokers.php`, `how-it-works/dealers.php`, `how-it-works/sales-exec.php` | Pro navigation flag removed |
| `assets/css/how-it-works-brokers.css`, `assets/css/how-it-works-dealers.css` | Contrast fixes (buttons, greys, greens) |
| `desks/index.php`, `desks/org.php`, `views/partials/dealer-network-dashboard.php` | Numbers with a space |
| `CLAUDE.md`, `docs/README.md`, `docs/ux/public-design-system.md` (**new**), `docs/decisions/public-ux-system.md`, `docs/decisions/buyer-experience.md` | The rules, recorded |

## After uploading
Hard-refresh once. Check: the header on /pricing and /how-it-works/brokers matches the homepage; menus open on
click and sit flush under the header; the account menu says "Sign up"; the homepage hero and the Cars for sale
sidebar look the same field for field.
