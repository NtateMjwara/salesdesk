# Sold cars leave the portal — files (30 Nov 2026)

Upload each file to the same path on the server. No migration, no setup.

| File | Change |
|---|---|
| `app/dealer/inventory.php` | Sold cars no longer listed or counted; no Sold tab; clearer message after Mark as sold |
| `app/exec/inventory.php` | Same for the exec's cars |
| `app/dealer/dashboard.php` | "Active listings" card no longer says "sold all time"; recent cars skip sold ones |
| `app/exec/dashboard.php` | "in total" count and recent cars skip sold ones |
| `views/partials/cars/car-grid.php` | Mark as sold confirmation says the car leaves SalesDesk and the Cars list |
| `docs/decision-log.md` | The decision (not needed on the server) |
