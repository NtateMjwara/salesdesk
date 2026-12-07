# CRM in the portal — spec (v1)

**Status: approved by Sfiso (28 Nov 2026). v1 built and merged (28 Nov 2026); not yet live on the server.** Built from `docs/crm/brief.md` and the decisions below.
Branch `claude/crm`, migration `db/0027_crm.sql`, module `includes/crm.php`.

**Build progress**
- [x] Migration 0027 + `sdCrmReady()` + `sdCrmBackfill()` (tested locally on a repo-built and a live-shaped database)
- [x] Timeline, tasks and assignment on the dealer and exec leads pages (`views/partials/crm/`, `crm.css`, `crm.js`),
      work lists (Unassigned / Untouched / Overdue / Stale / Mine), contact buttons that log, stage changes and
      confirm/dispute on the timeline, exec leads released on suspend/decline, assignment email. Inline CSS/JS removed
      from both pages. Tested locally in a browser: each role, before and after 0027, viewer read-only, forged
      writes refused, closing still creates the commission.
- [x] Lead submission: auto-assign (`sdCrmOnNewLead()`, inside the submission transaction, logged as SalesDesk) and an
      in-app notification to the exec (they already get the new-lead email).
- [x] Platform leads (no broker) shown to dealers and execs once 0027 has run, and closing one invoices the dealer the
      full commission (decided 28 Nov 2026, see `decision-log.md`). Admin → Payouts lists them as platform sales and
      has "Mark settled" for when the dealer pays.
- [x] `cron/crm-alerts.php` (every 15 minutes): untouched (2 business hours) and escalated (4) alerts by in-app +
      email, stale alerts in-app during business hours, follow-up reminders in-app + email, the 08:00 morning summary on
      business days, and `nudge-check.php` handing over its 48h / 5-day dealer nudges. Tested locally against fixed
      timestamps across the Saturday close, the go-live cut-off and repeat runs.
- [x] Broker status-only view and email: `app/broker/leads.php` no longer selects phone, email, message or dealer
      notes, shows first name, stage, key dates and a stage history (`sdCrmStageHistory()`: dates and stages only,
      lost reason only from the fixed list `SD_LEAD_LOST_REASONS`), styles in `assets/css/broker-leads.css`. First
      name only (`sdBuyerFirstName()`) on the broker dashboard, earnings page, new-lead email and notification, and
      deal-closed email; the new-lead email has no phone and says the dealership will contact the buyer. A lead from
      another desk won't open. Tested locally: no buyer contact detail, surname, note or free-text reason on any
      broker page; phone and full name still reach the dealer and exec.
- [x] POPIA scrub + Erase buyer data: `includes/popia.php` (`sdPopiaScrubLeads()`, guard `sdPopiaReady()`), used by
      the weekly `cron/popia-scrub.php` and by superadmin **Admin → Buyer data** (`app/admin/buyer-data.php`, step-up to
      open; find by phone / email / lead ref / number; shows everything held for an access request; erase with a
      reason, audited as `lead.buyer_erased` and logged in `popia_audit`). Also clears `dealer_notes`, typed-in lost
      reasons and notifications about the lead, and cancels open follow-ups; the first weekly run re-checks every old
      lead once. Outcome codes are kept (fixed list, not personal). `audit_logs` is never edited: from 0027 lead audit
      entries hold no free text (stage-change notes go to the timeline only). Tested locally.
- [x] My day on dashboards: `sdCrmMyDay()` + `views/partials/crm/my-day.php` on `app/dealer/dashboard.php` (whole
      dealership, with who's on each item) and `app/exec/dashboard.php` (the exec's own leads): overdue follow-ups,
      follow-ups due later today (Johannesburg day), untouched and gone-quiet leads, each linking to the lead. Same rules
      as the leads page tabs, so the counts match. Hidden until 0027 has run. Both dashboards' recent leads now include
      platform leads, and the exec's recent leads use the assigned scope. Tested locally.

## 1. Decisions (settled 28 Nov 2026)

