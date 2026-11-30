# Edit a car — files and setup (branch `claude/edit-car`, 30 Nov 2026)

Upload each file to the same path on the server (paths are from the site root, next to `index.php`).

## New files

| File | What it is |
|---|---|
| `app/dealer/car-edit.php` | The Edit car page (dealer portal; also serves execs) |
| `app/exec/car-edit.php` | The exec's address for the same page |
| `includes/car_listing.php` | Shared car form logic: choice lists, checks, photo upload, saving an edit, commission lock |
| `views/partials/cars/fields-details.php` | Car form fields: Details |
| `views/partials/cars/fields-specs.php` | Car form fields: Specs and condition |
| `views/partials/cars/fields-features.php` | Car form fields: Features |
| `views/partials/cars/fields-commission.php` | Car form fields: Commission |
| `assets/css/car-edit.css` | Edit car page styles |
| `db/0032_lead_commission_lock.sql` | Migration: each lead keeps the commission from when the buyer enquired |
| `docs/decisions/car-editing.md` | The decisions and how it works |

## Changed files

| File | Change |
|---|---|
| `app/dealer/car-upload.php` | List a car now uses the shared fields and checks (no change for users) |
| `app/dealer/inventory.php` | "Edit car" in each car's ⋯ menu, and the title opens it |
| `app/exec/inventory.php` | Same, for the exec's own cars |
| `views/partials/cars/car-grid.php` | The Edit car link |
| `assets/css/cars.css` | Clickable car title |
| `assets/js/car-upload.js` | Commission preview follows the price field on Edit car |
| `includes/app_nav.php` | "Cars" stays highlighted on Edit car |
| `app/dealer/leads.php` | Closing a lead pays the commission locked on the lead |
| `api/leads/submit.php` | A new enquiry locks the car's commission and price |
| `includes/importers/WebsiteImporter.php` | Refreshes no longer overwrite commission |
| `includes/importers/CsvImporter.php` | Re-imports no longer overwrite commission |
| `includes/migrations.php` | Registers 0032 in Database updates |
| `.gitignore` | Keeps uploads and logs out of Git (not needed on the server) |
| `CLAUDE.md`, `docs/README.md`, `docs/architecture.md`, `docs/decision-log.md`, `docs/open-items.md` | Docs (not needed on the server) |

## On the server

1. Upload the files above.
2. **Admin → Database updates** → run **0032** (safe to run more than once). It locks every open lead to its car's
   commission and price as they are at that moment.
3. Nothing else: no new cron job, no settings.

Order doesn't matter: before 0032 runs, closing a lead works exactly as before.
