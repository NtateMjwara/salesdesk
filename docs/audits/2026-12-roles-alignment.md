# Brokers, dealers and sales execs: alignment audit (7 Dec 2026)

**Status:** built 7 Dec 2026 (migration 0057, branch `claude/charming-goldberg-t69l1w`), D4 included once Sfiso had
clarified it the same day. Sfiso's answers and what was built are in section 6. The findings below are kept as written for the record.

**How it was done:** a read of the code on `main` as of 7 Dec 2026 (migration 0056), following one car and one lead
from listing to payout through every role's screens, emails and notifications, and checked against the decision docs
(`dealer-workspace.md`, `crm/spec.md`, `paid-distribution.md`, `pricing-model.md`, `broker-stock-emails.md`). It was
not run against a database or in a browser. Each finding names the file and line so it can be checked.

---

## 1. The short version

The three roles each work well on their own screens. The trouble is at the joins between them, and it comes from four
root causes:

1. **The sale has no single moment.** "Closing a lead" (which creates the broker's commission) and "marking a car
   sold" (which takes it off every desk) are two separate actions on two separate pages, and neither one triggers the
   other. Importers mark cars sold too, and they never touch the leads. So cars that are sold stay on desks, leads for
   cars that are gone stay open, and a broker's sale can end without anyone recording that it was theirs.
2. **Nobody has decided whose car it is.** Some code treats a car as the exec's ("cars you listed": Cars page,
   dashboard, analytics, suspend and reinstate), other code treats it as the dealership's (editing, paid listings, seat
   suspension). The pricing doc says the cars are the dealership's. The exec screens don't agree yet.
3. **Hand-offs between roles send no usable signal.** The most important cross-role notifications (new lead, deal
   closed, please confirm a sale) have no "Open" link. An exec can't close a deal and has no way to tell the
   principal that one is ready. A broker has no way at all to reach the dealership.
4. **The exec's life cycle has dead ends.** A declined exec who clicks "Apply to a different dealership" lands back on
   the same screen. There is no way to leave a dealership or be removed from one; the admin workaround leaves the exec
   still attached to the old dealership's cars and buyers.

The rest of this document is the detail, then a suggested order of work and the questions for Sfiso.

## 2. How the roles connect today

```
             lists cars (upload / import)            pushes cars (paid listings, credit)
  EXEC ───────────────────────────────► CAR ◄──────────────────────────────────── EXEC / DEALER
   ▲  works leads assigned to them       │  broker adds to desk (commission)
   │  (can't close, can't mark sold)     ▼
   │                                    DESK (broker) ◄── buyer enquires ──► LEAD (locked to desk)
   │                                                                        │
   └──── principal assigns / reassigns ◄─────── DEALER (principal) ◄────────┘
                                                closes lead → commission → payout → BROKER
```

The broker only ever sees: their desk, the status of their leads (first name, stage, dates) and their commission.
They never see who at the dealership is working a lead, and have no way to contact the dealership.

---

## 3. Findings

Severity: **High** = money, buyers' personal data or a broken journey; **Medium** = wrong data or a missing signal
that people will notice; **Low** = consistency and wording.

### A. The sale (money)

**A1. Closing a lead doesn't mark the car sold. (High, Decide)**
- *What happens:* the dealer closes the lead in Leads; the car stays `active`. It stays on every broker's desk, other
  buyers keep enquiring, and any paid listings on it **renew and charge the dealer again**, because the hourly job only
  ends a paid listing when the car's status changes (`includes/pushes.php` `sdPushesRun()`).
