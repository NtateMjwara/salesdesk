# Salesdesk pricing model — brokers and dealers (Dec 2026)

**Dealer prices changed on 28 Dec 2026 (0080): Pro R10 000 with 10 000 credits, Elite R20 000 with 20 000 credits, paid by
EFT** (`manual-payments.md`). The R3 000 / R4 500 figures below are the ones before that.

**Status: decided by Sfiso on 6–7 Dec 2026. Built in phases 1–9 (7 Dec 2026, 0051–0056). Not live until Sfiso
switches it on** in Admin → Plans → New pricing (phase 8); until then brokers and dealers see today's plans. Build plan at the end of this doc. Once live, this
model replaces the broker Free / Pro R99 / Elite R199 plans, the dealer Free / Business Pro / Enterprise plans, the 10%
Salesdesk cut of listing fees and multi-dealership accounts. Where `plans-and-billing.md` or `paid-distribution.md`
disagree with this doc, this doc wins. Shared doc (editable): https://claude.ai/artifact/EbVA3GQGGBwYZ1P9Zn5UAE

## Summary

Brokers join free and move up through Bronze, Silver and Gold by verified audience or proven results on Salesdesk.
Dealers pay R3,000 (Pro) or R4,500 (Elite) a month, and each plan includes listing credit that is paid out in full to
the brokers who carry their cars.

Salesdesk earns from three places: the part of each dealer plan it keeps, the fee on credit top-ups, and 10% of
commission on sales. Brokers pay Salesdesk nothing, and keep the full listing fee.

## Broker tiers

Every broker tier is free. A broker's tier is set by verified audience or results, never by payment.

|  | Bronze | Silver | Gold |
| --- | --- | --- | --- |
| Membership | Free | Free | Free |
| Commission cars the broker adds | Up to 150 | Up to 150 | Up to 150 |
| Paid listings received | None | Up to 25,000 | Up to 100,000 |
| Can refuse a paid listing | — | No | Yes, accepts or declines each one |
| Listing price | — | R0.50 per car per 30 days | Sets own price, R0.50 to R5 |
| Placement | Standard | Standard | Listed first |
| Broker keeps | Commission on sales | Commission + full R0.50 per listing | Commission + full own price |

Rules carried over from earlier decisions:

- A Silver desk takes paid listings from any number of dealerships, up to its 25,000 cap (today's Pro limit of 50
  dealerships per desk is dropped; Sfiso, 7 Dec 2026). A Gold broker's price is at most R5 per car per 30 days (was R50).
- A broker can't remove an accepted paid listing, but can stop it renewing.
- Broker payouts are by EFT, monthly, with a R500 minimum payout.
- A listing fee counts as earned once its 30 days are paid.
- Nobody approves a payout to themselves, or one that includes cars they placed.

## Qualifying for Silver and Gold

> **Changed 9 Dec 2026 (Sfiso): followers no longer qualify.** Tiers follow unique desk visitors and confirmed leads
> only; see "Followers are information, not a route" below. The followers row and the 90-day follower audit in this
> section describe the rules from 7 to 9 Dec 2026.

A broker qualifies for a tier by meeting any one of its routes. The numbers are set in Admin → Plans so they can
change without code.

| Route | Silver | Gold |
| --- | --- | --- |
| Verified followers, all platforms combined | 50,000+ | 100,000+ |
| Unique desk visitors, last 90 days | 1,000+ | 5,000+ |
| Verified leads delivered, last 90 days | 10+ | 50+ |

**90 days is the counting window, not a route** (Sfiso, 7 Dec 2026). Desk visitors and leads are counted over the last
90 days on Salesdesk: Silver is 1,000+ unique visitors and/or 10+ leads, Gold is 5,000+ and/or 50+. There is no
minimum time on Salesdesk. (An earlier draft listed "Time on Salesdesk" as a route; it was a misreading.)

Sfiso's view: follower numbers don't necessarily equal outcomes, so desk visitors and leads are the main way to
qualify. Review the numbers after three months of real data.

**Visitors and leads take precedence over followers** (Sfiso, 7 Dec 2026). Followers can promote a broker, but
staying in the tier needs results: at the 90-day audit, a broker who reached Silver or Gold on followers must show
that tier's unique visitors or leads over those 90 days, or is demoted to the tier their visitors and leads support.
Example: 100,000 followers → Gold; 90 days later, without 5,000+ unique visitors or 50+ leads, they drop. (Built in
phase 3 this way: the audit is 90 days after a follower-based promotion; a broker demoted at it can't go straight back
up on followers alone, only on visitors or leads, until a superadmin lets followers count again. Confirmed by Sfiso,
7 Dec 2026.)

Why these levels: Silver brokers can't refuse paid listings, so dealers need to know a Silver desk has a real
audience. Gold brokers set their own price and are listed first, so Gold must be clearly earned.

### Followers are information, not a route (9 Dec 2026)

Decided by Sfiso on 9 Dec 2026, with the new pricing live:

- Every broker starts on Bronze and **graduates automatically** on the numbers: unique desk visitors and/or confirmed
  leads over the last 90 days (Silver 1 000 / 10, Gold 5 000 / 50; edited in Admin → Plans → New pricing). Promotion is
  the night a broker qualifies; nobody has to check or approve it. The monthly check and the two-miss demotion stay.
- **Followers never move a tier.** Connecting social accounts (signing in, or a link SalesDesk checks) is optional.
- **Only dealerships and sales execs see followers**: "N verified social followers" on a desk in the paid listings
  desk picker (dealer and exec Push cars) and on the dealer Brokers page, shown only when the broker has verified
  accounts. Buyers never see them. The broker's Your tier page no longer shows followers as a tier number; it keeps
  the optional accounts section and says what followers are for. Superadmins still see them in Admin → Broker tiers.
- Built (no migration): `sdTierFor()` takes visitors and leads only (`includes/tiers.php`); no new follower audits start;
  a broker who reached a tier on followers before 9 Dec keeps their running 90-day audit, which then moves them to the
  tier their visitors and leads support. "Let followers count again" is gone from Admin → Broker tiers, and the
  followers row from Admin → Plans. The stored follower thresholds (`tier_*_followers`) are kept only because the
  Brokers how-it-works page still reads them.
- Tested on local MariaDB through Apache: 10 unit checks of the rules (250 000 followers alone stays Bronze; 1 000
  visitors → Silver; old follower audits run out as before; monthly checks ignore followers); the nightly job; Your
  tier, Admin → Broker tiers, Admin → Plans (saving the numbers keeps the follower values), dealer Push cars and
  Brokers pages; no follower count on public pages.

