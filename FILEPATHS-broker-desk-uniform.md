# Broker portal: My desk matches the Marketplace — files (30 Nov 2026)

Upload each file to the same path on the server. No migration, no setup.

| File | Change |
|---|---|
| `app/broker/inventory.php` | My desk gets the Marketplace's filters, sort and 12-per-page pages; both tabs use one card |
| `views/partials/broker/car-card.php` | **New.** The shared car card for the Marketplace and My desk |
| `.htaccess` | Old share links (`/c/{car}/?ref=…`, which returned "page not found") now open the car, and the broker still gets the lead |
| `docs/decision-log.md` | The decision (not needed on the server) |
