# Communications (Admin → Communications)

Decided by Sfiso on 12 Dec 2026. Part 1 (broker invites) is built (0064); on 13 Dec 2026 he added an editable invite
email and a 7-day limit on keeping invites, and part 2 (announcements) was built (0065). Part 3 (messages) was built the
same day (0066).

The admin side needs one place to talk to people: inviting prospective brokers, announcements to existing users, and
two-way messages with brokers, sales execs and dealer principals. These are three features with very different risks,
built in this order:

1. **Broker invites**: the sending rules, the email design and the do-not-contact list. Built, 0064.
2. **Announcements**: to groups of existing users. Built, 0065.
3. **Messages**: two-way, with every role. Built, 0066.

Since 18 Dec 2026 there's also a **Contact form** tab: messages sent from the public `/contact` page (0068,
`docs/decisions/contact-page.md`). They count towards the Communications menu figure.

## Who can use it

- **Superadmins**, plus **admins a superadmin has given Communications** (`users.comms_access`, Admins → an admin →
  Account → Give Communications; needs the emailed step-up code like the other account actions, audited as
  `admin.comms_granted` / `admin.comms_revoked`). Superadmins always have it.
- `sdCommsCanUse()` / `requireComms()` in `includes/comms.php`. The menu item shows for superadmins (People group) and
  for admins who have access.

## Part 1: broker invites (built, 0064)

**What the admin does** (`/app/admin/comms`): for each person, type a **name**, an **email address** and **where the
address came from**; **Add another** adds a row. At most **10 invites a day** across all admins (`SD_COMMS_INVITES_PER_DAY`);
the count starts again the next day (the database's day). The form never offers more rows than are left today, and the
server refuses a batch bigger than what's left (nothing is sent, the rows are put back). Also on the page: preview the
email (opens in a new tab), send yourself a test (doesn't count), the list of invites (sent, opened the link, joined,
opted out, not sent, with Try again), and a box to add someone to the do-not-contact list.

**The email** (`sdCommsInviteEmail()`): from **"SalesDesk Team"** (the `SMTP_FROM` address), replies go to
**support@salesdesk.co.za** (confirmed by Sfiso, 13 Dec 2026), signed **Sfiso, Founder, Salesdesk** (Sfiso, 13 Dec 2026: "Salesdesk" in the signature).
Default subject "Thabo, an invitation to run your own car showroom on SalesDesk". It explains the broker model in three steps (pick cars, share your desk, earn commission), says
it's free, needs no stock and pays into the broker's own bank account, and has one button, **Create my free desk**. The
footer says it's a one-off and **where we got the address** (the admin's words), with a **Don't contact me again**
link. It never mentions commission amounts. HTML and plain-text versions, plus one-click unsubscribe headers (RFC 8058).

**Editing the wording** (13 Dec 2026, 0065, superadmins only): Communications → **Email wording**
(`/app/admin/comms-wording`) edits every line of the invite (subject, small heading, heading, message, the three steps,
the ticked points, the button, the line under it, the closing line) and the **signature** (name and title) used at the
end of every Communications email. `{first_name}` is the only placeholder; plain text only (no HTML); Preview shows
unsaved changes; "Back to the original" restores the built-in wording. Saved in `comms_templates` (`sdCommsTemplate()`),
audited as `comms.template_saved` / `comms.template_reset`. **The small print can't be edited**: that it's a one-off,
where we got the address, and the "Don't contact me again" link (POPIA). Admins with Communications who aren't
superadmins send invites with the saved wording but can't change it.

**Sender** can be changed without code by defining these in `includes/config.php` on the server: `SD_COMMS_FROM_NAME`,
`SD_COMMS_REPLY_TO`; `SD_COMMS_SIGNATURE_NAME` and `SD_COMMS_SIGNATURE_TITLE` are only the signature's starting values
(the Email wording page wins once saved).