### Verification

- Followers count only from accounts the broker connects by signing in to that platform, or that an admin verifies.
  Platforms: YouTube, TikTok, X, Facebook, Instagram, LinkedIn. Signing in is built (phase 9, 0056) for all but
  LinkedIn, and each platform switches on once its app is approved; LinkedIn stays on admin checks.
- Desk visitors are unique people over 90 days, excluding bots and the broker's own visits.
- A lead counts only if the buyer confirmed it with a one-time code **by email** (Sfiso, 7 Dec 2026) and it isn't linked
  to the broker's own phone, email or device.

### Re-checks and demotion

- Tiers are re-checked on the 1st of every month. Promotion happens as soon as a broker qualifies.
- A broker is demoted only after missing the tier at two monthly checks in a row, giving one month's grace.
- On demotion, accepted paid listings run to the end of their current 30 days and don't renew. No new ones arrive that
  the new tier doesn't allow.
- An admin can set a broker's tier by hand, with the reason logged.

## Dealer plans

Every dealer plan covers one dealership and unlimited cars on commission. Paying plans add sales exec seats, the right
to place paid listings, and monthly listing credit.

|  | Free | Pro | Elite |
| --- | --- | --- | --- |
| Price per month (excl. VAT) | R0 | R3,000 | R4,500 |
| Dealerships per account | 1 | 1 | 1 |
| Cars on commission | Unlimited | Unlimited | Unlimited |
| Sales execs | 1 | 15 | 30 |
| Can place paid listings | No | Yes | Yes |
| Listing credit included each month | — | 3,000 credits (R1,500) | 5,000 credits (R2,500) |
| Salesdesk keeps from the plan | — | R1,500 | R2,000 |
| Fee on extra top-ups | — | 20% | 10% |
| Real cost per included credit | — | R1.00 | R0.90 |

Public wording: "Pro, R3,000 a month, includes 3,000 listing credits." The split between what Salesdesk keeps and the
credit isn't shown publicly.

Prices exclude VAT until VAT becomes a legal requirement. Monthly plans are paid by Stitch auto-debit. Enterprise
accounts invoiced today move to Elite on Stitch auto-debit (Sfiso, 7 Dec 2026).

## Networks and VIP perks are retired (Sfiso, 7 Dec 2026)

Dealers now place paid listings on the desks they choose, so neither side needs a network.

- **Broker networks** go: brokers no longer join business networks, and there are no network limits on any tier.
- **Dealer networks** go: the organisation stays only as the **business account** (one dealership, owner, plan,
  billing, credit, execs). No applications, invitations or network brokers.
- **VIP perks** go: network-only stock, the network bonus, network announcements and the network dashboard.
- Tables and past records are kept (nothing is dropped). Leads that already carry a network bonus keep it, because
  commission is locked on the lead when the buyer enquires.

## Credits and top-ups

One credit is R0.50 of listing value, not one listing.

- A Silver listing costs 1 credit per car per 30 days. A Gold broker charging R2 draws 4 credits (R5, the most, draws 10).
- Plan credit lands each month the plan renews.
- Pro and Elite dealers can top up any time. The smallest top-up is R100 of credit, plus the plan's top-up fee.
- Free dealers can't top up, because they can't place paid listings.
- Credit never expires and is never refunded.
- On a downgrade to Free, the balance is frozen and works again if the dealer upgrades.
- Top-ups and invoices are paid online through Stitch. EFT is still accepted.

Sales execs can top up credit of their own. Their limits follow their dealership's plan: an exec at a Free dealership
can't place paid listings, and an exec at a Pro or Elite dealership pays that plan's top-up fee.

## Who earns what

On a plan, Salesdesk keeps 44–50% and brokers receive the rest once the credit is spent. On top-ups, brokers receive
the full credit value and Salesdesk keeps only the fee.

| Example (all credit spent) | Dealer pays | Brokers receive | Salesdesk keeps |
| --- | --- | --- | --- |
| Pro plan, one month | R3,000 | R1,500 | R1,500 |
| Elite plan, one month | R4,500 | R2,500 | R2,000 |
| Pro top-up of 2,000 credits | R1,200 | R1,000 | R200 |
| Elite top-up of 2,000 credits | R1,100 | R1,000 | R100 |

Salesdesk's top-up share is before Stitch's transaction costs, which Salesdesk pays.

Commission is unchanged: Salesdesk keeps 10% of the commission on each sale. On a R5,000 commission the broker gets
R4,500 and Salesdesk R500.

For a broker: a Silver desk carrying 3,000 paid listings earns R1,500 a month. A Gold desk carrying 2,000 listings at R1
earns R2,000 a month, on top of any commission.

## Exec seats on downgrade

When a dealership drops to a plan with fewer exec seats, the most recently added execs lose access first (last in,
first out).

- Example: a Pro dealership with 12 execs moves to Free. The first exec added keeps access; the other 11 are suspended.
- Suspended execs keep their account and history, and are restored in joining order if the dealership upgrades. Their
  open leads move to the dealership and its dealer principal, and their cars are paused until they come back (0057).
- No existing dealership has execs today, so nobody is affected at launch.

## What changes from today's build

| Area | Today | New model |
| --- | --- | --- |
| Broker plans | Free, Pro R99, Elite R199 | Bronze, Silver, Gold, all free |
| Reach badges | Silver/Gold/Platinum badge beside the plan | The tier is the badge |
| Salesdesk cut of listing fees | 10% | None; brokers keep the full fee |
| Dealer plans | Free, Business Pro, Enterprise | Free, Pro, Elite |
| Multiple dealerships | Enterprise feature | Removed; one dealership per account |
| Business networks | Brokers join dealers' networks | Removed; the organisation is only the business account |
| VIP perks | Business Pro and Enterprise | Removed |
| Gold / Elite listing price | R0.50 to R50 | R0.50 to R5 |
| Dealerships per Pro / Silver desk | 50 | No limit (25,000 cap only) |
| Plan fee vs credit | Separate | Plan includes credit |
| Top-up fee | None | 20% Pro, 10% Elite |

Pages and screens to update when this is built: Admin → Plans, /pricing, the broker and dealer how-it-works pages and
their FAQs, and the broker earnings calculator. "We earn when you earn" becomes 10% of commission only, and the hero
toast changes from R0.45 to R0.50.

The only R99 subscriber is a test account, so no real broker needs moving across.

