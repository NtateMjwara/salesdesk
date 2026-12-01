# Payments on Stitch (replacing PayFast)

**Status: decided and built 1 Dec 2026 (0043, branch `claude/stitch`). Tested locally against a stand-in for Stitch's
API (the workspace can't reach Stitch). Next: Sfiso sets up the test client on the server and runs
Admin → Stitch → "Check connection"; see Open items.**

## Decided (Sfiso, 1 Dec 2026)
- **Stitch replaces PayFast across the platform.**
- **Monthly plans** (broker Pro R99, Elite R199, Business Pro R3 000) use **Stitch's automatic collection**
  (Stitch Subscriptions: debit order or card, chosen by the customer on Stitch's page, collected every month).
- **Customers already paying through PayFast stay on PayFast until their subscription ends.** Every new sign-up uses
  Stitch once it's set up. PayFast is removed when the last PayFast subscription has ended (Admin → Stitch shows how
  many are left).
- **Payouts to brokers** (commission and push fees) are **sent by Stitch when a superadmin presses Pay**. Four-eyes, the
  step-up code and the bank-encryption gate are unchanged. Recording an EFT by hand stays as a backup.
- **Paid online through Stitch** (Pay by Bank, or card where the client has it), with **EFT still accepted**:
  push credit top-ups, Enterprise invoices, commission invoices.

## How it works

**Connection** (`includes/stitch.php`). Settings in `includes/stitch.config.php` (server only, gitignored; template
`stitch.config.example.php`), or env vars `STITCH_CLIENT_ID` / `STITCH_CLIENT_SECRET`. `STITCH_MODE` 'test' or 'live'
(a `test-` client is always test). Client tokens (OAuth client credentials at `https://secure.stitch.money/connect/token`)
are fetched per job, so one product not being switched on doesn't block the others: payments
(`client_paymentrequest`), payouts (`client_disbursement`), webhooks (`client_webhook_manage`), subscriptions
(`subscription:plan subscription:collection`). Tokens are cached in `stitch_tokens` until a minute before they expire.
One GraphQL endpoint, `https://api.stitch.money/graphql`, for test and live.

**Webhooks** (`/api/billing/stitch-webhook`). Stitch sends them through Svix. Every request's signature (svix-id,
svix-timestamp, svix-signature; HMAC-SHA256 with the `whsec_` secret) and timestamp (10 minutes either way) are checked
before anything is read; anything else gets 401. Each Svix message is handled once (`stitch_events.svix_id`). 5xx means
"try again" (Svix retries). The secret is saved by Admin → Stitch → "Connect webhooks" (`stitch_webhooks`), or set as
`STITCH_WEBHOOK_SECRET` in the config.

**Online payments** (`includes/stitch_payments.php`, `stitch_payments`).
- "Pay now" on the top-up, Enterprise and commission invoices (`views/partials/billing/pay-online.php`), on the Push
  credit pages (a new top-up goes straight to payment; open invoices have "Pay … now"), in the commission invoice email,
  and on the dealer's lead ("Invoice · pay R…"). POST `/app/billing/stitch-pay` checks the person may pay it (top-up:
  the account's contacts or the requester; invoice: the business's principal / owner; commission: a dealer with write
  access to that dealership; never SalesDesk staff), then creates a payment request for exactly what's owed
  (externalReference = ours, payerReference "SalesDesk", beneficiaryReference = the invoice number) and sends them to
  Stitch. Pressing Pay again within 30 minutes reuses the same request.
- Back at `/app/billing/stitch-return?ref=` SalesDesk **asks Stitch** for the state (never trusting the query string).
  The same check runs on every `payment` webhook and in the daily job. A completed payment for the full amount is
  applied once (`applied_at` claim): the top-up's credit is added (`sdCreditTopupMarkPaid(…, 'stitch')`), the invoice
  is marked paid (`sdMarkInvoicePaid(…, 'stitch')`), or the commission is recorded as paid by the dealer
  (`commissions.dealer_paid_at / _reference / _via`). A payment that arrives but can't be applied (e.g. the top-up was
  cancelled meanwhile) is flagged in Admin → Stitch and superadmins are told.
- **Commission invoices**: a broker's commission is still approved and paid out by superadmins as before; the
  dealer's payment is shown on Admin → Payouts ("Dealer paid online"). A platform sale (no broker) is still settled by a
  superadmin, with the online reference filled in.
- New page `/app/billing/commission?id=`: the commission invoice the dealer is emailed, printable, with Pay now.