| Question | Decision |
|---|---|
| Who the CRM is for | **Dealerships and their sales execs first.** Brokers get a cleaner status-only view; broker CRM tools are a later phase. |
| Lead ownership | **Manual assignment with an automatic default.** A lead on a car an exec uploaded goes to that exec. Every other lead lands in an **Unassigned** queue for the principal to assign or reassign. Execs see only leads assigned to them. |
| Broker visibility | **Status only, no contact details.** Brokers see the buyer's first name, the car, the stage and key dates. No phone, email, buyer message, dealer notes or activity. |
| Plan gating | **Core free, advanced paid.** Everything in v1 is free on every plan. Phase 2/3 extras (reports, kanban, templates, group views) become Business Pro / Enterprise perks. |
| Buyer communication | **Click-to-contact and log.** WhatsApp, call and email buttons open the exec's own app with a prefilled message, and the contact is logged on the timeline. SalesDesk sends nothing to the buyer. |
| v1 scope | Activity timeline, follow-up tasks with reminders, assignment, speed-to-lead and stale-lead alerts, and the leads pages moved to external CSS/JS. |
| Alert thresholds | **No first contact within 2 business hours** → "untouched". **No activity for 5 days** on an open lead → "stale". |

## 2. What does not change

- Pipeline stages: new → contacted → test_drive → negotiation → closed / lost, the "lost" reason prompt, and closing.
- Closing still runs the existing commission flow, unchanged: commission row, network bonus, invoice, staff-close
  confirmation (0017) and the four-eyes rule (0016). Execs still can't close.
- Attribution: the CRM never writes `broker_id`, `salesdesk_id`, `organization_id`, `attributed_at`, network bonus
  columns or anything in `commissions`.
- Dealer workspace rules: every dealer write goes through `requireDealerWorkspace()`, viewers are read-only, and admin
  actions are stamped `_workspace`.
- The `leads.dealer_notes` column stays in the table (no data dropped). It becomes read-only once the CRM is live.

## 3. v1 features

### 3.1 Activity timeline (replaces the single notes box)

A newest-first timeline on each lead. Entries are **immutable**: a mistake is corrected with a new note, so the
timeline is a trustworthy record of what happened.

| Type | Logged by | Notes |
|---|---|---|
| `note` | person | Free text, up to 2,000 characters |
| `call` | person / contact button | Outcome: reached · no answer · voicemail · wrong number |
| `whatsapp`, `email` | person / contact button | Optional summary |
| `test_drive` | person | "Test drive done" with optional feedback (appointments with dates come in phase 2) |
| `status_change` | system | Written by the existing status update, e.g. "Contacted → Test drive" (and the lost reason) |
| `assignment` | system | "Assigned to Thabo by Sfiso", "Unassigned" |
| `task` | system | Task created, done or cancelled |
| `system` | system | Imported note, deal confirmed or disputed, buyer data erased |

- The composer has an activity type picker, a text box and an optional "Add a follow-up" shortcut (see 3.2).
- Any person-logged contact (`call`, `whatsapp`, `email`, `test_drive`) on a `new` lead sets `first_contact_at`, and
  offers to move the stage to **contacted** (one click, not automatic).
- Every entry updates `leads.last_activity_at`.
- **Migration of existing notes:** each non-empty `dealer_notes` becomes one `system` entry, "Note carried over
  from the old notes box", dated at the lead's `updated_at`. No history is lost.

### 3.2 Follow-up tasks