**The old broker Elite plan (R199, code `broker_elite`) is retired** (Sfiso, 7 Dec 2026): never offered, kept only so old
records read correctly. "Elite" from now on means the dealer plan only.

## Parked

A single Westvaal Motor Group account over all its town dealerships is parked until a workable solution is found.
Until then each town dealership is its own account.

## Build plan (agreed with Sfiso, 7 Dec 2026)

Everything is built behind one switch in Admin → Plans, **"New pricing live"**. Each phase can be uploaded when done
and nothing changes for brokers or dealers until the switch is ticked, because broker tiers and dealer plans depend on
each other.

| # | Phase | Migration | Needs first |
| --- | --- | --- | --- |
| 0 | Record decisions in this doc | — | — |
| 1 ✓ | Plan catalogue and settings: Bronze / Silver / Gold (free); dealer Free / Pro / Elite (Enterprise becomes Elite); retire broker Pro R99 and Elite R199; settings for exec seats, included credit, top-up fee and tier thresholds; a list of business accounts holding more than one dealership | 0051 | — |
| 2 ✓ | Dealer plans: included credit lands at each renewal; credits shown instead of Rand (ledger stays in cents); top-up fee by plan; exec seats with last-in-first-out suspension and restore, open leads to the dealer principal; credit frozen on Free; one dealership per account; Enterprise invoices move to auto-debit | 0052 | 1 |
| 3 ✓ | Broker tiers: unique desk visitors (90 days, no bots, not the broker's own visits); monthly re-check on the 1st, promotion the night a broker qualifies, demotion after two missed checks; admin override with reason; the tier replaces the reach badges | 0053 | 1 |
| 4 ✓ | Verified leads: the enquiry goes through as today; a buyer who gave an email confirms it with a code or link; leads linked to the broker's own phone, email or device don't count | 0054 | — |
| 5 ✓ | Paid listings: Silver = fixed R0.50, can't refuse, up to 25,000, no dealership limit; Gold = accepts each, own price R0.50–R5, up to 100,000, listed first; Bronze none; no 10% cut on periods paid after go-live | 0055 | 2, 3 |
| 6 ✓ | Retire networks and VIP perks: menus, pages, limits, emails and lead code; the organisation stays as the business account; network-only cars open to every broker; past records kept | — (none needed) | — |
| 7 ✓ | Public pages and copy: /pricing, broker and dealer how-it-works and FAQs, earnings calculator, "We earn when you earn", hero toast R0.50, portal Plan pages | — | 1 (built alongside 2–6) |
| 8 ✓ | Go-live: R99 test account to Bronze, Business Pro → Pro, Enterprise → Elite; sweep in each state and role; Sfiso ticks the switch | — | 1–7 |
| 9 ✓ | Brokers sign in to their social accounts (admin checks remain meanwhile) | 0056 | Platform app reviews |

Phase 9 doesn't block go-live.

## Answered 7 Dec 2026

- Lead codes by email. Networks and VIP perks retired (above). Gold's maximum price R5. Silver's 50-dealership limit
  dropped, 25,000 cap kept. Enterprise moves to auto-debit.
- **Verified followers stay a route**, with no time rule, but visitors and leads take precedence: see the 90-day
  audit under "Qualifying for Silver and Gold".
- **Bronze keeps the short buyer demand report** (top 3 groups); Silver and Gold get the full report.
- **A buyer's enquiry goes through as it does now.** A buyer who gave an email confirms it; only confirmed leads count
  towards tiers. Email stays optional.
- **Network-only cars open to every broker** when networks are retired (dealers told beforehand).

## Phase 1 as built (7 Dec 2026, 0051)

Nothing changes for brokers or dealers: the new plans are not offered and the new settings aren't enforced or shown
outside Admin → Plans until the go-live phase.

- **New plans** (`db/0051_pricing_model_plans.sql`): broker **Bronze**, **Silver**, **Gold** (`broker_bronze`,
  `broker_silver`, `broker_gold`, all R0) and dealer **Elite** (`business_elite`, R4 500). Bronze is a new plan rather
  than a renamed Free, so its settings can be prepared without touching today's Free; it becomes the default at
  go-live. Business Free and Pro carry over with the same codes.
- **Retired at go-live, untouched until then:** broker Free, broker Pro (R99), broker Elite (R199,
  `SD_ELITE_PLAN_CODE`), business Enterprise. They keep working exactly as today.
- **New business settings** (`SD_LIMIT_KEYS` in `includes/entitlements.php`, `'launch' => 'pricing'`): `max_execs`
  (Free 1, Pro 15, Elite 30; Enterprise unlimited), `included_credits` (0 / 3 000 / 5 000), `topup_fee_pct`
  (0 / 20 / 10). A new `percent` setting type (0–100, shown "20%"); included credit and the fee always need a number
  (no Unlimited). Hidden on /pricing and the Plan pages until `sdNewPricingLive()`.
- **Broker tier settings:** 150 commission cars each; paid listings Bronze 0, Silver 25 000, Gold 100 000; no
  dealership limit per desk; Gold chooses and prices; full buyer demand on Silver and Gold.
- **Guards** (`sdUpdatePlan()`): the new-only plans can't be ticked "Offered" before go-live, and a broker tier's price
  must stay R0.
- **Qualifying numbers** in `platform_config` (`tier_silver_followers` … `tier_gold_leads`), edited in
  **Admin → Plans → New pricing** (Gold must ask for more than Silver on every route; audited as
  `tier.thresholds_updated`, shown under Recent plan changes).
- **Go-live checklist** on the same page (`sdNewPricingChecklist()`): business accounts holding more than one
  dealership (must be split), dealerships with more verified execs than their plan will allow, and the accounts that
  move at go-live (broker Pro/Elite subscribers, Enterprise businesses and how many are invoiced).
- Admin → Plans marks each card **New pricing** or **Retired at go-live**, and settings that apply from go-live. The
  business Limits table (Dealerships → Business tab) notes the same.
- Module: `includes/pricing_model.php` (`sdNewPricingLive()`, `sdNewPricingPlanRole()`, `sdTierThresholds()`,
  `sdSaveTierThresholds()`, `sdNewPricingChecklist()`). The switch itself (`platform_config.new_pricing_live`) gets its
  Admin → Plans control in the go-live phase.
- Tested on local MariaDB through Apache: 0051 run twice; Admin → Plans (cards, edit forms, tier form, checklist with
  test data for each case) on desktop and phone; every guard refused as expected; /pricing, both how-it-works pages,
  the broker and dealer Plan pages and the admin user page render identically before and after 0051, with the old and
  new code.

## Phase 2 as built (7 Dec 2026, 0052)

Nothing changes for brokers or dealers until the new pricing goes live: every rule below checks `sdNewPricingLive()`.
Before that, top-ups, the Team page and the credit pages work exactly as today (checked page by page against the old
code, before and after 0052).

- **Migration** `db/0052_pricing_dealer_plans.sql`: table `plan_credit_grants` (one row per business per paid period),
  ledger kind `plan`, `credit_topups.fee_cents` / `fee_pct`, `sales_executives.seat_suspended_at`.
- **Included credit** (`includes/plan_credit.php`): Pro 3 000 credits (R1 500), Elite 5 000 (R2 500), from the plan
  setting `included_credits`. It lands when a plan payment is recorded (Stitch and PayFast renewals, a plan change in
  admin) and the daily billing job catches any it missed. It's bought credit: no expiry, no refund. Statement line
  "Included with your plan"; audited `credit.plan_credit_added`; the business is notified.
- **Top-up fee** (`includes/credit.php`): the invoice shows the credit and the plan's fee on separate lines (Pro 20%,
  Elite 10%, from `topup_fee_pct`) and the total; online payment charges the total; only the credit is added when it's
  paid. An exec pays their dealership's plan's rate.
