# Editing a car after it's listed

**Status: built 30 Nov 2026 on `claude/edit-car`, migration `0032_lead_commission_lock.sql`.** Decided by Sfiso on
30 Nov 2026. Code: `includes/car_listing.php`, `app/dealer/car-edit.php` (exec: `app/exec/car-edit.php`).

Before this there was no way to change a car once it was listed: only pause, resume and mark as sold. Price and
commission changes are common, so dealers had to delete and re-list, which loses the car's web address and its leads.

## Decided

| Question | Decision |
|---|---|
| What happens to open leads when commission changes | **Locked on the lead.** A broker earns the commission that was showing when the buyer enquired. Editing a car changes the commission for new enquiries only. |
| Imported cars (website, CSV, Motus, Westvaal) | **The stock feed owns price, vehicle details, specs and photos.** They're shown read-only on the edit page ("make those changes at the source"), because the next refresh would overwrite them. Commission, features and network-only stay editable. **Refreshes never overwrite commission** (all four importers). |

Rules that follow from the existing model (not new decisions):

- **Who can edit:** the dealership edits any of its cars: the principal, an admin with write access in the dealer
  workspace (operator / delegate), the business owner in group mode. A **sales exec** edits only the cars they listed
  (the same scope as their Pause / Resume). **Viewers** can't edit: no Edit link, and the page sends them back.
- **Network-only** on the edit page: same rule as List a car, only the principal / business owner on a Pro or Enterprise
  business. Execs don't see it.
- **Sold cars can't be edited.** A SalesDesk **hold** stays in place; the page says editing doesn't release it.
- **The web address (slug) never changes on edit**: brokers have shared it.
- **Brokers with the car on their desk get an in-app notice** when the commission amount changes (up or down), saying
  buyers who already enquired keep theirs. No email.
- Every edit is audited as `car.edited` (only the fields that changed; photos as a count, features as ids). Admin edits
  carry the `_workspace` stamp.

## How it works

**Commission lock (0032):** `leads.locked_commission_type`, `locked_commission_value`, `locked_price`.
- Set when a lead is submitted (`sdLockLeadCommission()` in `api/leads/submit.php`), from the car as it is then.
- The migration backfills every open lead (not closed, not lost) from its car as it is when 0032 runs.
- Closing a lead (`app/dealer/leads.php`) and the close preview read `sdLeadCommissionSql()`: the locked values, falling
  back to the car for leads without them (before 0032, or a lost lead reopened). A percentage network bonus is worked out
  from the locked price too.
- Before 0032 runs, everything behaves as before (closing reads the car) and the edit page says so where it matters.

**Edit page** (`/app/dealer/car-edit?id=N`, `/app/exec/car-edit?id=N`): one form, sections in this order: Details,
Broker commission, Photos (pick the cover, tick to remove, add more), Specs and condition (folded, optional), Features.
"Save changes" saves everything at once and goes back to Cars. It opens from the car card's ⋯ menu ("Edit car") or the
car's title.

**One car form:** the fields and the checks are shared with List a car: `views/partials/cars/fields-details.php`,
`fields-specs.php`, `fields-features.php`, `fields-commission.php`, and `sdCarParseDetails()`, `sdCarParseSpecs()`,
`sdCarParseCommission()`, `sdCarSaveUploads()`, `sdCarFieldOptions()`. Change a field once and both pages follow.
A dropdown keeps a current value that isn't in its list (e.g. make "VW", body "Hatch" from an import or an older car),
so saving never blanks it.

**Imported car** = `cars.source_platform` is anything but `manual`. The server ignores posted details and photos for
these, so a hand-crafted request can't change them either.

## Open

- The open importer branches (`claude/project-thread-*`, `claude/import-hub`) still have the CSV importer writing
  commission on refresh. When they're merged, keep the change from this branch (commission set once, on first import).
- Optional: show brokers the locked commission per open lead on their Leads page (today they see it once the deal
  closes, on Earnings).
- Dealer analytics pipeline values use the car's current commission. Fine for an estimate; revisit if it matters.
