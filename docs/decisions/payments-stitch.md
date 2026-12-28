# Payments on Stitch (replacing PayFast)

**Since 28 Dec 2026 online payment is switched off** (no payment company has accepted SalesDesk yet): customers pay by EFT, see
`manual-payments.md`. Everything below is kept and comes back with Admin → Payments → Banking details → Paying online.

**Status: decided and built 1 Dec 2026 (0043). Rebuilt the same day for Stitch Express (branch `claude/stitch-express`)
once it was clear SalesDesk's Stitch account is a Stitch Express account. Tested locally against a stand-in that
follows the Express API spec (the workspace can't reach Stitch). Next: Sfiso uploads the files, presses Admin → Stitch →
"Connect to Stitch" and "Check connection", and makes a test payment; see Open items.**

## Decided (Sfiso, 1 Dec 2026)
- **Stitch replaces PayFast across the platform.**
- **Monthly plans** (broker Pro R99, Elite R199, Business Pro R3 000) are charged by Stitch automatically every month.
  On Stitch Express that means **card subscriptions** (Express has no debit orders), and only once Stitch has switched
  on recurring payments for the account (see Open items).
- **Customers already paying through PayFast stay on PayFast until their subscription ends.** New sign-ups use Stitch
  once card subscriptions are on. PayFast is removed when the last PayFast subscription has ended (Admin → Stitch shows
  how many are left).
- **Paid online through Stitch**, with **EFT still accepted**: push credit top-ups, Enterprise invoices, commission
  invoices.
- **Payouts to brokers**: Sfiso chose "Stitch sends payouts when a superadmin approves". **Stitch Express can't do this**:
  its only outgoing payment is a withdrawal of SalesDesk's balance to SalesDesk's own verified bank account. So payouts
  stay as before, EFT recorded in Admin → Payouts (four-eyes, step-up and bank encryption unchanged). Paying brokers
  through Stitch would need a Stitch account with disbursements (Stitch's enterprise API); Sfiso to decide whether to
  ask Stitch about that later.

## Why it was rebuilt (1 Dec 2026)
The first build used Stitch's enterprise GraphQL API (`secure.stitch.money` / `api.stitch.money`). On the server every
token request came back HTTP 403: the account is on **Stitch Express** (`express.stitch.money`), a separate REST API
with its own sign-in. Sfiso supplied the Express API spec (OpenAPI, Dec 2026) and the connection was rewritten against
it. The SalesDesk side (pages, tables, the 0043 migration, how payments and plans are applied) is unchanged; no new
migration.

## How it works

**Connection** (`includes/stitch.php`). Settings in `includes/stitch.config.php` (server only, gitignored; template
`stitch.config.example.php`), or env vars `STITCH_CLIENT_ID` / `STITCH_CLIENT_SECRET`. `STITCH_MODE` 'test' or 'live'
(a `test-` client is always test). `STITCH_SUBSCRIPTIONS` true moves new monthly sign-ups to Stitch.
Base `https://express.stitch.money`. Token: `POST /api/v1/token` with `{clientId, clientSecret, scope}`, valid 15
minutes, cached in `stitch_tokens` for 14. One token per job: payments (`client_paymentrequest`: payment links,
payments, webhook, redirect URLs, account) and subscriptions (`client_recurringpaymentconsentrequest`, which Stitch
switches on per account). A 401/403 with a cached token is retried once with a fresh one. Amounts are in cents.

**One-time set-up** (Admin → Stitch → **Connect to Stitch**, step-up code; safe to press again): registers the webhook
`https://salesdesk.co.za/api/billing/stitch-webhook` (`POST /api/v1/webhook`; Stitch returns the signing secret once,
saved in `stitch_webhooks`) and the return address `https://salesdesk.co.za/app/billing/stitch-return`
(`POST /api/v1/redirect-urls`, max 5 per account). If the webhook was already added in Stitch's dashboard, Stitch won't
show the secret again: paste it into the config as `STITCH_WEBHOOK_SECRET`.

**Webhooks** (`/api/billing/stitch-webhook`). Express sends one event, `payment.paid`, through Svix:
`{id (payment), status "PAID", amount, type LINK|SUBSCRIPTION|CONSENT|TERMINAL, linkId, subscriptionId, …}`. Following
Svix's receiver guidance: the signature is checked on the raw body before anything is decoded (constant-time compare,
5-minute timestamp window); a failed check gets **400**. Each Svix message is handled once (`stitch_events.svix_id`),
and money is also de-duplicated by Stitch's payment id. A verified payload is trusted, so the handler doesn't call
Stitch back and replies fast (Svix switches off endpoints that keep failing); only an unexpected error answers 500,
which Svix retries for about a day.

**Online payments** (`includes/stitch_payments.php`, `stitch_payments`).
- "Pay now" on the top-up, Enterprise and commission invoices (`views/partials/billing/pay-online.php`), on the Push
  credit pages, in the commission invoice email, and on the dealer's lead. POST `/app/billing/stitch-pay` checks the
  person may pay it (top-up: the account's contacts or the requester; invoice: the business's principal / owner;
  commission: a dealer with write access to that dealership; never SalesDesk staff), then creates a **payment link**
  (`POST /api/v1/payment-links`: amount, payerName, merchantReference = our reference, expires in 24 hours, payer email)
  and sends them to Stitch's page with `redirect_url` = the return address. Pressing Pay again within 30 minutes reuses
  the same link. The customer pays by whatever the Stitch account offers (card, Capitec Pay, …).
- The return address is registered exactly, so it carries no reference: the session remembers what the person just
  started (`$_SESSION['stitch_return']`). `/app/billing/stitch-return` asks Stitch (`GET /api/v1/payment-links/{id}`:
  PENDING / PAID / EXPIRED / CANCELLED). A paid link for the full amount is applied once (`applied_at` claim), by the
  webhook, the return page or the daily job, whichever comes first: the top-up's credit is added, the invoice is
  marked paid, or the commission is recorded as paid by the dealer (`commissions.dealer_paid_*`). Stitch treats PAID as
  final, so a payment for a link SalesDesk had already marked expired is still applied. A wrong amount, or a payment
  that can't be applied (e.g. the top-up was cancelled meanwhile), is flagged in Admin → Stitch and superadmins are told.
- **Commission invoices**: a broker's commission is still approved and paid out by superadmins as before; the dealer's
  payment is shown on Admin → Payouts. New page `/app/billing/commission?id=`: the printable commission invoice.

**Monthly plans** (`includes/stitch_billing.php`; the same `billing_checkouts` / `subscriptions` rows as PayFast,
provider 'stitch'). Only when `STITCH_SUBSCRIPTIONS` is true; otherwise new sign-ups stay on PayFast.
- Upgrade → `POST /api/v1/subscriptions`: `initialAmount` = the first month (charged when the customer saves their card),
  `amount` = the monthly price, `startDate` = the same day next month (the 28th at most), monthly `byMonthDay`,
  `merchantReference` = our checkout reference, payer name (max 20), email, payerId. `/app/billing/pay` sends them to
  Stitch's page; they come back to the return address.
- Express only sends `payment.paid`, so the rest is read back (`GET /api/v1/subscriptions`; there's no "get one"):
  - the return page, or the daily job, sees **AUTHORISED** → on the plan, paid through the first monthly date (+3 days'
    grace). A first payment that arrives before that also activates.
  - each `payment.paid` (type SUBSCRIPTION) → the first one is logged; later ones move paid-through a month on (+ grace);
    a wrong amount is rejected and superadmins are told.
  - daily: **FAILED_AND_WILL_RETRY** → past_due, the customer is told Stitch will try again; **FAILED** (Stitch retried
    daily for 3 days and stopped for good) → past_due and ending at the paid-through date, the customer is asked to
    subscribe again; **CANCELLED / EXPIRED** → runs to the paid-through date, then Free.
  - daily: subscription payments whose webhook never arrived are found in `GET /api/v1/payment` (last 3 days, matched on
    merchantReference) and counted; sign-ups not approved within 24 hours are dropped and cancelled at Stitch.
  - Each payment is logged in `billing_events` (provider 'stitch', `pf_payment_id` = Stitch's payment id), so Admin →
    Plans' figures include both providers and a payment is never counted twice.
- Cancel (the customer, or a superadmin in Admin) → `POST /api/v1/subscriptions/{id}/cancel`; the plan runs to its
  paid-through date. Lapse unchanged (`sdBillingLapse`).
- Not on Stitch: "update card". A customer who wants another card cancels and subscribes again.

**Payouts** (`includes/stitch_payouts.php`): no "Pay with Stitch" on Express; the file keeps Admin → Payouts working
without it. The 0043 payout columns (`provider`, `provider_ref`, `provider_status`, `provider_by`, push payouts'
'processing') stay for a future Stitch account with disbursements; the first (enterprise) version of the code is in git
(commit 824fdfb).

**Daily job** (Billing, 02:15): payment links still pending after 10 minutes are checked with Stitch (up to 100 a run;
Stitch allows 120 lookups a minute) and expired after 3 days; card subscriptions are reconciled as above.

**Admin → Stitch** (`/app/admin/stitch`, superadmins, under Money): settings, test / live, 0043, webhook secret, how
many PayFast subscribers are left; set-up steps; **Check connection** (reaching Stitch Express, signing in for payments
and for subscriptions, payment links readable, return address registered, webhook secret saved, which bank account
withdrawals go to, subscriptions readable; nothing is created or charged); **Connect to Stitch**; every online payment
and webhook with what was done, plus every request Stitch refused (a subscription or payment link that couldn't be started) with Stitch's own reason; a superadmin who hits a refusal also sees the reason on screen. Both buttons need the step-up code. Times on the page are South African time (`sdLocalTime()` in `includes/functions.php`, 1 Dec 2026;
the database stores the server's time, UTC).

## Open items
1. **Card subscriptions need Stitch.** Ask Stitch to enable recurring card payments (the
   `client_recurringpaymentconsentrequest` scope) for the account. When Check connection shows "Subscriptions" OK, add
   `define('STITCH_SUBSCRIPTIONS', true);` to `stitch.config.php`. Until then new monthly sign-ups go to PayFast.
2. **Confirm in test mode that the first month is charged when the card is saved.** The spec calls `initialAmount` "the
   initial payment amount" without saying when it's taken. The first test subscription should show a payment in Admin →
   Stitch → Webhooks straight away ("activated (first payment)"). If it doesn't, the first month is free and the start
   date needs changing.
3. **Return address on payment links.** The spec documents `?redirect_url=` (one of the registered URLs) for
   subscriptions and card consents; SalesDesk adds it to payment links too. If Stitch doesn't send the customer back
   after a test payment, the payment is still applied by the webhook; only the "thank you" page is skipped.
4. **Broker payouts through Stitch** aren't possible on Express. Sfiso to decide whether to ask Stitch about an account
   with disbursements.
5. Switching Pro → Elite while subscribed still means cancel, then subscribe (as with PayFast).
6. When the last PayFast subscription ends: remove `includes/payfast.config.php` and, later, the PayFast code.
7. The test client secret was shared in a chat on 1 Dec 2026: generate a new one before going live (generating a new
   secret stops the old one at once), and keep live credentials out of chats (only in `stitch.config.php` on the server).
8. Regulatory (paid-distribution open item): holding dealers' credit and paying brokers; confirm with Stitch.
