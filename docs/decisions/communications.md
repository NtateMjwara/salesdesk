# Communications (Admin → Communications)

Decided by Sfiso on 12 Dec 2026. Part 1 (broker invites) is built (0064). Parts 2 and 3 are decided and not built yet.

The admin side needs one place to talk to people: inviting prospective brokers, announcements to existing users, and
two-way messages with brokers, sales execs and dealer principals. These are three features with very different risks,
built in this order:

1. **Broker invites**: the sending rules, the email design and the do-not-contact list. Built, 0064.
2. **Announcements**: to groups of existing users. Not built.
3. **Messages**: two-way, with every role. Not built.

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
**support@salesdesk.co.za**, signed **Sfiso, Founder, SalesDesk**. Subject "Thabo, an invitation to run your own car
showroom on SalesDesk". It explains the broker model in three steps (pick cars, share your desk, earn commission), says
it's free, needs no stock and pays into the broker's own bank account, and has one button, **Create my free desk**. The
footer says it's a one-off and **where we got the address** (the admin's words), with a **Don't contact me again**
link. It never mentions commission amounts. HTML and plain-text versions, plus one-click unsubscribe headers (RFC 8058).

**Sender and signature** can be changed without code by defining these in `includes/config.php` on the server:
`SD_COMMS_FROM_NAME`, `SD_COMMS_REPLY_TO`, `SD_COMMS_SIGNATURE_NAME`, `SD_COMMS_SIGNATURE_TITLE`.

**What the person sees**: the button goes to `/auth/invite?t=…`, which notes the first click and opens sign-up as a
broker with their email filled in. **Joined** in the list means an active account now has that address.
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

### Email delivery

All of SalesDesk's email goes through one SMTP account on shared hosting (login codes, password resets, lead alerts), so
cold email is kept small: 10 a day, sent straight away (no queue needed at that size). A send the mail server refuses
is saved as **Not sent** with the reason and can be tried again; it doesn't use up the day's 10. Bounces that arrive
later as emails go to the `SMTP_FROM` mailbox, not into SalesDesk.

### Open items

- **How long to keep invites of people who never joined** (name, address, source). Sfiso to decide a period; the
  do-not-contact hashes are kept for good.
- Check SPF, DKIM and DMARC for salesdesk.co.za before the first real batch, so invites don't land in spam.
- support@salesdesk.co.za must be a mailbox someone reads.

## Part 2: announcements (decided, not built)

To groups of existing users by role (and later tier, plan, province, dealer group): a banner in the portal people can
close, a notification, and optionally an email per announcement, which can be scheduled. Announcement emails carry an
unsubscribe link, separate from account emails, which can't be turned off.

## Part 3: messages (decided, not built)

- One **Messages** feature for brokers, sales execs and dealer principals: a conversation with "SalesDesk" in the
  portal, an email when a new message arrives, replies in the portal (not by email).
- **Users can start conversations** too (a support line), not only reply.
- On the admin side, one shared **SalesDesk team inbox** (like Admin → SalesDesk leads), not one admin's.
- A message to a dealership goes to a **named person**, not the dealership as a whole.
- Admins who aren't superadmins only message people in their own portfolio.

## Files (part 1)

`db/0064_communications.sql`, `includes/comms.php`, `app/admin/comms.php`, `app/admin/comms-preview.php`,
`auth/invite.php`, `auth/invite-optout.php`, `api/email/invite-unsubscribe.php`, `assets/css/comms.css`,
`assets/js/comms.js`; changed: `app/admin/admins-view.php` (the access switch), `includes/app_nav.php` and
`views/layout-app.php` (the menu item), `includes/migrations.php` (0064 registered).
