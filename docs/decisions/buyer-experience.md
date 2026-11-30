# Buyer experience plan (agreed 30 Nov 2026)

**Status: phases 1 (0033), 2 (no migration) and 3 (branch `claude/evaluate-connect`, 0035) built, 30 Nov 2026; phase 4 (Compare and Return) next.** The buyer-facing site (homepage, Cars for sale, car page, desks). The
mobile alignment pass in `public-ux-system.md` is done; this is what comes after it.

## Why

SalesDesk is a creation of defiance: to be considered by brands and dealerships it has to be **twice as good as the
incumbents** for a buyer, not level with them. "Twice as good" here means faster on a phone, understanding what South
Africans actually type, honest about price, and bringing the buyer back when the right car arrives.

## The five principles

Every buyer feature serves one of these; anything that serves none of them is secondary.

1. **Discover**: find relevant cars effortlessly.
2. **Evaluate**: decide whether a car is worth buying.
3. **Compare**: understand the alternatives.
4. **Connect**: reach the right person without unnecessary steps.
5. **Return**: pick the search up again without starting over.

## Decided (Sfiso, 30 Nov 2026)

- **Car photos stay where they are** (dealer and importer URLs, `/uploads/cars/`). No image hosting or CDN for now,
  for cost. Performance work around photos is limited to what the page controls: lazy loading, the right `sizes`,
  never loading more photos than are shown.
- **No licensed valuation data** (TransUnion, Lightstone) for now: SalesDesk is getting its foot in the door. Any price
  context comes from SalesDesk's own listings.
- **No trust signals or ratings** on the buyer site: brokers already do that job.
- **Compare** is in, and a buyer can **email the comparison** (to themselves or someone else).
- **Car requests**: a buyer states a price range and car type (plus optional make, model and province) and asks to
  be emailed when a matching car is listed.

## Phases

