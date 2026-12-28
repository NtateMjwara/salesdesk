# Paid distribution: dealers and execs push cars to brokers' desks

> **7 Dec 2026:** the broker and dealer plans and listing-fee split in this doc are being replaced by `pricing-model.md` (decided, not built). Where they differ, `pricing-model.md` wins.

**Status: decided 1 Dec 2026. Steps 1–6 built (0038–0043), 1 Dec 2026; step 6 (Stitch) is in `payments-stitch.md`.
Paid distribution can launch now (tick "Offered" on Elite in Admin → Plans): brokers see what they earn and are paid
monthly, by Stitch (or EFT) once Stitch is set up.** Not a pivot: the commission model stays as it is for Free brokers, and paid distribution is added for
paying brokers.

## Name: "paid listings" (Sfiso, 2 Dec 2026)
People see **paid listings**, never "pushes": public pages, portal menus, page titles, buttons, notifications and
emails (branch `claude/broker-hiw`). Glossary: a push → a **paid listing**; push fee(s) → **listing fee(s)**; push
credit → **listing credit**; push price (Elite) → **listing price**; Push cars / Pushed cars (menus) → **Paid listings**;
to push → **to place a paid listing** (button "Place N cars"). Code, tables, URLs, audit actions and cron file names keep
"push" (`car_pushes`, `/app/dealer/push`, `push.*`), so this doc and the code still say push.

## Why
Today brokers find cars and earn commission when one sells. Paid distribution adds the reverse: dealerships and sales
execs pay to place cars on the desks of brokers who can market them. Brokers on paid plans earn from that placement,
which rewards brokers who can show real reach (followers, traffic, leads), not only those who close sales.

## Decided

**Plans (brokers)**

| | Free | Pro | Elite |
|---|---|---|---|
| Pays SalesDesk | Nothing | R99 / month (unchanged) | R199 / month |
| Earns | Commission on cars they list | Commission on cars they list, plus push fees | The same as Pro |
| Can receive pushes | No | Yes, and **can't refuse them** | Yes, and **chooses which to accept** |
| Push price | n/a | Fixed: R0.50 per car per 30 days | **Set by the broker** (proposed: R0.50 to R50) |
| Most pushed cars on the desk at once | n/a | 25 000 | **Unlimited** |
| Dealerships that can push to the desk | n/a | 50 (a dealership's execs count as that dealership) | **Unlimited** |
| Reach badge (Silver, Gold, Platinum) | No | **Yes, by their numbers** | **Yes, by their numbers** |
| When dealers choose desks | Not listed | Listed | **Listed first** |

- Pro and Elite keep every commission privilege: they can still list any car themselves for commission (open
  marketplace rule unchanged). They just don't have to.
- Decided 1 Dec 2026 (replaces "every broker accepts each push", agreed earlier the same day): Pro is the simple,
  open tier; choosing what goes on the desk is an Elite privilege.
- **Pro's limit of 50 dealerships** (set by Claude at Sfiso's request): a dealership and all its execs count as one.
  With dealerships averaging around 100 cars, 50 fills a large share of the 25 000 cap without one desk becoming every
  dealer's catalogue, and leaves room for other desks.

**Who can push (businesses)**
- **Only paying business plans can push** (Sfiso, 1 Dec 2026): Business Pro and Enterprise dealerships, and their
  execs, push every month and pay from credit. **Business Free can't push**, and neither can its execs, even with credit
  of their own. No pushes are included free with any plan.
- **Admins can award free pushes** as promotional credit, case by case; never by default (Sfiso, 1 Dec 2026).
  Superadmins only, with a reason, recorded in the audit log (step 3). **The broker still earns the normal push fee
  (minus the platform fee), paid by SalesDesk**, because a Pro broker can't refuse the push (Sfiso, 1 Dec 2026).
- **Enterprise is now R4 500 / month** (was R12 000; Sfiso, 1 Dec 2026). Business Pro stays R3 000.

**Pushing**
- A dealership (principal, or operator in the workspace) or a sales exec chooses a car and a broker's desk and pushes it.
  Each desk is a separate push: the same car to 3 desks = 3 push fees.
- **Pro: pushes go straight onto the desk** and are charged at once. The Pro broker can't refuse them (the 25 000
  limit is the cap).
- **Elite: the broker accepts each push.** Credit is held when the car is pushed and charged only when the broker
  accepts. A push the broker doesn't answer within 3 days lapses and the credit is released. (Elite brokers will need
  "accept all from this dealer" as a bulk action on the pending list, still one charge per car.)
