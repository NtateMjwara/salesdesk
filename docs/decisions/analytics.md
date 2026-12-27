# Analytics (0074)

Decided by Sfiso, 27 Dec 2026. Built the same day. Code: `includes/analytics.php` (counting and reading),
`includes/analytics_ui.php` (the report), `includes/analytics_brokers.php` (brokers in the dealer and exec portal).

## Decisions

- Brokers, dealerships and sales execs all have an **Analytics** page, over a **week, month, 90 days, 6 months, year or all
  time**.
- **Dealerships and execs see all of any broker's analytics** (Sfiso, 27 Dec 2026: "the data will help them decide to push
  their cars into the broker's desk"), whether or not the broker carries their cars.
- **Free on every plan and tier**, seeing brokers' analytics included (Sfiso, 27 Dec 2026). Never put it behind a plan limit.
- Built with these defaults (not yet confirmed or changed by Sfiso):
  - A broker's **earnings and commission are never shown** to a dealership or exec, nor buyers' names or details.
  - Other dealerships' cars on a broker's desk are listed by car, without naming the dealership.
  - The broker's own page says dealerships and execs see these figures. So do `/privacy` and `/terms`.

## What each person sees

| Who | Page | What |
|---|---|---|
| Broker | `/app/broker/analytics` | Their desk: visits, sources, cars shown and opened, taps, enquiries, sold, what buyers open there, best cars |
| Dealership | `/app/dealer/analytics` | All their cars: the same report, plus value sold, brokers, sales execs (car views, enquiries, sold, time to first contact) and where the period's enquiries are now |
| Exec | `/app/exec/analytics` | Traffic on the cars they listed; the enquiries assigned to them (as on their Leads page) |
| Dealership, exec | `/app/{dealer,exec}/brokers` | Carrying your cars (figures for their cars only) or All brokers (whole desks; search, province, tier, sort) |
| Dealership, exec | `/app/{dealer,exec}/broker?desk=` | One broker's report: Whole desk or Your cars on it, and Place cars on this desk (paid listings) when the broker takes them |

The paid listings desk picker links to each desk's analytics.

## How counting works

- **Each person counts once a day** for each thing (a car shown, opened, WhatsApp tapped…), and once a day per desk,
  dealership or exec for visits. Totals add up over any period and refreshing can't inflate them.
- **Visits are not the tier's visitors.** Tiers count different people over 90 days (`desk_visitors`); someone who comes on
  three days is one visitor and three visits. A broker's report in the dealer portal shows both.
- *Shown*: at least half the card on screen for a second. *Opened*: the car page. *Taps*: WhatsApp or Enquire. *Enquiries*
  and *Sold* come from `leads` (sold on the day it was closed), so they go back to the start. Traffic starts on the day
  0074 runs (`platform_config.analytics_since`); the page says so.
- *Confirmed by the buyer*: enquiries the buyer confirmed by email, without the broker's own; the count broker tiers use
  (0054). Shown next to all enquiries, because dealerships choose desks on these figures and raw enquiries can be inflated.
- **Not counted:** bots, anyone signed in to the portal (or whose browser has been), private sellers' cars, cars not for
  sale, a desk that doesn't carry the car.
- **Which desk:** the broker's link (`?ref=`) if valid, else the desk in the address. None: straight on SalesDesk.
- **Sources:** the first outside site that day. WhatsApp and most apps don't say where a visitor came from, so our own
  WhatsApp share links carry `via=whatsapp`; other links opened in an app count as "Direct, or a link in an app".
- **Comparisons** show only when the whole period before was counted (traffic) or came after the first enquiry (enquiries
  and sales). Under 10 before: the number, not a percentage.

## Data

- `analytics_daily`: totals per day, car and desk (with the dealership and exec at the time). `analytics_visits`: visits per
  day and source for desks, dealerships and execs. No personal information in either.
- `analytics_seen`: who was counted today, as a scrambled code that changes daily; deleted by the nightly job
  (`cron/reach-nightly.php`).
- The endpoint is `/api/cars/activity.php` (a name ad blockers leave alone), desk visits come with
  `/api/salesdesks/visit.php`. `assets/js/car-activity.js` is on every public page once 0074 has run.
- Local test, 27 Dec 2026: 316 000 daily rows; the busiest dealership's year in about half a second.

## Later

- When `analytics_daily` passes a few million rows: merge days older than two years into months.
