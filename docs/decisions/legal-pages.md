# Privacy policy, POPIA and terms (13 Dec 2026)

Before this, `/privacy`, `/terms` and `/popia` were linked from the footer, the cookie banner, every enquiry form and
the sitemap, but returned "page not found". Sfiso, 13 Dec 2026: build the privacy page with a POPIA section, and the
terms page; drop the unused cookie choices.

## Decided (Sfiso)
- **Business:** Salesdesk (Pty) Ltd, trading as SalesDesk, South Africa. Servers in South Africa.
- **Information Officer:** Sifiso Mtshwaga, sfisom@salesdesk.co.za (registered with the Information Regulator).
- **One privacy page with a POPIA section** (`/privacy#popia`); `/popia` redirects there. **Terms** are a separate page.
- **Cookie choices:** Analytics and Marketing removed. Nothing used them: SalesDesk runs no analytics or advertising
  trackers. The banner now offers Strictly necessary (always on) and Functional (the 90-day broker link; since 0081, 28 Dec 2026, on unless switched off, `broker-memory.md`). The notice
  version is `2026-12-13.1`, so every visitor is asked once more.

## Refunds and cancelling (Sfiso, 14 Dec 2026; terms §9, `/terms#refunds`)
- **Monthly plans:** cancel any time on the Plan page; no further charges; the plan runs to the end of the paid month,
  then Free. **No refund for the rest of the month.**
- **Enterprise:** cancel any time, no notice period (by email to support@); runs to the end of the paid month; no refund
  for the rest of it.
- **Listing credit:** no expiry. **Unused credit from a top-up is refunded on request within 7 days of paying for it**;
  after that, not refundable. Free (promo) credit is never refundable. **Unused credit is forfeited when an account
  closes.**
- **Paid listings:** run their full 30 days once started, no refunds; renewal can be stopped any time; a listing that
  never starts returns its credit to the balance (as built in 0041).
- **Commission:** invoiced only for a sale recorded as complete. Commission paid isn't refunded, including when a
  dealership recorded or paid before the sale was complete ("that's their admin").
- The same wording is shown where people buy or cancel: the plan cards ("Cancel any time; we don't refund the rest of a
  month"), the cancel confirmation, the PayFast hand-off page, the dealer and exec Listing credit pages (with a link to
  `/terms#refunds`) and the top-up invoice line.

## As built
- `/privacy` (`privacy.php`): the short version; who we are (business details, Information Officer); buyers (browsing,
  enquiring, who sees what, WhatsApp, car requests, emailed comparisons, details remembered on the device); staying
  with your broker (client locks, 0067); account holders (account, money, portal work, emails, invites); cookies (a
  table of every cookie); who else handles it; how long we keep it (a table); keeping it safe; **Your rights under
  POPIA** (`#popia`: rights, how to use them, why we may use information, children, complaints); changes.
- `/terms` (`terms.php`): 13 numbered sections: about, what SalesDesk is, using the site, buyers, accounts, brokers,
  dealerships, sales executives, plans and payments, content, our responsibility, suspending and closing, changes,
  law and contact (with the ECTA s43 business details). Prices, fees and limits are never written on the page: it
  points to what the portal shows, so it can't contradict Admin → Plans.
- `includes/legal.php`: `SD_LEGAL` (business details; an empty field is left off the pages), `SD_LEGAL_UPDATED` (the
  "Last updated" date on both pages), `sdLegalFacts()` (every retention period, read from the constants and settings
  that apply it: `popia_retention_days`, `SD_CLIENT_LOCK_MONTHS`, `SD_MSG_KEEP_YEARS`, `SD_CONTACT_KEEP_MONTHS`, `SD_COMMS_INVITE_KEEP_DAYS`,
  `SD_REQ_*`, `SD_DESK_VISIT_KEEP_DAYS`, `VISITOR_COOKIE_DAYS`, `RECENTLY_VIEWED_DAYS`), `sdLegalToc()` (the "On this
  page" list: sticky beside the text on desktop, tap to open on phones).
- `assets/css/legal.css`: both pages, tokens only. Tables stack into labelled rows on phones.
- The footer's POPIA link goes to `/privacy#popia`. Sign-up's first step says "By continuing you agree to the
  SalesDesk Terms and confirm you've read our Privacy policy" (`auth/register.php`).

- **23 Dec 2026 (0070, buyer accounts):** `/privacy` gained "Your SalesDesk account (My SalesDesk)", the
  signed-in enquiry, lock at sign-up under "Staying with your broker", and two rows in the retention table (accounts
  deleted 24 months after the last sign-in; sign-in codes). `/terms` §5 covers buyer accounts. `sdLegalFacts()` reads
  `SD_BUYER_UNUSED_MONTHS`, `SD_BUYER_SESSION_DAYS` and `SD_BUYER_CODE_MINUTES`. "Last updated" is 23 December 2026.

## Made true while writing it
- **Old IP addresses are cleared** by the weekly POPIA job (`sdPopiaClearOldIps()`, `includes/popia.php`): visitor
  records and car views 90 days after last use, the audit log's IP and browser after 12 months, failed sign-ins after
  30 days. Each table is walked in 7-day windows from where the last run stopped (`platform_config`
  `popia_ip_cleared_<table>`). Before this they were kept for ever.
- **Cookie choices are recorded again.** `recordCookieConsent()` declared the visitor id as text and the endpoint passes
  a number; with `strict_types` that threw, the error was swallowed, and no choice was ever logged in
  `cookie_consents`. Fixed (`includes/cookie-consent.php`).

## Open items (Sfiso)
- **Refunding credit is manual.** There's no admin action yet to take refunded credit out of an account: today a
  refund means paying it back by EFT and the credit stays spendable. An Admin → Push credit "Refund unused credit"
  action (removes the credit, records the refund, audited) would close this. Also decide whether the top-up fee is
  refunded with the credit.
- **Fill in `SD_LEGAL`:** CIPC registration number and director names (POPIA s18 and ECTA s43 ask for them). Until
  then they're simply not shown. The registered address was filled in on 18 Dec 2026 (Cnr Brand Road & Swart Drive,
  President Park AH, Midrand, 1685; Sfiso), with the contact page.
- **Have a lawyer read both pages** before relying on them. The wording describes what the system actually does; the
  liability clause (terms §11: limited to 12 months of fees) and the "reply within 30 days" promise are the parts to
  check first.
- **PAIA manual:** private bodies need one (small businesses may be exempt). The privacy page doesn't mention one.
- **Closing an account** is by email to support (terms §12). There's no self-service delete; the policy promises
  deletion or anonymisation except tax records (5 years), which is a manual job today.
- **Desk visitor counting uses the strictly necessary `sd_vid` cookie.** It's disclosed in the cookie table. Counting
  visitors for broker tiers is arguably analytics; if a lawyer says it needs consent, it moves under Functional.
- Whenever the pages' wording changes, change `SD_LEGAL_UPDATED` too. If the cookie categories change, bump
  `COOKIE_CONSENT_POLICY_VERSION`.
