# Superadmin — decisions (Sep 2026)

## Model
- Superadmin is a flag on an admin account (`users.is_superadmin`), not a new role.
- User #13 (Sfiso) is the first superadmin, set by migration 0014.
- Until 0014 has run, every admin is treated as a superadmin, so nobody can be locked out.

## Superadmin only
- Admin accounts: invite, suspend, reinstate, remove, grant or revoke superadmin.
- Assignment: give dealerships and orgs to admins, hand over or share a whole portfolio, and assign unmanaged entities.
- Sees every dealership and org.
- Payout actions: approve, mark paid, mark failed, retry.
- Dashboard, Audit, Database, Migrations and Listing check.
- Adding or removing an entity's managing admins.
- **Plans (Nov 2026, 0019):** Admin → Plans (catalogue, prices, limits, MRR); a broker's plan and custom limits (Users → Edit → Plan & limits). See `plans-and-billing.md`.

## Admins (scoped to their dealerships and orgs)
- Their own dealerships, orgs and approvals.
- Users connected to them. Admin accounts never appear on the Users page.
- CIPC reviews for their own dealerships and orgs.
- Payouts: read-only.
- Content pages (blog, careers, newsletter, outreach) are still open to all admins. Not decided yet. (Most of these were removed in the Oct 2026 lean-up.)

## Users page (Oct 2026)
- Suspend / Reactivate tested and kept as the way to deactivate users.
- The list opens on **Current** (everyone except suspended). **Pending** and **Suspended** are separate views, so suspended accounts never show in the everyday list.
- Role chips, quick filters (email unverified, stuck in signup, joined this week), search and sort.
- Bulk actions (UA_BULK_ACTIONS in `includes/user_admin.php`):
  - Admins (scoped): Suspend, Reactivate.
  - Superadmins also: Activate, Activate + verify, Finish onboarding, Mark email verified / unverified, Resend verification code, Send password reset code (max 25 at a time), Clear lockout, Set custom car limit (Nov 2026), Export selected (step-up).
  - A confirmation shows how many users will change and how many will be skipped, with a dealer-cascade warning. Each user runs through the single-user function, and a `users.bulk_action` summary is audited.
- Fixed: `suspendDealer()` / `reinstateDealer()` wrote to `commissions.dealer_notes`, which isn't in the repo schema, so they crashed halfway through. They now skip that marker when the column is missing.

## Guardrails
- There must always be at least one active superadmin.
- No self-demotion, self-suspension or self-removal.
- An entity can't lose its only active manager.
- Admin sessions are re-checked against the database on every request.
- Step-up: an emailed code, valid for 15 minutes, for admin-account actions, payouts and the Database tool.
- Everything is audited. Removed admins are suspended, not deleted, so the audit log stays complete.

## Fixed along the way
- `/app/admin/database` had no access check.
- `payouts.php` crashed with "Cannot redeclare csrf_hidden_field".
- **Car limit consistency (Nov 2026):** the users list let scoped admins set a car limit while users-view treated it as superadmin-only. Car limits are now superadmin-only everywhere and stored as plan custom limits (0019).

## Open items
- `app/dealer/test-fetch.php` and `app/dealer/verify-deployment.php` are unauthenticated debug scripts and should be deleted from the server.
- Impersonation ("view as") is deferred.
- ~~Non-admin sessions aren't re-checked on each request.~~ Fixed 27 Dec 2026, see Suspensions.
- `reinstateDealer()` reactivates every paused car, including ones under a superadmin listing hold.
- User deletion (permanent delete for accounts with no history; erase personal data for the rest): proposed, not decided.

## Suspensions (safety release, 27 Dec 2026, 0075)
- Everyone signed in to the portal is checked against their account on every request (`includes/session.php`, one
  primary-key query): suspended, deleted or changed role means signed out at once. Portal pages go to the sign-in page with
  the reason, APIs answer 401, public pages open signed out. My SalesDesk (buyers) has its own cookie and isn't affected.
- Signing up again with a suspended account's email is refused; it used to make the account active again.
- Suspending a principal also takes the dealership offline (`dealers.is_active = 0`, `dealers.suspended_at`), so cars its
  team resumes or an importer adds stay out of buyers' sight. Its sales execs can still sign in.
- Coming back (reinstated, or an admin-managed dealership brought online) switches on only the cars that were live. Cars
  paused before are marked `cars.kept_paused_at`; SalesDesk holds and cars paused with their exec (`exec_paused_at`) also
  stay off. One place for the rule: `includes/dealer_offline.php`. The message says how many stay paused.
- Dealerships already suspended when 0075 runs have no record of which cars were paused before: all come back except
  holds and cars of execs who aren't working there.
- **A suspended broker's desk goes offline (Sfiso, 27 Dec 2026, 0076, `includes/desk_offline.php`)** and comes back when
  they are reactivated (`salesdesks.suspended_at`; a desk that was off for another reason stays off). While it's offline:
  - the desk page is the normal 404; a link the broker shared to a car opens that car on SalesDesk;
  - enquiries through their links, codes or already open pages are SalesDesk's, with no broker commission;
  - client locks wait for them (`client-locks.md`), and their leads and commission so far aren't touched;
  - paid listings waiting for their answer are released (credit back); running ones end and their unused days are
    credited back (0077, `paid-distribution.md`, "Unused days"). They don't come back with the desk.
  A new list or link that names a car's desk must join `salesdesks` with `is_active = 1`.
