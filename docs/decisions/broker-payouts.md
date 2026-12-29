# Paying brokers, and their encrypted bank details

Built 28 Dec 2026 (migration 0083) at Sfiso's request: "banking encryption and turning on paying brokers".
Code: `includes/bank_accounts.php`, `includes/payouts.php`, `includes/push_earnings.php`. Pages: Admin → Payouts,
`/app/admin/payout-setup`, `/app/admin/payout-pay`, broker Earnings. (Money coming in: `manual-payments.md`.)

## What was wrong before

- Brokers' account numbers were stored as plain text, though the privacy policy says they're encrypted.
- "Mark paid" was off until a server setting and a command-line script were run, and no page showed a full account number,
  so an EFT couldn't be made.
- An approved commission whose broker had no bank account dropped off Payouts for good.

## How it works

1. **Turn it on once** (superadmin, emailed code): Payouts → Turn on paying brokers. It makes a key on the server, encrypts
   every saved account (each read back before the plain number goes) and opens the Pay buttons.
2. **Approve** a commission. The payout is scheduled into the broker's own account. No account yet: the broker is asked for
   one, and the payout is scheduled by itself when they save it.
3. **Pay** opens once the dealership has paid SalesDesk's invoice (that's in the terms: a commission is payable then). The
   Pay page shows the amount, full account number, branch code and the broker's BR number, each with a copy button.
4. **Mark as paid** after sending the EFT. The broker gets an email. A returned EFT: Mark failed, then Retry.

Listing fees work the same, scheduled on the 1st from R500 (`paid-distribution.md`).

## Rules

- Four-eyes is unchanged, and someone who may not pay a payout can't see its bank details either.
- A full account number shows only on the Pay page: superadmins, after the emailed code, every view audited
  (`payout.bank_viewed`). Everywhere else, the last 4 digits.
- A changed account: the broker is emailed, waiting payouts move to it, and the Pay page warns for 14 days. A payout is
  recorded against the account that was on the Pay page when it was paid.
- Once encryption is on, a number is never saved in plain text. If the key is missing or wrong, saving and paying stop.

## The key

- `includes/bank-key.config.php`, server only, in `.gitignore`. Never in git, the database, an email or a page.
  `BANK_ENCRYPTION_KEY` in the environment works when there's no file.
- `platform_config.bank_key_check` is a fingerprint, so a missing or swapped key is noticed.
- The file is read as text, never `include`d: opcache can serve the previous file for a few seconds, and numbers would be
  encrypted with a key that's gone (found in testing).
- A copy belongs in a password manager (Payouts reminds until that's confirmed). Lost for good: "Start again with a new
  key", and every broker adds their account again.
- AES-256-GCM, tied to the broker's user id: a number copied to another broker's row can't be read.
- `bank_accounts.encryption_version`: 0 plain, 1 the format of 0006 (never used), 2 encrypted, 9 unreadable.
  `account_number` keeps `****` and the last 4 digits.

Database backups made before turning it on still hold plain numbers: delete the old ones.
