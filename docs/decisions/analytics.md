# Analytics (0074)

Decided by Sfiso, 27 Dec 2026. Built the same day. Code: `includes/analytics.php` (counting and reading),
`includes/analytics_ui.php` (the report), `includes/analytics_brokers.php` (brokers in the dealer and exec portal), `includes/analytics_admin.php` (admins, 0078).

## Decisions

- Brokers, dealerships and sales execs all have an **Analytics** page, over a **day, week, month, 90 days, 6 months, year or
  all time** (Day added by Sfiso, 29 Dec 2026).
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

| Admin | `/app/admin/analytics` and `-dealers`, `-dealer?id=`, `-brokers`, `-broker?desk=`, `-execs`, `-exec?id=` | See "Admin" below |

The paid listings desk picker links to each desk's analytics.

## Admin (28 Dec 2026, 0078)

Asked for by Sfiso, 28 Dec 2026 ("we need to go back to do the admin analytics screens as well"). The same report and
periods, as **Analytics** in the admin menu with four tabs: Overview, Dealerships, Brokers, Sales execs. Built with these
defaults, taken from the existing rules (not yet confirmed or changed by Sfiso):

- **Superadmins see all of SalesDesk. Other admins see the dealerships they manage** (`dealer_managers`), together and one by
  one, and their execs; an address for anyone else's sends them back to the list. Every admin sees every broker's desk, as
  every dealership does.
- **Superadmins only:** who joined (brokers, dealerships, execs, buyer accounts, private sellers' cars), money (commission,
  SalesDesk's fee on it, plans paid, listing credit bought and its fee), dealer groups (each importer's dealerships together)
  and the dealerships on a broker's desk. A broker's own earnings aren't shown on their report. Buyers are never named.
- **Visits to SalesDesk as a whole** are counted from the day 0078 runs (`platform_config.analytics_site_since`): each person
  once a day on any public page (`analytics_visits.scope = 'site'`, `sdAnSiteVisit()`). Another admin's Visits are their
  dealerships' own, so someone who looks at two dealerships' cars counts for both; the page says so.
- Money counts on the day it happened: commission when the sale was recorded, plans, invoices and credit when paid. Card
  plans come from `billing_events`; a Stitch first payment counts too, also in Admin → Plans "received in 30 days", which
  used to miss it.
- The all-of-SalesDesk figures are remembered for 5 minutes. Local test, 28 Dec 2026: 302 dealerships, 316 000 daily rows,
  all time in under a second.
- A dealership's page (Admin → Dealerships) and a broker's or exec's (Admin → Users) have an **Analytics** button.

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
- **Day** is today, with buttons to the day before and after (up to two years back). In the address a past day is its date
  (`?range=2026-12-28`), so links and lists keep it. Traffic is stored per day, not per hour, so there is no chart
  by hour. Today isn't over, so it shows yesterday's number, never a percentage.
- **The chart matches the timeframe** (Sfiso, 29 Dec 2026: "it should just correlate"): one bar is one timeframe. Day shows
  days (7 bars), Week weeks (5), Month months (5, of 30 days), 90 days (4), 6 months (4), Year years (3). The last bar, darker,
  is the number above it. All time is by calendar month (by year after three years). Up to 7 bars carry their number. A bar
  from before counting started says "–", not 0.
- **Comparisons** show only when the whole period before was counted (traffic) or came after the first enquiry (enquiries
  and sales). Under 10 before: the number, not a percentage.

## Data

- `analytics_daily`: totals per day, car and desk (with the dealership and exec at the time). `analytics_visits`: visits per
  day and source for desks, dealerships, execs and all of SalesDesk (0078). No personal information in either.
- `analytics_seen`: who was counted today, as a scrambled code that changes daily; deleted by the nightly job
  (`cron/reach-nightly.php`).
- The endpoint is `/api/cars/activity.php` (a name ad blockers leave alone), desk visits come with
  `/api/salesdesks/visit.php`. `assets/js/car-activity.js` is on every public page once 0074 has run.
- Local test, 27 Dec 2026: 316 000 daily rows; the busiest dealership's year in about half a second.

## Later

- When `analytics_daily` passes a few million rows: merge days older than two years into months.
