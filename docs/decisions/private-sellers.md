# Private sellers (phases 1, 2 and 3)

Phase 2 (0072, 25 Dec 2026) is described in [Phase 2](#phase-2-still-for-sale-figures-and-dealership-offers) below,
phase 3 (0073, 27 Dec 2026) in [Phase 3](#phase-3-messages-counter-offers-lower-the-price-sold-checklist-trade-ins).

**Decided and built:** 23 December 2026 (Sfiso: "Build it as shown"; approved mockup "SalesDesk private sellers,
phase 1"). Migration **0071**. Branch `claude/private-sellers`. Builds on buyer accounts
(`docs/decisions/buyer-accounts.md`): a private seller is a buyer account that lists a car.

## What Sfiso decided

- **One "Selling a car" door.** The Sign in page's tabs are **Buying a car / Selling a car** (Sfiso: "Whether the user
  is a private seller, broker, sales exec, or dealership, they sell a car").
  - Selling a car = the password sign-in as before, plus "Selling your own car? Email me a code instead".
  - "Create a selling account" shows four cards: **Private seller, Broker, Sales executive, Dealership**.
  - Private seller: sign up with an emailed code, give a mobile number once, then list the car.
  - The other three go to today's registration wizard with the role already chosen (`/auth/register?role=`).
  - The Brokers and Dealerships homepages' sign-up buttons open their card (`?as=sell&new=1&pick=broker|dealer`).
- **Free, at most 2 cars at a time, no commission.** Private cars are never on broker desks or in the Marketplace.
- **Enquiries go through SalesDesk.** The seller sees the buyer's name, phone and email in My SalesDesk and by email.
  The seller's number is never shown, and there's no WhatsApp button. An enquiry to a private seller is not a lead:
  no broker, no commission, no client lock.
- **Trust:**
  - **email, not SMS** (Sfiso, 23 Dec 2026: "We are not going to use SMS as yet, use emails for private sellers as
    well"): the seller's email address is confirmed by the code they sign in with, and the car page says "Email
    address confirmed". The mobile number is still asked for once, unchecked, for SalesDesk to call the seller about a
    car; buyers never see it;
  - **SalesDesk checks every car** before it goes live (Admin → Private cars: Approve, or Turn down with a reason the
    seller is told), with a warning when the registration number was listed before;
  - the registration number is required and never shown;
  - cars carry a "Private seller" label;
  - the car page warns: "Never pay a deposit before you've seen the car and its papers. Meet somewhere public, check
    that the registration papers match the seller's ID, and pay only by bank transfer once you're sure."
- **Search:** private cars are in the main results, with a **Sold by** filter (All / Dealerships / Private sellers)
  and no boost.
- **Phase 2:** built 25 Dec 2026 (see below). Paid boosts are left for a later phase.

## How it works

- **Storage.** A private car is an ordinary `cars` row (`source_platform = 'private'`, commission 0, used, no VAT),
  so search, the car page, saved cars and compare all work. It hangs off a hidden `dealers` row per seller
  (`company_name 'Private seller'`, `dealers.private_account_id` set, no user), whose address holds the seller's town
  and province. `private_listings` holds the registration number, finance status and the check
  (`pending → live / declined → sold / removed`); `private_enquiries` holds buyers' enquiries.
- **Car status follows the check:** `paused` while being checked or turned down, `active` once approved, `sold` when
  the seller marks it sold. Editing a live car sends it back to be checked.
- **Your details** (once, before the first car): first name if missing, and a South African mobile number
  (`sdPrivatePhoneSave()`, no code). The email address is already confirmed by the sign-in code. Admin → Private cars
  shows the number as a tap-to-call link.
- **List your car** (`/account/sell/`): four steps (the car, photos, about the car, check and send). Photos are shrunk
  in the browser to 1 600 px before upload; 4 to 12 photos. The registration number is checked against the seller's
  other open cars.
- **My SalesDesk → My cars:** each car with its state (Being checked, Live, Not live with the reason, Sold), Edit, Mark
  as sold, Remove, and its enquiries (name, Call, Email). A buyer's enquiries tab shows "Sent to a private seller".
- **Car page:** "Sold by" with the deposit warning, "{Name}, a private seller in {town}", "Email address confirmed", "Car checked by SalesDesk"; the enquiry box "Ask {Name} about this car" posts to
  `/api/private/enquire` (one enquiry per car per phone a day, 5 a minute per IP). No dealer stats, no related cars
  from the "dealer", no VAT line. Only the platform URL works; the desk URL 404s.
- **Admin → Private cars** (superadmins; count of cars waiting in the menu): To check / Live / Turned down / Sold or
  removed, search by car, town, seller or registration number. Each car shows its photos and what to look at: the
  registration number listed before by a private seller, a dealership listing the same make, model and year within
  1 000 km (photos may be copied), the seller's confirmed email address, the seller's other cars, scam words in the description
  ("deposit", "overseas" …), and a price far below similar cars. Approve, or Turn down / Take down with a reason that
  is emailed word for word.
- **Kept out of:** the Marketplace and adding to a desk (`sdMarketplaceNetworkSql()`, `sdBrokerMayListCar()`), the
  weekly broker stock email, the lead API, the dealerships directory and its search, Admin → Dealerships, and the
  commission fields of the trade search API.
- **POPIA:** the registration number and buyers' details on enquiries are cleared when the car is sold or removed;
  buyers' details on a car that stays listed are cleared after the enquiry retention period; a car turned down and
  not changed is removed after 90 days; deleting the account removes its cars (weekly POPIA job,
  `sdPrivatePrune()`). The privacy policy (`#selling`) and terms (`#private`) say so.

## Files

`db/0071_private_sellers.sql`, `includes/private_sellers.php`,
`account/sell/index.php`, `views/partials/account-my-cars.php`, `api/private/enquire.php`,
`app/admin/private-cars.php`, `assets/js/sell.js`, `assets/js/private-enquiry.js`, `assets/css/sell.css`,
`assets/css/private-cars.css`; changes in `auth/login.php`, `account/index.php`, the car page, the cars page, the
vehicle card and filter fields.

## Open items

- **SMS** (later, Sfiso's call): confirming the seller's mobile by SMS was built and then taken out before release.
  Adding it back needs an SMS provider (e.g. BulkSMS), a code table and a "Mobile number confirmed" line.
- **Boosts** (later phases, Sfiso 25 Dec 2026): paid boosts for private cars.
- **Fees on dealership offers** (Sfiso: "Nothing for now"): none. Brokers stay out of private cars until the money
  rules are reworked (Sfiso: "We have a lot of work to do on the money rules").
- Sellers can't reply in the portal; they call or email the buyer.

## Phase 2: still for sale, figures and dealership offers

**Decided and built:** 25 December 2026 (Sfiso: "Build it as shown"; approved mockup "SalesDesk private sellers,
phase 2"). Migration **0072**. Branch `claude/private-sellers-2`. Logic in `includes/private_offers.php`.

### What Sfiso decided

1. **Every dealership** can make offers (principals, workspace admins with write access, and verified sales execs).
2. **No fee** for now, on either side.
3. **Seller details on accepted offers** are cleared 30 days after the outcome.
4. **Brokers stay out** of private cars for now (money rules are being reworked).
5. **No boosts** yet.
6. **Still-for-sale check and seller figures:** yes.

### How it works

- **How do you want to sell it?** Last step of List your car: *Buyers and dealership offers* (the default), *Buyers
  only*, or *Dealership offers only*. An offers-only car is never shown to buyers (its `cars.status` stays `paused`,
  so it's on no public page, desk or sitemap); `private_listings.audience` = `both` / `buyers` / `offers`.
- **Still for sale?** Every 14 days after the car went live or was last confirmed, the daily job emails the seller
  with three one-click links (`/account/sell/still?t=…&a=yes|sold|remove`, no sign-in, valid 7 days, used once) and
  My cars shows the same question. "Yes" works on the click; "Sold" and "Take it off" ask once more with a button, so
  a mail scanner opening links can't take a car down. No answer in 7 days: the car is **hidden** (status `hidden`,
  off SalesDesk, nothing deleted, the seller is emailed) until they say it's still for sale; hidden for 60 days, it's
  removed. Hidden and reserved cars count towards the 2-car limit.
- **Figures** on each car in My cars: views in the last 14 days, saves, enquiries, dealership offers (made in the last
  14 days, or accepted), and for offers-only cars the dealerships that looked. A car buyers see that has had 50+ views
  in 14 days, no enquiries, and been live a week shows a hint with the middle price of similar cars.
- **Private cars** in the portal (`/app/dealer/private-cars`, `/app/exec/private-cars`, one partial
  `views/partials/private-dealer.php`; "Buy → Private cars" in the menu, badged with cars in the dealership's
  province nobody there has opened): *Near you* (the dealership's province by default; filters province, make,
  price), *Offers sent* (90 days), *Accepted*. A car shows its photos, details, town, asking price, similar cars'
  middle price, service history and finance, **never the seller**. Opening a car records that the dealership looked.
- **Offers:** an amount (R1 000 up to the asking price), standing 1, 3 or 7 days (3 by default), an optional note.
  One open offer per dealership per car; it can only be raised. The seller is emailed each offer and raise.
- **The seller accepts or declines** in My cars (Accept asks first). Accepting copies the seller's first name, mobile
  and registration number onto that offer for the dealership, shows the seller the dealership's name and street
  address, puts the car on `reserved` (off SalesDesk), ends the other offers (their dealerships are told) and emails
  and notifies the dealership.
- **Outcome:** the dealership marks *We bought it* (the car is sold) or *It fell through* (it goes back on SalesDesk);
  the seller can do the same (Sold to them / It fell through). 14 days after acceptance the still-for-sale question
  asks the seller whether it sold. An accepted offer with no outcome has the seller's details cleared after 90 days.
- **Daily email** to each active dealership's principal: up to 10 new private cars in its province (each car once),
  switched off on the Private cars page.
- **Daily job:** `cron/private-sellers-daily.php` (09:20, `private_daily` in Admin → Scheduled jobs): ends offers that
  ran out, hides cars with no answer, asks the question, sends the dealership email. The weekly POPIA clean-up
  (`sdPrivatePrune()` → `sdPrivateOffersPrune()`) removes cars hidden 60 days and clears seller details on offers.
- **Admin → Private cars** shows Hidden / Offer accepted, how the seller sells it and the offers. Taking a car down ends
  its open offers.
- Privacy policy (`#selling`, retention table) and terms (`#private`) updated; `SD_LEGAL_UPDATED` 25 Dec 2026.

### Files (phase 2)

`db/0072_private_sellers_2.sql`, `includes/private_offers.php`, `cron/private-sellers-daily.php`,
`account/sell/still.php`, `app/dealer/private-cars.php`, `app/exec/private-cars.php`,
`views/partials/private-dealer.php`; changes in `includes/private_sellers.php`, `includes/cron.php`,
`includes/migrations.php`, `includes/app_nav.php`, `views/layout-app.php`, `account/index.php`,
`account/sell/index.php`, `views/partials/account-my-cars.php`, `app/admin/private-cars.php`, `privacy.php`,
`terms.php`, `includes/legal.php`, `assets/css/account.css`, `assets/css/sell.css`, `assets/css/private-cars.css`,
`assets/js/sell.js`.

## Phase 3: messages, counter-offers, lower the price, sold checklist, trade-ins

**Decided and built:** 27 December 2026 (Sfiso: "Build it as shown"; approved mockup "SalesDesk private sellers,
phase 3"). Migration **0073**. Branch `claude/private-sellers-3`.

### What Sfiso decided

1. **Messages: "Only once shared".** Buyers and sellers talk in SalesDesk. Neither sees the other's number until they
   press "Share my number with …" (one way: sharing yours doesn't show you theirs).
2. **Counter-offers: yes.** One counter per offer.
3. **Trade-in: "48Hr before other dealerships see it".**
4. **Agreement of sale: skipped** ("we are not getting involved that far"). The sold checklist is a guide, not legal
   advice.
5. **Seller checks (ID / papers badge): left out.**
6. **Boosts: left out for now.** Still no fees, no brokers, no SMS.

### How it works

- **Messages** (`includes/private_messages.php`, `views/partials/private-thread.php`).
  - Only a buyer signed in to My SalesDesk can message. Not signed in, "Message the seller" opens the sign-up sheet.
  - One conversation per buyer per car (`private_threads`, `private_messages`). The seller can't message their own car.
  - The buyer reads them in **My SalesDesk → Messages**; the seller inside each car's card in **My cars** (buyers on
    the left, the open conversation on the right; on a phone, one then the other).
  - Email: the other side gets one email when a message arrives and nothing was waiting unread for them.
  - Messages mentioning deposits, couriers, payment links, "release fees" and similar are flagged ("check this"), and
    both sides see a warning. Limits: 30 messages an hour per account, 10 new conversations a day per buyer.
  - When the car comes off SalesDesk, its conversations close and shared numbers are cleared; they're deleted 30 days
    later, or after 12 months with no message (daily job). The system note "X shared their number" never holds the
    number.
  - The old enquiry form (name, phone, email to the seller) shows only before 0073; old enquiries stay in My cars.
  - Seller figures count buyers who messaged with the old enquiries ("buyers messaged").
- **Reports** (`private_reports`). "Report this car" on the car page and in the conversation (buyer); "Report this
  buyer" in the conversation (seller). Reasons: scam, wrong details or photos, already sold (buyer), rude or spam
  (seller), something else. Superadmins are notified; **Admin → Private cars → Reports** shows the report and the
  reported conversation (only that one), with "Close the conversation" and "Mark done" with a note. Nobody is told who
  reported them. A report's text is cleared 12 months after it's handled.
- **Counter-offers** (`sdPrivateCounterOffer()`, `sdPrivateAcceptCounter()` in `includes/private_offers.php`).
  - The seller presses **Counter** on an open offer and types "I'd take R …" (more than the offer, up to the asking
    price). The offer then stands at least another day.
  - The dealership sees "Counter-offer: R …" (Near you and Offers sent) and either **Accept R …** (works like the
    seller accepting: details shared, car reserved, other offers end; the seller is emailed) or **makes a new offer**
    (more than its old one, less than the counter). No second counter: the seller accepts or declines the new offer.
- **Lower the price** (`sdPrivateLowerPrice()` in `includes/private_tools.php`). On a live car, in My cars: only a lower
  price (at least half the current one), no new check. The form shows who will be told and the middle price of similar
  cars. Signed-in buyers who saved the car and confirmed car alerts it now matches are emailed (at most once a week per
  car, at most 100 emails). Buyers see "was R …" on the car page for 30 days. A higher price still goes through Edit.
- **Sold checklist.** On a sold car in My cars, five ticks (change of ownership within 21 days; settlement letter;
  money cleared; keys and papers; insurance), saved as you tick. "x of 5 done. This list is a guide, not legal advice."
- **Trade-ins.**
  - After an enquiry on a dealership's car, the success box asks "Got a car to trade in?" → "Get offers for my car" →
    `/account/sell/?trade={lead}`. The link works for the browser that enquired, or the account with that email, for
    30 days.
  - The car is listed with the List your car form (it needs the gearbox, province and town for dealerships), set to
    dealership offers only. It needs a buyer account, is checked by SalesDesk and counts towards the 2 cars.
  - From SalesDesk's approval, **only the enquired dealership sees it for 48 hours** (`first_look_until`), whatever its
    province; the principal is notified and emailed, and so is the person working the lead (notification). The
    dealer sees "Trade-in from your lead · only you, N h left" with a link to the lead. Then every dealership can make
    offers, and it goes in the daily email.
  - My SalesDesk → Enquiries shows "Trade in a car" on recent dealership enquiries.

### Files (phase 3)

- `db/0073_private_sellers_3.sql`, `includes/migrations.php`
- `includes/private_messages.php` (new), `includes/private_tools.php` (new), `includes/private_offers.php`,
  `includes/private_sellers.php`, `includes/legal.php`
- `account/index.php`, `account/sell/index.php`, `views/partials/account-messages.php` (new),
  `views/partials/private-thread.php` (new), `views/partials/account-my-cars.php`, `views/partials/private-dealer.php`
- `cars-for-sale/car-detail/index.php`, `api/leads/submit.php`, `app/admin/private-cars.php`
- `assets/js/account-talk.js` (new), `assets/js/car-detail.js`, `assets/css/account.css`, `assets/css/sell.css`,
  `assets/css/car-detail.css`, `assets/css/private-cars.css`
- `privacy.php`, `terms.php`

### Open items (phase 3)

- The mockup's trade-in form was shorter (make and model, year, km, price, registration, photos). The build uses the
  full List your car form because dealerships need the gearbox and the town. It could be trimmed later.
- Messages are text only (no photos).

