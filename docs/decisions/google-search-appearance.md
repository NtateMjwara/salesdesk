# How SalesDesk appears in Google

**Status:** built 19 Dec 2026 on branch `claude/google-sitelinks` (Sfiso, from his mockup of the search result).

Google picks the site name, the title it shows and the sublinks ("sitelinks") itself. We can't set them directly; we
give it clear signals and it updates after it recrawls (usually days to a few weeks).

## What Sfiso wants Google to show

- Site name **Salesdesk**, homepage title **New & used cars for sale | South Africa**, description
  "We are building South Africa's largest automotive distribution network, transforming how people explore, discover
  and shop for cars."
- Sublinks: **New cars for sale**, **Used cars for sale**, **Vehicle finance**, **Dealerships**, **Contact**.

## What the site does for that

| Page | Title | Description |
|---|---|---|
| `/` | New & used cars for sale \| South Africa | We are building South Africa's largest automotive distribution network… |
| `/cars-for-sale/?condition=new` | New cars for sale \| South Africa | Explore the latest new car listings across South Africa. |
| `/cars-for-sale/?condition=used` | Used cars for sale \| South Africa | Find quality pre-owned vehicles from trusted dealers across South Africa. |
| `/cars-for-sale/?condition=demo` | Demo cars for sale \| South Africa | Nearly new demo cars with low mileage… |
| `/tools/finance-calculator/` | Vehicle finance calculator \| South Africa | Work out the monthly repayments on your next car… |
| `/dealerships/` | Dealerships \| South Africa | Browse South Africa's leading dealerships… |
| `/contact` | Contact \| Salesdesk | Get in touch with the Salesdesk team… |

- Titles have no live counts (a number that changes every day made Google rewrite them). The part before the first
  `|` is what Google usually uses as the sublink's name.
- The site name is "Salesdesk" in both the WebSite and Organization JSON-LD and in `og:site_name`.
- Sign-in and sign-up pages (`views/layout-auth.php`) are `noindex`, so "Create your account" drops out of results.
- The finance page's description says what it is (a repayment calculator), not "finance options": SalesDesk doesn't
  arrange finance.

## After uploading

1. Delete the files in `/sitemap/cache/` on the server so the sitemaps rebuild now (otherwise within 6 hours).
2. Google Search Console → URL inspection → Request indexing for the homepage and the five pages above.
3. Search Console → Sitemaps: resubmit `https://salesdesk.co.za/sitemap.xml`.

## Open items

- The address under the result shows `salesdesk.co.za` (our canonical host). Showing `www.salesdesk.co.za` would mean
  moving the whole site to www, which isn't worth the risk.
- Google can still choose other pages (e.g. Broker desks, How it works) as sublinks; there's no setting to remove one.