**Monthly plans** (`includes/stitch_billing.php`; the same `billing_checkouts` / `subscriptions` rows as PayFast,
provider 'stitch').
- Upgrade → a Stitch subscription plan for our plan and price (made once, `stitch_plans`; a price change makes a new
  one) → a subscription collection for the customer (contractReference = our checkout ref, collected monthly on today's
  day of the month, 99 = last day; payer details from their profile: a mobile number is required) →
  `/app/billing/pay` sends them to Stitch's approval page.
- Webhooks: approved → on the plan, paid-through 7 days ahead so the first collection can clear; each successful
  collection → paid-through a month on (+3 days' grace, as before); a failed collection → past_due (plan kept to the
  paid-through date); cancelled → runs to the paid-through date; expired before approval → checkout expired. A payment
  that arrives before the approval webhook still activates. A collection for the wrong amount is rejected. Each
  collection is logged in `billing_events` (provider 'stitch'), so Admin → Plans' figures include both providers.
- Cancel (the customer, or a superadmin in Admin) → Stitch cancels the collection; the plan runs to its paid-through
  date. Lapse unchanged (`sdBillingLapse`).
- `sdBillingAvailable()` / `sdBillingProvider()`: Stitch once it's set up and 0043 has run; until then PayFast, so
  deploying this before Stitch is configured never switches billing off.
- Not on Stitch: "update card". A customer who wants another account cancels and subscribes again.

**Payouts** (`includes/stitch_payouts.php`, `includes/payouts.php`).
- Admin → Payouts: "Pay with Stitch" on each scheduled commission and push fee payout (when Stitch is set up, bank
  encryption is on, and the broker's bank is one Stitch pays). A disbursement (DEFAULT, same day) from SalesDesk's float
  at Stitch, nonce = our payout + retry count (a resent request never pays twice); the payout goes to "processing"
  (`payouts.provider / provider_ref / provider_status / provider_by`; `push_payouts` the same, plus status
  'processing').
- Disbursement webhook / daily check: completed → paid exactly as an EFT recorded by hand (`sdCommissionPayoutPaid()`,
  `sdPushPayoutMarkPaid(…, 'stitch')`; the broker is told); error / cancelled → failed (broker asked to check their bank
  details; Retry as before); paused (float short) → superadmins told to top up the float; reversed after paying →
  superadmins told, sorted out by hand.
- The manual "Mark paid" / "Mark failed" steps moved, unchanged, into `includes/payouts.php` so both routes finish a
  payout the same way.

**Daily job** (Billing, 02:15): checks with Stitch on payments still pending after 10 minutes and payouts still
processing (a missed webhook), and expires payment requests older than 3 days.

**Admin → Stitch** (`/app/admin/stitch`, superadmins, under Money): settings found, test / live, 0043, webhooks,
how many PayFast subscribers are left; set-up steps; **Check connection** (a token per job, then every operation, type
and bank code SalesDesk uses looked up in Stitch's live schema, with the fields Stitch expects); **Connect webhooks**;
every online payment and webhook with what was done. Both buttons need the step-up code.

## Open items
1. **Confirm the Subscriptions operations.** Stitch's public docs give the fields but not the operation names, so
   `clientSubscriptionPlanCreate`, `clientSubscriptionCollectionCreate` and `clientSubscriptionCollectionCancel` (and
   their input type names) are best guesses, kept in one place (`SD_STITCH_GQL_*` in `includes/stitch_billing.php`).
   "Check connection" shows the real names and fields; a screenshot is enough to correct them. The same check confirms
   `clientWebhookAdd`'s input and the disbursement input types.
2. **Webhook payload shapes** for `collection` / `transaction` are read defensively (the collection id, contract
   reference and state are looked for anywhere in the payload). Watch Admin → Stitch → Webhooks during the first test
   subscription.
3. **Ask Stitch to**: switch on Pay by Bank, Subscriptions (DebiCheck / card) and Payouts for the client; allowlist the
   site's domain for redirects (test clients only allow localhost); set up and fund the float account for payouts.
4. **Banks**: the broker bank list maps to Stitch bank codes (`SD_STITCH_BANK_IDS`). The check flags any code Stitch
   doesn't accept; Mercantile, Old Mutual, SA Home Loans and Ubank are the ones to watch. "Other" is always paid by EFT.
5. Switching Pro → Elite while subscribed still means cancel, then subscribe (as with PayFast).
6. When the last PayFast subscription ends: remove `includes/payfast.config.php` and, later, the PayFast code.
7. The test client secret was shared in a chat on 1 Dec 2026: regenerate it before going live, and keep live
   credentials out of chats (only in `stitch.config.php` on the server).
8. Regulatory (paid-distribution open item): holding dealers' credit and paying brokers; confirm with Stitch.