### 1. Foundations
- **One vehicle vocabulary.** Master lists of makes, models and body types (and their aliases: "VW" → Volkswagen,
  "Hatch" → Hatchback, "LDV/bakkie" → Bakkie), the M&M code where there is one. Every importer and the step form map
  onto it as cars come in; a one-off backfill cleans existing cars. Replaces the `sdMakeVariants()` patch. Search,
  similar cars, price context and Compare all depend on this, so it goes first.
  **Dependency:** the open importer branches (Motus, Westvaal, CSV changes, import hub: PRs #3–#7) touch the same
  code. They should be merged (or closed) before this starts.
- **Mobile performance audit.** Measure first (Lighthouse on a mid-range phone profile, on the homepage, Cars for sale,
  car page and a desk), then fix what the page controls. Known already: the full Font Awesome library loads from an
  outside CDN on every page and blocks the first paint; self-host only the icons used.

### 2. Discover
- **Search that understands buyers.** On top of the vocabulary: synonyms and slang ("bakkie", "double cab", "auto",
  "diesel bakkie under 300k"), typo tolerance, and suggestions that jump straight to a make, model or body type.
- **Separate buyer and professional journeys.** The buyer site is for buyers: no commission talk, no "Sell & earn"
  in the main buyer navigation. One clear "For brokers & dealers" entry leads to the professional pages, which keep
  their own navigation.

### 3. Evaluate and Connect
- **Price context from SalesDesk's own listings**, shown only when it's honest: a minimum number of genuinely
  comparable cars (same normalised model, close year and mileage), with the comparable cars visible so the buyer can
  see the basis. No label at all when there aren't enough.
- **A lighter enquiry.** Remember a returning buyer's details, WhatsApp as the primary action on phones, fewer
  required fields. Attribution (desk, `?ref=`) and POPIA consent stay exactly as they are.

### 4. Compare and Return
- **Compare up to 3 cars** side by side (from saved cars or a card's compare toggle), with a shareable link, and
  **email the comparison**.
- **Car requests** (point 5 above): price range + car type (+ optional make, model, province) + email, confirmed by a
  double opt-in email (POPIA), with an unsubscribe link in every mail. Matching runs when a car is listed or imported;
  emails go out as a short digest so a big import doesn't flood anyone. This also covers "a saved car dropped in
  price" later.
- Today's saved searches belong to an anonymous browser cookie and have no email; car requests are new, not an
  extension of them.

### Later
- Recommendations ("similar cars") once the vocabulary makes them accurate.
- Personalised browsing beyond recently viewed and saved cars.

## Phase 1 as built (30 Nov 2026)

**One vehicle vocabulary** (`includes/vehicle_vocab.php`, list in `includes/data/vehicle-vocabulary.php`, 0033).
- 72 makes with their other spellings (VW, Volkswagon, Merc, Mercedes Benz, Chev …) and the South African models of
  the main brands, plus the 12 body types List a car offers with their aliases (Hatch, Saloon, Double Cab, LDV …).
- Names are compared on a key that ignores case, spaces, hyphens and accents ("CX 5" = "CX-5", "Citroen" = "Citroën").
- A model is matched on the start of the model text, longest first: "Polo Vivo 1.4 Trendline" is model Polo Vivo,
  and "1.4 Trendline" moves to the front of the variant. BMW and Mercedes model codes are understood: "320i" is
  3 Series (variant "320i …"), "C200" is C-Class, "GLC 300d" is GLC.
- "Range Rover" as a make becomes Land Rover with "Range Rover …" as the model. It is no longer a make in List a car
  or the brand pickers; businesses that had it as a brand were switched to Land Rover by 0033.
- Nothing is ever refused. A name the list doesn't know is kept as written (tidied) and listed in
  **Admin → Vehicle names** (`/app/admin/vehicle-names`, superadmins), where one mapping (or "add as a new make /
  model") fixes every car with it and every future import. Mappings live in `vehicle_name_aliases`.
- Applied everywhere a car is written: all four importers (right before the car is saved, so Motus's detail-page
  check still compares the feed's own spelling; the website importer, which has no variant field, only gets the
  make tidied and exact model matches, so no words are lost), List a car and Edit car. The model field now suggests
  the chosen make's models. `sdCarMakes()` / `sdMakeVariants()` / the car form's make list all read the vocabulary.
- 0033's follow-up step tidies every existing car once (leaving `updated_at` alone) and reports what is still
  unrecognised. "Check all cars again" on the admin page re-runs it. A car's web address never changes.
- Not done: the M&M code (no source to map it from yet).

**Mobile speed.** The full Font Awesome kit from cdnjs (about 22 KB compressed CSS plus up to 300 KB of fonts, and a
connection to another server, on every page) is replaced by a self-hosted set of only the 194 icons the site uses:
`assets/css/icons.css` (about 4 KB compressed) and three cut-down fonts in `assets/fonts/icons/` (25 KB together).
Built by `includes/build/build-icons.py`; **a new icon must be added by re-running it** (see CLAUDE.md). Car photos
already lazy-load with fixed sizes; the page now also opens the connection to the first photos' host early
(`<link rel="preconnect">`). A Lighthouse run against the live site (before/after) is still to do: the local copy
can't load the real photo hosts, so it can't give honest numbers.

## Variant = trim only (30 Nov 2026)

Sfiso: a 2026 VW Polo Vivo 1.4 Trendline (5DR) is make Volkswagen, model Polo Vivo, variant **1.4 Trendline (5DR)**,
never "Polo Vivo 1.4 Trendline (5DR)"; a BMW 3 Series 320i M Sport Edition is variant **320i M Sport Edition**.
`sdVocabNormalise()` now removes the make (and its spellings) and the model (and its aliases) from the start of the
variant, whole words only, so a model code ("C200" for a C-Class, "320i" for a 3 Series) stays. A variant that
finishes a longer model moves into the model first ("Polo" + "Vivo 1.4" → Polo Vivo / 1.4; "Ranger" + "Raptor 3.0" →
Ranger Raptor / 3.0), except a trim that only starts like one ("i20" + "N Line" stays an i20). Existing cars:
Admin → Vehicle names → "Check all cars again" (or run 0033 again). Importers and the car form apply it on save.

## Phase 2 as built (30 Nov 2026)

**Search that understands buyers** (`includes/buyer_search.php`, on top of the vocabulary).
- Typed words become the ordinary filters: makes and models (also a model on its own: "hilux", "polo vivo", "x3"),
  body types and slang (bakkie, LDV, kombi, 7 seater, hatch), cabs (double cab, d/cab, single cab, king cab),
  4x4, automatic / manual (an automatic is any of Automatic, DSG, CVT, Semi-Automatic), fuel, new / demo / used,
  money ("under 300k", "R250 000", "between 150k and 250k", "1.2m"), years ("2018", "2015-2018", "after 2019",
  "2018+"), distance ("under 100 000 km"), places (provinces and the cities buyers name: jhb, pta, cape town,
  durban, pe, bloem …) and "cheap" / "low mileage" (sort order).
- Typos are fixed when one known word is close ("toyta" → Toyota, "deisel" → diesel, "corola" → Corolla), but
  never when the word as written finds cars ("gold" stays a colour). The page then says what it searched for.
- Words it doesn't know stay as text; every one must appear in the car's year, make, model, variant or colour
  ("raider", "320i", "white").
- On /cars-for-sale/ and a desk, a typed search redirects to the address with those filters (so the sidebar,
  chips, sharing and the back button all show it) and only leftover words in `q`. Search-only filters: `model`
  (only with its own make), `gearbox`, `drive=4x4` (four/all-wheel drive, or "4x4" in the car's name, since feeds
  often leave drivetrain empty), `cab`. Pages with them are `noindex`. The live counts (api/cars/search.php) read
  `q` the same way, so "Show 3 cars" matches the page.
- Suggestions (api/cars/suggest.php) come from the vocabulary with the number of cars on sale for each (only ones
  with cars), the make or model being typed ("toyota hi" → Toyota Hilux), and, once every word is understood, the
  whole search restated ("Diesel bakkies under R400 000 · 3 cars"). Placeholders show the kind of search that works.

**Separate buyer and professional journeys** (`views/layout-public.php`, `$navMode`).
- Buyer navigation: Buy a car (now with Find a SalesDesk), Finance & tools, and one quieter "For brokers &
  dealers" menu (brokers, dealerships, sales executives, pricing). "Sell & earn" and the orange "Sell your car"
  button are gone. The drawer has the same, with the pro links in one closed group; its footer offers only
  "Brokers & dealers: sign in" (buyers don't need an account).
- Pro pages (how it works for brokers / dealers / sales executives, pricing) set `$navMode = 'pro'`: plain links
  to those pages, "Browse cars", Sign in and "Join free". No car search or saved-cars heart.
- Dead links removed: `/sell/private/`, `/sell/dealer/`, `/tools/affordability|pre-approval|insurance|valuation|
  running-costs/` and `/account/saved-searches/` were in the menus but don't exist (404).
- Commission talk taken off buyer pages: the homepage trade cards are one quiet line ("Selling cars for a
  living?"), the footer blurb and trust badge, the desk directory's intro and broker band, and the desk page's
  "Commission-protected" tag and trust line. The desk page keeps "the dealer pays the commission — the price you
  see is the price you pay" (it tells the buyer they pay nothing extra). Car pages still show commission to
  signed-in trade accounts only.

## Phase 3 as built (30 Nov 2026)

Decided by Sfiso before building: WhatsApp enquiries are recorded as leads first and go to the **dealer or the sales
exec, never the broker**; price context shows a range plus **"Good price" only**; returning buyers' details are
remembered **on their own device only**.

**Price context** (`includes/price_context.php`), a "How the price compares" section on the car page (and a "Good price"
badge by the price when it applies).
- Similar = same make and model, a year either side, new against new (used and demo together), and for used cars
  mileage within 30% (at least 20 000 km either way). Needs at least 5 similar cars on sale, or nothing is shown.
- Shows where the price sits on a scale from the cheapest to the dearest similar car, the middle price, the 6 most
  similar cars (linked) and, in plain words, what "similar" meant. "Not a valuation" is said on the page.
- "Good price" only when the car is in the cheapest quarter and at least 7% under the middle price. Nothing is ever
  called overpriced; a car above the middle just shows the range.
- Index `cars(make, model, year)` (0035) keeps the lookup fast.

**A lighter enquiry** (car page, `assets/js/public.js`, `api/leads/submit.php`, `includes/enquiry.php`).
- Required: name, phone, POPIA consent. Email, "when are you buying" and a message are optional.
- WhatsApp: the buyer fills the same short form and taps "Chat on WhatsApp"; the lead is saved with the same
  attribution as a form enquiry (desk or `?ref=`, commission locked), then WhatsApp opens with a ready-made message.
  It goes to the sales exec working the lead (the verified exec who listed the car), else the dealer principal
  (`profiles.phone`). A dealership with nobody to message (e.g. platform-run, no principal yet) shows the form only.
  The number is never in the page: the API returns the WhatsApp link after saving. A buyer who already enquired still
  gets the chat (no second lead). On phones and tablets WhatsApp is the main button; on desktop "Send enquiry" is.
- The old WhatsApp buttons that went to the broker directly (the broker card and the sticky phone bar) are gone; the
  sticky bar's WhatsApp button now takes the buyer to the form. The desk storefront's own "WhatsApp the broker about
  this desk" button is unchanged (not about a specific car).
- `leads.enquiry_channel` (0035) records form or WhatsApp; dealers and execs see "Chose WhatsApp" on the lead.
- Remember me: after an enquiry the buyer's name, phone and email are kept in their own browser (localStorage) and
  filled in next time, with "Not you? Clear". Unticking "Remember my details on this device" forgets them.

## Open questions for Sfiso
- Car requests are demand data. Showing dealers and brokers anonymised demand ("14 buyers want a bakkie under R350k in
  Gauteng") could be a strong reason for brands to join. Undecided; never with buyer contact details.