- **Credits instead of Rand** on the dealer and exec credit pages (balances, statement, set aside), 1 credit = R0.50.
  Invoices, amounts to pay and Admin → Listing credit stay in Rand. The ledger stays in cents.
- **Credit frozen on Free:** spending already needs a plan with paid listings; the credit page now says the balance is
  kept and works again on Pro or Elite. Top-ups are refused on Free.
- **Exec seats** (`includes/exec_seats.php`): Free 1, Pro 15, Elite 30 (`max_execs`). Approving, reinstating or
  accepting a placement needs a free seat (Team page, admin review, exec invitations). Over the limit, the newest
  verified execs are paused (last in, first out): their open leads go back to Unassigned for the dealer principal, they
  see "Access suspended" with the reason, and they and the principal are notified. Since 0057 their cars at that
  dealership are paused and their paid listings ended (B3, roles audit), and come back with them. When seats free up they come back in
  joining order. An exec a person suspended is never brought back automatically. Runs on every plan or limit change
  and in the daily billing job. The Team page header shows "2 of 15 exec seats in use".
- **One dealership per business account:** a business plan's Dealerships setting and a custom limit can only be 1
  once live. Accounts with more are on the go-live checklist (phase 1) and have to be split first.
- **Elite on auto-debit:** Elite is sold like Pro (Stitch card subscription), never invoiced. Moving today's
  Enterprise accounts onto it is part of go-live (phase 8), and needs Stitch's recurring payments switched on
  (`STITCH_SUBSCRIPTIONS`).
- Wording: "Business Pro and Enterprise" becomes "Pro and Elite" once live (credit pages, paid listings, admin).

### Choices made while building (confirmed by Sfiso, 7 Dec 2026)

1. **A comped (free) plan gets no included credit.** Give promotional credit instead when it's wanted.
2. **Included credit follows a payment made after go-live.** It lands once per payment: a renewal, or the plan being
   started. Moving a plan's paid-until date by hand in admin adds nothing. An admin-set paid plan with no end date gets
   it once, when it starts.
3. ~~**A paused exec's cars stay on sale.**~~ **Changed 7 Dec 2026** (roles audit, B3, Sfiso): when an exec stops
   working for any reason, seat suspension included, their cars at that dealership come off every desk and their paid
   listings end. When the seat frees up and the exec comes back, the cars come back too
   (`docs/audits/2026-12-roles-alignment.md`, section 6).
4. **Top-ups are in whole credits** once live (multiples of R0.50; the smallest is still R100 = 200 credits). People
   still type the amount in Rand; exec monthly spending limits are also still set in Rand.
5. **Switching the new pricing off again brings paused execs back** (the next daily job), so the switch can be undone.
6. Running paid listings when a dealer drops to Free are handled with paid listings (built in phase 5: they run to the end of their 30 days and don't renew).

## Phase 3 as built (7 Dec 2026, 0053)

Brokers see nothing new until the new pricing goes live. Before that the tiers are worked out every night as a preview
that only superadmins see (Admin → Broker tiers): no notifications, no plan changes, the Reach page and reach badges
as today. Unique desk visitors are counted from the day 0053 runs, so brokers have their 90 days of numbers at go-live.

- **Migration** `db/0053_pricing_broker_tiers.sql`: tables `desk_visitors` (one row per desk per visitor) and
  `broker_tiers` (one row per broker: tier, how it was reached, follower audit date, missed checks, admin hold and
  the numbers behind it), and a random salt for hashing IP addresses (`platform_config.desk_visit_salt`).
- **Unique desk visitors** (`includes/desk_visits.php`, `api/salesdesks/visit.php`, `assets/js/desk-visit.js`): the
  desk's storefront and its car pages report the visit once per page, by script, after the page loads (bots that
  don't run scripts never report; known crawlers and tools are turned away). A visitor is the browser's visitor
  cookie; seeing the desk again doesn't add one. Not counted: the broker signed in, a browser that has been signed in
  to the broker's account, admins and superadmins. One connection adds at most 5 new visitors to a desk a day (so
  clearing cookies can't pump the number). The IP address is stored only as a salted hash. Rows are deleted 180 days
  after the visitor was last seen (POPIA). Platform car pages (no desk in the URL) don't count for any desk.
- **Tier engine** (`includes/tiers.php`), run every night with the reach job (`reach_nightly`, 03:20; no new cron
  line):
  - Promotion the night a broker qualifies on any one route (followers, visitors or leads, thresholds from Admin →
    Plans → New pricing).
  - A tier reached on followers gets a 90-day audit. At the audit the broker needs that tier's visitors or leads, or
    moves to the tier those support, and followers stop promoting them.
  - On the 1st of each month (the first nightly run of the month) a Silver or Gold broker whose visitors and leads
    don't support their tier misses the check; two misses in a row and they move to the tier their numbers support. A
    check they pass resets the count. A broker still inside a follower audit isn't monthly-checked (the audit covers
    it).
  - Once live: the broker is notified of every move and warning, the change is audited (`tier.changed`), and the tier
    becomes their plan (Bronze / Silver / Gold, comped, provider `tier`), so limits and buyer demand follow it.
    A broker still paying for Pro or Elite online is left on it; moving them is part of go-live (phase 8).