- **A car that's already on that desk can't be pushed to it**, including a car the broker added themselves. So a car a
  broker picked for commission can't be turned into a cheaper push.
- **30 days per placement, renewed automatically**: after 30 days the push fee is charged again from credit, with no
  new acceptance, until the dealer or exec stops it, the broker stops it renewing, or the car sells.
- **Once on the desk, a pushed car stays for its 30 days.** No broker (Pro or Elite) can remove it mid-placement; both
  can stop it renewing, and it comes off when its paid 30 days end. So the dealer always gets the 30 days it paid for.
- **No commission on a pushed car for that desk.** If a pushed car sells through the desk it was pushed to, that broker
  earns no commission on it. Leads are still attributed to the desk (for the broker's performance figures).
- **No label.** Pushed cars look the same as any other car on SalesDesk. The broker terms will say brokers must declare
  paid promotion in their own social media posts; that is their responsibility.

**Money**
- **Prepaid credit.** Dealerships and execs top up credit, and pushes draw on it; there are no per-car payments.
  Payments move to **Stitch** (collection and payouts to brokers), replacing PayFast.
- **Exec credit: either.** An exec can top up their own credit, and a dealership can also let its execs spend the
  dealership's credit.
- **Credit rules (Sfiso, 1 Dec 2026):** one balance per business (all its dealerships share it), plus one per exec;
  smallest top-up **R100**; **no refunds, no expiry**
  (one exception since 0077, see "Unused days"); the business turns each exec on with a **monthly limit**.
- **Push fees go to the broker, minus SalesDesk's platform fee of 10%** (the same as on commission): a 50c push pays the
  broker 45c.
- **Minimum payout R500, paid once a month**, to the broker's own bank account, with the four-eyes rule on payouts.
  A balance under R500 carries over to the next month.
- **A push fee counts as earned the moment its 30 days are paid for** (there are no refunds), so it joins that month's
  payout (Sfiso, 1 Dec 2026).
- **Four-eyes on push payouts** (Sfiso, 1 Dec 2026): there's no "closer" as with commission, so the rule is no
  self-interest: a superadmin can't pay a push payout to themselves, or one that includes cars they pushed (e.g. from a
  dealer workspace). Works with one superadmin.
- Price excludes VAT, like all SalesDesk prices, until SalesDesk registers for VAT.
- Sfiso's position: SalesDesk keeps working to meet every legal and regulatory requirement as it comes up (e.g. holding
  dealers' credit and paying it out to brokers).

**Brokers market their reach**
- Brokers can show their social media accounts and follower counts on their profile, for dealers choosing where to
  push. Next to them: what SalesDesk measures itself (desk views, leads, response time, sales). Follower counts are
  shown as self-reported until checked.
- **Reach badges: Silver, Gold and Platinum**, for Pro and Elite brokers alike, awarded by their numbers. Only verified
  numbers count: SalesDesk checks the accounts and follower counts (by admin review at first, e.g. screenshots; by
  linking the accounts later). The badge shows on the desk profile dealers see. Elite desks are still shown first when
  dealers choose where to push. (Decided 1 Dec 2026; replaces "a verified badge for Elite only".)
