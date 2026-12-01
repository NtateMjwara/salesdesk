# Push-fee launch copy + Stitch times in SA time (branch `claude/push-copy`, 1 Dec 2026)

No migration. Upload these files over the existing ones (same paths from the site root).

| File (path from the site root) | What changed |
|---|---|
| `pricing.php` | Headline, "We earn when you earn", platform fee row, push FAQs: all switch on when Elite is offered. Plan FAQ no longer names PayFast. |
| `includes/pricing.php` | New `sdPricingPushFacts()`: prices, fee, R500 minimum and plan names for the launch copy |
| `how-it-works/brokers.php` | "Get paid for your reach" section, Push fees calculator tab, push FAQs; last-click and networks corrections; links fixed |
| `how-it-works/dealers.php` | "Push your cars" section, push cost row and FAQs; last-click correction; dead "Learn more" button now "See pricing" |
| `how-it-works/sales-exec.php` | Push line in "What you can do"; links fixed |
| `assets/css/how-it-works-brokers.css` | **New**: the broker page's styles (moved out of the page) plus the new sections |
| `assets/css/how-it-works-dealers.css` | **New**: the dealer page's styles (moved out of the page) plus the new section |
| `assets/js/how-it-works-brokers.js` | **New**: the earnings calculator (moved out of the page) with the Push fees tab |
| `sitemap/static.php` | How-it-works URLs without `.php`; removed `/brokers.php` and `/dealers.php`, which don't exist |
| `includes/functions.php` | New `sdLocalTime()`: shows a stored time in South African time |
| `app/admin/stitch.php` | Times on Admin → Stitch shown in South African time |
| `docs/decisions/paid-distribution.md` | Open item 4 done; "Launch copy as built" section |
| `docs/decisions/payments-stitch.md` | Notes the SA times |

## After uploading
- Nothing changes on the public pages yet. Ticking "Offered" on Elite in Admin → Plans switches on the push copy
  everywhere at once.
- Admin → Stitch times should now read two hours later than before (UTC → South African time).
