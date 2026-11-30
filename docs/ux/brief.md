# Logged-in platform UX campaign — brief

**Status: direction agreed with Sfiso (28 Nov 2026, see section 9). Phase 1 (foundation) built and merged 28 Nov 2026. Phase 2 (dealer and exec) built and merged 28 Nov 2026. Phase 3 (broker) built and merged 28 Nov 2026. Phase 4 (admin) is split in two (decided 29 Nov 2026): part one (lists and detail pages) built 29 Nov 2026 on `claude/ux-admin`; part two (money, system pages, sweep) built 29 Nov 2026 on `claude/ux-admin-2`.** Covers everything behind login: admins, dealers
(principal and workspace modes), sales execs and brokers. The public website comes later.

## 0. How this was put together

Every main logged-in page (33 of them: 9 admin, 11 dealer, 5 exec, 8 broker) was opened on a local copy, as each
role, on a phone (iPhone 13 size) and a laptop (1366 px). Each was screenshot and measured: text size, tap-target size,
sideways scrolling, page length, primary buttons. The CSS and page code were inventoried too. (Icons don't load on
the local copy because the icon font comes from an outside CDN, so missing icons in the screenshots weren't counted.)

## 1. What's wrong today

### Low friction and clarity
- **On a phone, opening a lead puts it below the whole list.** Tapping a lead on the dealer leads page adds the detail
  at the bottom, about 1,400 px down, under all 15 leads. The detail itself is another 1,800 px: contact, stage,
  owner, follow-ups, log form, timeline and attribution, stacked.
- **Too many words before the work.** The dealer leads page on a phone shows a title, two rows of tabs (work lists and
  stages, both cut off at the right edge), a search box, an assignee dropdown and a separate Search button before the
  first lead.
- **Leftover admin pages.** Blog, careers, newsletter, outreach, import and listing-check are still in `app/admin/` but
  nothing links to them. The October lean-up removed the features, not the pages.

### Strong visual hierarchy
- **The type has no scale.** The CSS uses **38 different font sizes**. On the phone, most text on the busy pages is
  under 12 px: 71 of 104 text items on the dealer leads list, 93 of 153 on a lead, 216 of 353 on the audit trail.
  9 px and 10 px are used 64 times.
- **Each role has its own page-title voice.** Dealer and exec pages use a serif italic ("Lead *pipeline*",
  "My *inventory*"), while admin and broker pages use bold sans, at different sizes.
- **The loudest button is often the wrong one.** On a dealer's car card, "Pause" is the biggest, brightest button.
  On the lead detail, "Update stage", "Close deal" and "Mark as lost" sit side by side with similar weight, halfway
  down the page.
- **On a phone, the dashboard's "List a car" button is just an empty blue pill.** The label is hidden on phones and
  the icon is all that's left.

### Mobile first, thumb zones
- **The only navigation on a phone is a hamburger in the top-left corner**, the hardest place to reach one-handed.
  Nothing is fixed at the bottom of the screen on any page.
- **Tap targets are small.** Between 3 and 43 controls per page measure under 36 px (Apple's minimum is 44 pt). The
  worst pages: admin audit, admin users, admin plans, a lead's detail.
- **Wide tables are squeezed onto phones.** The dealer leads table scrolls sideways inside its box, so the stage column
  is off-screen.
- **At tablet width (1024 px), the admin top bar runs out of room.** "Audit", the notification bell and the account
  menu are pushed off-screen.

### Reusable elements
- The same few things are built over and over, each with its own CSS:
  - **about 10 tab styles** (`adm-tab`, `d-tab`, `bl-tab`, `dnet-tab`, `home-tabs`, the CRM work tabs, `ua-chips`…)
  - **at least 8 ways to show a lead's stage** (`d-status-pill`, `dash-lead-status`, `bl-stage`, the badges…)
  - **7 empty-state styles**
- **Dealer pages load about 5,100 lines of CSS on every page**: `dealer.css` plus four "patch" files
  (dashboard, analytics, settings-leads-team, exec-leads) layered on top of each other.
- **The app layout carries 692 lines of CSS inline**, and **about 1,000 inline `style=` attributes** are spread
  through the pages: car upload alone has 109.
- **Broker pages link to `broker.css`, which doesn't exist**, so brokers get no role styling at all.

### User-first problem solving: filters
Every list filters differently:

| Page | What filtering looks like now |
|---|---|
| Dealer leads | Work-list tabs + stage tabs + search + assignee dropdown + Search button |
| Dealer inventory | Owner pills + status dropdown + search + Search button |
| Broker marketplace | Search + make + commission + sort, each with a label, + Filter button |
| Broker leads | Stage tabs only, no search |
| Broker earnings | Two dropdowns |
| Admin users | Segmented tabs + chips + search + sort + Search button (the best of them) |
| Admin audit | Four labelled fields + Filter + Clear |

Problems they share:
- You press a button to apply.
- On a phone, the filters take up the screen before any results.
- Active filters aren't summarised, so you can't see at a glance what's applied or undo one with a tap.
- The number of results isn't always shown.
- Some pages mix two filter systems (tabs and dropdowns) that both narrow the same list.

## 2. Principles (the rules every screen follows)

1. **One screen, one job.** Each page answers one question ("What needs me today?", "Which car do I add?") and the
   answer is the first thing on it.
2. **One primary action per screen.** It's the only filled button, and on a phone it sits in the thumb zone (the
   bottom third). Destructive actions are never the loudest thing on the page.
3. **Show the work, not the chrome.** Content starts within the first screenful on a phone: no stacked filter forms
   above the list.
4. **Lists and details are separate on a phone.** Tapping a row opens its detail full-screen with a Back button;
   desktop keeps the side-by-side view.
5. **Every empty screen says what to do next**, with one button that does it.
6. **Readable by default.** Body text is 15 px on phones and 14 px on desktop; nothing is under 12 px; tap targets are
   at least 44 px.
7. **Built once, used everywhere.** If two pages need the same thing, it's one component with one CSS rule set.

## 3. The design system (reusable elements)

One stylesheet set for every logged-in page: `tokens.css` (colours, type, spacing, radius, shadow), `app.css`
(the components below) and role CSS only where a role truly differs. The four dealer patch files, the 692-line inline
layout CSS and the inline `style=` attributes are folded in and deleted as each page moves over. Each component is a
`sdUi*` PHP function in `includes/ui.php` (built in phase 1) that returns escaped HTML, with a fixed set of options, so a
page calls it instead of writing its own markup.

**Type scale (6 sizes instead of 38):** 12 caption · 14 body (desktop) / 15 body (phone) · 16 emphasis · 18 section
title · 22 page title · 28 big number. One page-title style for every role: the serif italic the dealer pages use today
(decided 28 Nov 2026); everything else is sans.

**Spacing:** 4-point steps (4, 8, 12, 16, 24, 32). **Tap targets:** at least 44 px. **Colours:** keep today's palette;
its existing tokens become the only colours allowed.

| Component | What it is / rules |
|---|---|
| **App shell** | **Desktop:** a left sidebar with grouped sections (it scales to admin's 12 links, unlike the top bar). **Phone:** a **bottom tab bar** with the role's 4 most-used places plus "More"; the top bar keeps the logo, notifications and account. |
| **Page header** | Title, one-line context, the primary action on the right (desktop) or in the action bar (phone). Optional back link. |
| **Action bar** | On phones, a fixed bar above the tab bar holding the screen's primary action (and at most one secondary). Used on detail and form screens: "Update stage", "Save", "Add to desk". |
| **Segmented control** | The one tab style. For switching views of the same list (All · Unassigned · Untouched). Scrolls sideways with a fade on phones; shows counts. |
| **Filter bar + filter sheet** | Search box and a "Filters" button with the number applied; active filters as removable chips; result count. On phones, "Filters" opens a bottom sheet. Applies as you change it, with no Search button. Details in section 4. |
| **Stage pill** | The one way to show a lead's stage, a car's status or an invoice status: a single partial with one colour per state. |
| **List row / card** | One row pattern for leads, cars, users and invoices: title, subtitle, a meta line, a status pill and an optional right-hand value. Becomes a card on phones; never a squeezed table. |
| **Data table** | Desktop only, for admin-density pages. Below 768 px it turns into list rows automatically. |
| **Stat card** | Number, label, small trend or sub-line. Tappable when it leads somewhere (e.g. "5 untouched" opens that list). |
| **Empty state** | Icon, one sentence on why it's empty, one button for the next step. Variants: first use, nothing matches the filters (with "Clear filters"), all done. |
| **Form field** | Label above, help text below, inline error; the same height everywhere; 16 px input text on phones (stops iOS zooming in). |
| **Toast** | Replaces the flash banners for "Saved"-type messages. Errors that need action stay inline. |
| **Confirm sheet** | For destructive actions (mark lost, suspend, erase): a bottom sheet on phones, a dialog on desktop, saying what will happen. |
| **Card** (phase 2) | `sdUiCard()`: a titled group of fields or facts, serif italic title. Settings and forms are built from cards. |
| **Settings screen** (phase 2) | `sdUiSettings()`: iPhone-style. On phones the list of sections is the first screen and a section opens on its own with "All settings" to go back; on desktop the list sits on the left. |
| **Reason sheet / post button** (phase 4) | `sdUiReasonSheet()` for a destructive action that asks why first (reject, decline, suspend): a bottom sheet on phones, a panel on desktop. `sdUiPostButton()` is a one-button POST form, optionally behind the confirm sheet. |
| **Copy button / pager** (phase 3) | `sdUiCopyButton()` shows only where copying works; `sdUiPager()` gives Previous · 1 … 4 5 6 … 12 · Next. |
| **Read-only value / photo picker** (phase 2) | `sdUiReadonly()` for things people see but can't change here (and who to ask); `sdUiPhotoField()` for a logo or profile photo, previewed before saving. |

A **UI kit page** (`/app/admin/ui-kit`, superadmin only) shows every component live, in every state, for review
before any page moves over, and for checking new work against later.

## 4. Filters: one pattern

```
[ 🔍 Search leads…                    ] [ Filters · 2 ]
  Untouched ✕   Assigned to Thabo ✕   Clear all            12 leads
[ All 15 | Unassigned 5 | Untouched 5 | Overdue 1 | Stale 3 ]   ← segmented control (views)
```

- **Views vs filters:** the segmented control holds the few views people switch between all day. Everything else
  (stage, assignee, intent, date, make, price) goes in **Filters**, which is a dropdown panel on desktop and a bottom
  sheet on phones.
- **Search** runs as you type (after a short pause) and also on Enter. It always searches the obvious fields: name,
  phone and car for leads; make, model and stock number for cars.
- **Every active filter shows as a chip** you can remove with one tap, plus "Clear all". The **result count** is always
  shown.
- **Filters live in the URL**, so Back works, a refresh keeps them, and a filtered list can be shared. Each page
  remembers the last filters you used (in your own browser).
- **Sort** sits in the same panel and isn't a separate control competing for space.
- No Search or Filter button is needed. Without JavaScript the form still submits.

## 5. Mobile: the thumb zone

- **Bottom tab bar per role** (to confirm, section 9):
  - **Dealer:** Today · Leads · Cars · Team · More
  - **Exec:** Today · Leads · Cars · More
  - **Broker:** Today · Marketplace · My desk · Leads · More (Earnings, Networks, Plan and Settings sit under More)
  - **Admin:** Dashboard · Users · Dealerships · Payouts · More
- **The primary action lives at the bottom**: in the action bar on detail screens, as a floating "+" on list screens
  where adding is the main job (List a car, Add follow-up).
- **Lead detail on a phone becomes a focused screen:**
  - **Top:** buyer, car, stage pill, and big WhatsApp / Call buttons.
  - **Below:** collapsible sections (Follow-ups, Timeline, Attribution).
  - **Pinned at the bottom:** "Move stage" (a sheet with the stages) and "Log". "Close deal" and "Mark lost" live in
    the stage sheet, away from your thumb's resting place.
- **Swipe and long-press are extras, never the only way** to do something.

## 6. Empty states: turn dead ends into next steps

| Where | Today | Proposed |
|---|---|---|
| Dealer, no cars | "No listings yet." | "Brokers can't send you buyers until you list a car." **[List a car]** · or **[Import from your website]** |
| Dealer, no leads | "No leads yet — brokers will start…" | "Leads land here as soon as a buyer enquires. Cars with photos and a commission get more brokers." **[See which cars need photos]** |
| Broker, empty desk | (marketplace only) | "Your desk is empty. Add cars from the marketplace, then share your desk link." **[Browse the marketplace]** **[Copy my desk link]** |
| Broker, no leads | "No leads yet." | "Share your desk link on WhatsApp to get your first buyer." **[Copy my desk link]** |
| Exec, My day clear | One line | "All caught up." plus the next follow-up coming up, if any |
| Any list, filters match nothing | Varies | "Nothing matches these filters." **[Clear filters]** |
| Admin approvals, none waiting | Plain | "Nothing waiting for approval." with when the last one was handled |

## 7. Role by role

- **Dealer (principal and workspace).**
  - *Today* (the dashboard) leads with My day, then the numbers, which become tappable shortcuts.
  - *Leads* gets the filter pattern, phone list → detail, and the focused lead screen.
  - *Cars*: a card grid; Pause and Sold move into a "⋯" menu; a floating "List a car".
  - *Car upload* becomes a step form (Basics → Photos → Price & commission → Review), saving as you go, with the action
    bar.
  - *Team* and *Settings* get grouped sections.
- **Sales exec.** The same screens as the dealer, minus Team. Their Today shows only their own work.
- **Broker.**
  - *Today* shows what's new for them: new leads, stage changes, commission moves, and the desk link, front and centre.
  - *Marketplace* gets the filter pattern plus "Add to desk" as the card's one button.
  - *Leads* stays status-only, with the standard list rows.
  - *Earnings*: a clear "owed to you / paid" summary first, then the list.
  - The missing `broker.css` gets resolved.
- **Admin.** Desktop-first, still usable on a phone.
  - The sidebar groups the 12 links: **People** (Admins, Users, Unplaced execs) · **Dealerships** (Dealerships,
    Workspaces, Approvals) · **Money** (Plans, Payouts) · **System** (Buyer data, Jobs, Audit, Database updates).
  - Tables use the data-table component.
  - Audit gets the filter pattern.
  - The orphaned pages are removed (with Sfiso's OK).

## 8. Phases

Each phase ships on its own, is tested on a phone and a laptop for each role, and is merged with a zip as usual.

1. **Foundation.** ✅ Built 28 Nov 2026: `tokens.css`, `app-shell.css`, `ui.css`, `assets/js/app.js`,
   `includes/ui.php`, `includes/app_nav.php`, the new `views/layout-app.php`, `/app/admin/ui-kit`, and the cleanup of
   unlinked pages. Body text is 15 px on desktop too, so nothing on unchanged pages gets smaller.
   - `tokens.css`, the type scale and the components in section 3.
   - The UI kit page.
   - The new app shell: sidebar on desktop, bottom tab bar on phones.
   - Every existing page keeps working inside the new shell.
2. **Dealer and exec.** ✅ Built 28 Nov 2026. Today, Leads (filters, list/detail, focused lead screen), Cars, Car upload (step form),
   Team, Settings. Their patch CSS files are deleted.
   - **Today:** greeting header, My day, tappable number cards, recent leads and cars as list rows (`today.css`).
   - **Leads:** segmented views and the filter bar; on phones the list and the lead are separate screens; "Log
     update" and "Move stage" in the action bar; close/lost dialogs from the stage sheet (`crm.css`).
   - **Cars:** status tabs, search and "Listed by", card grid with actions in a "⋯" menu (Mark as sold asks first),
     an add button in thumb reach on phones (`cars.css`, `views/partials/cars/car-grid.php`).
   - **List a car:** "Step N of 6" with a progress bar, Back/Continue in the action bar, real tap-friendly choices,
     an Upload button that stays on the photos step, live commission preview, tap a thumbnail to pick the cover, and
     a review that only lists what was filled in (`car-upload.css`, `car-upload.js`).
   - **Team:** requests waiting for approval first, then the team, then suspended/declined folded away; Decline and
     Suspend ask for an optional reason in a sheet (`team.css`).
   - **Settings:** the settings screen component for the dealer; one page of cards for the exec (`settings.css`).
   - The four patch files are gone: Analytics keeps its own stylesheet (`analytics.css`, loaded only there), the
     network roster cards moved into `dealer-network.css`, and Network and Plan use the shared page header.
3. **Broker.** ✅ Built 28 Nov 2026. Today, Marketplace, My desk, Leads, Earnings, Networks, Plan.
   - **Today:** the desk link front and centre (copy, WhatsApp, open), number cards, and a "What's new" feed of new
     leads, stage changes and commission moves (`includes/broker_today.php`, `broker-today.css`).
   - **Marketplace:** the filter bar; cards lead with what the broker earns and have one button, Add to desk (still in
     place, with Undo); page numbers (`sdUiPager`). **My desk:** a Share sheet per car; Remove in the "⋯" menu with the
     confirm sheet (`broker-market.css`, `broker-inventory.js`).
   - **Leads:** the dealer's list-then-lead screen, still status only (`broker-leads.css` on top of `crm.css`).
   - **Earnings:** owed to you / paid to you first, then commissions and payouts, then the bank account
     (`broker-earnings.css`).
   - **Networks, Plan, Choose cars:** shared header, pills, empty states and the confirm sheet (which can now sit on a
     single button). Plan is display only: no prices, plan rules or billing wording changed.
   - **Settings:** the settings screen component (You, Your desk, Password); the phone overflow is gone.
   - New shared pieces: `sdUiCopyButton`, `sdUiPager`, row icon tones, `window.sdToast`, the card "⋯" menu in `ui.css`.
   - Removed: `broker-inventory.css`, `desk-org.css` (nothing used them any more). The missing `broker.css` from the
     audit is resolved: brokers use the shared components plus small page files.
4. **Admin.** Split in two merges (decided by Sfiso, 29 Nov 2026).
   - **Part one, lists and detail pages.** ✅ Built 29 Nov 2026 (branch `claude/ux-admin`).
     - **Users:** page header, the Users / CIPC verifications switch and the Current / Pending / Suspended views as
       segmented controls, the filter bar (role, email, signup, joined and sort in Filters, chips, result count),
       the data table (cards on phones), page numbers. Suspend and Reactivate use the confirm sheet (the dealer
       warning is on the sheet); the old suspend dialog is gone. Bulk actions are unchanged.
     - **CIPC verifications, Approvals:** data tables, Approve behind the confirm sheet, Reject / Decline in a reason
       sheet (`exec-requests-table.php`, `agent-requests-table.php`). The old reason dialog is no longer used on
       admin pages (the dealer Network page still uses it).
     - **Dealerships, Admins, Unplaced execs:** page header, filter bar where there's a search, data tables or list
       rows, pills and empty states.
     - **User, Dealership and Admin detail pages** (and their partials): back link, header with pills, segmented tabs,
       cards, stat cards, data tables, shared buttons, fields and the confirm sheet in place of the browser's
       `confirm()`. Suspending an exec or a network broker uses the reason sheet.
     - Shared: `adminStatusBadge()` now returns the one status pill; data tables label their cells from the column
       headers on phones (`app.js`); a sheet hides the tab bar on phones while it's open.
   - **Part two, money, system pages and sweep.** ✅ Built 29 Nov 2026 (branch `claude/ux-admin-2`, on top of part one).
     - **Dashboard:** "Needs you" rows (CIPC reviews, failed payouts), tappable number cards, People and Money cards,
       recent activity and recent leads as list rows. All inline styles gone.
     - **Payouts:** page header, number cards that jump to their section, data tables. Approve and Retry use the
       confirm sheet; Mark paid takes the EFT reference in the row and asks before saving; Mark failed is a reason
       sheet (reason required). The old dialog and the page's inline script are gone. Money rules are unchanged:
       the four-eyes checks and messages are exactly as before.
     - **Audit:** the filter pattern (search, Type, When, chips, count), the change shown in place with View, page
       numbers. `from` / `to` dates in the URL still work. Inline styles and script gone.
     - **Plans, Buyer data, Jobs, Database updates, Workspaces, step-up confirm:** shared header, cards, pills, buttons,
       fields, tables and empty states. No plan rules, prices or billing wording changed.
     - **Accessibility pass:** every admin page passes an automated WCAG 2 AA check (axe) on a laptop. On logged-in
       pages the faint grey (`--faint`) and the red are a little darker so small text reaches 4.5:1, and links inside
       grey help text are underlined (`tokens.css`).
     - **Left as they are:** `app/admin/database.php` (the raw database tool: its own page, not in the menu), the bulk
       confirmation on Users and the Add dealership / Invite admin forms, which still open as the older dialog (their
       fields and buttons use the shared styles).
5. **Sweep.** Notifications, Settings, the remaining inline styles, plus an accessibility pass (contrast, focus
   order, screen-reader labels). The admin pages' share was done in phase 4 part two; the rest of the portal is still to do.
   - **Part one, Import.** ✅ Built 29 Nov 2026 (branch `claude/import-hub`, migration 0029; Sfiso's request).
     - **Import hub** (`app/dealer/import`): cards for the importers every dealership has (Spreadsheet, plus "One car
       at a time"), then "Your brand" with the brand importers switched on for this dealership, then recent imports.
       Which importers exist and who may use them: `includes/imports.php` (`SD_IMPORTERS`).
     - **Spreadsheet import** moved to `app/dealer/import-csv` and **Motus import** (`app/dealer/import-motus`) were
       rebuilt with the shared header, cards, fields, stat cards and list rows; their inline styles and scripts moved
       to `import.css` and `import.js`. The Motus page is shared with execs (`views/partials/import/motus-page.php`).
     - **Motus is Motus-only:** a superadmin switches it on per dealership (Platform controls → Brand importers). Off =
       gone from the hub and blocked on the server (page and enrichment API). The 0029 step switches it on for every
       dealership that had already used it.
     - **Execs:** verified execs at a Motus dealership get Import → `app/exec/import-motus` (Motus only). The principal
       (or the SalesDesk managers, when SalesDesk runs it) is notified about each exec import, and it's audited.
     - **Website import** is retired and hidden (see `open-items.md`).
     - Red pills now use the darker red on every logged-in page, and links in card sub-lines are underlined (axe).
     - Fixed on the way: a new car from a CSV always failed ("too few arguments to generateUniqueSlug"); the CSV
       importer now passes the variant and stock number like the Motus importer.
   - **Part two, the rest of the sweep:** Notifications, exec Invitations, dealer Analytics, broker inventory confirm,
     invoices, the accessibility pass.

Rough size: Phase 1 is the biggest single step. Phases 2–4 are each about the size of the CRM page work.

## 9. Decisions

Decided by Sfiso (28 Nov 2026):
1. **Phone navigation:** a bottom tab bar replaces the hamburger.
2. **Desktop navigation:** a left sidebar for every role.
3. **Page titles:** the serif italic for every role.
4. **Order:** foundation, then dealer/exec → broker → admin.

5. **Text size:** body text at least 15 px on phones (decided 28 Nov 2026; kept at 15 px on desktop too).
6. **Cleanup:** delete anything nothing links to (decided 28 Nov 2026). Done in phase 1: the admin blog, careers,
   newsletter, outreach, import and listing-check pages, the `(001)`/`1.php`/`002` copies, the two debug scripts and
   their logs, and `includes/listing_consistency.php`. Kept on purpose: the small redirect files for old URLs
   (`desk-orgs`, `exec-approvals`, broker `org-*`/`create-org`/`desk-org`), the cache helpers and the importer example.

## 10. Not in this campaign

The public website (browse, car pages, storefronts, pricing), emails, and new features. Where a screen redesign
exposes a missing feature, it goes on `open-items.md` instead of being built here.
