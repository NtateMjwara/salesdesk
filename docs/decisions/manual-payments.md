# Payments by EFT, account numbers and the new dealer prices

**Decided by Sfiso and built 28 Dec 2026 (0079, 0080).** No payment company has accepted SalesDesk yet, so customers pay
by EFT and a superadmin records the money. Wins over `payments-stitch.md` and `plans-and-billing.md` where they differ.

## Decided (Sfiso, 28 Dec 2026)
- Payments are processed by hand, through invoices. **Every account has an account number**, used as the reference.
- **Pro R10 000 a month = 10 000 listing credits** (R5 000 worth; SalesDesk keeps R5 000). **Elite R20 000 a month =
  20 000 listing credits** (R10 000 worth; SalesDesk keeps R10 000). "100 and 200 Silver and Gold desks" is what the
  credits can buy ("as much as"), **not a cap**. A credit stays R0.50; exec seats (15 / 30) and top-up fees (20% / 10%)
  didn't change.
- **SalesDesk's bank account is built in as the default**, and superadmins can change it in the portal.

## How it works
- **Account numbers** (`billing_accounts`): two letters and seven digits, like `DL4827153`. DL = a dealership's business,
  SE = sales exec, BR = broker. The digits are random and the last is a check digit, so a mistyped number is caught. They
  never change. Buyers have none. One number covers the plan, top-ups and commission invoices. A broker's is the reference
  SalesDesk puts on payouts to them (prefilled in Admin → Payouts).
- **A plan starts the day the money arrives.** The Plan page's Upgrade button makes an invoice (an *order*:
  `starts_on_payment = 1`). Nothing is owed on it; it can be cancelled, and cancels itself 14 days after its due date.
  Renewals go out 7 days before the month ends, and are owed. Unpaid 7 days after the due date, the plan lapses and that
  invoice becomes an order again: paying it starts a full month that day.
- **Moving up** starts straight away on payment; the rest of the old month isn't refunded. **Moving down**: stop the
  bigger plan, then order the smaller one; paid early, it waits until the bigger one ends (`sdOrderWaitsUntil()`).
  A stopped plan can be carried on with until it ends (`sdPlanResume()`), nothing extra to pay.
- **Recording a payment** (Admin → Payments, superadmins, step-up code): debts before orders, oldest due date first,
  unless an invoice is named in the reference, matches to the cent, or is chosen. Extra money stays on the account and pays
  the next invoice. A short payment leaves the rest owing; an order never starts on part of its price. The same amount on
  the same account within 5 days asks first. The customer gets a receipt (email and notification).
- **Undo** a payment on the wrong account, with a reason. Not once it has started a plan or added credit, nor when it paid
  a commission invoice whose broker has been paid since.
- **Four-eyes**: money recorded by whoever closed a deal never pays that deal's commission invoice.
- **Bank statement**: upload the CSV from internet banking (up to 2 MB). Lines are matched by account number (or an
  invoice number, less sure); nothing is recorded until a superadmin confirms. A payment already recorded by hand is only
  ticked off. The same line is never added twice. The file isn't kept; "Not a customer" deletes a line's description, and
  lines nobody deals with are cleared after 90 days.
- **Listing credit per invoice** (`business_invoices.included_credits`): fixed when the invoice is issued, added once when
  it's paid. Card subscriptions from before keep their old price and old credits.
- **Commission invoices** are paid the same way. Recording one marks the dealership as having paid (Admin → Payouts); a
  platform sale that is approved is then settled.
- **Customers see** Payments (`/app/dealer/account`, `/app/exec/account`): number, what to pay, balance, bank details and a
  statement of account, printable at `/app/billing/statement`.
- **Online payment is off, not removed**: Admin → Payments → Banking details → Paying online. Off by default once 0079 has
  run. Card subscriptions already running carry on.

## Bank details
`includes/bank_details.php`. The built-in account is `includes/bank.config.php`, **on the server only**: the repository is
public, so the file is gitignored and `bank.config.example.php` is the template. Details saved in the portal
(`platform_config` `salesdesk_bank_*`) win. Changing them needs the step-up code, is audited, and every superadmin is told.
Invoices show the account in force when they're opened.

## Existing payers
0080 changes the plans only where they still have the old price. Invoices already issued keep their price and credits; the
new price starts with the next invoice. Its PHP step tells each paying business once, by notification and email.

## Code
`includes/account_payments.php` (accounts, payments, statement), `includes/bank_statement.php`, `includes/bank_details.php`,
`includes/invoicing.php` (orders), `includes/plan_credit.php`, `includes/payments_ui.php`, `assets/css/payments.css`,
`app/admin/payments*.php`, `app/admin/banking.php`. Daily: `cron/billing-daily.php`.

## Open
- [ ] Try the upload with a real Capitec Business CSV (built from common layouts, not from a real file).
- [ ] VAT: at these prices about 10–20 paying dealerships pass the R2.3 million a year that requires VAT registration.
      Check the threshold in force with an accountant; invoices have no VAT line today.
- [ ] `SD_LEGAL` has no company registration number, and its address differs from the one on the bank's letter.