- **Admin → Broker tiers** (`/app/admin/tiers`, superadmins): count per tier, every broker with their numbers and how
  they got their tier, and a form to set a tier by hand with a reason, optionally held until a date (no automatic
  change until then), end a hold, or let followers count again. Audited `tier.set_by_admin` / `tier.hold_released`.
  Admin → Plans → New pricing shows tonight's counts and links to it.
- **The tier replaces the reach badges** once live: the broker's Reach page becomes **Your tier** (tier, unique
  visitors, leads, verified followers, what the next tier needs and what keeps this one, how tiers work); the menu
  item becomes "Your tier"; the paid listings desk list shows the tier pill, the tier's numbers and a Tier filter; the
  nightly job stops awarding badges. Follower accounts are still checked in Admin → Reach checks.
- Leads count every lead on the broker's desk over 90 days until verified leads (phase 4) narrow it (one function,
  `sdTierLeadCounts()`).
- Tested on local MariaDB through Apache: 0053 run twice; every affected page identical to the old code before 0053;
  after it, with the switch off, only the desk pages' visit script and the admin menu and Plans link differ; the visit
  endpoint (counted, repeat, owner, admin, bot, daily cap, missing header, wrong method, CSRF on admin forms); the
  nightly job off and on (promotion on visitors and followers, follower audit demotion, two missed monthly checks,
  re-promotion, admin hold kept overnight, hold ended, paid Pro subscription left alone); a real browser on a desk,
  a desk car page and a platform car page; and 25 unit checks of the tier rules.

### Choices made while building (confirmed by Sfiso, 7 Dec 2026)

1. **Counting starts when 0053 runs**, before go-live, so no broker starts at zero. Nobody but superadmins sees the
   numbers until then.
2. **What counts as a visitor:** a browser (cookie) that runs the page's script, at most 5 new ones per connection per
   desk per day; the broker's own browser and SalesDesk staff don't count. Visitor rows are deleted after 180 days.
3. **A failed follower audit stops followers promoting** that broker until a superadmin ticks "Let followers count
   again" in Admin → Broker tiers.
4. **Demotion goes straight to the tier the numbers support** (Gold with Bronze numbers goes to Bronze, not Silver).
5. **The monthly check runs on the first nightly run of each month**, and a broker inside a follower audit skips it.
6. **An admin hold is optional.** Without a date, the admin's tier stands until the normal checks move it (a follower
   audit doesn't apply; two missed monthly checks do).
7. **Until verified leads (phase 4), every desk lead counts.**
8. **Once live, the tier is the broker's plan** (comped). Brokers still paying R99 / R199 online are moved at go-live.
9. What happens to running paid listings when a broker moves down is built with paid listings (built in phase 5: see "Phase 5 as built").

## Phase 4 as built (7 Dec 2026, 0054)

The enquiry itself is unchanged. From the day 0054 runs, a buyer who gives an email is asked to confirm it, so brokers
have confirmed leads by go-live. Brokers see "confirmed leads" only once the new pricing is live; before that the tier
preview in Admin → Broker tiers already counts confirmed leads only.

- **Migration** `db/0054_pricing_verified_leads.sql`: `leads.buyer_confirmed_at`, `leads.broker_own` and table
  `lead_confirmations` (hashes of the code and link only).
- **The buyer's email** (`includes/lead_confirm.php`): the usual "enquiry received" email now carries a 6-digit code
  and a "Confirm my enquiry" button. Buyers without an email get nothing new.
- **Confirming:** on the car page, after "Enquiry sent", a box takes the code (`api/leads/confirm.php`; only the
  browser that sent the enquiry can use it), with "Send a new code". The button opens `/enquiry/?t=…`
  (`enquiry/index.php`), where the buyer presses Confirm (a button, so a mail scanner opening the link confirms
  nothing). Code and link last 7 days; 5 wrong codes and the code stops (the link still works); at most 3 emails per
  enquiry, a minute apart. Audited `lead.buyer_confirmed` (code or link). Expired codes are deleted nightly.
- **Linked to the broker** (`leads.broker_own`, at submission, desk leads only): the broker signed in; the browser
  has been signed in to the broker's account; the buyer's phone is the broker's (last 9 digits, so 082… and +2782…
  match); or the buyer's email is the broker's (ignoring case, a +tag and, for Gmail, dots). The lead stays a normal
  lead for the dealer and the broker; it never counts towards a tier.
- **What counts for a tier** (`sdTierLeadCounts()`): desk leads in the last 90 days that the buyer confirmed and that
  aren't linked to the broker, **one per buyer email inbox** per broker.
- **Screens once live:** Your tier says "Confirmed leads" and explains the rule; the broker's Leads list shows "Buyer
  confirmed", and a lead's detail shows "Buyer confirmed" or "Linked to you · doesn't count for your tier". Admin →
  Broker tiers shows, per broker, desk leads in all, confirmed, linked to the broker, and how many count.
- `enquiry` and `car-requests` are reserved desk names.
- **Fixed on the way:** "Send enquiry" on car pages did nothing since the public phases 4–6 change (2 Dec 2026, on
  `main`): `assets/js/car-detail.js` called a click-guard helper that stayed behind in `public.js` ("lock is not
  defined"). It now uses `window.sdBusy`. A hotfix copy of `main`'s file with only that fix was handed over separately.
- Tested on local MariaDB through Apache: 0054 run twice; pages identical to the old code before 0054 (apart from the
  new `/enquiry/` page); a real browser sending enquiries on desk and platform car pages (with and without email,
  signed in as the desk's broker, with the broker's phone and email); wrong, right, expired and locked codes; the
  resend limits; another browser's code refused; the email link page (opening it confirms nothing, pressing Confirm
  does, a second visit says it was used); tier counts (one per inbox, own leads excluded); switch off and on.

### Choices made while building (confirmed by Sfiso, 7 Dec 2026)

1. **Buyers confirm from the day 0054 runs**, before go-live, so confirmed leads build up. Leads from before 0054
   were never confirmed, so they don't count towards tiers. (The alternative: count pre-0054 desk leads not linked
   to the broker for their 90 days.)
2. **Every buyer with an email is asked**, platform car pages included (it tells the dealer the email is real), not
   only desk leads.
3. **One buyer counts once per broker** over the 90 days, however many cars they enquire about (one email inbox).
4. **"Linked to the broker"** = signed in as the broker, a browser that has been signed in to the broker's account,
   the broker's phone number, or the broker's email. Such a lead is kept as a normal lead; it just never counts.
