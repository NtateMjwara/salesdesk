# SalesDesk docs — index

Start with `/CLAUDE.md` (stack, conventions, rules). Then read what the task needs.

| Doc | Read it when |
|---|---|
| `product-overview.md` | You need the business model, the roles, or the glossary (desk, network, principal, VIP…) |
| `architecture.md` | You're adding a page, a module, a migration, or touching routing |
| `decision-log.md` | You want the history and the reason behind a rule, or what's still undecided |
| `open-items.md` | Before going live, or when picking up loose ends |
| `crm/brief.md` | Working on the CRM (the next project) |
| `ux/public-design-system.md` | Any public page: one header, the vehicle taxonomy, the shared filter fields, components, numbers, contrast, performance |
| `sa-locator.md` | Editing the South African location dataset (`sa-locator.js`) |
| `audits/2026-12-roles-alignment.md` | Anything that crosses brokers, dealers and sales execs: the 7 Dec 2026 audit of where the three roles don't line up (the sale, whose car it is, the exec life cycle, hand-offs). Decided and built 7 Dec 2026 (0057), D4 (the Platform's leads, Admin → SalesDesk leads) included; section 6 lists what was built |

## Decision docs (`decisions/`)

These are the specs agreed with Sfiso in planning sessions. Each one records what's decided, what's built (with
migration numbers) and what's still open.

