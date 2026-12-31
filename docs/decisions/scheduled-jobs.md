# Running the scheduled jobs by hand (31 Dec 2026)

Status: built, on branch `claude/modest-lamport-73nomp`. No migration.

## Why

On 31 Dec 2026 every Motus photo stopped showing. Imported photos stay on the dealer groups' servers, and some links run
out: Motus has one signed token for all its photos (ours ran out on 31 Dec 2026 at 10:45 SA time; the new one is valid to
31 Dec 2027), Rola and Super Group sign each photo for about 30 days. The nightly stock jobs renew them, but the server
hadn't been starting those jobs for about a week. Sfiso pressed Run now on Motus and the other groups and every photo came
back, so the jobs work: the server's schedule is the problem.

**Decided by Sfiso (31 Dec 2026):** keep it simple. While the server's schedule doesn't work, he runs the jobs by hand once a
day, with **one button for stock and one for everything else**. A separate hourly photo job was built and taken out again
(it needed the same schedule).

## How it works

Admin → Scheduled jobs → **Run today's jobs** (superadmins, with the usual security code; one code covers both buttons for 15
minutes). Code: `includes/cron_groups.php`, `cron/run-group.php`.

- **Run stock jobs:** the 13 dealer group jobs, up to three at a time (each waits on a different group's website). Rola, Super
  Group and Motus start first, because their photo links run out.
- **Run everything else:** the other 12 jobs, one after another. Best after 08:00, when the morning emails may go out.
- It runs in the background; the page can be closed. The page shows how many are done and which are running.
- **Only what's due runs.** A daily job that finished since 19:00 last night is done for today. Hourly and 15-minute jobs run on
  each press unless they ran within that time. The POPIA clean-up runs once a week, listing fee payouts once a month, the
  brokers' stock email on Mondays from 07:00.
- **Safe to press again:** a second press while it's busy does nothing. After an interruption it runs only what's left.
- One job failing doesn't stop the others; it's named on the page and tried again on the next press.
- If the server can't start a background process, the page does the work itself after answering, one job at a time.

Also:

- The dashboard shows "Run today's jobs" under Needs you when jobs are waiting, and names jobs that failed or were stopped. Both
  stay quiet when the server's schedule works.
- A job the server ended part-way shows "Stopped before finishing" (it used to show "Running on schedule"), with PHP's reason in
  its log when there is one.
- A car photo that doesn't load shows "Photo coming soon" (`assets/js/photo-fallback.js`), on public and portal pages.

## Limits of running by hand

- Jobs meant to run every 15 minutes or every hour run only when the button is pressed: lead alerts and follow-up reminders,
  paid listing renewals, scheduled announcements, viewing reminders. Pressing "Run everything else" more than once a day helps.
- Announcement emails go out 80 per press (at most once an hour), the Monday broker email 150 per press.
- On Mondays the broker email waits while stock is importing: press "Run everything else" again once stock is done.

## Open

- [ ] Find out why the server isn't starting jobs (hosting control panel → Cron Jobs). `php cron/run-group.php stock` and
      `… other` can also be crontab lines, so two lines could replace all 25.
- A new job must be added to a group in `SD_CRON_GROUPS`, or neither button runs it.