- *Who it hurts:* the dealer (charged for a sold car), other brokers (promoting a car that's gone), buyers.
- *Where:* `app/dealer/leads.php:104-330` (close flow; no `cars` update), the close dialog has no "car sold" option.
- *Suggested fix:* the close dialog gets a ticked-by-default box "This car is sold: take it off SalesDesk", which marks
  the car sold in the same step.

**A2. Marking a car sold (by hand or by an importer) never touches its leads. (High, Decide)**
- *What happens:* Cars → Mark sold, or an importer finding the car gone from the dealer's feed, sets `status = 'sold'`
  and nothing else. Open leads on the car stay at New / Contacted / Negotiating. No commission is created unless
  someone separately goes to Leads and closes the right one.
- *Who it hurts:* **brokers**: if their buyer bought the car and the dealer only marks it sold, the commission is never
  raised. This is the single biggest trust risk for brokers. Also execs and principals, who get "gone quiet" alerts on
  leads for a car that's gone.
- *Where:* `app/dealer/inventory.php:57-72`; importers, e.g. `includes/importers/MotusSelectImporter.php:360`,
  `CfaoImporter.php:264`, `HatfieldImporter.php:328`, `NttImporter.php:274`, `CmhImporter.php:273`,
  `MotusApiImporter.php:1347`.
- *Suggested fix:* when a car with open leads is marked sold, ask "Who bought it?" with its open leads listed
  (pick one = close it with the commission flow; "someone else" = the others are marked lost). For cars an importer marks
  sold, put their open leads in a new **"Car sold: what happened?"** work list on the dealer's Leads page and tell the
  principal (or the managing admins), so the outcome is always recorded.

**A3. After one lead closes, the other leads on the same car stay open. (Medium, Decide wording)**
- *What happens:* two brokers' buyers enquire about the same car; one buys. The other broker's lead shows
  "Negotiating" forever and the dealership keeps getting stale alerts for it.
- *Suggested fix:* on close (and on A2), the car's other open leads are marked lost with a new fixed reason, "Car sold
  to another buyer" (added to `SD_LEAD_LOST_REASONS` so brokers can be shown it), and their follow-ups cancelled.

**A4. A broker is never told when a paid-listing car sells. (Medium, Fix)**
- *What happens:* a lead on a pushed car has its commission locked at R0 (`sdPushLockLead()`). On close, all the broker
  notifications and emails sit inside `if ($gross > 0 && $net > 0)`, so the broker hears nothing.
- *Where:* `app/dealer/leads.php:174`.
- *Fix:* send a "Sold through your desk (paid listing, no commission)" notification outside that block.

**A5. The server lets a closed or lost lead be moved back to an earlier stage. (High, Fix)**
- *What happens:* the screens only offer "Move stage" on open leads, but the POST handlers don't check. A dealer
  (`app/dealer/leads.php:104`) or the assigned exec (`app/exec/leads.php:68`) can send `update_status` for a closed
  lead and move it to New or Lost, leaving a commission row (possibly already approved or paid) on a lead that is no
  longer closed. The only legitimate way back is Dispute (`sdDisputeDeal()`), which removes the commission properly.
- *Fix:* refuse any stage change on a closed or lost lead in both handlers (reopening a lost lead could be allowed for
  the dealer only, if Sfiso wants that, but never a closed one).

### B. Whose car is it? (exec or dealership)

**B1. Exec screens find "their" cars by who uploaded them, not by dealership. (High, Fix)**
- *What happens:* the exec Cars page, its Pause/Resume actions, the dashboard and Analytics select
  `uploaded_by_exec_id = ?` with no dealership check. An exec has one `sales_executives` row; if they move dealership
  (admin declines them, then they accept an invitation elsewhere, see C2), that row's `dealer_id` changes but their old
  cars still point at it. They then see, pause and resume the **old dealership's** cars from their new portal. Editing
  is already dealership-scoped (`sdCarForEdit()`), so the screens disagree with each other.
- *Where:* `app/exec/inventory.php:33` (pause/resume check), `:66`, `:77`; `app/exec/dashboard.php:31`, `:85`;
  `app/exec/analytics.php:54`, `:76`, `:93`, `:106`.
- *Fix:* add `c.dealer_id = <exec's dealership>` to every one of these.

**B2. Execs at importer-fed dealerships have an empty Cars page. (Medium, Decide)**
- *What happens:* most stock on SalesDesk is imported. Imported cars have no uploading exec (or all belong to whichever
  exec ran the import). Execs at those dealerships see no cars, can't pause or mark one sold, and leads on them land in
  Unassigned. Yet the same exec can push **any** of the dealership's cars as a paid listing (`sdPushDealerCars()` is
  dealership-wide).
- *Suggested fix:* exec Cars shows the whole dealership's stock with a "Listed by me" filter (as the dealer's Cars page
  already has an exec filter); edit / pause stay limited to the exec's own cars unless Sfiso wants more.

