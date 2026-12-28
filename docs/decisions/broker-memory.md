# The broker who brought the buyer

Decided by Sfiso, 28 Dec 2026 ("Build with 30 days"). Migration **0081**, `includes/broker_memory.php`.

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

## IP addresses: a clue, never the decision
Phone networks and offices share one address between many people, and one person's address changes. So an address never
credits a lead. When a browser nobody is remembered on has the same connection and kind of device as somebody **exactly one**
broker brought in the last 7 days (and at most 3 people), the enquiry form, sign-up sheet and Sign in page ask **"Did {desk}
send you here?"**. This is for apps like Facebook and Instagram, which open links in a browser of their own. The answer
decides; no answer changes nothing; "No" isn't asked again. The server works the question out again before accepting an
answer, so another desk's id can't be sent. Only a keyed hash of the address is kept.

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
- `sdMemDeskForPage()` for any text that names the buyer's broker; `sdMemGuess()` / `sdMemAnswer()` and
  `views/partials/sent-by.php` for the question.
- `visitor_sessions.last_tracking_code` is no longer written or read once 0081 has run.
- **A new email to buyers that links to a car needs `?via=salesdesk`.**

## Limits
- It is per browser. A buyer who clicks on a phone and enquires on a laptop isn't recognised until they've enquired or signed up
  once (then the client lock knows their phone number and email).
- Clearing cookies or private browsing forgets the broker.

## Open
- [ ] An attorney's view on "on unless switched off".