- A task has a title, a type (call / WhatsApp / email / test drive / other), a due date and time, and an assignee
  (defaults to the lead's assignee, or the person creating it).
- Actions: mark done (logs to the timeline), reschedule, cancel. Done and cancelled tasks stay visible on the lead.
- **Reminders:** an in-app notification and an email to the assignee when a task falls due (checked every 15 minutes).
  Overdue tasks appear in the daily digest (3.4).
- **My day** block on the dealer and exec dashboards: overdue tasks, tasks due today, untouched leads, stale leads.
  Each row links to the lead.
- Closing or losing a lead offers to cancel its open tasks.

### 3.3 Assignment

- New column `leads.assigned_user_id` (the user who works the lead: a verified sales exec of that dealership, or the
  principal).
- **Automatic default** at lead submission: if the car's `uploaded_by_exec_id` points to a **verified** exec of the
  same dealership, the lead is assigned to that exec. Otherwise it's unassigned.
- **Who can assign / reassign / unassign:** the principal, and admins in operator, delegate or group mode. Viewers and
  execs can't.
- Assigning notifies the new assignee (in-app and email) and logs an `assignment` entry.
- If an exec is suspended, rejected or leaves the dealership, their open leads go back to Unassigned, and the principal
  is notified.
- **Exec visibility changes:** execs see leads **assigned to them** (today: leads on cars they uploaded). With the
  automatic default, that's the same set on day one. A reassigned lead moves with the assignment.
- Existing leads are backfilled with the same rule as new ones.

### 3.4 Speed-to-lead and stale-lead alerts

- **Untouched:** a `new` lead with no `first_contact_at` after **2 business hours**. The assignee is notified (or the
  dealership contacts, if unassigned). At 4 business hours, the principal is notified too.
- **Stale:** an open lead (not closed or lost) with no activity for **5 days**. The assignee is notified.
- **Business hours (default, editable in `platform_config`):** Mon–Fri 08:00–17:00, Sat 08:00–13:00, SAST. Sundays
  and public holidays don't count. A lead that comes in at 16:30 on Friday is untouched at 09:30 on Saturday.
- Each alert fires **once per quiet period**: a new activity resets the clock, so a lead that goes quiet again can
  alert again.
- Leads show **Untouched** / **Stale** / **Overdue task** badges in the list, and they're filter tabs.
- **Daily digest** (08:00) to each dealership's principal: untouched, stale and overdue counts, with links. It's
  skipped when there's nothing to report.
- **Relationship to the existing `cron/nudge-check.php`:** once the CRM is live, the CRM alerts replace its 48-hour
  and 5-day dealer emails, so dealers don't get two sets. The 10-day admin flag stays as it is.

### 3.5 Contact buttons

- On the lead detail: **WhatsApp** (`wa.me` link with a prefilled greeting naming the buyer and the car), **Call**
  (`tel:`) and **Email** (`mailto:` with a subject).
- Clicking a button logs the activity (`whatsapp`, `call` or `email`) and asks for an optional outcome or summary.
  Logging must not block the button: the contact app opens either way.
- Phone numbers are normalised to the `27…` international format for WhatsApp.

### 3.6 Broker view (status only)

- `app/broker/leads.php` shows: buyer **first name**, the car, the stage, the enquiry date, the date the stage last
  changed, intent, and network bonus and commission status as today. It also shows a stage history built from
  `status_change` entries only (dates and stages, no notes).
- Removed for brokers: phone, email, the WhatsApp/call/email buttons, the buyer message, `dealer_notes` and the
  activity timeline.
- The broker's **new-lead email** (`sendNewLeadEmail(..., 'broker')`) stops including the buyer's phone number, and
  says the dealership will contact the buyer.
- This is a visible change for brokers (today they always see contact details). No explanation on the page
  (Sfiso, 28 Nov 2026): the contact details are simply not there. The new-lead email and notification keep one short
  line saying the dealership will contact the buyer.

### 3.7 Page rework

- `app/dealer/leads.php`, `app/exec/leads.php` and `app/broker/leads.php` move their inline styles and scripts to
  `assets/css/crm.css` and `assets/js/crm.js` (data-attribute hooks), loaded with `sdAsset()`.
- The timeline, composer and task list are one shared partial, `views/partials/crm/lead-panel.php`, used by the
  dealer and exec pages so they behave the same.
- Dealer list columns: buyer, car, desk, intent, **assignee**, **next task**, stage, age, badges.
- Dealer filter tabs: All · **Unassigned** · **Untouched** · **Stale** · **Overdue tasks**, plus the existing stage tabs.
  There's an assignee filter too.
- Exec filter tabs: My leads · Untouched · Stale · Overdue tasks, plus stages.

## 4. Who can do what

| Action | Principal / operator / delegate / group | Viewer (admin) | Sales exec | Broker | Superadmin |
|---|---|---|---|---|---|
| See all the dealership's leads | yes | yes (read-only) | own assigned only | own desk, status only | via workspace |
| See buyer contact details | yes | yes | own assigned | **no** | via workspace |
| Add activity / log contact | yes | no | own assigned | no | via workspace |
| Create / complete tasks | yes | no | own assigned leads | no | via workspace |
| Assign / reassign | yes | no | no | no | via workspace |
| Move stage (pre-close) | yes | no | own assigned | no | via workspace |
| Close (commission flow) | yes, as today | no | no: "Sold / Lost: ask to close" (0057, Ready to close) | no | as today |
| Ask about a lead (fixed questions) | answers | no | answers on own assigned | asks (0057) | via workspace |
| Erase a buyer's personal data | no | no | no | no | **yes** (step-up) |

## 5. Data model — `db/0027_crm.sql` (idempotent)

**`leads`: schema brought in line with the code** (each step only runs if needed, so a live database that was
changed by hand is left as it is)
- `attribution_type` ENUM('broker','platform') DEFAULT 'broker', added if missing (the prerequisite from
  `open-items.md`). Leads with no broker are set to 'platform'.
- `broker_id`, `salesdesk_id` made nullable (platform leads have neither).
- `buyer_name`, `buyer_phone` made nullable (the POPIA scrub sets them to NULL).

**`leads` additions**
- `assigned_user_id` INT UNSIGNED NULL, FK → users (ON DELETE SET NULL), index (`assigned_user_id`, `status`)
- `assigned_at` DATETIME NULL, `assigned_by_user_id` INT UNSIGNED NULL (NULL = automatic)
- `first_contact_at` DATETIME NULL
- `last_activity_at` DATETIME NULL, index (`dealer_id`, `status`, `last_activity_at`)

**`lead_activities`**
`id, lead_id (FK, cascade), dealer_id, type ENUM(note, call, whatsapp, email, test_drive, status_change,
assignment, task, system), outcome VARCHAR(30) NULL (call outcome, or what a system entry records, e.g.
`notes_carried_over`, `auto`, `unassigned`), body TEXT NULL, meta JSON NULL, actor_user_id NULL, actor_mode
VARCHAR(20) NULL (workspace mode), source_ref VARCHAR(40) NULL UNIQUE (set only by imports, e.g. `audit:123`,
`notes:45`, so the backfill is safe to re-run), created_at`. Index (`lead_id`, `created_at`), (`dealer_id`, `created_at`).

**`lead_tasks`**
`id, lead_id (FK, cascade), dealer_id, title VARCHAR(150), type ENUM(call, whatsapp, email, test_drive, other),
due_at DATETIME, assignee_user_id, created_by_user_id, done_at NULL, done_by_user_id NULL, cancelled_at NULL,
reminded_at NULL, created_at, updated_at`. Index (`assignee_user_id`, `done_at`, `due_at`), (`lead_id`).

**`lead_alerts`** (one row per alert sent, so each fires once per quiet period)
`id, lead_id (FK, cascade), alert_type ENUM(untouched, untouched_escalated, stale), anchor_at DATETIME, sent_at`.
UNIQUE (`lead_id`, `alert_type`, `anchor_at`). `anchor_at` is the `last_activity_at` (or `created_at`) the alert was
measured from.

**`platform_config` keys** (seeded, editable): `crm_untouched_business_hours` = 2, `crm_untouched_escalate_hours`
= 4, `crm_stale_days` = 5, `crm_business_hours` = `mon-fri 08:00-17:00; sat 08:00-13:00`, `crm_extra_holidays`
(one-off dates; the regular South African public holidays, including Easter and Sunday-to-Monday moves, are worked out
in code) and `crm_live_since` (when 0027 ran). Leads that went quiet before `crm_live_since` show their badges and count
in the digest, but don't each send an alert on the first day.

**PHP post-step `sdCrmBackfill()`** (in `SD_MIGRATION_POST`):
1. Write `status_change` entries from the `lead.status_changed` audit history, including the notes typed with each
   change and the workspace mode, so old leads have a timeline.
2. Carry each `dealer_notes` over as a `system` / `notes_carried_over` entry, unless that exact text already came in
   with the history.
3. Apply the default assignment rule to every lead (open and closed, so an exec keeps seeing what they see today).
   Leads that were ever assigned or unassigned by hand are skipped.
4. Set `first_contact_at` from the first audited stage change (or `status_updated_at` when there's no history), and set
   `last_activity_at`. The lead's own `updated_at` isn't changed.

Each step is safe to re-run.

**`sdCrmReady()`** checks the new tables and columns. Before the migration runs, the leads pages work exactly as they
do today.

## 6. Module and files

**New**
- `includes/crm.php`: `sdCrmReady()`, `sdCrmAddActivity()`, `sdCrmLogContact()`, `sdCrmAssign()`,
  `sdCrmAutoAssign()`, `sdCrmCreateTask()`, `sdCrmCompleteTask()`, `sdCrmCancelTask()`, `sdCrmTimeline()`,
  `sdCrmMyDay()`, `sdCrmAlertsRun()`, `sdCrmDigestRun()`, `sdCrmBusinessHoursBetween()`, `sdCrmEraseBuyer()`,
  `sdCrmBackfill()`, and a single `sdCrmCanSeeContact()` / `sdCrmCanWrite()` that holds the visibility rules from §4.
  Mutators return `[bool, string]` and write audit entries.
- `db/0027_crm.sql`
- `cron/crm-alerts.php` (every 15 minutes: untouched, stale and task reminders; at 08:00 it also sends the digest)
- `views/partials/crm/lead-panel.php`, `views/partials/crm/my-day.php`
- `assets/css/crm.css`, `assets/js/crm.js`

**Changed**
- `app/dealer/leads.php`, `app/exec/leads.php`, `app/broker/leads.php` (rework, see 3.6 and 3.7)
- `app/dealer/dashboard.php`, `app/exec/dashboard.php` (My day)
- `api/leads/submit.php` (auto-assign, first activity, notify the assignee)
- `includes/mailer.php` (task reminder, assignment, untouched/stale, digest emails; broker new-lead email without
  the phone number)
- Exec status changes (suspend / reject / leave): unassign their open leads
- `cron/nudge-check.php` (skip the 48-hour and 5-day dealer nudges when `sdCrmReady()`)
- `cron/popia-scrub.php` (also scrubs CRM data, see §7)
- `includes/migrations.php` (register 0027 and its post-step)
- `app/admin/buyer-data.php` (built): superadmin "Erase buyer data", plus search and an access-request view
- Docs: this spec, `brief.md`, `decision-log.md`, `architecture.md`, `open-items.md`

## 7. POPIA

- Brokers no longer see buyer contact details anywhere (page, email, notification).
- Activity notes and task titles can contain personal information. The weekly `popia-scrub.php` clears them
  along with the lead: it replaces `body` and task titles with "[removed]" on leads past `popia_retention_days`,
  and keeps types, outcome codes and dates for the record. (Built: the outcome is a code from a fixed list such as
  "No answer", so it's kept. The scrub also clears `dealer_notes`, typed-in lost reasons and the notifications about
  the lead, and cancels open follow-ups.)
- **Erase buyer data** (superadmin, step-up, reason required): runs the same scrub straight away on one lead, for an
  access or deletion request. It's audited as `lead.buyer_erased`.
- The lead panel shows the buyer's consent and when they gave it.
- Placeholder text in the composer nudges execs to record only what the sale needs (no ID numbers or banking details).

## 8. Audit actions (new)

`lead.activity_added`, `lead.contact_logged`, `lead.assigned`, `lead.unassigned`, `lead.task_created`,
`lead.task_completed`, `lead.task_rescheduled`, `lead.task_cancelled`, `lead.buyer_erased`. The existing
`lead.status_changed` is kept.

## 9. Testing (before handover)

- A local MariaDB seeded with leads in every stage, with and without notes, on cars with and without an uploading
  exec, plus a principal-owned and an admin-run dealership.
- Before migration 0027: every leads page and dashboard loads and behaves as today.
- After it: the backfill result (notes carried over, timeline from the audit log, assignments), then each role in
  §4, including viewer writes being blocked and an exec opening another exec's lead by URL (must be refused).
- Closing still creates the commission, the invoice and the staff-close confirmation exactly as before.
- Cron: untouched timing across the business-hours edges (Friday evening, Saturday afternoon, a public holiday),
  alerts not repeating, reminders, the digest, and the dealer not getting the old nudges as well.
- Broker page and new-lead email show no contact details.
- `php -l` on every changed file.

## 9a. Roles audit changes (7 Dec 2026, 0057)

See `docs/audits/2026-12-roles-alignment.md`, section 6. Every stage change now goes through `sdLeadSetStage()`
(`includes/lead_outcomes.php`): a closed or lost lead can't move back; closing marks the car sold and closes the car's
other open leads as lost ("Car sold to another buyer"). Dealer Leads gains three lists that show only when they have
something in them: Car sold (who bought it?), Ready to close (exec requests) and Broker questions. A paid-listing lead
goes to the exec who paid for the listing. Released leads tell every dealership contact.

D4: on a dealership SalesDesk runs (no principal), an unowned lead is the **SalesDesk team's** (shown instead of
"Unassigned"), worked by any admin who can run the dealership; superadmins hear about its leads when no managing admin
has Operate (`getLeadContacts()`). Admin → SalesDesk leads lists that queue and the direct buyers (no broker).

## 10. Later phases (not in v1)

- **Phase 2:** buyer record (repeat enquiries joined by phone or email per dealership), kanban board, saved filters,
  CSV export, test-drive appointments with dates.
- **Phase 3 (Business Pro / Enterprise):** reports (funnel, response times, exec leaderboard, lost reasons),
  WhatsApp/email templates, trade-in and finance details, group-wide CRM for Enterprise owners.
- **Broker tools:** to be scoped once the dealer CRM is in use.

## 11. Confirmed with Sfiso (28 Nov 2026)

1. **Business hours:** Mon–Fri 08:00–17:00 and Sat 08:00–13:00 are right (the `crm_business_hours` default).
2. **Unassigned queue:** only the principal assigns; execs can't claim leads.
3. **Broker wording:** no explanation on the page (removed).
4. **Server:** the host allows a cron every 15 minutes. All jobs are set up and watched from Admin → Scheduled jobs
   (0028, `app/admin/cron.php`).
5. **Old audit notes:** the POPIA clean-up blanks the `notes` field of old `lead.status_changed` audit entries; the
   entries themselves stay.