| Doc | Covers |
|---|---|
| `decisions/pricing-model.md` | **Pricing model (decided 7 Dec 2026; phases 1–9 built, 0051–0056, not live until Sfiso switches it on in Admin → Plans):** **live since 9 Dec 2026**; brokers free in Bronze / Silver / Gold tiers by unique desk visitors or confirmed leads (followers are information for dealers and execs only, 9 Dec 2026) (unique desk visitors counted from 0053; buyers confirm enquiries by email code from 0054; Admin → Broker tiers; paid listings follow the tier from 0055; networks and VIP perks retire at go-live, phase 6; public pages and Plan pages ready, phase 7; the go-live switch, phase 8; brokers sign in to social accounts to count followers, phase 9, 0056); dealers Free / Pro R3 000 / Elite R4 500 with included listing credit, top-up fees, exec seats. Wins over `plans-and-billing.md` and `paid-distribution.md` where they differ |
| `decisions/plans-and-billing.md` | Plans, limits, entitlements, business orgs and networks, PayFast, invoicing, grace, VIP perks, pricing page |
| `decisions/payments-stitch.md` | Payments on Stitch Express (decided and built 1 Dec 2026, 0043): Pay now on top-ups / invoices / commission invoices, monthly card subscriptions, payouts stay EFT, PayFast for existing subscribers, Admin → Stitch, open items |
| `decisions/dealer-workspace.md` | How admins work inside dealerships: principal / operator / delegate / viewer, money controls, delegation, unplaced execs |
| `decisions/superadmin.md` | Superadmin vs admin powers, Users page, guardrails |
| `decisions/desk-org-seo.md` | Attribution, desk/org titles, directory and hubs, canonical and noindex rules |
| `decisions/public-ux-system.md` | Public site CSS layers, components, partials, JS hooks |
| `decisions/brand-importers.md` | Brand importers per dealership: Motus Select, Westvaal, Hatfield, CFAO, NTT, CMH, NMI, Alpine, BB, Super Group, SMG, Eastvaal, Rola (McCarthy looked at and skipped) (how each source works, the rules they share) |
| `decisions/notifications.md` | Notifications (13 Dec 2026): laid out like the Leads page; a notification is read by opening it (full text, a button to where it links, Mark as unread); All / Unread views; Mark all read |
| `decisions/client-locks.md` | Client locks (13 Dec 2026, 0067): a buyer who confirmed an enquiry through a broker stays that broker's client for 6 months from their latest enquiry; their commission enquiries through other desks or SalesDesk go to that broker; recognised by phone or email (hashes only); paid listings excluded; SalesDesk never locks; Admin → Client locks (superadmins): look a buyer up by phone or email, end a lock early with a reason the broker is told |
| `decisions/legal-pages.md` | Privacy policy with a POPIA section (`/privacy`, `/privacy#popia`, `/popia` redirects) and Terms (`/terms`), 13 Dec 2026: business details in `includes/legal.php`, retention periods read live from the code; Analytics and Marketing cookie choices removed; old IP addresses cleared weekly; cookie choices recorded again |
| `decisions/contact-page.md` | Contact page `/contact` (Sfiso, 18 Dec 2026, 0068): WhatsApp, email and the Midrand office (by appointment only), hours with a live open/closed line, a message form saved in Admin → Communications → Contact form and emailed to support@, kept 12 months; footer Help column; registered address filled in |
| `decisions/dealerships-directory.md` | Dealerships directory (Sfiso, 19 Dec 2026, no migration): `/dealerships/` with search, province chips, Near me, town / group / brand / stock / budget filters, province and dealer-group pages, one page per dealership (address and directions, no phone), `?dealer=` / `?group=` on the cars page; homepage Dealer groups section (six group cards) replaced New, used or demo |
| `decisions/audience-homepages.md` | Audience homepages (Sfiso, 21 Dec 2026, no migration): a pinned strip on top of the header (Buyers · Brokers · Dealerships, on the right; in the phone menu on phones), Buyers `/`, Brokers `/brokers`, Dealerships `/dealers` (they replace the how-it-works pages, which redirect); one menu for all (Buy a car, Finance & tools), menu items without icons; no prices or commission figures on either page |
| `decisions/buyer-accounts.md` | Buyer accounts, My SalesDesk (Sfiso, 23 Dec 2026, 0070): free personal account, sign-in by emailed code; saved cars, alerts and enquiries on every device; signing up on a broker's desk or link makes the buyer that broker's client for 6 months (the small print says so); enquiries show only car, dealership, date and Still for sale / Sold; accounts unused for 24 months deleted; Sign in page has Buying a car / Broker or dealership tabs (Selling a car since 0071) |
| `decisions/private-sellers.md` | Private sellers, phase 1 (Sfiso, 23 Dec 2026, 0071): Sign in is Buying a car / Selling a car, with Private seller, Broker, Sales executive and Dealership cards; a buyer account lists up to 2 cars free, no commission, never on desks or in the Marketplace; seller's email confirmed by the sign-in code (no SMS); every car checked in Admin → Private cars (approve, or turn down with a reason); registration number required, never shown; enquiries go to the seller through SalesDesk (seller's number never shown); Sold by filter on the cars page; deposit warning on the car page. **Phase 2** (25 Dec 2026, 0072): still-for-sale check every 14 days (hidden after 7 days without an answer), seller figures, How do you want to sell it? (buyers and/or dealership offers), Private cars in the dealer and exec portal with offers (1/3/7 days, raise only), accept shares the seller's first name, mobile and registration number, bought / fell through, daily email to dealerships; no fee, no brokers, no boosts |
| `decisions/google-search-appearance.md` | How SalesDesk appears in Google (Sfiso, 19 Dec 2026): site name Salesdesk, the homepage title and description he chose, titles for the five wanted sublinks (new, used, vehicle finance, dealerships, contact), sign-in pages noindex, Search Console steps |
| `decisions/communications.md` | Admin → Communications (decided 12 Dec 2026): superadmins and admins given access; part 1 built (0064): invite prospective brokers (name, email, where the address came from; 10 a day; one invite per address, ever; details kept 7 days; do-not-contact list kept forever; email from SalesDesk Team signed by Sfiso, replies to support@; wording editable by superadmins, 0065); part 2 built (0065): announcements to brokers, dealer principals and execs (banner, notification, optional email, scheduling, hourly job); part 3 built (0066): two-way messages, users can start them, one shared team inbox, dealerships by named person, non-super admins limited to their portfolio |
| `decisions/broker-stock-emails.md` | The Monday email of new cars for brokers' desks, opt-out, and how sold cars leave desks |
| `decisions/car-editing.md` | Editing a listed car: who can edit, imported cars, commission locked on the lead (0032) |
| `decisions/paid-distribution.md` | Paid distribution (decided 1 Dec 2026; steps 1–5 built, 0038–0042): dealers and execs pay brokers to push cars to their desks, Pro (can't refuse pushes, 50c) and Elite (unlimited, sets its price, chooses pushes, listed first), Silver/Gold/Platinum reach badges, prepaid credit, brokers' push earnings paid monthly from R500, open items |
| `decisions/buyer-experience.md` | The buyer-site plan: five principles, phases; phases 1 (vehicle vocabulary 0033, Admin → Vehicle names, self-hosted icons) 2 (buyer search, buyer/pro navigation) 3 (price context, WhatsApp-first enquiry, 0035) and 4 (Compare, emailed comparisons, car requests, 0036) built, plus buyer demand for dealers and brokers (0037) |

**Keeping them current:** when a feature ships, update its decision doc (status, migration, open items) in the same
branch. Note that `desk-org-seo.md` and the older parts of `superadmin.md` predate the November business-org model.
Where they conflict, `plans-and-billing.md` wins (e.g. "desk organisations" are now business networks, and the 3-brand
rule is gone).
