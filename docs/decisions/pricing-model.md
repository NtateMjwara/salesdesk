# Salesdesk pricing model — brokers and dealers (Dec 2026)

**Status: decided by Sfiso on 6–7 Dec 2026. Not built.** Don't build any of it until Sfiso says so. Once built, this
model replaces the broker Free / Pro R99 / Elite R199 plans, the dealer Free / Business Pro / Enterprise plans, the 10%
Salesdesk cut of listing fees and multi-dealership accounts. Where `plans-and-billing.md` or `paid-distribution.md`
disagree with this doc, this doc wins. Shared doc (editable): https://claude.ai/artifact/EbVA3GQGGBwYZ1P9Zn5UAE

## Summary

Brokers join free and move up through Bronze, Silver and Gold by verified audience or proven results on Salesdesk.
Dealers pay R3,000 (Pro) or R4,500 (Elite) a month, and each plan includes listing credit that is paid out in full to
the brokers who carry their cars.

Salesdesk earns from three places: the part of each dealer plan it keeps, the fee on credit top-ups, and 10% of
commission on sales. Brokers pay Salesdesk nothing, and keep the full listing fee.

## Broker tiers

Every broker tier is free. A broker's tier is set by verified audience or results, never by payment.

|  | Bronze | Silver | Gold |
| --- | --- | --- | --- |
| Membership | Free | Free | Free |
| Commission cars the broker adds | Up to 150 | Up to 150 | Up to 150 |
| Paid listings received | None | Up to 25,000 | Up to 100,000 |
| Can refuse a paid listing | — | No | Yes, accepts or declines each one |
| Listing price | — | R0.50 per car per 30 days | Sets own price (minimum R0.50) |
| Placement | Standard | Standard | Listed first |
| Broker keeps | Commission on sales | Commission + full R0.50 per listing | Commission + full own price |

Rules carried over from earlier decisions:

- A broker can't remove an accepted paid listing, but can stop it renewing.
- Broker payouts are by EFT, monthly, with a R500 minimum payout.
- A listing fee counts as earned once its 30 days are paid.
- Nobody approves a payout to themselves, or one that includes cars they placed.

## Qualifying for Silver and Gold

A broker qualifies for a tier by meeting any one of its routes. The numbers are set in Admin → Plans so they can
change without code.

| Route | Silver | Gold |
| --- | --- | --- |
| Verified followers, all platforms combined | 50,000+ | 100,000+ |
| Unique desk visitors, last 90 days | 1,000+ | 5,000+ |
| Verified leads delivered, last 90 days | 10+ | 50+ |
| Time on Salesdesk | Any | At least 90 days |

Sfiso's view: follower numbers don't necessarily equal outcomes, so desk visitors and leads are the main way to
qualify. Review the numbers after three months of real data.

Why these levels: Silver brokers can't refuse paid listings, so dealers need to know a Silver desk has a real
audience. Gold brokers set their own price and are listed first, so Gold must be clearly earned. The 90-day rule stops
anyone buying followers and reaching Gold on day one.

### Verification

- Followers count only from accounts the broker connects by signing in to that platform, or that an admin verifies.
  Platforms: YouTube, TikTok, X, Facebook, Instagram, LinkedIn.
- Desk visitors are unique people over 90 days, excluding bots and the broker's own visits.
- A lead counts only if the buyer passed OTP verification and isn't linked to the broker's own phone, email or device.

### Re-checks and demotion

- Tiers are re-checked on the 1st of every month. Promotion happens as soon as a broker qualifies.
- A broker is demoted only after missing the tier at two monthly checks in a row, giving one month's grace.
- On demotion, accepted paid listings run to the end of their current 30 days and don't renew. No new ones arrive that
  the new tier doesn't allow.
- An admin can set a broker's tier by hand, with the reason logged.

## Dealer plans

Every dealer plan covers one dealership, unlimited cars on commission and unlimited brokers in its network. Paying
plans add sales exec seats, the right to place paid listings, and monthly listing credit.

