# Photo links: keeping imported cars' photos showing (0086, 31 Dec 2026)

Status: built, on branch `claude/modest-lamport-73nomp`. Sfiso asked for the cause of the broken Motus photos, then for a
more reliable way to fix this kind of problem.

## What happened

On 31 Dec 2026 every Motus photo on SalesDesk stopped showing (the photo counts stayed, because the addresses were still
saved). Imported photos stay on the dealer groups' own servers, and Motus's only open with a signed token in the address:
one token for the whole photo store, with an end date. The token on our listings ran out on **31 Dec 2026 at 10:45 SA
time**. Motus had put a new one on its site two days earlier (valid to 31 Dec 2027).

The nightly Motus job was already able to swap the token, and did when run locally. On the server it hadn't: judging by the
links on the public site, the Motus, Rola and Super Group jobs had last updated listings about a week before. Some Rola
and Super Group photos were broken for the same reason. **Why the jobs stopped on the server isn't known yet.** Nobody was
told, because Admin → Scheduled jobs called a job that was killed part-way every night "Running on schedule".

So three things were wrong: links depended on long jobs finishing, nobody checked photos, and nobody was told.

## Which photos can expire

| Group | Photo address | How it's renewed |
|---|---|---|
| Motus | one signed token for every photo, about a year | swapped on every listing at once |
| Rola, Super Group | each photo signed, about 30 days | the car's page is read again |
| All others | permanent | only break if the group moves or replaces a photo |

## How it works now

**1. A short hourly job** (`cron/photo-links-hourly.php`, job `photo_links`, `includes/photo_links.php`), at most about 7
minutes, separate from the stock jobs:

- **Renew:** Motus's token from 3 days before it ends (`SD_MS_TOKEN_DAYS`), Rola's and Super Group's links when they have
  run out or are about to. Uses newer links already in the nightly stock copy first, and only then reads the site.
- **Check:** opens the main photo of 15 cars per dealer group, going round all cars in turn, so a surprise shows within hours.
- **Repair:** a photo that doesn't open is renewed, or its car's page is read again first that night.
- **Tell:** superadmins get a notification and an email when at least 3 of a group's photos, and at least 30% of those
  checked, still don't open. At most once a day per group.

**2. Safety rules when changing links.** A new Motus token must open other cars' photos before it is put on listings. A site
that is down changes nothing. A listing never loses its photos because a link ran out. Renewing links doesn't touch a car's
"updated" time or commission.

**3. The nightly jobs still renew too.** Motus now renews photos first, before its long read, so a run that's cut short has
already done it. Rola and Super Group keep retrying a car whose page failed 5 times once its links have run out.

**4. Scheduled jobs that stop are noticed.** A run the server ended part-way shows "Stopped before finishing", with PHP's
reason when there is one. `sdCronWatchdog()` tells superadmins (notification and email, once a day) about any job that is
late, failed or stopped; the admin dashboard shows it under "Needs you". It runs from two jobs (lead alerts and photo links),
so it still works when one of them stops. If the server starts no jobs at all, only the dashboard shows it.

**5. In the browser,** a photo that still fails shows "Photo coming soon" instead of a broken picture
(`assets/js/photo-fallback.js`), on public and portal pages.

## Considered and not done

- **Copying every photo to our server:** permanent, but thousands of cars with up to 30 photos each is far too much
  storage for shared hosting, and photos would go stale. Copying only each car's main photo is possible later.

## For a new importer

If its photos are read from each car's page, add its source to `SD_PHOTO_REREAD` in `includes/photo_links.php` (Hatfield and
Alpine aren't there: their photos come with the nightly stock list). If its photo addresses carry an end date
(`sdPhotoLinkExpiry()` reads `se=` and `Expires=`), it also needs a renewal there.

## Open

- [ ] Go live: upload, run 0086, add the crontab line (`47 * * * *`), then Run now on "Photo links (hourly)".
- [ ] Find out why the nightly stock jobs stopped: Admin → Scheduled jobs → each job's last runs, then the host's limit on
      how long a cron job may run and how much memory it may use.
- [ ] The alert email hasn't been tested with real delivery (no mail server locally).
- [ ] BB (6 of 56 photos) and CMH (1 of 72) had a few photos that no longer open on the groups' own servers. The new check
      has those cars' pages read again.