**B3. Three different rules for an exec's cars when the exec stops working. (High, Decide)**
- *What happens:*
  - Principal suspends an exec (`app/dealer/team.php:236`) or an admin does (`includes/admin_scope.php:434`): **all
    the exec's live cars are paused.** They vanish from every broker's desk, and the hourly job then **ends every paid
    listing on them** (`sdPushesRun()` ends pushes whose car isn't active), so the dealer loses placements it paid for
    and brokers lose listings mid-period, which `paid-distribution.md` promises never happens.
  - Plan downgrade takes the exec's seat (`includes/exec_seats.php`): cars **stay on sale** ("the cars are the
    dealership's", `pricing-model.md`).
  - Admin declines a verified exec (`admin_scope.php` `reject` from `verified`): cars stay on sale but still point at
    the exec (see B1, B5).
- *Who it hurts:* brokers, whose desks lose cars because of a dealership's staffing change; dealers, who lose paid
  listings.
- *Suggested fix:* one rule everywhere, the one the pricing doc already states: **the cars are the dealership's** and
  stay on sale when an exec is suspended, declined or leaves. (If the principal wants them off, they pause them from
  Cars.)

**B4. Reinstating an exec un-pauses cars it shouldn't. (High, Fix)**
- *What happens:* reinstate runs `UPDATE cars SET status = 'active' WHERE uploaded_by_exec_id = ? AND status = 'paused'`.
  That also re-activates cars **on a SalesDesk hold** (which only superadmins may release, `dealer-workspace.md` phase 3),
  cars the dealer or exec had paused on purpose, and (after a move, B1) cars at another dealership.
- *Where:* `app/dealer/team.php:284-290`, `includes/admin_scope.php:456`.
- *Fix:* if B3 is accepted, suspension no longer pauses cars and this goes away. Otherwise only restore cars the
  suspension itself paused (record them), never cars with a `hold_reason`, and only at the exec's dealership.

**B5. Lead emails go to the exec who uploaded the car, not the one working the lead. (High, Fix)**
- *What happens:*
  - New lead: `api/leads/submit.php:568` emails the **buyer's name and phone** to the uploading exec whenever they're
    "verified", without checking they still work at that dealership. Assignment (`sdCrmOnNewLead()`) and the WhatsApp
    link (`sdEnquiryWhatsAppContact()`) both do check. After a move (B1), the buyer's details go to an exec at a
    different business: a POPIA breach.
  - Deal closed: `app/dealer/leads.php:297` emails the uploader, not the lead's assignee. If the principal reassigned
    the lead, the person who actually sold the car isn't told.
- *Fix:* both emails go to the lead's assignee (`leads.assigned_user_id`, the person the CRM already notifies in-app),
  never to an exec who no longer works at the car's dealership.

### C. The exec's life cycle

**C1. "Apply to a different dealership" loops back to the same screen. (High, Fix)**
- *What happens:* a declined exec's status page and the Invitations page link to `/auth/register.php?reapply=1`.
  Nothing reads `reapply`; `register.php` sees the exec already has a `sales_executives` row and sends them back to the
  dashboard, which shows "Request declined" again. The only way out is an admin invitation.
- *Where:* `includes/exec_guard.php:145`, `app/exec/invitations.php:76`, `auth/register.php:91`.
- *Fix:* let a declined (and a pending) exec re-open the dealership step: `reapply=1` starts the relink wizard when the
  row is `rejected` or `pending`; the existing upsert in `handleWizardDealership()` already handles the rest.

**C2. An exec can't leave a dealership and a principal can't remove one. (High, Decide)**
- *What happens:* exec Settings says "To move to another dealership, contact SalesDesk"; accepting an invitation
  refuses a verified or suspended exec (`includes/exec_placement.php:223`). The principal's only tool is Suspend, which
  keeps the exec tied to the dealership forever. Admins' workaround is to decline a verified exec and invite them
  elsewhere, which causes B1 and B5. The CRM spec (3.3) assumed an exec "leaves the dealership"; that path was never built.
- *Suggested fix:* **Remove from team** for the principal and **Leave this dealership** for the exec. Either one: the
  exec becomes unplaced (can apply or be invited elsewhere), their open leads go back to Unassigned, their cars stay
  with the dealership (B3), and their old cars no longer count as theirs anywhere (B1). Probably one migration
  (0057: a `left` state or a `left_at` column, so history keeps who listed what).

**C3. Join requests wait forever, and principals only hear about them by email. (Medium, Fix)**
- *What happens:* admins get an in-app notification and an email for a join request; principals get only the email
  (`auth/authentication.php:490`). There's no reminder and no expiry, and the exec can't withdraw or change the request
  (C1). Invitations expire after 14 days; applications never do.
- *Fix:* in-app notification for principals too (link to Team); a reminder after 2 days; the exec can withdraw and pick
  another dealership (C1).

**C4. The "seat paused" notification links to a page the exec can't open. (Low, Fix)**
- `includes/exec_seats.php:170` links to `/app/exec/settings`; a suspended exec is stopped by `requireExecVerified()`
  on every exec page. Link to `/app/exec/dashboard` (which shows the status page with the reason).

### D. Hand-offs and signals

**D1. The key cross-role notifications have no "Open" link. (High, Fix)**
- The notifications page only shows "Open" when `meta.link` is set (`app/notifications.php:109`). These have none:

  | Notification | Who gets it | Where |
  |---|---|---|
  | New lead: {car} | Broker | `api/leads/submit.php:493` |
  | New lead on {car} | Principal / managing admins | `api/leads/submit.php:510` |
  | Deal closed: commission pending | Broker | `app/dealer/leads.php:240` |
  | Please confirm a sale | Principal | `app/dealer/leads.php:225` |
  | Lead status updated | Exec | `app/dealer/leads.php:364` |
  | Sales exec request | Managing admins | `auth/authentication.php:481` |

  The new-lead and deal-closed emails link to the leads list, not the lead (`includes/mailer.php` around line 1096),
  and admins of admin-managed dealerships land on a dealer page without the workspace chosen.
- *Fix:* every one gets a link straight to the lead (`/app/broker/leads?id=`, `/app/dealer/leads?id=`,
  `/app/exec/leads?id=`, the Team page, Approvals). For admins, a link that opens the right workspace first.

**D2. An exec can't close a deal and has no way to say one is ready. (Medium, Decide)**
- *What happens:* execs only move leads up to Negotiating (decided in the CRM spec). But nothing tells the principal
  that an exec's lead is ready to close: exec stage changes notify nobody, and there's no "ready to close" list. The
  principal has to find it. Same for "this buyer has gone, mark lost".
- *Suggested fix:* an exec button **"Sold: ask the dealership to close"** (and "Lost: ask to close") with a short
  note. It notifies the principal (or the managing admins) with a link, and the dealer's Leads page gets a **Ready to
  close** tab. Closing itself stays with the dealership, as decided.

**D3. Released leads on admin-managed dealerships tell no one. (Medium, Fix)**
- When an exec is suspended or declined, `sdCrmReleaseExecLeads()` notifies the principal only (`includes/crm.php:611`).
  A dealership with no principal (every importer dealership SalesDesk runs) gets no notice. Use `getDealerContacts()`.

**D4. On admin-managed dealerships nobody can own a lead. (Medium, Decide)**
- `sdCrmAssignees()` offers the dealership's execs and its principal. A SalesDesk-run dealership has no principal, and
  admins can't be assignees, so with no exec every lead stays Unassigned and the untouched/stale alerts can't be
  cleared by assignment. Suggested: the operating admin can assign a lead to themselves.

**D5. Small wording leftovers. (Low, Fix)**
- The exec's "Lead status updated" says "a lead on your listing" (pre-CRM wording; it now goes to the assignee).
- Broker Leads empty state says "Share your desk link or a car's link" and the dealer's says "more brokers sharing
  them" (`app/broker/leads.php:142`, `app/dealer/leads.php:552`, `app/dealer/dashboard.php:231`). Positioning says the
  desk is the broker's showroom, not link sharing (`product-overview.md`).

### E. Broker and dealership

**E1. There is no channel between a broker and the dealership. (Medium, Decide)**
- A broker can't ask whether a car is still available before advertising it, can't ask about a lead that has stalled,
  and can't query a commission that hasn't appeared (A2). Dealers, for their part, see only *how many* brokers carry
  each car (`app/dealer/dashboard.php:93`), not which ones; the only broker list they had was the Network page, which
  retires at go-live, and Analytics' "Top brokers".
- *Options for Sfiso:* (a) a "Query this lead" button for the broker that notifies the assignee/principal with a fixed
  set of questions (no free-text contact details exchanged); (b) a "Brokers carrying your cars" list for dealers;
  (c) leave it as is.

**E2. Brokers don't see who is working their lead. (Low, Decide)**
- The broker's lead says "The dealership works each one". Showing the assignee's first name and the dealership's
  average first-response time would make it feel worked (no contact details, in line with the CRM spec).

**E3. The exec who paid for a paid listing doesn't get its leads. (Low, Decide)**
- A lead on a pushed car goes to the exec who uploaded the car (or Unassigned), not the exec whose credit paid for the
  push. Suggested: a lead on a pushed placement goes to the pusher if they're a verified exec of that dealership.

### F. Consistency

- **Exec numbers disagree between screens.** Leads and the dashboard count leads *assigned* to the exec; Analytics
  counts leads on cars the exec *uploaded* (`app/exec/analytics.php:54`) and times "response" from the last stage
  change instead of the CRM's first contact. Analytics also counts across a cars × leads join, which the speed rules
  forbid. Fix with B1: count assigned leads, one subquery per figure.
- **Exec status pages** (`includes/exec_guard.php`) still use the old styles and `.php` links; the Invitations page is
  one of the last old-style pages (`open-items.md`).
- **`product-overview.md`** still describes the old broker and business plans and networks; update it when the new
  pricing goes live.

---

## 4. Suggested order of work

**Step 1: bugs, no decisions needed, no migration** (one branch, e.g. `claude/roles-alignment-fixes`)
A4, A5, B1, B4 (the hold part at least), B5, C1, C3, C4, D1, D3, D5 and the exec Analytics figures (F).

**Step 2: "one moment of sale"** (needs A1–A3 decided)
Close marks the car sold; Mark sold asks who bought it; importer-sold cars go to a "Car sold: what happened?" list;
the car's other leads are closed as "Car sold to another buyer". No migration expected (the lost reason is a fixed
list in code).