|  | Free | Pro | Elite |
| --- | --- | --- | --- |
| Price per month (excl. VAT) | R0 | R3,000 | R4,500 |
| Dealerships per account | 1 | 1 | 1 |
| Cars on commission | Unlimited | Unlimited | Unlimited |
| Sales execs | 1 | 15 | 30 |
| Can place paid listings | No | Yes | Yes |
| Listing credit included each month | — | 3,000 credits (R1,500) | 5,000 credits (R2,500) |
| Salesdesk keeps from the plan | — | R1,500 | R2,000 |
| Fee on extra top-ups | — | 20% | 10% |
| Real cost per included credit | — | R1.00 | R0.90 |

Public wording: "Pro, R3,000 a month, includes 3,000 listing credits." The split between what Salesdesk keeps and the
credit isn't shown publicly.

Prices exclude VAT until VAT becomes a legal requirement. Monthly plans are paid by Stitch auto-debit.

## Credits and top-ups

One credit is R0.50 of listing value, not one listing.

- A Silver listing costs 1 credit per car per 30 days. A Gold broker charging R2 draws 4 credits.
- Plan credit lands each month the plan renews.
- Pro and Elite dealers can top up any time. The smallest top-up is R100 of credit, plus the plan's top-up fee.
- Free dealers can't top up, because they can't place paid listings.
- Credit never expires and is never refunded.
- On a downgrade to Free, the balance is frozen and works again if the dealer upgrades.
- Top-ups and invoices are paid online through Stitch. EFT is still accepted.

Sales execs can top up credit of their own. Their limits follow their dealership's plan: an exec at a Free dealership
can't place paid listings, and an exec at a Pro or Elite dealership pays that plan's top-up fee.

## Who earns what

On a plan, Salesdesk keeps 44–50% and brokers receive the rest once the credit is spent. On top-ups, brokers receive
the full credit value and Salesdesk keeps only the fee.

| Example (all credit spent) | Dealer pays | Brokers receive | Salesdesk keeps |
| --- | --- | --- | --- |
| Pro plan, one month | R3,000 | R1,500 | R1,500 |
| Elite plan, one month | R4,500 | R2,500 | R2,000 |
| Pro top-up of 2,000 credits | R1,200 | R1,000 | R200 |
| Elite top-up of 2,000 credits | R1,100 | R1,000 | R100 |

Salesdesk's top-up share is before Stitch's transaction costs, which Salesdesk pays.

Commission is unchanged: Salesdesk keeps 10% of the commission on each sale. On a R5,000 commission the broker gets
R4,500 and Salesdesk R500.

For a broker: a Silver desk carrying 3,000 paid listings earns R1,500 a month. A Gold desk carrying 2,000 listings at R1
earns R2,000 a month, on top of any commission.

## Exec seats on downgrade

When a dealership drops to a plan with fewer exec seats, the most recently added execs lose access first (last in,
first out).

- Example: a Pro dealership with 12 execs moves to Free. The first exec added keeps access; the other 11 are suspended.
- Suspended execs keep their account and history, and are restored in joining order if the dealership upgrades. Their
  open leads move to the dealership and its dealer principal.
- No existing dealership has execs today, so nobody is affected at launch.

## What changes from today's build

| Area | Today | New model |
| --- | --- | --- |
| Broker plans | Free, Pro R99, Elite R199 | Bronze, Silver, Gold, all free |
| Reach badges | Silver/Gold/Platinum badge beside the plan | The tier is the badge |
| Salesdesk cut of listing fees | 10% | None; brokers keep the full fee |
| Dealer plans | Free, Business Pro, Enterprise | Free, Pro, Elite |
| Multiple dealerships | Enterprise feature | Removed; one dealership per account |
| Plan fee vs credit | Separate | Plan includes credit |
| Top-up fee | None | 20% Pro, 10% Elite |

Pages and screens to update when this is built: Admin → Plans, /pricing, the broker and dealer how-it-works pages and
their FAQs, and the broker earnings calculator. "We earn when you earn" becomes 10% of commission only, and the hero
toast changes from R0.45 to R0.50.

The only R99 subscriber is a test account, so no real broker needs moving across.

## Parked

A single Westvaal Motor Group account over all its town dealerships is parked until a workable solution is found.
Until then each town dealership is its own account.
