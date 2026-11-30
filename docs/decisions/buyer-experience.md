# Buyer experience plan (agreed 30 Nov 2026)

**Status: agreed with Sfiso, not started.** The buyer-facing site (homepage, Cars for sale, car page, desks). The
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

## Open questions for Sfiso
- Phase 1 needs the open importer branches settled first: merge them, or close the ones that won't ship?
- Car requests are demand data. Showing dealers and brokers anonymised demand ("14 buyers want a bakkie under R350k in
  Gauteng") could be a strong reason for brands to join. Undecided; never with buyer contact details.
