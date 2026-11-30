# Public desks: phone alignment and counts — files (30 Nov 2026)

Upload each file to the same path on the server. No migration, no setup.

| File | Change |
|---|---|
| `broker/index.php` | Desk storefront: "Cars on this desk" counts only the cars shown (no sold or paused); views no longer multiplied; CSS loads with a content hash |
| `assets/css/desks.css` | Phone layout of the desk storefront hero (avatar, tags, buttons, stats) |
| `assets/css/browse.css` | Phone layout of the results toolbar (Filters / Sort / count) on desks and Cars for sale |
| `desks/index.php` | Content-hash CSS; the "up to three brands" line updated (that rule is gone) |
| `desks/org.php` | Content-hash CSS |
| `.htaccess` | **Network hub pages** (`/desks/{business}/`, `/desks/independent/`) had no route and showed "page not found" on the live site; now they open |
| `docs/…` | Notes (not needed on the server) |
