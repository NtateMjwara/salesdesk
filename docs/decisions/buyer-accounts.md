# Buyer accounts: My SalesDesk

**Decided and built:** 23 December 2026 (Sfiso: "Build buyer accounts as shown, sellers later"; approved mockup
"SalesDesk buyer accounts"). Migration **0070**. Branch `claude/buyer-accounts`.

## What Sfiso decided

- **Buyers can open a free personal account.** Enquiring never needs one.
- **Lock at sign-up** (Sfiso: "Yes, lock at sign-up"). A buyer who signs up on a broker's desk, or through a
  broker's link, becomes that broker's client for 6 months, as if they had confirmed an enquiry there
  (`docs/decisions/client-locks.md`). The first broker keeps them. Signing up straight on SalesDesk locks nobody.
- Since 0081 (`broker-memory.md`) the broker who brought the buyer to SalesDesk comes first, on any page, the Sign in page
  included; "straight on SalesDesk" means nobody brought them.
- **The buyer is told at sign-up**, in the small print under the form: "You found this car through {desk}, so they
  become your broker: for 6 months, enquiries you make on SalesDesk go to them." ("You found us through {desk}" when
  they didn't start from a car.)
- **"Your broker" shows in My SalesDesk**, with a link back to their desk.
- **Enquiries show only the car, the dealership, the date and "Still for sale" / "Sold"**: never the dealership's
  notes, stages or who is working the lead.
- **Accounts unused for 24 months are deleted.**
- **Private sellers came next** (0071, `docs/decisions/private-sellers.md`): they use this same account, and the Sign
  in page's tabs became "Buying a car" / "Selling a car".

## How it works

- **No password.** The buyer types their email (first name optional) and gets a 6-digit code by email:
  - the code works for 15 minutes and allows 5 tries;
  - at most 3 codes per address per 15 minutes, and 10 per IP address per hour;
  - it works only in the browser that asked for it.
  - Sign-up and sign-in are the same step: a new email makes the account.
- **Staying signed in.** A browser stays signed in for 180 days from when it was last used, through its own cookie
  `SD_BUYER` (HttpOnly, SameSite=Lax). This is separate from the portal's 60-minute session. "Sign out on every
  device" ends them all.
- **Where to sign up or sign in:**
  - **Desk page:** a "Save cars and get alerts on any device" prompt with **Sign up free**.
  - **The heart:** a guest who saves a car still saves it to the browser as before. The sign-up sheet then opens,
    once a visit, headed "Keep your saved cars on every device".
  - **Saved cars** (`/account/wishlist/`): the same prompt.
  - **Header "Sign up"** on the Buyers audience goes to the account sign-up. The Brokers and Dealerships homepages keep
    the trade sign-up.
  - **Sign in page** has two tabs:
    - "Buying a car": the email code. It says that signing up here ties you to no broker.
    - "Selling a car" (called "Broker or dealership" until 0071): email and password as before, plus private sellers (`docs/decisions/private-sellers.md`).
    - The trade tab opens first when the visit is clearly about the portal: an error, a timeout, a portal page to go
      back to, or arriving from `/brokers` or `/dealers`.
- **On signing in:**
  - this browser's saved cars move into the account;
  - confirmed enquiries from the last 24 months and alerts made with the same email join the account;
  - a new account made on a desk starts the lock (audited as `client_lock.started`, via signup).
- **My SalesDesk** (`/account/`) has four tabs:
  - **Saved cars:** Enquire and Remove. A sold car stays, labelled, until removed.
  - **Alerts:** Pause / Start, Delete and New alert, up to 5. Alerts made while signed in are on at once, with no
    confirmation email.
  - **Enquiries:** as decided above.
  - **My details:**
    - first name and optional mobile, which fill in enquiries;
    - email address: changing it sends a code to the new address;
    - Sign out on every device;
    - Delete my account.
  - Sidebar: "Your broker", while a lock is active.
- **Enquiring while signed in:**
  - the car page form is filled in;
  - with the account's own email, the enquiry counts as confirmed straight away (no code) and shows in My SalesDesk;
  - confirming starts or extends the lock as usual.
  - A guest's enquiry confirmed by code also joins their account, if they have one.
- **Deleting an account** removes it, its devices and saved cars at once. Its alerts stop and lose their email
  address. Enquiries stay with the dealership, unlinked. A lock (hashes only) stays with the broker.
- **The weekly POPIA clean-up** (`popia_scrub`) deletes accounts unused for 24 months, old codes and signed-out
  devices.
- **Admin → Client locks** shows a sign-up lock as "Started when they signed up for a SalesDesk account on the
  broker's desk".
- **The privacy policy and terms say all this:** `/privacy` "Your SalesDesk account", "Staying with your broker" and
  the retention table; `/terms` §5.

## As built

- `db/0070_buyer_accounts.sql`:
  - new tables: `buyer_accounts`, `buyer_login_codes`, `buyer_sessions`, `buyer_saved_cars`;
  - `client_locks.started_via` ('lead' | 'signup') and `buyer_account_id`, and `started_lead_id` may now be empty;
  - `leads.buyer_account_id` and `car_requests.buyer_account_id`;
  - car requests gain the status `paused`.
- `includes/buyer_accounts.php`:
  - readiness: `sdBuyerAccountsReady()`;
  - signed-in state: `sdBuyerCurrent()` / `sdBuyerId()`;
  - codes: `sdBuyerCodeStart()` / `sdBuyerCodeVerify()`;
  - after sign-in: the merge and claim, and `sdBuyerLockAtSignup()`;
  - My SalesDesk: `sdBuyerBroker()`, `sdBuyerSavedCars()`, `sdBuyerAlert*()`, `sdBuyerEnquiries()`;
  - delete and clean-up: `sdBuyerDeleteAccount()`, `sdBuyerAccountsPrune()`.
- `api/account/code.php`: start and verify.
- `account/index.php` (My SalesDesk) and `account/sign-out.php`.
- `views/partials/buyer-signup.php` (the sheet), `assets/js/buyer-account.js`, `assets/css/buyer-account.css` (public
  bundle) and `account.css` §5.
- Saved cars follow the account through `includes/visitor.php` (`getWishlistCarIds()`, `toggleWishlist()`,
  `isCarWishlisted()`), so every heart on the site works the same signed in or not.
- Before the migration has run, nothing changes: no prompts, the old sign-in page, and saved cars stay on the device.

## Open items

- **Brokers aren't told when a buyer signs up on their desk.** They see "Your client" when that buyer enquires. A
  notification, or a count on the broker dashboard, would be Sfiso's call.
- **The Brokers page could promise it:** "Buyers who sign up on your desk stay yours for 6 months" (Sfiso's call;
  no figures).
