# Private sellers (phase 1)

**Decided and built:** 23 December 2026 (Sfiso: "Build it as shown"; approved mockup "SalesDesk private sellers,
phase 1"). Migration **0071**. Branch `claude/private-sellers`. Builds on buyer accounts
(`docs/decisions/buyer-accounts.md`): a private seller is a buyer account that lists a car.

## What Sfiso decided

- **One "Selling a car" door.** The Sign in page's tabs are **Buying a car / Selling a car** (Sfiso: "Whether the user
  is a private seller, broker, sales exec, or dealership, they sell a car").
  - Selling a car = the password sign-in as before, plus "Selling your own car? Email me a code instead".
  - "Create a selling account" shows four cards: **Private seller, Broker, Sales executive, Dealership**.
  - Private seller: sign up with an emailed code, confirm the mobile by SMS, then list the car.
  - The other three go to today's registration wizard with the role already chosen (`/auth/register?role=`).
  - The Brokers and Dealerships homepages' sign-up buttons open their card (`?as=sell&new=1&pick=broker|dealer`).
- **Free, at most 2 cars at a time, no commission.** Private cars are never on broker desks or in the Marketplace.
- **Enquiries go through SalesDesk.** The seller sees the buyer's name, phone and email in My SalesDesk and by email.
  The seller's number is never shown, and there's no WhatsApp button. An enquiry to a private seller is not a lead:
  no broker, no commission, no client lock.
- **Trust:**
  - the mobile number is confirmed once by SMS (without an SMS provider it's saved unconfirmed, and admin checks it);
  - **SalesDesk checks every car** before it goes live (Admin → Private cars: Approve, or Turn down with a reason the
    seller is told), with a warning when the registration number was listed before;
  - the registration number is required and never shown;
  - cars carry a "Private seller" label;
  - the car page warns: "Never pay a deposit before you've seen the car and its papers. Meet somewhere public, check
    that the registration papers match the seller's ID, and pay only by bank transfer once you're sure."
- **Search:** private cars are in the main results, with a **Sold by** filter (All / Dealerships / Private sellers)
  and no boost.
- **Phase 2 (later):** offers from dealerships, paid boosts.

## How it works

- **Storage.** A private car is an ordinary `cars` row (`source_platform = 'private'`, commission 0, used, no VAT),
  so search, the car page, saved cars and compare all work. It hangs off a hidden `dealers` row per seller
  (`company_name 'Private seller'`, `dealers.private_account_id` set, no user), whose address holds the seller's town
  and province. `private_listings` holds the registration number, finance status and the check
  (`pending → live / declined → sold / removed`); `private_enquiries` holds buyers' enquiries.
- **Car status follows the check:** `paused` while being checked or turned down, `active` once approved, `sold` when
  the seller marks it sold. Editing a live car sends it back to be checked.
- **Mobile check** (`includes/sms.php`): BulkSMS when `includes/sms.config.php` holds a token; a 6-digit code, 10
  minutes, 5 tries, 3 sends an hour. With no provider, the number is saved unconfirmed and Admin → Private cars
  says so. `SD_SMS_PROVIDER = 'log'` writes the SMS to the PHP error log (local testing only).
- **List your car** (`/account/sell/`): four steps (the car, photos, about the car, check and send). Photos are shrunk
  in the browser to 1 600 px before upload; 4 to 12 photos. The registration number is checked against the seller's
  other open cars.
- **My SalesDesk → My cars:** each car with its state (Being checked, Live, Not live with the reason, Sold), Edit, Mark
  as sold, Remove, and its enquiries (name, Call, Email). A buyer's enquiries tab shows "Sent to a private seller".
- **Car page:** "Sold by" with the deposit warning, "{Name}, a private seller in {town}", "Mobile number confirmed"
  (only if it is), "Car checked by SalesDesk"; the enquiry box "Ask {Name} about this car" posts to
  `/api/private/enquire` (one enquiry per car per phone a day, 5 a minute per IP). No dealer stats, no related cars
  from the "dealer", no VAT line. Only the platform URL works; the desk URL 404s.
- **Admin → Private cars** (superadmins; count of cars waiting in the menu): To check / Live / Turned down / Sold or
  removed, search by car, town, seller or registration number. Each car shows its photos and what to look at: the
  registration number listed before by a private seller, a dealership listing the same make, model and year within
  1 000 km (photos may be copied), mobile confirmed or not, the seller's other cars, scam words in the description
  ("deposit", "overseas" …), and a price far below similar cars. Approve, or Turn down / Take down with a reason that
  is emailed word for word. SMS settings: send a test SMS.
- **Kept out of:** the Marketplace and adding to a desk (`sdMarketplaceNetworkSql()`, `sdBrokerMayListCar()`), the
  weekly broker stock email, the lead API, the dealerships directory and its search, Admin → Dealerships, and the
  commission fields of the trade search API.
- **POPIA:** the registration number and buyers' details on enquiries are cleared when the car is sold or removed;
  buyers' details on a car that stays listed are cleared after the enquiry retention period; a car turned down and
  not changed is removed after 90 days; deleting the account removes its cars (weekly POPIA job,
  `sdPrivatePrune()`). The privacy policy (`#selling`) and terms (`#private`) say so.

## Files

`db/0071_private_sellers.sql`, `includes/private_sellers.php`, `includes/sms.php`, `includes/sms.config.example.php`,
`account/sell/index.php`, `views/partials/account-my-cars.php`, `api/private/enquire.php`,
`app/admin/private-cars.php`, `assets/js/sell.js`, `assets/js/private-enquiry.js`, `assets/css/sell.css`,
`assets/css/private-cars.css`; changes in `auth/login.php`, `account/index.php`, the car page, the cars page, the
vehicle card and filter fields.

## Open items

- **SMS provider:** until `includes/sms.config.php` is on the server with a BulkSMS token, mobile numbers are saved
  unconfirmed and the car page doesn't say "Mobile number confirmed".
- **Phase 2:** dealership offers on private cars, paid boosts (Sfiso's call on pricing).
- Sellers can't reply in the portal; they call or email the buyer.
