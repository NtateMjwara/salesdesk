# Sold cars leave brokers' desks too — files (30 Nov 2026)

Upload each file to the same path on the server. No migration, no setup.

| File | Change |
|---|---|
| `app/broker/inventory.php` | My desk no longer lists sold cars (or counts them in "My desk · N" and the slot counter) |
| `includes/plan_grace.php` | The broker's paused-cars section and its count skip sold cars |
| `includes/org_membership.php` | Business network roster and Find brokers: "cars on desk" skips sold cars |
| `includes/admin_scope.php` | Admin network lists: "cars on desk" skips sold cars |
| `includes/user_admin.php` | Admin user page: "Cars on desk" skips sold cars |
| `docs/decision-log.md` | The decision (not needed on the server) |
