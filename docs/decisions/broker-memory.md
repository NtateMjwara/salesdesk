# The broker who brought the buyer

Decided by Sfiso, 28 Dec 2026 ("Build with 30 days"). Migrations **0081** and **0082**, `includes/broker_memory.php`.

> "When a buyer clicks a SalesDesk link, whether it be through WhatsApp, Twitter, or wherever, we need to … attribute that
> buyer to the broker whose link they clicked or desk, until they enquire or sign up … we have to make sure that the buyer
> belongs to the broker that brought them to SalesDesk."

## What was wrong
- A broker's link counted only for the exact car shared. Another car, or SalesDesk's own pages, lost the broker.
- Visiting a desk wasn't remembered at all.
- SalesDesk's own car lists link to the **first desk that has the car**, so a buyer one broker brought could end up as
  another broker's lead just by browsing.
- The latest car link replaced the earlier one (it only affected sign-ups).
- The car page saved the broker's link without the cookie choice the notice promised.

## The rules
1. **An arrival** is a page opened from outside SalesDesk that is a broker's desk, a car on it, or any page with a broker's
   `?ref=`. Moving around SalesDesk isn't an arrival, and neither is a link in our own emails (`?via=salesdesk`).
2. **The first broker keeps the buyer for 30 days** after the last arrival through them (`SD_MEM_HOLD_DAYS`), even if the
   buyer enquires on another broker's desk. After that, another broker's link or desk takes over.
3. **SalesDesk can't take them for 90 days** (`SD_MEM_KEEP_DAYS`).
4. It covers every car and every page, whether or not the broker lists the car (like client locks).
5. **Then the client lock takes over** (0067): a confirmed enquiry, or a sign-up, makes them that broker's client for 6
   months. A client lock always comes before this memory.
6. **Another broker's paid listing** stays with that broker.
7. If the broker can't take leads (account or desk off), the enquiry follows the page used, and the next broker to bring
   the buyer takes over.
8. **Nobody known?** The page decides, as before: the desk in the address, or SalesDesk.
9. Not counted: bots and link previews, anyone signed in to the portal, and browsers they have signed in on.

## The same connection, another browser (0082)
0081 asked the buyer "Did {desk} send you here?" when their connection suggested a broker. Sfiso, the same day: "minimize the
buyer's admin as much as possible … reliably track the user and their IP address and tie them to the broker." So the question
is gone and **the connection decides by itself**, with these limits, because phone networks and offices share one address
between many people and a wrong match moves commission:

- **Only for a browser nobody is remembered on.** What a buyer clicked themselves always comes first, and another broker's own
  link or desk takes a matched buyer straight away (no 30 days).
- **Quiet connection** (at most 4 browsers in 7 days: a home, a phone) that points to **exactly one** broker: matched on any
  device, so a phone and then a laptop.
- **Busy connection** (a phone network, an office): matched only when the one other browser on the same kind of device in the
  last hour had just come through a broker. That is the Facebook or WhatsApp browser, then Safari or Chrome.
- **Two brokers or a crowd: no match**, and the page decides.
- The 30 / 90 days run from the real arrival, not from the match. A match never leads to another match.
- Connections follow the browser: a link opened on mobile data, then the phone on home Wi-Fi, then the laptop there works.
- IPv6 addresses are compared by their first half (the home or phone); only keyed hashes are kept.
- The enquiry's consent line and the sign-up small print name the broker, as for any remembered broker. A confirmed enquiry or
  sign-up then makes the client lock.

Also in 0082, so fewer arrivals are missed: the visit is reported as soon as the page is ready (it waited for every photo),
and one address may report 240 a minute (it was 60, shared by everyone on a phone network).

## Privacy
- **On unless switched off** (Cookie preferences → Functional). Saying no, under this notice or an earlier one, stops it and
  deletes what was remembered for that browser. The legal ground is legitimate interest, with the right to object.
  **Sfiso should have an attorney confirm this.**
- `/privacy#clients` explains it in full; `/terms` tells buyers and brokers. The notice's version changed, so every visitor
  is shown the banner once more.
- The consent line on the enquiry form, and the sign-up small print, name the broker who will get the buyer.
- Arrivals and memories are deleted after 90 days (weekly POPIA job). How a lead was credited stays with the lead; it holds
  no personal information.
- Nothing was carried over from the old memory, because it was saved without the choice buyers were promised.

## Who sees what
- **The broker** who gets the lead: "You brought this buyer", and "they came through your WhatsApp link on 12 Jan 2027".
- **The other desk** is told nothing, as with client locks.
- **Superadmins:** Admin → **Lead credit** (`/app/admin/lead-credit`): every lead since 0081, why it went where it did, the desk
  it was sent from and every arrival behind it. Search by lead number, buyer's phone or email, broker, desk or car. Read
  only: attribution is locked on the lead.

## Code
- Tables: `visitor_brokers` (one broker per browser), `broker_arrivals` (the trail), `lead_credits` (one per lead).
- `assets/js/desk-visit.js` → `api/salesdesks/visit.php` → `sdMemArrive()`.
- `api/leads/submit.php` step 3c → `sdMemRoute()`, `sdMemLeadCredit()`. Step 3b's `sdClientLockRoute()` now also says how it
  decided; only `null` lets the memory be looked at. `sdTrackForBroker()` and `sdDeskPaidListing()` are shared by both.
- `sdMemDeskForPage()` for any text that names the buyer's broker.
- `sdMemSeen()` records the connection (car page, arrivals); `sdMemMatch()` matches by it (car page, sign-up sheet, Sign in page).
  A match is a `visitor_brokers` row with `entry = 'ip'` and the dates of the real arrival; such a row is never matched from.
- `visitor_sessions.last_tracking_code` is no longer written or read once 0081 has run.
- **A new email to buyers that links to a car needs `?via=salesdesk`.**

## Limits
- Another device on **another** connection (clicks on mobile data, enquires on the office computer) isn't recognised until
  they've enquired or signed up once; then the client lock knows their phone number and email.
- A busy phone network matches only an app's browser to the phone's own, within the hour. On a quiet one, two strangers who
  happen to share an address in the same week would be matched. Rare, and Admin → Lead credit shows it as "Same connection".
- Two people in one home count as one buyer.

## Open
- [ ] An attorney's view on "on unless switched off", and on matching by connection without asking.