**What the person sees**: the button goes to `/auth/invite?t=…`, which notes the first click and opens sign-up as a
broker with their email filled in. **Joined** in the list means an active account now has that address (and, once the
details are cleared, that someone finished sign-up with it: `comms_invites.joined_user_id`, set by `finaliseOnboarding()`
and by the clean-up).
"Don't contact me again" goes to `/auth/invite-optout?t=…` (a button, so mail scanners can't opt anyone out); mail
apps' own unsubscribe button posts to `/api/email/invite-unsubscribe.php`.

### POPIA rules built in

- **One invite per address, ever, and no reminders** (`comms_invites.email_hash` is unique). POPIA s69 allows one
  approach to someone who isn't a customer, to ask whether they'd like to hear from us.
- **The email says where we got the address** (s18), in the admin's words, so the field is required.
- **Do not contact is permanent**: anyone who opts out, or whom an admin adds, goes on `comms_suppressions` and is never
  invited, whoever types them in later. Only a sha256 hash of the address is kept there, so the list holds no personal
  information.
- Addresses that already have an active (or suspended) account are skipped: they're users, not prospects.
- Every send, failure, first click and opt-out is in the audit log (`comms.invite_sent`, `comms.invite_failed`,
  `comms.invite_opened`, `comms.invite_optout`, `comms.suppressed`).

### Kept 7 days (Sfiso, 13 Dec 2026)

An invite's **name, address, source and error are cleared 7 days after it was sent** (`SD_COMMS_INVITE_KEEP_DAYS`,
`sdCommsCleanupInvites()`, run by the hourly Communications job and when the page opens). What stays is the address's
hash (so the same address is still never invited twice), the dates, whether they opened, joined or opted out, and who
sent it; the list shows such a row as "Invite N · Name, address and source cleared after 7 days". The links in the email
keep working: "Create my free desk" opens sign-up without the address filled in, and "Don't contact me again" still works
(it says "your address"). A **Not sent** invite whose details were cleared can't be tried again; the address can simply
be typed in again (the old row is removed then). The **do-not-contact list is kept forever** (hashes only).

### Email delivery

All of SalesDesk's email goes through one SMTP account on shared hosting (login codes, password resets, lead alerts), so
cold email is kept small: 10 a day, sent straight away (no queue needed at that size). A send the mail server refuses
is saved as **Not sent** with the reason and can be tried again; it doesn't use up the day's 10. Bounces that arrive
later as emails go to the `SMTP_FROM` mailbox, not into SalesDesk.

### Open items

- Check SPF, DKIM and DMARC for salesdesk.co.za before the first real batch, so invites don't land in spam.
- support@salesdesk.co.za must be a mailbox someone reads.

## Part 2: announcements (built, 0065, 13 Dec 2026)

**What the admin does** (Communications → **Announcements**, `/app/admin/comms-announcements`, anyone with
Communications): a **title**, a **message** (plain text, paragraphs), **who gets it** (any of brokers, dealer principals,
sales execs, with how many are active and how many get emails), **Normal** (blue banner) or **Important** (amber banner,
shown first, email subject starts "Important:"), an optional **button** (label plus a SalesDesk page or an https://
address), **send at** (empty = now; up to 90 days ahead) and **banner shows until** (default 14 days; empty = until each
person closes it), and **Also email it**. Also: Email me a test, Preview the email, and a list with status (Scheduled,
Showing, Ended, Cancelled, Stopped), how many it reached, how the emails are going and how many closed the banner, with
**Cancel** (scheduled) and **End now** (showing).

**What people get** when it goes out (`sdAnnPublish()`): every **active** user in the chosen roles at that moment gets
- a **notification** (type `announcement`) that links to their **Announcements** page (`/app/announcements`, the last
  6 months);
- a **banner** at the top of every portal page (at most 2 at once, important first) until the end date, until they close
  it (×), or until an admin ends it;
- an **email**, if ticked, unless their address isn't verified or they turned announcement emails off. Emails are queued
  (`comms_email_queue`) and sent by the hourly job at up to **80 an hour** (`SD_COMMS_EMAILS_PER_HOUR`, can be set in
  config.php), from SalesDesk Team, signed with the saved signature, replies to support@. Each person is checked again
  just before sending (still active, still wants them).

**Unsubscribing**: every announcement email has "Stop announcement emails" (`/auth/announcement-emails?t=…`, a button,
and a way to turn them back on) and one-click unsubscribe headers (`/api/email/announcement-unsubscribe.php`). It only
stops announcement emails (`comms_email_prefs`): announcements still show in the portal, and account emails (leads,
payouts, sign-in codes) can't be turned off.

**Scheduled** announcements go out on the first run of the hourly job after their time (also when the Announcements page
is opened). Admins never see banners; an admin opening `/app/announcements` goes to the admin page.

Audited: `comms.announcement_created`, `comms.announcement_published`, `comms.announcement_withdrawn`,
`comms.announcements_email_off` / `_on`.

Later, if wanted: tiers, plans, provinces or dealer groups as audiences.

## Hourly job

`cron/comms-hourly.php` (Admin → Scheduled jobs → **Communications (hourly)**, at :27 every hour): publishes scheduled
announcements that are due, sends up to 80 queued announcement emails, clears invite details older than 7 days, deletes
conversations 2 years after their last message, and (0068) deletes contact form messages older than 12 months.
Crontab line: `27 * * * * php /path/to/salesdesk/cron/comms-hourly.php >> /path/to/logs/comms.log 2>&1`.

## Part 3: messages (built, 0066, 13 Dec 2026)

Decided: one Messages feature for brokers, sales execs and dealer principals; **users can start conversations** (a
support line), not only reply; one shared **SalesDesk team inbox**, not one admin's; a message to a dealership goes to a
**named person** (its principal or one of its sales execs); admins who aren't superadmins only message people in their
own portfolio. Replies happen in the portal, not by email.