- **Badge levels** (set by Claude at Sfiso's request, 1 Dec 2026; easy to change). A level needs both numbers, over the
  last 90 days:

  | Badge | Reach | And leads on SalesDesk |
  |---|---|---|
  | Silver | 5 000+ | 3+ |
  | Gold | 25 000+ | 10+ |
  | Platinum | 100 000+ | 25+ |

  - **Reach** = verified followers on YouTube, TikTok, X (Twitter), Facebook, Instagram and LinkedIn, added together, plus
    views of the broker's desk and cars on SalesDesk in the last 90 days.
  - **Leads** = buyer leads that came through the broker's desk in the last 90 days. This is SalesDesk's own proof that
    the audience is real and buys: followers can be bought, leads can't.
  - SalesDesk's figures update every night; follower counts are re-verified every 90 days. If a broker falls below
    their level, they keep the badge for one more month, then move to the level their numbers support.
  - The badge is shown on the desk profile dealers see, with the numbers behind it (reach, leads, response time), so
    dealers can judge for themselves.
- An influencer's challenge is to show that value to dealers. SalesDesk gives them the tools; it doesn't guarantee
  pushes.

**Proposed defaults (not yet confirmed by Sfiso)**
- No refunds within a placement's 30 days: a car that sells or is removed by the dealer comes off the desk at once.
- Elite push price between R0.50 and R50 per car per 30 days (the maximum protects dealers from a mistyped price).
- If credit runs out, pushed cars stay until their paid 30 days end, then come off.
- If a broker drops from Pro to Free, each pushed car comes off when its paid 30 days end and doesn't renew.

## Open items
1. Reach badges: revisit the thresholds once real brokers' numbers are in. (TikTok counts: Sfiso, 1 Dec 2026.)
2. Desk directory, later: filters by brands and body types the broker specialises in (today: province, badge, plan,
   name), and response time as a figure dealers see.
3. Moving from PayFast to Stitch (broker and business subscriptions are live on PayFast), and confirming Stitch will
   onboard SalesDesk for payouts.
4. ~~Launch copy~~ Done 1 Dec 2026 (branch `claude/push-copy`, see "Launch copy as built" below).
5. Interaction with existing features: the weekly broker stock email, VIP network-only stock, buyer demand (could
   suggest which desks to push to), and desk car limits on Free.


## Launch copy as built (1 Dec 2026, branch `claude/push-copy`, no migration)
Wording decided by Sfiso, 1 Dec 2026. Every push line appears **by itself when Elite is ticked "Offered"**
(`sdPricingPushFacts()['live']` in `includes/pricing.php`); until then the pages read as before, so launch stays one tick.
Prices, fee, R500 minimum and plan names come from the code and the live plan catalogue, never typed into the copy.
- **/pricing**: headline "Start free. Earn on every sale — and on your reach."; sub: brokers earn commission, and on
  Pro and Elite dealerships also pay to put cars on their desk; dealerships pay commission only on a sale, or push cars to
  the desks they choose. "We earn when you earn" keeps its title: 10% of what brokers earn (commission when a sale pays
  out, push fees when a placement is paid); dealerships pay no fee on top, no cost per lead. Comparison table: the
  platform fee row reads "10% of commission and push fees" for Pro and Elite. FAQ: "How does SalesDesk make money?"
  rewritten, new "What are push fees?" and "How do dealerships pay for pushes?". The plan FAQ no longer names PayFast.
- **Push prices in public copy**: Pro's 50c a car per 30 days is published; Elite is "brokers set their own price", with
  no range (the R0.50–R50 range is still a proposed default).
- **/how-it-works/brokers**: new "Get paid for your reach" section (each receiving plan's push lines, you keep 90%, paid
  monthly from R500, reach badges, no commission on pushes); the calculator gets a **Push fees** tab (100–25 000 pushed
  cars at the Pro price, less 10%: 1 000 cars = R450, 25 000 = R11 250 per 30 days; "pushes aren't guaranteed"); three
  push FAQs (what they are, refusing one, commission).
- **/how-it-works/dealers**: new "Push your cars" section (Pro desks 50c, Elite desks the broker's price and acceptance,
  prepaid credit from R100, no commission on that desk); push row in the cost table; three push FAQs.
- **/how-it-works/sales-exec**: one "what you can do" line (push from own or the dealership's credit).
- A business plan named like a broker plan reads "Business Pro" in this copy.
- Fixed at the same time (wrong whatever the launch): the broker and dealer pages said **first click wins**
  (it's last click, locked at enquiry); the broker page said brokers can **create an organisation** and invite promoters
  (replaced by joining dealership and brand networks); `.php` and `/c/` links, a dead `/dealers.php` button (now
  "See pricing"), `.php` canonical URLs, and the sitemap listing `.php` how-it-works URLs plus `/brokers.php` and
  `/dealers.php` (which don't exist). The broker and dealer pages' inline `<style>` and calculator `<script>` moved to
  `assets/css/how-it-works-brokers.css`, `how-it-works-dealers.css` and `assets/js/how-it-works-brokers.js`.
- Still open: the sales exec page is styled with inline `style=""` throughout (move out when it's next reworked); the
  dealer hero's "5,000+ promoter storefronts / 50,000+ social storefronts" figures are not SalesDesk's real numbers.

## Broker how-it-works rebuilt (2 Dec 2026, branch `claude/broker-hiw`, no migration)
- `/how-it-works/brokers` follows Sfiso's mockup: "Your marketplace. Your audience. Your business."; two ways to earn
  (sales commissions, paid listings); how it works as two branches; a calculator with Paid listings / Commission / Both
  (listings at the Pro price less 10%, commission less the platform fee, membership cost); commercial partnerships;
  who it's for; membership; transparency; ten FAQs answered with the decided rules; closing band.
- **Membership cards, three lines each (Sfiso, 2 Dec 2026)**: Free = up to 150 cars on your desk · earn commission on
  cars you choose · join up to 3 business networks. Pro = unlimited cars and networks · earn from paid listings: R0.50 a
  car per 30 days · reach badge: Silver, Gold or Platinum. Elite = choose which paid listings you accept · set your own
  price per listing · shown first when dealers choose desks. Prices, limits and which plans show come from Admin →
  Plans (an unoffered Elite leaves two cards); buttons follow the visitor like /pricing.
- The page is written for launch: Sfiso ticks Elite "Offered" when he uploads it (decided 2 Dec 2026), so it doesn't
  wait for `sdPricingPushFacts()['live']`.
- Look: the mockup's light layout on the site's tokens (orange, Sora / DM Sans, green for earnings), in its own
  `assets/css/how-it-works-brokers.css`; dealers and sales exec keep the dark theme in `hiw.css`.

## Dealership how-it-works rebuilt (2 Dec 2026, branch `claude/dealer-hiw`, no migration)
- `/how-it-works/dealers` follows Sfiso's mockup: "Your inventory. More reach. More opportunities."; two distribution
  models (commission-based, paid inventory distribution); list once, be seen everywhere; distribution partners; a
  distribution calculator (vehicles × broker marketplaces × the Pro price, for 30 days); how it works (three steps,
  two branches, "your dealership closes the sale"); dealership workspace; comparison with classifieds; commercial
  partnerships; membership; nine FAQs answered with the decided rules; closing band.
- Decided with Sfiso, 2 Dec 2026: **three plan cards** (Free = list unlimited cars · pay commission only when a car
  sells · up to 5 brokers in your network. Business Pro = place paid listings on brokers' desks · up to 100 network
  brokers, and invite them · VIP perks: network-only stock and a bonus. Enterprise = several dealerships in one
  business · unlimited network brokers · everything in Business Pro, invoiced monthly); the workspace section shows an
  **enquiries list** (the hero already shows the dashboard); the partnerships panel carries a **"Business Pro and
  Enterprise" tag**.
- The old page's unverified "5,000+ / 50,000+ storefronts" figures and the "verified promoter" FAQ (which promised
  public desk stats) are gone with it.
- Both pages now share one set of components (`includes/hiw_ui.php`, `assets/css/hw.css`, `assets/js/how-it-works.js`);
  the broker page moved onto them with the same content.

## Step 1 as built (1 Dec 2026, 0038)
- **The Elite plan** (`broker_elite`, R199/month) exists but is **not offered**. Elite and the push settings stay off
  /pricing and the broker and dealer Plan pages until paid distribution launches: **launching = ticking "Offered" on
  Elite in Admin → Plans** (`sdPushLaunched()`; Admin → Plans explains this on the Elite card). Admins can still put a
  broker on Elite by hand before launch (e.g. for a pilot).
- **Plan settings** (`includes/entitlements.php`, editable per plan in Admin → Plans, overridable per account):
  `max_pushed_cars` (Free 0, Pro 25 000, Elite unlimited), `max_push_dealers` (Free 0, Pro 50, Elite unlimited),
  `push_control` (Elite only: own price, choose pushes, listed first), and for businesses `can_push` (Free no, Pro and
  Enterprise yes). Elite also has everything Pro has (unlimited desk cars and networks, full buyer demand).
  `SD_PUSH_FEE_CENTS` = 50 (the Pro price).
- **Wording**: /pricing cards and comparison table, and both Plan pages, use one set of lines
  (`sdPricingFeature()`, `sdPlanPushFeatures()` in `includes/pricing.php`). Free reads "Commission-based".
- **Enterprise is R4 500**: 0038 changes it only if it was still at the old R12 000.
- **Pro → Elite while Pro is paid by card**: the Plan page says to cancel Pro first and upgrade when it ends. A direct
  switch needs a PayFast subscription update; to build with Stitch (or before launch if needed).
- Nothing pushes yet: the settings are read by steps 4–5.

## Step 2 as built (1 Dec 2026, 0039)
- **Brokers: Business → Reach** (`/app/broker/reach`). Any broker can add their YouTube, TikTok, X, Facebook, Instagram
  and LinkedIn (link + follower count); the link must be on that platform's site. Shows reach (checked followers + car
  views on their desk, 90 days), leads (90 days), the badge, what the next level needs, and how badges work. Free
  brokers can add accounts; the badge starts when they're on Pro or Elite.
- **Superadmins: People → Reach checks** (`/app/admin/reach`). Accounts waiting for a check, oldest first, with a link
  to the profile: verify (recording the count actually seen) or "Not accepted" with a reason. The broker is notified
  either way; every action is in the audit log.
- **Rules in code** (`includes/reach.php`): a changed count goes back for a check and the last checked count keeps
  counting meanwhile; a changed link starts from nothing; "Not accepted" stops the account counting. Accounts are sent
  back for a check after 90 days (the old count keeps counting until rechecked, since the wait is on SalesDesk's side).
- **Nightly job** "Reach badges (nightly)", 03:20 (`cron/reach-nightly.php`): works out every broker's numbers and badge.
  A rise shows the same night; a drop keeps the badge for 30 days (one notice), then moves to the level the numbers
  support; moving off Pro/Elite removes the badge straight away. Brokers are notified when a badge starts, rises or
  ends.
- Tables: `broker_social_accounts`, `broker_reach`.
- Not yet: showing the badge to dealers. That comes with the desk directory in step 4.

## Step 3 as built (1 Dec 2026, 0040)
- **Dealers: Dealership → Push credit** (`/app/dealer/credit`) and **execs: You → Push credit** (`/app/exec/credit`), in
  the menus once paid distribution launches. Balance (promotional part shown, spent first), credit set aside for pushes
  waiting for an Elite broker, invoices to pay, and the statement (who spent each push).
- **Top-ups**: the business owner (or the principal of a one-dealership business: the same rule as billing) or the exec
  asks for an amount from R100. SalesDesk issues an EFT invoice (`SDC-YYYY-NNNNN`, due in 7 days), emails it with the
  bank details, and shows it at `/app/billing/topup?id=` (printable). Only Business Pro / Enterprise businesses and their
  execs can top up, and only after launch.
- **Execs**: the owner turns each verified exec on with a monthly limit (R), sees what each spent this month, and can
  turn them off. Holds count against the limit; a released hold gives it back.
- **Superadmins: Money → Push credit** (`/app/admin/credit`): record the EFT payment (reference needed; credit added)
  or cancel an invoice; award promotional credit to a business or exec (reason needed, up to R10 000 at a time, works
  before launch for pilots); every balance and totals. Recording payments and awarding credit need the step-up code.
- **Spending API for step 4** (`includes/credit.php`): `sdCreditCharge()` (Pro: charged at once), `sdCreditHold()` then
  `sdCreditCaptureHold()` / `sdCreditReleaseHold()` (Elite: set aside until the broker answers), `sdCreditSpendable()`
  (balance, or what's left of an exec's monthly limit). Promotional credit is spent first. Every movement is a ledger
  row with the balance after it; the ledger always adds up to the balance (checked in testing).
- Tables: `credit_accounts`, `credit_holds`, `credit_ledger`, `credit_topups`, `credit_exec_access`. Everything audited
  (`credit.*`); owners and execs are notified of credit added and of access granted.
- No refunds, so there's no refund screen. A payment recorded by mistake can't be undone on screen yet; that would be a
  database correction (rare; worth a proper "reverse" action if it ever happens).

## Step 4 as built (1 Dec 2026, 0041)
- **Dealers and execs: Sell → Push cars** (`/app/dealer/push`, `/app/exec/push`), in the menu after launch, for Business
  Pro / Enterprise. Three steps: **choose desks** (directory of Pro and Elite desks: Elite first, then by reach; badge,
  reach, leads in 90 days, price, places left; filters: name, province, badge, Elite only) → **choose cars** (the
  dealership's cars for sale, search, select all) → **review** (per desk: cars, price, Pro straight on / Elite waits for
  the broker, what's skipped and why; total; which credit pays) → **Push**. Nothing is charged before Push.
  Tabs: On desks (renews / won't renew, Stop renewal / Renew again), Waiting (Elite), Ended (declined, lapsed, ended,
  with the reason).
- **Who pays**: anyone who can make changes in the dealership's workspace pays from the business's credit; an exec pays
  from their own credit or, when allowed, the business's (monthly limit). If credit runs short, as many cars as it
  covers are pushed and the rest are reported.
- **Brokers: Sell → Pushed cars** (`/app/broker/pushes`): Elite answers pushes (Accept, Decline, Accept all from a
  dealership, with what they'd earn) and sets their price (R0.50–R50; new pushes use it, running placements keep
  theirs). Pro and Elite see cars on their desk with the date each renews and can stop renewal. "Remove" on My desk is
  refused for a pushed car until its paid 30 days end.
- **Rules in code** (`includes/pushes.php`): a car already on the desk (picked or pushed) can't be pushed to it; Pro caps
  (25 000 cars, 50 dealerships, execs counting as their dealership) from the plan settings; renewal is charged at the
  price the car was pushed at, from the same credit and by the same person (so an exec's limit still applies); whoever
  stopped renewal is the only side that can turn it back on.
- **Hourly job** "Pushes (hourly)" at :07 (`cron/pushes-hourly.php`): renews placements whose 30 days are up, or ends them
  (renewal stopped, not enough credit, broker off Pro/Elite, business off Business Pro/Enterprise); ends placements whose
  car is no longer for sale (no refund); lapses Elite pushes unanswered after 3 days (credit returned).
- **No commission on pushed cars**: when a lead comes in on a pushed placement, it is locked at R0 commission (no network
  bonus) and marked; closing it creates no commission. Dealers, execs and the broker see "Pushed car · no commission"
  on the lead.
- **The broker's own desk limit** doesn't count pushed cars, and the downgrade clean-up never pauses them.
- Every paid 30-day period is recorded (`push_periods`: price, bought vs promotional credit) for step 5's earnings.
- Tables: `car_pushes`, `push_periods`, `broker_push_prices`; columns `broker_inventory.push_id`, `leads.push_id`.

## Unused days (Sfiso, 27 Dec 2026, 0077, `includes/push_credit_back.php`)
The one exception to "no refunds". When SalesDesk suspends a broker, the paid listings running on their desk end and the
account that paid gets credit back for the days that weren't shown.
- Counted from the start of the listing's current 30 days to the moment the desk went offline; a day that has started counts
  as shown; rounded to the cent. Bought and promotional credit go back in the split they were paid with.
- An exec's monthly limit gets it back too, when the listing was paid for in the same calendar month.
- **The broker keeps the fee for the days shown** (default set by Claude, told to Sfiso 28 Dec 2026): `push_periods` price, fee
  and share shrink to those days. A period already in a payout (scheduled or paid) isn't changed, so SalesDesk funds that
  credit; the admin's message says how much.
- Whoever manages the account is notified, and an exec who placed listings with the business's credit. They read that the desk
  is offline, never that the broker was suspended. Statement line: "Returned: unused days".
- Listings don't come back when the broker is reactivated. The hourly job does the same for anything left, including listings on
  desks of brokers suspended before 0077 ran. Never twice for the same 30 days (`push_periods.returned_at`).
- Doesn't apply when a car sells, the dealer removes it, or the broker moves down a tier: those stay as they were.

## Step 5 as built (1 Dec 2026, 0042)
- **Earnings fixed with each period**: every paid 30-day period (`push_periods`) records SalesDesk's 10% fee and the
  broker's share (`fee_cents`, `net_cents`; `sdPushFeeSplit()`, the fee rounded to the cent: 50c → 5c fee, 45c to the
  broker). Periods paid with promotional credit earn the same; the payout shows how much of it SalesDesk funds.
  0042 works out the split for periods paid before it ran.
- **Brokers: Business → Earnings** (`/app/broker/earnings#push`), once paid distribution is live (or earlier for a broker
  who already has push earnings, e.g. a pilot): earned and not paid yet (with when it's paid, or how much more reaches
  R500), on its way, paid to date; earnings by month (placements, push fees less the fee, status: earning this month /
  carried over / on its way / paid / failed). The Payouts list now shows commission and push fee payouts together, with
  what each was for. A failed push payout asks the broker to check their bank account. Pushed cars shows "Earned, not
  paid yet" linking there.
- **Monthly job** "Push fee payouts (monthly)", 1st at 05:40 (`cron/push-payouts-monthly.php`): one payout per broker
  for everything earned before the 1st and not paid out, when it's R500 or more. Less carries over. A broker owed R500+
  without a bank account is reminded (in-app and email, once a month) and the money carries over. Safe to run again
  (one payout per broker per month; periods are linked to the payout that pays them). Brokers are told when a payout is
  scheduled, paid (with the EFT reference) or fails.
- **Superadmins: Money → Payouts**, new "Push fee payouts" section (superadmins only; it's platform-wide): to pay, waiting
  from earlier months, earned this month, SalesDesk's fees in 30 days; "Prepare last month's payouts" (the monthly job,
  by hand); each payout with the bank, amount (push fees less the fee, SalesDesk-funded part): Mark paid (EFT reference),
  Mark failed (reason), Retry (into the broker's current bank account), and paid in the last 30 days. The same step-up
  code and the same "bank encryption must be on" gate as commission payouts. Four-eyes as above, enforced in
  `sdPushPayoutBlock()`; refusals are audited.
- Every action is audited (`push_payout.scheduled`, `.paid`, `.failed`, `.retry_scheduled`, `.four_eyes_blocked`).
- Table: `push_payouts`; columns `push_periods.fee_cents`, `net_cents`, `payout_id`.
- Step 6 (0043): payouts stay EFT recorded by hand: SalesDesk's Stitch account is Stitch Express, which can't pay third parties (`payments-stitch.md`).

## Build plan (proposed 1 Dec 2026)

Most of this can be built **before Stitch**, on what exists: payouts to brokers already run by manual EFT with the
four-eyes rule (Admin → Payouts), Enterprise already pays invoices by EFT, and car views and leads are already recorded.
Credit top-ups start the same way: the dealership or exec pays by EFT against a SalesDesk invoice and the credit is
added when the money arrives. Stitch then replaces the manual steps.

| Step | What | Needs first |
|---|---|---|
| 1 ✓ | Plans: Elite plan (R199), the new plan settings (pushed-car cap, dealership cap, own price, accepts pushes, can push for businesses), /pricing and Plan pages | — |
| 2 ✓ | Reach: brokers add their social accounts and follower counts; admin verification queue; nightly badge job; badge and numbers on the desk profile | — |
| 3 ✓ | Credit: balances for dealerships and execs, a ledger (top-ups, holds, charges, releases), EFT top-up invoices, statements; dealership lets execs spend its credit; superadmins award promotional credit | — |
| 4 ✓ | Pushing: a directory of Pro and Elite desks (Elite first, filters, badges); push one or many cars to one or many desks; Elite pending list with accept / accept all / 3-day lapse; 30-day renewals job (brokers can stop renewal); "already on the desk" rule; no commission on a pushed car's lead for that desk | Steps 1, 3 |
| 5 ✓ | Broker earnings: push earnings (minus 10%) on the Earnings page; R500 minimum, paid monthly; push earnings join Admin → Payouts | Step 4 |
| 6 ✓ | Stitch Express: top-ups and invoices paid online, card subscriptions; payouts stay EFT (Express can't pay brokers); retire PayFast (built 1 Dec 2026, 0043: `payments-stitch.md`) | A Stitch account and API access; open item 3 |

Each of steps 1–5 is about the size of one buyer-experience phase, each with its own migration; step 6 is the largest
and depends on Stitch onboarding. Steps 1, 2 and 3 can start now; nothing they need is still open.

## Risks noted in discussion
- At 50c, pushing costs dealers far less than a commission, so dealers may push widely to avoid commission, and Pro
  desks can't refuse. The brakes: the 25 000 cap and the limit on dealerships per Pro desk, a car already on a desk
  can't be pushed to it, and Elite brokers choosing and pricing their own pushes (Elite has no cap, but chooses).
  Watch what Pro desks look like to buyers once pushing starts.
- Small payouts cost money to send: hence the platform fee and minimum payout.
- Collecting money from dealers and paying it to brokers may need registration as a third-party payment provider; to
  confirm with Stitch and SalesDesk's bank before launch.

## Changes from the roles audit (7 Dec 2026, 0057)
- When an exec stops working at a dealership (suspended, seat paused, declined, removed or left), the paid listings
  they paid for at that dealership end, and the broker is told (`sdExecStopCars()`, `includes/exec_lifecycle.php`).
  They aren't restarted when the exec comes back.
- A lead on a paid listing goes to the exec who paid for the listing, if they're still verified at that dealership
  (E3, `sdCrmOnNewLead()`).
- When a paid-listing car sells (a lead closes, or the car is marked sold), the paid listing ends and the broker is
  told (A4).
