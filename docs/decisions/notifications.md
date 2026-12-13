# Notifications (the bell)

Decided by Sfiso, 13 Dec 2026. Built the same day. No migration.

## How it works

- **Same layout as the Leads page.** `/app/notifications` shows the list. Clicking a notification opens it in full
  (`?id=…`). On desktop it opens beside the list. On phones it gets its own screen, with Back to return to the list.
- **A notification is read by opening it.** Opening the page no longer marks everything as read; only the one you open
  is. The bell count and the list's "New" pills follow.
- **The list** shows each notification's icon by kind, its title, the start of its text, and how long ago it came.
  Unread ones are bold, with a "New" pill; read ones are greyed. There are two views: All and Unread (with counts).
  The list is paged, 30 a page.
- **The open notification** shows the full text, the kind and the date. When the notification has a link, a button
  takes you there, named by where it goes ("Open the lead", "Open the conversation", "See earnings" …). There is also
  **Mark as unread**.
- **Mark all read** is in the page header while anything is unread.
- Everyone with a portal account (brokers, dealers, execs, admins) uses the same page.

## Code

- `includes/notifications.php` (new) holds:
  - the icon, colour and kind for each type: `sdNotifLook()`, by type name, since types are spread over the modules;
  - the safe same-site link and its button label: `sdNotifLink()`, `sdNotifLinkLabel()`;
  - the list, counts, read / unread and mark all: `sdNotifList()`, `sdNotifCounts()`, `sdNotifSetRead()`,
    `sdNotifMarkAllRead()`.

  Every function is limited to the signed-in user's own notifications.
- `app/notifications.php` (rewritten). It reuses `.lead-screen` / `.lead-detail` from `crm.css` and `sdUiRow`;
  `assets/css/notifications.css` (rewritten) styles the open notification.
- `assets/js/notifications.js` is no longer used and was removed. The page needs no JavaScript.
  `api/notifications/mark-read.php` stays.

## Open items

- No dropdown preview under the bell; the bell opens this page.
