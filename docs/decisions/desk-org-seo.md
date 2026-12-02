# Desk organisations & SEO — decisions (Sep 2026)

> **Retired (Sfiso, 2 Dec 2026): the public organisation layer is gone.** An organisation is now a dealership's
> business account (plan, billing, broker network, VIP perks, lead attribution), not something buyers browse.
> Removed from public pages:
> - the homepage "Desk organisations" section;
> - the organisation cards and the "Independent brokers" tile on /desks/;
> - the hubs (/desks/{org-slug}/ and /desks/independent/ now 301 to /desks/; `desks/org.php` deleted);
> - sitemap-orgs.xml (410 Gone);
> - the organisation in desk and car titles, meta descriptions, breadcrumbs and JSON-LD (`memberOf`);
> - the organisation and VIP network tags on desks and the organisation badge on desk cards and car pages;
> - the "Network page" links in the broker and dealer portals and the admin Business panel.
>
> Why: since September an organisation means a dealership with a broker network. Desk titles such as "Desk | Dealership"
> implied the broker represents that dealership (any broker lists any dealer's cars), the hubs listed brokers rather than
> cars, and they showed publicly which brokers work with which dealer.
>
> Unchanged: networks in the portal (apply / invite / approve, network-only stock, network bonus, business dashboard,
> announcements), lead org attribution (`leads.organization_id`), and the org slug (kept internally).
>
> The VIP network badge (perk 4b) went too: the pricing page and the broker how-it-works page no longer list it.
>
> The rules below are history, except attribution (unchanged), flat URLs, merit-based ordering on /desks/, platform
> car pages being noindex when a desk carries the car, and "My SalesDesk" desks being noindex.

> **Note (Nov 2026):** "desk organisations" are now **business networks** (see `plans-and-billing.md`). The attribution,
> URL, title, directory and noindex rules below still apply. The org hubs at `/desks/{org-slug}/` now show business
> networks, and a hub 404s until it has a verified broker with an active desk.

## Decided
- Attribution is unchanged. The lead goes to the desk slug in the URL, or to a valid ?ref=. Last click wins, and leads.organization_id is snapshotted when the lead is submitted. The org is presentation only.
- Desks own their organic traffic. Desk car pages are self-canonical, and desks compete for rankings themselves.
- Desk and car URLs stay flat (/{desk}/ and /cars-for-sale/{desk}/{car}/). The org never appears in a URL.
- Title pattern: "Desk | Org | SalesDesk", or "Desk | Independent Car Broker | SalesDesk". Suffixes are dropped from the right when the title runs past about 60 characters (70 on car pages, which read "Car — Price | Desk | Org | SalesDesk").
- /desks/ is the organisation directory (org cards plus an independent tile) above the full broker list. Hubs are at /desks/{org-slug}/ and /desks/independent/. Hubs list desks, not cars.
- Hub and directory ordering is neutral and merit-based: live cars, then views, then desk id.
- A platform car page (/cars-for-sale/car/{slug}/) is noindex whenever any live desk carries that car.
- Desks still named "My SalesDesk" are noindex and left out of sitemap-desks.xml.
- Org slugs "independent", "org" and "index" are reserved.
- OEM naming is flexible: partner with the brand, or give the org a similar name.

## Deferred
- Keeping a buyer tied to one desk across a visit. For now, if the buyer lands on Desk A and then enquires through Desk B, Desk B gets the lead.
- Replacing "first-listed desk" linking on /cars-for-sale/ and in sitemap-cars.
- Keeping old org slugs working after a rename. Renaming an org currently changes its slug (admin_scope.php), which breaks the old hub URL. This needs a slug-history table plus 301 redirects. (Since 2a, a single-dealership business's slug is fixed once real. Check whether Enterprise renames still change it.)

## Implemented in
includes/desk-seo.php, includes/desk-directory.php, views/partials/desk-card.php, desks/index.php, desks/org.php, broker/index.php, cars-for-sale/car-detail/index.php, includes/structured-data.php, sitemap/orgs.php, .htaccess