5. **Code and link last 7 days; 5 wrong codes stop the code; at most 3 emails per enquiry.**
6. **Brokers see whether a buyer confirmed** (a "Buyer confirmed" label on the lead) once live, never the buyer's
   email or phone.
7. **WhatsApp enquiries count only when the buyer also gave an email** (the email field is on the same form). A buyer
   who leaves it empty is never asked, as agreed.

## Phase 5 as built (7 Dec 2026, 0055)

Paid listings now follow the broker's tier once "New pricing live" is ticked. Before that, paid listings work exactly
as they did (Pro / Elite, R0.50–R50, 10% fee). Code: `includes/pushes.php`, `includes/push_earnings.php`; screens:
Paid listings for dealers, execs and brokers, broker Earnings, Admin → Payouts.

- **Who takes what.** The tier is the broker's plan (phase 3 puts them on it), so the plan settings from phase 1 do
  the work: Silver takes listings at a fixed R0.50 (1 credit) per car per 30 days, straight onto the desk, up to
  25 000 cars; Gold sets a price from R0.50 to R5 (1 to 10 credits) and accepts each one, up to 100 000 cars; Bronze
  takes none and isn't shown to dealers. No dealership limit on either.
- **Gold first.** Dealers see Gold desks first, then the rest by unique visitors and leads (90 days). The "Plan" filter
  goes; the "Tier" filter stays (it showed no desks once live before this fix).
- **Credits for dealers.** Dealers and execs see prices, totals and what they can spend in credits ("4 credits"
  for a R2 desk); car prices stay in Rand. Brokers see Rand (what they earn).
- **No 10% fee.** A 30-day period paid after go-live earns the broker the full price. Periods paid before go-live keep
  the fee they were paid with. Payout emails leave the fee line out when there's none.
- **Gold's maximum R5.** A Gold broker can set at most R5. A price saved before go-live above R5 is used as R5 for new
  listings.
- **Each listing records the terms it runs under** (`car_pushes.placed_tier`, 0055): Silver or Gold, when it's placed
  and each time it renews.
- **Moving down.** When a broker moves below those terms (Gold → Silver, or to Bronze), their listings stay on the desk
  to the end of the 30 days already paid and don't renew. Listings still waiting for a Gold broker's answer are
  cancelled within the hour (or when they try to accept) and the dealer's credit returned. If the broker moves back up
  before the 30 days end, renewal carries on as before. Both sides see "Won't renew" with the reason and end date.
- **Dealer drops to Free.** The same: running listings finish their 30 days and don't renew; waiting ones are cancelled
  and the credit returned (to the frozen balance). The Free dealership still sees its running listings, read-only, with
  a note, until they end.
- **The hourly job** (`cron/pushes-hourly.php`) does the cancelling and the ending, and its log line counts listings
  released because a broker moved down or a dealership's plan changed.

Tested locally: 0055 run twice; every paid listings page (dealer, exec, both brokers, earnings, Admin → Payouts)
identical to the old code with the switch off, before and after 0055; with the switch on, before and after 0055:
prices, Gold-first order, Silver straight on / Gold accept, no fee on new periods, a R10 listing from before go-live
renewing at R5, Gold → Silver, Silver → Bronze and dealer → Free, moving back up.

### Choices made while building (confirmed by Sfiso, 7 Dec 2026)

1. **Listings placed before go-live carry on under the desk's terms at their next renewal**: on a Silver desk at R0.50,
   on a Gold desk at their own price up to R5 (a R10 listing renews at R5). Both sides see "Renews at" beforehand.
   (The alternative: end every listing placed before go-live at its next renewal, so dealers place them again.)
2. **On Gold → Silver, every Gold listing stops renewing**, even one priced at R0.50. Dealers can place it again on
   the Silver terms once it ends. (The alternative: listings at exactly R0.50 carry on.)
3. **A broker who moves back up before the 30 days end** keeps the listings renewing, without anyone doing anything.
4. **A Silver listing on a desk that moves up to Gold keeps renewing at R0.50**, never at the Gold price, so no dealer
   pays more without choosing to.
5. **Waiting listings are cancelled within the hour** of a broker leaving Gold or a dealer dropping to Free, with the
   credit returned, rather than left to lapse after 3 days.
6. **Public pages (/pricing, the broker how-it-works page and its FAQ) still say 10%** until phase 7 rewrites them.

## Phase 6 as built (7 Dec 2026, no migration)

Business networks and VIP perks switch off when "New pricing live" is ticked, and come back if it's ever unticked.
Nothing is deleted and no migration is needed: the tables, memberships, applications, announcements and the dealer's
network-only marks all stay as records. One check, `sdNetworksRetired()` (`includes/pricing_model.php`), decides it.

- **Limits.** The four network limits (networks a broker may join, brokers in a network, inviting brokers, VIP perks)
  count as 0 for everyone once live and are hidden on the Plan pages. Admin's limit tables mark them "Retired with
  business networks".
- **Menus and pages.** "Network" (dealer) and "My networks" (broker) leave the menus. Old links and bookmarks show a
  short "Business networks have been retired" page pointing to Paid listings, Marketplace or Your cars; anything
  posted to them is turned away with that message. Dashboard network nudges, the network meters on the Plan pages,
  the network picker at registration and the "your networks' dealerships" part of the weekly stock email go.
- **Every car open.** Network-only cars open to every broker straight away: on the Marketplace, on desks and on public
  pages. The nightly job (billing-daily, VIP step) then clears the "in force" mark and brings back desk cars that were
  paused for being network-only, with the same link (no notification is sent). The dealer's own "network only" tick
  is kept but no longer offered on the car form.
- **New leads carry no network.** A lead submitted after go-live has no business network and no network bonus. Leads
  that already carry a bonus keep it (commission is locked on the lead).
- **Actions refused.** Applying, inviting, answering an invite, reviewing members, opening or closing a network,
  setting the bonus, marking cars network-only and posting announcements all return "Business networks have been
  retired…", from the dealer portal, the broker portal and admin alike.
- **Admin.** Approvals keeps only the Sales execs queue. A dealership's Business tab shows "Broker network: retired,
  N brokers were in it; their records are kept" instead of the network controls, and drops the VIP perks line.
  Past announcements stay listed.
- **Go-live checklist** (Admin → Plans) adds: dealerships with network-only cars (to tell beforehand), how many desk
  cars come back, and how many memberships and waiting applications or invitations switch off.