**Step 3: the exec life cycle** (needs B2, B3, C2, D2 decided)
Cars are the dealership's; Remove from team / Leave dealership; Ready to close. Probably migration 0057.

**Step 4: broker and dealership** (needs E1–E3 and D4 decided)

Each step ends with the usual handover (files, migration, server steps) and an update to the matching decision doc.

## 5. Questions for Sfiso

1. **A1:** When a dealer closes a deal, should the car come off SalesDesk in the same step (a box ticked by default)?
2. **A2:** When a car is marked sold, by hand or by an importer, should the dealer be asked which lead bought it, and
   should importer-sold cars with open leads go on a "what happened?" list?
3. **A3:** When one lead on a car closes, should the car's other open leads close as lost ("Car sold to another
   buyer"), so those brokers see the outcome?
4. **B2:** Should execs see the whole dealership's cars (with a "Listed by me" filter), or only their own as today?
5. **B3:** When an exec is suspended, declined or leaves, do their cars stay on sale (the dealership's cars), as the
   seat rule already does? Today a manual suspension takes them off every desk and ends their paid listings.
6. **C2:** Should principals be able to remove an exec from the team, and execs be able to leave a dealership?
7. **D2:** Should execs get "Sold: ask the dealership to close", with a Ready to close list for the principal?
8. **D4:** On dealerships SalesDesk runs, may the operating admin own leads?
9. **E1:** Should brokers be able to query the dealership about a lead (a fixed set of questions, no contact details),
   and should dealers see which brokers carry their cars?
10. **E2 / E3:** Show brokers the first name of the person working their lead? Give paid-listing leads to the exec who
    paid for the listing?

## 6. Decisions and what was built (7 Dec 2026)

Sfiso's answers to section 5, and how each was built. Migration **0057** (`db/0057_roles_alignment.sql`). Everything
works before it has run; the parts that need it (Leave / Remove, Ready to close, broker questions, the exit marker on
cars) appear once it has.

| Item | Sfiso's answer | Built |
|---|---|---|
| A1 | Yes: closing a deal takes the car off SalesDesk. | Every stage change goes through `sdLeadSetStage()` (`includes/lead_outcomes.php`). Closing marks the car sold (`sdSaleCarSold()`): off every desk, paid listing ended, broker told. |
| A2 | Yes, but only when the car has open leads. | Mark as sold on a car with open leads opens "Who bought it?" (`/app/dealer/inventory?sold=ID`). A car an importer marks sold with open leads lands on the dealer's Leads → **Car sold** list (crm_alerts job tells the dealership once; cars sold in the last 14 days only). |
| A3 | Yes. | The car's other open leads close as lost, "Car sold to another buyer"; each broker is told. |
| A4, A5 | (Fix) | Broker told when a paid-listing car sells. A closed or lost lead can't be moved back, on the server. |
| B1 | (Fix) | Exec screens are scoped to the exec's current dealership. |
| B2 | Yes, the whole dealership's cars, with a "listed by me" filter. | `/app/exec/inventory` shows the dealership's cars, filter "Listed by: Me". Edit / Pause / Resume only on the exec's own cars. |
| B3 | Take them off every desk and end their listings. | Applied to every way an exec stops working: suspend (dealer, admin, seat), decline, remove, leave. `sdExecStopCars()` (`includes/exec_lifecycle.php`) pauses the exec's cars at that dealership, marks them `exec_paused_at`, ends their paid listings, tells the brokers. |
| B4 | (Fix) | Reinstating restores only the cars the exit paused (`sdExecRestoreCars()`), never a SalesDesk hold, never another dealership's cars. |
| B5 | (Fix) | The new-lead email goes to the exec working the lead. |
| C1, C3, C4 | (Fix) | "Choose a different dealership" works (`/auth/register?reapply=1`); principals get join requests in the app too, and one reminder after 2 days (nudge_check job); the seat notice links to the exec dashboard. |
| C2 | Yes to both. | Principal (or admin): Team → **Remove from team**; admin: Dealership → Team → Remove. Exec: Settings → **Leave this dealership**, or "Withdraw my request" while pending. New status `left`; their leads go back to the dealership. |
| D1, D3, D5 | (Fix) | Cross-role notifications carry an Open link (admins through `sdWorkspaceLink()`); released leads tell every dealership contact; wording. |
| D2 | Yes. | Exec: "Sold: ask to close" / "Lost: ask to close" on a lead. Dealer Leads → **Ready to close**. |
| D4 | "The leads that don't belong to Brokers belong to the Platform by default. Not necessarily the Admin, the Platform." Clarified: both readings below. | Built, see "D4" below. No migration. |
| E1 | Yes to both. | Broker Leads → **Ask the dealership** (fixed questions, fixed answers, one open question a lead, one a day; `includes/lead_queries.php`). Dealer Leads → **Broker questions**. New dealer page **Brokers** (`/app/dealer/brokers`): which desks carry the dealership's cars, leads and sales per desk over 90 days. |
| E2, E3 | Yes to both. | Brokers see the first name of whoever works their lead (never an admin's) and the dealership's usual first-response time. A paid-listing lead goes to the exec who paid for the listing. |

**Things to know**
- An exec's cars are the ones with their `uploaded_by_exec_id`. Importers set it to the exec who ran the import, so
  suspending or removing that exec pauses every car of that import. Reinstating brings them back.
- Seat suspension (Dec 2026 pricing) now pauses the exec's cars too (B3 applies to every exit). `pricing-model.md` said
  "cars stay on sale"; it has been updated.
- No new cron lines: the crm_alerts job sends the "car sold: who bought it?" notices, nudge_check the join-request
  reminders.

**D4: the Platform's leads** (Sfiso, 7 Dec 2026: "Yes, that is a correct summation" to 1, and "Any SalesDesk admin
can work it, without any one admin owning it" to 2)
1. **A buyer with no broker is SalesDesk's lead.** This was already how commission works (0012): no broker share is
   paid, the dealership pays the whole commission to SalesDesk. New: SalesDesk staff follow these leads on
   **Admin → SalesDesk leads → Direct buyers** (stage, who's working it, the commission when it closes). Read-only, no
   buyer contact details; a row opens the lead in the dealership's workspace.
2. **On a dealership SalesDesk runs (no principal), a lead nobody owns is the SalesDesk team's**, not any one admin's.
   It reads "SalesDesk team" instead of "Unassigned" everywhere (lead, list, My day, the Leads view, the morning
   summary, release messages). Leads are still never assigned to an admin; assigning one to a sales exec hands it over.
   The shared queue across those dealerships is **Admin → SalesDesk leads → SalesDesk team**. Its alerts and notices go
   to the dealership's managing admins, and to every superadmin when none of them has Operate
   (`getLeadContacts()`, `includes/functions.php`), so no lead goes unheard on a dealership nobody has been given.
   Admin links open the dealership's workspace first.
   - "Any SalesDesk admin" is built as any admin who can run that dealership: its admins with Operate, and every
     superadmin (the existing workspace rule, `dealer-workspace.md`). Opening it to admins who don't manage the
     dealership would mean they see those buyers' contact details too; that's Sfiso's call if he wants it.
   - Code: `sdCrmPlatformRun()`, `sdCrmNobodyLabel()`, `sdCrmBackToNobody()` (`includes/crm.php`),
     `includes/platform_leads.php`, `app/admin/leads.php`.
