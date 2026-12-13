# Client locks: a buyer stays with the broker who brought them

Decided by Sfiso, 13 Dec 2026. Built the same day in migration 0067 (`includes/client_locks.php`).

This replaces "last click wins" for repeat buyers. Before this, an enquiry belonged to whichever desk or link the buyer
used that time. So a buyer a broker had brought in could enquire through another broker's desk, or straight on
SalesDesk, and the broker who did the work lost them. (The 90-day `?ref=` cookie only partly helped: it needs cookie
consent and works only on one browser.)

## The rule

- **A buyer who confirms an enquiry made through a broker's desk or link becomes that broker's client.**
  - "Confirms" means the 0054 email confirmation (code or link). Only a confirmed lead starts a lock.
  - A buyer who gives no email can't confirm, so they never start one.
  - A lead linked to the broker themselves (`leads.broker_own`) never starts one.
- **For 6 months**, the client's commission enquiries are credited to that broker. That covers enquiries:
  - through any other broker's desk or link;
  - straight on SalesDesk;
  - on a car the broker doesn't list.
- **The 6 months run from the client's latest enquiry** credited to that broker; each new one starts them again.
- **A sale or a lost lead doesn't end the lock.** It carries on for the 6 months.
- **Only commission enquiries follow the lock.** An enquiry on another broker's paid listing stays with that broker,
  who earns the listing fee; there's no commission on it.
- **SalesDesk never locks a client.** A buyer who came straight to SalesDesk is SalesDesk's lead for that enquiry, as
  before. If they later confirm an enquiry through a broker, they become that broker's client from then on.
- **The broker who brought the buyer first keeps them.** Once a buyer is locked, a confirmed enquiry through another
  broker doesn't move the lock.
- **If the broker can't take leads** (account or desk switched off), the enquiry follows the normal rule and the lock
  waits for them.
- The rules that already applied to every lead still apply:
  - an enquiry about the same car with the same phone within 30 days is a duplicate;
  - attribution is locked on the lead once it's saved;
  - commission is locked on the lead.

## How the buyer is recognised

- A buyer is recognised by their **phone number** (the last 9 digits, so 082… and +27 82… match) **or their email
  address** (as one inbox: case, +tags and Gmail dots ignored). Either one is enough.
- `client_locks` keeps only sha256 hashes of those two, never the details themselves.
- Locks that ran out are deleted by the weekly POPIA clean-up.

## Who sees what

- **The broker who gets the lead** sees two labels:
  - "Your client came back" on a lead that came to them through the lock, with a note explaining why;
  - "Your client" on any of their leads whose buyer is locked to them, with "Your client until {date}".

  Their new-lead notification says "{first name}, your client, enquired again…".
- **The desk or page the buyer used** is told nothing. The enquiry simply isn't theirs; who the buyer belongs to is
  never shown.
- **The audit log** keeps the desk (or SalesDesk) the buyer actually came through: `lead.created` →
  `client_lock_id` and `came_through`. It also logs `client_lock.started`.
- **Dealers and the buyer:** nothing changes for them.

## Code

- **`db/0067_client_locks.sql`:**
  - adds the `client_locks` table and `leads.client_lock_id`;
  - its follow-up step (`sdClientLocksBackfill()`) locks the buyers of confirmed broker leads from the last 6 months,
    oldest first.
- **`includes/client_locks.php`** has the rule:
  - `sdClientLockRoute()` at enquiry;
  - `sdClientLockOnConfirm()` when the buyer confirms;
  - `sdClientLockForLead()` for the broker's screen;
  - `sdClientLocksPrune()` weekly.
- **Changed:**
  - `api/leads/submit.php` (step 3b, before the lead is saved);
  - `includes/lead_confirm.php` (`sdLeadConfirmMark()`);
  - `app/broker/leads.php`;
  - `includes/cron.php` (POPIA job);
  - `includes/migrations.php`.

## Open items

- **No admin screen for locks yet.** One would let staff see a buyer's lock or end it early: `client_locks.released_at`
  / `released_by` are ready for it.
- **The privacy policy should say this** (Sfiso to word it): after a buyer enquires through a broker, their enquiries
  for the next 6 months go to that broker.
- **The Brokers page could promise it**, along the lines of "Your clients stay yours for 6 months" (Sfiso's call).
