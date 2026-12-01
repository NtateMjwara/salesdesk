# Public refining, part 2 (branch `claude/public-refine`, 1 Dec 2026, late)

No migration. Upload after the push-copy and public-refine zips. Same paths from the site root.

| File | What changed |
|---|---|
| `views/partials/public-header.php` | **New**: the site header, phone search and phone menu, moved out of layout-public.php so sign-in can use it too |
| `views/partials/public-nav-state.php` | **New**: what the header needs (signed in or not, saved cars, the brokers & dealers links) |
| `views/layout-public.php` | Uses the two partials above (no visible change) |
| `views/layout-auth.php` | Sign in / sign up / reset / verify get the site header; logo removed from the card; inline style and script moved out |
| `assets/css/auth.css` | The card and page frame (was inline in layout-auth.php) |
| `assets/js/auth-loading.js` | **New**: the buttons' loading spinner (was inline in layout-auth.php) |
| `views/partials/hero-search-widget.php` | No title; the fields sit in a scrolling area |
| `assets/css/hero-search.css` | Scrolling fields with soft edge shadows; card capped to the screen on desktop |
| `assets/css/home.css` | Hero content starts at the top, about 10px under the header |
| `assets/js/home.js` | Keeps the fields at their closed height so "More filters" scrolls inside the card |
| `how-it-works/brokers.php`, `how-it-works/dealers.php` | No extra Google Fonts; drawings use the site fonts |
| `assets/css/how-it-works-brokers.css`, `assets/css/how-it-works-dealers.css` | Sora / DM Sans / DM Mono |
| `docs/ux/public-design-system.md` | Hero, auth header and font rules |

## Check after uploading
Hard-refresh the homepage: the hero and the button fit on the first screen; open "More filters" and the hero
stays the same height while the card scrolls. Open /auth/login: the site header on top, no logo in the card.