Tested locally: every network-related page (both portals, dashboards, Marketplace and My desk, Plan pages, settings,
car form, admin Approvals, Business tab, user limits, public browse, desks and registration) identical to the old code
with the switch off; with the switch on: menus gone, retired pages shown, posts refused (records unchanged), a
network-only car visible to a broker outside the network, the nightly job opening it and restoring the paused desk
car, a lead on a network member's desk carrying no network or bonus; switched off again: the bonus and the network-only
pause came back.

### Choices made while building (confirmed by Sfiso, 7 Dec 2026)

1. **No migration.** Everything is switched off in code, so going back is possible. The tables stay (nothing dropped).
   Phase 9 now takes migration 0056.
2. **Waiting applications and invitations are left as they are**, not withdrawn or emailed. They simply can't be
   answered. (The alternative: withdraw them at go-live and tell the brokers.)
3. **No email to network brokers or businesses at go-live.** The retired page explains it to anyone who looks; the
   go-live checklist lists the businesses with network-only cars so you can tell them yourself beforehand.
4. **Old links keep working** and show the retired page, rather than a "page not found".
5. **The dealer's network-only tick is kept in the database**, so unticking "New pricing live" puts it back. It's no
   longer shown on the car form.

## Phase 7 as built (7 Dec 2026, no migration)

The public pages and the portal Plan pages show the new pricing once "New pricing live" is ticked. With it unticked
every page is exactly as today (checked page by page against the old code).

- **/pricing.** Hero "Free for brokers. Simple plans for dealerships." Broker cards Bronze / Silver / Gold, each "Free"
  ("Earned on results, never bought" on Silver and Gold) with "Join free" (or "See your tier" for a signed-in broker).
  A new "How brokers move up" table shows the routes (1 000+ / 5 000+ unique visitors, 10+ / 50+ verified leads in 90
  days, 50 000+ / 100 000+ verified followers) and how the checks work. Dealer cards Free / Pro R3 000 / Elite R4 500
  with "includes 3 000 (5 000) listing credits", exec seats and top-up fees; billing "monthly auto-debit, cancel any
  time". The platform fee reads "10% of commission"; the fee band says "We earn when you earn" on commission only.
  A new FAQ (10 questions) replaces the network and Pro R99 ones. Retired plans (broker Free / Pro / Elite, Enterprise)
  are hidden.
- **How it works, brokers.** Tiers instead of membership plans ("Free at every stage", "Your tier" on the broker's
  own), new FAQ, the hero toast reads "+ R0.50". The earnings calculator drops the membership cost and gains a price
  slider (R0.50 to R5); it starts at 3 000 paid listings at R0.50, up to Gold's 100 000.
- **How it works, dealers.** Plan lines show execs, included credits and the top-up fee; the dark "Broker networks"
  panel becomes "Paid distribution: put your stock on the desks you choose"; new FAQ including listing credits and
  Silver / Gold desks.
- **Plan pages.** Dealer: meters for sales execs and listing credit instead of dealerships; the three plans with the
  new lines. Broker: "Every tier is free", the three tiers with how to reach each, no buy buttons; buying a broker
  plan is refused once live, and checkout refuses any retiring plan.
- One shared catalogue (`includes/pricing.php`) feeds all of these, so the texts agree everywhere. The kept Free / Pro
  business plans still have network taglines in the database; `sdNewPricingTagline()` shows the new ones once live.

Tested locally: switch off, every affected page (pricing as guest, broker and dealer; both how-it-works pages and the
sales exec one; both Plan pages; reach; home) identical to the old code; switch on with the new plans offered: all
pages load with no PHP errors, the texts above checked, the calculator at R0.50 × 3 000 = R1 500.

### Choices made while building (confirmed by Sfiso, 7 Dec 2026)

1. **Retired plans disappear once live**, from /pricing and the Plan pages, and can't be bought, even if still ticked
   "Offered". The new plans (Bronze, Silver, Gold, Elite) still need ticking "Offered" at go-live (phase 8 does it).
2. **The broker Plan page has no buy buttons**: it shows the three tiers and how to reach each. A broker still on the
   R99 subscription sees the tiers and can cancel (phase 8 moves them to Bronze).
3. **The public FAQ says "one credit is R0.50 of listing value"**, so a dealer can work out what 3 000 credits buy.
   It doesn't say how much of the R3 000 SalesDesk keeps.
4. **The calculator starts at 3 000 listings at R0.50** (R1 500 a month) with a slider up to R5, and says earnings
   aren't guaranteed.
5. **Dealer plan cards say "Monthly auto-debit · cancel any time".**
6. **Top-up fees are shown publicly**: 20% on Pro, 10% on Elite.
7. **The kept plans' new taglines are shown by code** ("One dealership and unlimited cars on commission." and
   "R3 000 a month, includes 3 000 listing credits."); phase 8 can store them in the plans instead.

## Phase 8 as built (7 Dec 2026, no migration)

The switch is in **Admin → Plans → New pricing** (superadmins). Code: `includes/pricing_golive.php`.

- **Before going live** the card lists what blocks it and what's worth knowing:
  - Blocks: a database update from 0051–0055 not run; a business account holding more than one dealership (split it
    first); an Enterprise business paying by card (cancel it first, so nobody is charged for Enterprise after go-live).
  - Warns: Stitch card subscriptions not switched on (Pro and Elite are then sold through PayFast or "Request");
    dealerships with network-only cars (tell them beforehand); dealerships with more execs than their plan allows.
