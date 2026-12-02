# Speed audit, priority 1 (branch `claude/perf-p1`, 2 Dec 2026)

Built on `claude/dealer-hiw`: upload that branch first. **No migration.**

## Upload (same paths from the site root)
| File | What changed |
|---|---|
| `includes/car_thumbs.php` | **New**: 640 px WebP card copies of hand-uploaded car photos (`sdCarThumbUrl()`, `sdMakeCarThumb()`, the backfill job) |
| `cron/car-thumbs.php` | **New**: the "Photo thumbnails" scheduled job (daily 03:50) |
| `includes/cron.php` | Registers the "Photo thumbnails" job |
| `includes/car_listing.php` | Each photo uploaded by hand gets its card copy straight away |
| `views/partials/vehicle-card.php` | Public car cards use the card copy |
| `views/partials/cars/car-grid.php` | Dealer and exec Inventory cards: card copy; first 4 photos load straight away, the rest lazily |
| `views/partials/broker/car-card.php` | Broker Marketplace and My desk cards: same |
| `views/partials/dealer-network-perks.php` | VIP perks car rows use the card copy |
| `app/broker/keep-cars.php` | "Keep which cars" rows use the card copy |
| `app/broker/inventory.php` | Passes each card's position (for the eager/lazy photos) |
| `includes/desk-directory.php` | Desk directory: card copies in the previews; listing and province counts cached (2 and 5 min; searches aren't cached) |
| `desks/index.php` | Desk directory stats strip cached (2 min) |
| `api/cars/search.php` | Count cached for a minute; `count_only=1`; **bug fix**: filtered searches returned no cars |
| `assets/js/browse.js`, `assets/js/home.js` | The "Show N cars" counter asks for the count only |
| `includes/entitlements.php` | Plans and limit overrides cached per request; `sdPrimeAccounts()` loads them for a whole list at once |
| `includes/org_membership.php` | Open networks list loads plans in one go |
| `includes/vip_network.php` | `sdNetworkPerkSummaries()`: perks for many businesses in 3 queries |
| `app/broker/networks.php` | Uses it (319 → 23 queries) |
| `includes/dealer_context.php` | `sdResolveAdminDealerAccessMany()`: admin access for a whole list at once |
| `app/admin/dealerships.php` | Uses it (198 → 21 queries) |
| `.htaccess` | **JavaScript is now compressed** (Apache sends it as `text/javascript`, which wasn't in the list: public.js went out at 42 KB instead of 12 KB); icons and the web manifest too |
| `CLAUDE.md`, `docs/architecture.md`, `docs/decision-log.md`, `docs/open-items.md` | The changes, your decisions, before/after numbers, P2 and P3 still to do |
| `FILEPATHS-perf-p1.md` | This file |

## Delete on the server
Nothing.

## After uploading
1. **Admin → Scheduled jobs → Photo thumbnails → Run now.** It makes card copies of photos uploaded before today, for
   about 50 seconds a run, and says how many are left; run it again until it says every photo has one. New uploads get
   theirs straight away. Optionally add its crontab line (shown on that page) so it catches any copy that failed.
2. Check `/uploads/cars/thumbs/` exists and holds `.webp` files, and that a car card on Cars for sale shows a photo
   whose address ends in `/thumbs/….webp` (right-click → open image). The car page still shows full photos.
3. If the job says "This server's PHP can't write WebP images", ask the host to enable WebP in GD; until then cards
   keep showing full photos, nothing breaks.
4. Check compression: `curl -sI -H 'Accept-Encoding: gzip' https://<your site>/assets/js/public.js` should show
   `Content-Encoding: gzip`. If it doesn't, the host compresses elsewhere (LiteSpeed or cPanel "Optimize Website");
   tell me what it shows.
5. Run PageSpeed Insights on the homepage, Cars for sale and a desk page and send me the numbers.