**For brokers, dealer principals and sales execs** (`/app/messages`, **Messages** in the menu with a count of unread
replies; on phones in More, with the count on the More tab): their conversations, newest first, and **Write to
SalesDesk** (a subject and a message). A conversation (`/app/messages-view?id=…`) shows the messages and a reply box.
Opening it marks it read and clears its bell notification. Staff working in a dealer workspace don't get it.

**For the team** (Communications → **Messages**, the first tab; the Communications menu item opens it and shows how
many need a reply): views **Needs a reply** (oldest first, so nobody waits longest), **Waiting on them**, **Closed**,
**All**, and a search. A conversation shows the messages, the person (name, role and desk or dealership, email, a link
to Users), a reply box with "Close the conversation after sending", and Close / Open again. **New message** finds a
named person by name, email, desk or dealership; **Send a message** on a person's page in Users does the same.

**Who sees what**: superadmins see every conversation and can write to any active broker, principal or exec. Admins with
Communications see and write to the people in their portfolio only (`adminUserScopeSql()`, the same rule as the Users
page: their dealerships' principals and execs, and their networks' brokers). Someone outside every admin's portfolio
is seen by superadmins only. Team messages show as "{first name} · SalesDesk team".

**Emails, one at a time**:
- When the team writes, the person gets a bell notification and an email ("New message from SalesDesk: {subject}",
  with the message and a **Read and reply** button), unless we already told them about that conversation and they
  haven't opened it since. These are account emails: no unsubscribe.
- When the person writes, one email goes to the team mailbox (`SD_MSG_TEAM_INBOX`, support@ by default; can be set in
  config.php) with the message and a link to reply, and no more for that conversation until someone on the team opens
  it.

**Closing**: the team closes a conversation when it's done; if the person writes again it opens again.

**Limits** (against abuse, people only; the team has none): 3 new conversations and 40 messages per person in 24 hours
(`SD_MSG_USER_NEW_PER_DAY`, `SD_MSG_USER_MSGS_PER_DAY`); 4 000 characters a message, 150 a subject. Plain text only.

**Text only** (Sfiso, 13 Dec 2026): no photos or documents in messages. The Write to SalesDesk form says so.

**Kept 2 years** (Sfiso, 13 Dec 2026; POPIA): a conversation is deleted 2 years after its last message
(`SD_MSG_KEEP_YEARS`), with its messages and the person's bell notifications about it. A new message restarts the
2 years. The hourly Communications job does it (`sdMsgCleanupOld()`, up to 500 conversations a run) and writes one
`comms.threads_deleted` audit entry with the count. The Write to SalesDesk form tells people; the team sees the date in
a conversation's Status card.

Audited: `comms.thread_started`, `comms.message_sent`, `comms.thread_closed`, `comms.thread_reopened` (never the
message text).

### Open items (part 3)

- No assigning a conversation to one admin; the shared inbox shows who replied last.

## Files

Part 3: `db/0066_communications_messages.sql`, `includes/messages.php`, `app/messages.php`, `app/messages-view.php`,
`app/admin/comms-messages.php`, `app/admin/comms-messages-view.php`, `app/admin/comms-messages-new.php`,
`assets/css/messages.css`; changed: `includes/comms.php` (the Messages tab), `includes/app_nav.php` and
`views/layout-app.php` (menu items and counts), `app/admin/users-view.php` and `assets/css/admin.css` (Send a message),
`includes/migrations.php`, `includes/cron.php` and `cron/comms-hourly.php` (the 2-year clean-up).

Part 2 and the 13 Dec changes: `db/0065_communications_announcements.sql`, `includes/announcements.php`,
`app/admin/comms-announcements.php`, `app/admin/comms-wording.php`, `app/announcements.php`, `auth/announcement-emails.php`,
`api/email/announcement-unsubscribe.php`, `assets/css/announcements.css`, `cron/comms-hourly.php`; changed:
`includes/comms.php`, `app/admin/comms.php`, `app/admin/comms-preview.php`, `auth/invite.php`, `auth/invite-optout.php`,
`auth/authentication.php` (joined), `views/layout-app.php` (the banner), `includes/cron.php` (the job),
`includes/migrations.php`, `assets/css/comms.css`.

Part 1:

`db/0064_communications.sql`, `includes/comms.php`, `app/admin/comms.php`, `app/admin/comms-preview.php`,
`auth/invite.php`, `auth/invite-optout.php`, `api/email/invite-unsubscribe.php`, `assets/css/comms.css`,
`assets/js/comms.js`; changed: `app/admin/admins-view.php` (the access switch), `includes/app_nav.php` and
`views/layout-app.php` (the menu item), `includes/migrations.php` (0064 registered).