- **Switching on** needs the tick box and a fresh sign-in (as for payouts). In one step:
  1. Brokers paying for Pro (R99) or Elite (R199) by card are cancelled at Stitch or PayFast. If one can't be
     cancelled, nothing else happens and the switch stays off (the message says which broker and why).
  2. Bronze, Silver, Gold and Elite are offered; broker Free, Pro, Elite and Enterprise are not; Bronze becomes the
     default broker plan. The Free and Pro business taglines that still mention networks get the new wording.
  3. The switch goes on (`new_pricing_live`, and `new_pricing_live_since` for included credit).
  4. **Enterprise → Elite** at the same R4 500. An invoiced business gets no more invoices: the plan runs to the date
     already paid (open invoices can still be paid), and the Plan page says "Paid until … · Elite is now paid by
     monthly auto-debit" with **Set up monthly auto-debit** in its last 7 days, so the first card payment starts when
     the paid month ends and nobody pays twice. Before that week, starting a checkout says from when it can be set up.
     A comped or hand-set Enterprise account stays as it is, on Elite. The business is told.
  5. **Every broker goes onto their tier's plan** (the tier worked out each night since 0053; Bronze needs no plan of
     its own because it's the default). A broker who paid for Pro or Elite moves straight onto their tier. Each broker
     with a desk gets one notification ("SalesDesk is now free for brokers. Your desk is Silver…", plus "your Pro
     subscription has been cancelled" where it applies).
  6. Exec seats follow each business's plan straight away (the newest execs above the limit are paused).
  Audited `pricing.went_live` with the counts; it shows under Recent plan changes.
- **Switching off** (in a fold under the switch, same tick box and sign-in) puts the plans back as they were before
  go-live (offered, default, taglines unless edited since), turns the switch off and puts brokers on a tier back on
  Free; paused execs come back. Cancelled card subscriptions aren't restarted and Enterprise businesses stay on Elite.
  Audited `pricing.switched_off`.
- Once live, the Silver and Gold qualifying numbers stay editable in the same section (they were hidden after go-live
  before this phase).

Tested locally (Apache, MariaDB): with the switch off every page identical to phase 7 apart from the new card and two
checklist lines in Admin → Plans; going
live refused without a fresh sign-in, without the tick, with a business holding two dealerships, and when Stitch
couldn't cancel the R99 subscription (nothing changed each time); then live: plans, default, taglines, the switch,
Enterprise → Elite with no more invoices, brokers on Silver and Gold, notifications and audit; the moved business's Plan
page before and inside its last week; checkout refused before the week, started inside it (PayFast sandbox), and the
payment replacing the invoiced plan with Elite on auto-debit and adding its 5 000 credits; a retired plan refused; every
public and portal page loading with no PHP errors; switched off (plans restored, brokers back on Free) and on again.

### Choices made while building (confirmed by Sfiso, 7 Dec 2026)

1. **No refund for the rest of a cancelled R99 / R199 month.** The broker moves onto their tier straight away (which
   includes what Pro gave). Only the test account pays R99 today.
2. **Brokers are told in the portal only** (one notification each), not by email. You can email them yourself.
3. **Invoiced Enterprise businesses keep their paid month, then move to auto-debit**: the "Set up monthly auto-debit"
   button shows in the last 7 days of the paid period. If they don't set it up, the plan ends at that date and they
   move to Free, as with any lapsed plan. They're told at go-live; there's no second reminder.
4. **Their first included credit (5 000) lands with their first auto-debit payment**, not at go-live (as decided in
   phase 2: included credit follows a payment made after go-live).
5. **Going live is blocked** while a business holds more than one dealership or an Enterprise business pays by card;
   the other checklist items only warn.
6. **Switching off doesn't restart cancelled subscriptions** or move Elite businesses back to Enterprise.

## Phase 9 as built (7 Dec 2026, 0056)

Brokers can sign in to YouTube, TikTok, X, Facebook or Instagram on **Your tier** (before go-live: **Your reach**),
`/app/broker/reach`. The platform asks them to let SalesDesk read their public profile; SalesDesk reads the account's id,
handle and follower count and records the account as verified at once (`verify_method = 'signin'`), with no admin check.
Adding a link for an admin to check stays exactly as before, for every platform.

- **Module:** `includes/social_signin.php`. `sdSocialStart()` keeps a one-time state (and a PKCE verifier for YouTube
  and X) in the session for 15 minutes and sends the broker to the platform; `/app/broker/social-callback` checks the
  state (one use, same broker), swaps the code for a token, reads the account, throws the token away and records it
  (`sdSocialRecord()`, audited `reach.account_signed_in`).
- **What is read:** YouTube, the channel's subscriber count (refused if hidden); TikTok, `follower_count`; X,
  `public_metrics.followers_count`; Facebook, a **Page** the broker manages (`followers_count`), with a chooser when they
  manage several; Instagram, a **professional** account's `followers_count`.
- **One account, one broker:** the platform's own account id is stored (`platform_user_id`, unique per platform). A
  second broker signing in to the same account is refused and audited (`reach.signin_refused`).
- **Apps:** each platform needs a SalesDesk app (client id and secret) in `includes/social.config.php` on the server
  (template `includes/social.config.example.php`, gitignored like the Stitch and PayFast files). A platform without an
  app shows no button. **Admin → Reach checks → Sign-in apps** shows which are on, what each platform's console needs,
  and the redirect address to register: `https://salesdesk.co.za/app/broker/social-callback`.
- **Re-checks:** a signed-in account comes up for its 90-day check like any other; the nightly job also tells the broker
  to sign in again (notification), and their page shows "Sign in again". Signing in refreshes the count at once; until
  then the last count keeps counting and the account waits in Admin → Reach checks, where it's marked as signed in.
- **Typing over a signed-in account** (new count or link) sends it to the admin queue as before; a different link lets
  go of the platform id. An admin's verify makes the count the admin's (`verify_method = 'admin'`).
- **0056** adds `verify_method`, `platform_user_id`, `platform_handle`, `signed_in_at` and the unique key. Before it runs,
  and with no apps configured, every page is as before.

Tested locally against a stand-in server for all five platforms: sign-in for each, the Facebook Page chooser,
hidden YouTube count, personal Instagram, no Page shared, a failed token swap, cancelling at the platform, a replayed or
another broker's state, a missing CSRF token, LinkedIn refused, the same account for a second broker refused, typing
over a signed-in account, the 90-day recheck and its notification, signing in again, admin verify; pages before and
after 0056 with no apps identical apart from the admin's new card; old and new pricing views.

### Choices made while building (Sfiso to confirm)

1. **No tokens are kept.** The count is read once, at sign-in. SalesDesk can't refresh it in the background, so the
   broker signs in again every 90 days (asked by notification). Keeping tokens would allow silent refreshes but means
   storing secrets for every broker.
2. **A signed-in account counts at once**, with no admin look. An admin can still mark it not accepted.
3. **One platform account counts for one broker.** A second broker is told to contact SalesDesk.
4. **LinkedIn stays on admin checks**: LinkedIn's API doesn't give apps a person's follower count.
5. **Facebook counts Pages only, Instagram professional accounts only**: Meta's API has no follower count for personal
   profiles. Those brokers add a link for an admin check.
6. **What Sfiso needs to do** (outside the code): register an app with each platform and pass its review (Google's
   verification for YouTube; TikTok's app review; Meta's app review and business verification for Facebook and
   Instagram; an X developer account whose access level allows reading the signed-in user, which may be a paid tier),
   then put each client id and secret in `includes/social.config.php`. Platforms can be switched on one at a time.
