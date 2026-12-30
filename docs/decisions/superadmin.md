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

## A dealership's status and its principal (29 Dec 2026, 0084)
Asked for by Sfiso: activate and deactivate a dealership, apart from online / offline, and remove, reassign and install its
principal. Everything is on one tab, Admin → Dealerships → (dealership) → **Status & principal**
(`views/partials/admin/dealer-status-panel.php`).
- **Two switches, four words** (`sdDealerState()`, shown with `sdDealerStatePill()` everywhere in admin):

  | Status | Buyers see it | Its people can work in it |
  |---|---|---|
  | Online | yes | yes |
  | Offline | no | yes |
  | Principal suspended | no | its sales execs, not the principal |
  | Deactivated | no | nobody, SalesDesk staff included |

- **Online / offline** (`adminSetDealerOnline()`): managing admins on dealerships SalesDesk runs, superadmins on all of them.
  Until this release a dealership with a principal couldn't be brought online from its page at all: one that was offline
  when it got its principal stayed offline. Refused while deactivated, and while the principal is suspended.
- **Deactivate / activate** (superadmins, `includes/dealer_status.php`): `dealers.deactivated_at`, optional reason, no code
  needed. Its cars come off (`sdDealerCarsOff()`), its offers on private cars end, and its people get a page saying so
  (`views/dealer-stopped.php`, `exec_guard.php`); no reminders go to them. Nothing is deleted, importers keep its stock up
  to date, and **the plan and invoices don't change** (Business tab). Activating puts it back as it was, online or offline
  (`deactivated_was_online`). Paid listings end like for any car taken off sale, without credit back.
- **Principal** (superadmins, with a code, `includes/dealer_principal.php`): **install**, **replace**, **move** to another
  dealership, **remove**. A review page lists what will happen first; if something changed meanwhile, it's shown again
  instead of done (`sdPrincipalKey()`). The person needs an active dealer account, or gets one by email.
  - The outgoing principal keeps their account but can't open the dealership from that moment; their open leads go back to
    the dealership (or the SalesDesk team), access they gave SalesDesk staff ends, and owning the business passes to the
    replacement, or to nobody.
  - Cars, team, leads, plan, invoices and commission stay with the dealership. No principal means SalesDesk runs it.
  - Both people, and the managing admins, are told; everything is in the audit log.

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
