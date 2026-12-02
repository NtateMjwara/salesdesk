# Dealership how-it-works + shared how-it-works components (branch `claude/dealer-hiw`, 2 Dec 2026)

Built on `claude/broker-hiw`: upload that branch first. **No migration.**

## Upload (same paths from the site root)
| File | What changed |
|---|---|
| `how-it-works/dealers.php` | Rebuilt from your mockup: hero with the portal dashboard, two distribution models, list once / be seen everywhere, distribution partners, distribution calculator, how it works, dealership workspace (enquiries list), comparison with classifieds, commercial partnerships (plan tag), membership cards, FAQ, closing band |
| `how-it-works/brokers.php` | Same page as before, now assembled from the shared components |
| `includes/hiw_ui.php` | **New**: the shared how-it-works components (`sdHw*` helpers: hero, sections, cards, steps, mocks, tables, plans, FAQ, CTA) |
| `assets/css/hw.css` | **New**: the shared how-it-works stylesheet |
| `assets/js/how-it-works.js` | **New**: both calculators (broker earnings, dealership distribution cost) |
| `assets/css/hiw.css` | Cut down to what the sales exec page uses (that page looks exactly the same; checked by screenshot) |
| `CLAUDE.md` | Points to the shared components |
| `docs/ux/public-design-system.md` | §4b rewritten: the shared components and how to use them |
| `docs/decisions/paid-distribution.md` | "Dealership how-it-works rebuilt" section with your decisions |
| `FILEPATHS-dealer-hiw.md` | This file |

## Delete on the server
| File | Why |
|---|---|
| `assets/css/how-it-works-brokers.css` | Replaced by `assets/css/hw.css` |
| `assets/js/how-it-works-brokers.js` | Replaced by `assets/js/how-it-works.js` |

## After uploading
- Open `/how-it-works/dealers` signed out: plan buttons read "Get started", "Get Business Pro" and "Talk to us"
  (Enterprise opens an email to sales). Signed in as a dealer they read "See your plan" / "Upgrade to Business Pro" /
  "Talk to us about Enterprise", with "Your plan" on the dealership's current plan.
- `/how-it-works/brokers` should look the same as after the last upload.
