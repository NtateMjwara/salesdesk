# Broker stock email and sold cars on desks

Status: built 30 Nov 2026 (migration 0031, branch `claude/project-thread-0lmcj0`, on top of the Westvaal importer).

Sfiso asked (30 Nov 2026): when a dealership sells a car it should disappear from brokers' desks, and brokers should get
an email every week to update their desk with new cars.

## Sold cars leave desks (already true, no change)

- The public desk (`broker/index.php`), desk search (`api/cars/search.php`), the browse page and sitemaps only show
  `cars.status = 'active'` cars at active dealerships. A car marked sold disappears from every desk at once.
- A car is marked sold by the dealership (Inventory → Mark sold) or by an importer when the car leaves the dealer's
  website (Motus weekly refresh, Westvaal nightly).
- The `broker_inventory` row stays (the desk's history, leads and attribution need it). Since 30 Nov 2026 the portal hides
  it too: My desk, its paused section and every desk count skip sold cars (`decision-log.md`, "Sold cars leave the
  portal"). This email still counts them, from the rows that stay.
- An old shared link to a sold car still opens the car page, with "This listing is sold, enquiries are paused".

## The weekly email

- **Who:** every active broker with a live desk, unless they've turned it off.
- **Which dealerships:** the ones the broker works with: dealerships they have (or had) a car from on their desk,
  including sold and paused desk cars, plus every dealership of a business whose network they're a verified member of.
  A broker with neither (a new broker) gets **"New on the Marketplace"** instead: the week's new cars from every
  active dealership (Sfiso, 30 Nov 2026). Once they add a car, the email follows that dealership's stock.
- **Which cars:** active cars at those dealerships added in the past week (since the last email if that was more
  recent), not already on the broker's desk. Network-only cars only for that business's network members (Marketplace rule).
- **Also says** how many of the broker's desk cars sold that week, and that they've already come off the desk.
- An email goes only when there's something to say (new cars or sold desk cars). The same summary goes into the
  broker's in-app notifications (type `stock_update`), linking to the Marketplace sorted by newest.
- Shows up to 20 cars, 5 per dealership, with price, mileage and the commission the broker would earn. Each car links
  to the Marketplace filtered to that car, where they press Add to desk.

## Schedule

- Job `broker_stock_weekly` on Admin → Scheduled jobs: `0 7-17 * * 1` (hourly on Mondays 07:00–17:00), after the Motus
  refresh (Mondays 04:00) and the Westvaal stock (daily 01:30).
- A run does nothing while either import job is still running; the next hourly run tries again.
- Each run sends at most 150 emails (`SD_STOCK_DIGEST_PER_RUN`), because shared hosts limit mail per hour. A broker
  emailed in the last 6 days is skipped, so the later runs finish the list and nobody gets two.
- Run now starts it in the background (long job), like the importers.

## Opt-out (POPIA)

- Settings → Emails (Turn off / Turn on).
- "Stop these emails" link in every email: `/auth/email-preferences?t=<token>`, no login needed. Opening the link
  only shows a button, so mail scanners that open links can't unsubscribe anyone.
- The mail app's own Unsubscribe button: `List-Unsubscribe` + `List-Unsubscribe-Post` headers (RFC 8058) pointing at
  `/api/email/stock-unsubscribe.php?t=<token>`. That POST has no CSRF token by design; the random token is the proof.
- Every change is audited: `stock_email.opted_out` / `stock_email.opted_in`, with how (settings, email_link, one_click).
- Lead, sale and payout emails can't be switched off.

## Open items

- The 150-per-run cap is a guess. If the host's hourly mail limit is lower, lower the constant.
