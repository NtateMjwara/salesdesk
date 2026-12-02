# Broker how-it-works rebuilt + "paid listings" naming (branch `claude/broker-hiw`, 2 Dec 2026)

Built on `claude/public-desk-cleanup`: upload the earlier branches first. **No migration.** Upload these files over the
existing ones (same paths from the site root). Nothing to delete.

## The broker page (from your mockup)
| File (path from the site root) | What changed |
|---|---|
| `how-it-works/brokers.php` | Rebuilt from the mockup: hero, two earning models, your marketplace, two-branch how it works, calculator, commercial partnerships, who it's for, membership (live from Admin → Plans), transparency, FAQ, closing band |
| `assets/css/how-it-works-brokers.css` | **New**: the page's light layout on the site's colours and fonts |
| `assets/js/how-it-works-brokers.js` | The new calculator (Paid listings / Commission / Both) |
| `assets/css/hiw.css` | The old broker page's rules removed (the dealer and sales exec pages are unchanged; checked by screenshot) |

## "Pushes" are now "paid listings" (labels only)
Menus, page titles, buttons, notices, emails and public copy. Code, URLs and the database keep "push".

| File | Where it shows |
|---|---|
| `includes/app_nav.php` | Menus: Paid listings, Listing credit (dealer, exec, broker, admin) |
| `app/broker/pushes.php` | Broker → Paid listings page |
| `app/broker/earnings.php` | Listing fees on Earnings |
| `app/broker/inventory.php` | Message when a paid listing can't be removed yet |
| `app/broker/leads.php`, `app/dealer/leads.php`, `app/exec/leads.php` | "Paid listing · no commission" on leads |
| `app/dealer/push.php`, `app/exec/push.php`, `views/partials/push/page.php` | Dealer / exec → Paid listings pages ("Place N cars") |
| `app/dealer/credit.php`, `app/exec/credit.php`, `app/admin/credit.php` | Listing credit pages |
| `app/admin/payouts.php` | Listing fee payouts section |
| `app/admin/plans.php` | The Elite "Offered" explanation |
| `app/admin/stitch.php`, `app/billing/topup.php`, `includes/stitch_payments.php` | Listing credit on payments and top-up invoices |
| `includes/credit.php` | Credit messages, statements, the top-up invoice email |
| `includes/pushes.php` | Messages and broker notifications when cars are listed |
| `includes/push_earnings.php` | Payout notices and emails to brokers |
| `includes/entitlements.php`, `includes/pricing.php` | Plan setting names and the /pricing feature lines |
| `includes/cron.php` | Scheduled jobs names: "Paid listings (hourly)", "Listing fee payouts (monthly)" |
| `includes/migrations.php` | Descriptions of 0038–0042 in Database updates |
| `pricing.php` | /pricing copy and FAQs |
| `how-it-works/dealers.php`, `how-it-works/sales-exec.php` | Paid listing copy |

## Docs
| File | What changed |
|---|---|
| `CLAUDE.md` | The naming rule; the broker page's own stylesheet |
| `docs/decisions/paid-distribution.md` | The naming decision and glossary; "Broker how-it-works rebuilt" section |
| `docs/ux/public-design-system.md` | The broker page is the light exception to the dark how-it-works theme |
| `FILEPATHS-broker-hiw.md` | This file |

## After uploading
1. **Tick "Offered" on Elite in Admin → Plans** (the page is written for launch; that's what you decided). Until then the
   membership section shows two cards and the portal menus stay hidden as before.
2. Open `/how-it-works/brokers` signed out and as a broker: the plan buttons should read "Get Pro" / "Get Elite" signed
   out, and "Your plan" / "Upgrade to …" for a broker.
