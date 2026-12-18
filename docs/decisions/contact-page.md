# Contact page (/contact)

Decided by Sfiso, 18 Dec 2026, from a clickable mockup he approved ("Build it as shown"). Built the same day in
migration 0068 (`includes/contact.php`).

## Decided (Sfiso)

- **Details:** WhatsApp 064 206 3598, email support@salesdesk.co.za, office at Cnr Brand Road & Swart Drive, President
  Park AH, Midrand, 1685. That address is also the **registered address** (now in `SD_LEGAL`, shown on the privacy
  policy and terms).
- **The office is by appointment only.** Nobody walks in: a visit is booked through the form ("Book a visit") and the
  team confirms a time by email.
- **Hours:** Monday to Friday 08:00–17:00, Saturday 09:00–14:00, closed Sundays and public holidays. WhatsApp keeps the
  same hours.
- **Messages from the form are saved in an admin inbox** (Admin → Communications → **Contact form**) **and emailed to
  support@salesdesk.co.za.**
- **Messages are kept 12 months**, then deleted (POPIA).
- **The team replies within one working day** (confirmed by Sfiso, 18 Dec 2026). The page, the sender's copy and the FAQ
  promise it; the wording lives in `contact.php` and `includes/contact.php`.
- "Elite" means top quality: the page follows the public design system, with no new colours, sizes or fonts.

## What visitors see

1. **A dark hero** with "Talk to a real person", the hours, and a live line: "Open now · until 17:00", or "Closed now · we
   open on Monday at 08:00", or "Closed today for Freedom Day · …". South African public holidays are worked out in
   code (`sdContactHolidays()`, Easter included, and a holiday on a Sunday moves to the Monday). A one-off holiday the
   President declares goes in `SD_CONTACT_EXTRA_HOLIDAYS` in `includes/config.php` on the server, e.g.
   `define('SD_CONTACT_EXTRA_HOLIDAYS', ['2027-05-29' => 'Election day']);`.
2. **Three ways to reach us:** WhatsApp (opens a chat with a greeting), Email, and Visit the office (by appointment;
   "Book a visit" fills the form in for a visit).
3. **The message form:**
   - "I am a…" Buyer / Broker / Dealership / Someone else, then a subject from that person's own list
     (`SD_CONTACT_SUBJECTS`).
   - Buyers asking about a car are reminded that the quickest way is the Enquire button on the car itself (that makes
     the lead and reaches the dealer straight away).
   - "Book an office visit" shows a "When suits you?" field.
   - Name, email, phone (optional), message (10 to 4 000 characters, with a counter), and a tick box agreeing to be
     contacted, with a link to the privacy policy.
   - Mistakes are shown in a summary at the top and next to each field; what they typed is kept.
   - After sending: "Message sent. Thanks, {name}", a note that a copy was emailed to them, "we'll reply within one
     working day", and for a visit: "Visits are by appointment only, so please wait for our confirmation before you
     come in."
   - Works without JavaScript (the script only narrows subjects, shows the extra notes and counts characters).
4. **Beside the form:** a map card with the office address, Google Maps and Directions links, the hours, the company
   details (name and registered address from `SD_LEGAL`, and the information officer's email), and links to the
   privacy policy and terms.
5. **Common questions** (5, through the shared FAQ partial): how quickly we reply, who to contact about a car,
   visiting the office, becoming a broker, and what we do with the details sent (POPIA).

**Signed-in brokers, dealer principals and sales execs** see a "Write to SalesDesk" card above the form pointing to their
portal Messages (0066), which keeps the whole conversation in one place. They can still use the form.

The footer of every public page has a new **Help** column: Contact us, WhatsApp, and the support email. `/contact` is in
the sitemap. The page has `ContactPage` / `Organization` structured data (address, phone, email, hours).

## What the team sees

Admin → Communications → **Contact form** (after Messages; the Communications menu count now includes contact messages
that need a reply):

- **Needs a reply / Replied / Closed / All**, with search by subject, name, email or phone.
- A message shows what they wrote, who they are (email, phone, a WhatsApp link for South African numbers, a link to their
  user account if they were signed in), when it was first opened and by whom, and when it will be deleted.
- **Reply by email** opens the team's mail app, addressed to them with their message quoted. Replying to the
  notification email in support@ also reaches them (its Reply-To is the sender).
- **Mark as replied** or **Close without a reply**, each with an optional note for the team (no personal details in it).
  Either can be undone ("Back to Needs a reply").
- Same access as the rest of Communications: superadmins and admins a superadmin gives it to.

## Rules built in

- **Spam:** a hidden field bots fill in (looks sent to them, isn't), a form sent within 3 seconds of opening is sent
  back to check (a second press goes through), 5 tries a minute per IP address, and at most 3 messages an hour and
  6 a day from one connection (`SD_CONTACT_PER_HOUR`, `SD_CONTACT_PER_DAY`).
- **POPIA:** only what the form asks for is saved; the IP address is kept only as a hash (for the limits). The audit log
  records that a message came in and its subject, never the person's details or words. Messages older than 12 months are
  deleted by the hourly Communications job (`sdContactCleanupOld()`), and the deletion is audited. The privacy policy
  has a "Writing to us on the contact page" section and a line in the retention table (read live from
  `SD_CONTACT_KEEP_MONTHS`).
- **Emails:** to the team (support@, or `SD_CONTACT_TEAM_INBOX` if defined in `includes/config.php`), with Reply-To set
  to the sender, and a copy to the sender. A failed email is logged (`[SalesDesk contact]`) and never loses the message,
  because it's already saved.
- **Before migration 0068 has run:** the page works and messages are emailed only (nothing is saved); if that email
  fails too, the visitor is asked to email or WhatsApp instead. The Contact form tab says the database update is needed.

## Audit actions

`contact.message_received`, `contact.message_replied`, `contact.message_closed`, `contact.message_reopened`,
`contact.messages_deleted`.

## Open items (Sfiso)

- **The office's map pin** is drawn (no Google embed, so no third-party cookies). If you want a real embedded map, it
  needs a cookie choice first.
- **WhatsApp out of hours:** the hours say WhatsApp keeps office hours; there's no auto-reply set up on the WhatsApp
  side.

## Files

New: `contact.php`, `includes/contact.php`, `app/admin/comms-contact.php`, `app/admin/comms-contact-view.php`,
`assets/css/contact.css`, `assets/js/contact.js`, `db/0068_contact_messages.sql`, this doc.
Changed: `includes/migrations.php`, `includes/comms.php` (Contact form tab; `sdCommsMail()` takes a Reply-To),
`includes/cron.php` and `cron/comms-hourly.php` (12-month clean-up), `includes/legal.php` (address, "Last updated",
`contact_months`), `privacy.php`, `views/layout-app.php` and `includes/app_nav.php` (menu count),
`views/layout-public.php` and `assets/css/public-shell.css` (footer Help column), `assets/css/messages.css` (admin
message view), `sitemap/static.php`.
