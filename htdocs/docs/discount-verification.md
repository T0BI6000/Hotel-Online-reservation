# Discount Verification

## Guest and Front-Desk Flow

New online Senior, PWD, and Child claims are provisional. Guests name the staying
beneficiary and acknowledge the discounted total, original regular total, and
possible additional balance before payment. Child claims require a child in the
guest count. No identity documents, ID numbers, or medical details are collected.

In Admin > Reservations, confirmed bookings with an unresolved claim show
**Verify Discount**. Staff check accepted proof against the hotel's approved
eligibility policy, enter a short review note, and choose:

- Eligible: retain the quoted discount.
- Not eligible: restore the original regular total and preserve earlier payments.
- Awaiting proof: leave pending; missing proof is not automatically fraud.

For an ineligible claim, **Collect Balance** requires staff to acknowledge actual
cash receipt. It records the complete outstanding stay balance, including any
unpaid deposit balance. It does not charge PayMongo or a saved card. The invoice,
payment history, guest notifications, and booking details reflect the adjustment.
The review and cash receipt retain administrator IDs and timestamps.

Pending claims block check-in. Ineligible claims block check-in until their
outstanding balance is settled. Verified claims retain the existing deposit
policy. Previous bookings and promo codes are not retroactively reclassified.

## Pricing and Policy Boundary

This feature preserves the existing discount and tax calculation; it does not
certify that calculation as legally compliant. For example, under the current
12% tax calculation, a PHP 3,000 room with a PHP 600 base discount has a
PHP 2,688 discounted total and PHP 3,360 regular total: the difference is PHP 672.
With zero tax, the same base discount produces a PHP 600 difference.

The rate, room subtotal, add-on subtotal, discount, and both totals are frozen
when the booking is created. Later price/settings changes cannot increase the
eligibility adjustment. A stale displayed quote is rejected before checkout.

Before production use, the hotel must review Senior/PWD eligibility, shared-room
allocation, and VAT treatment with its qualified adviser. PWD hotel benefits
include applicable VAT exemption under [RA 10754](https://ncda.gov.ph/disability-laws/republic-acts/republic-act-no-10754-an-act-expanding-the-benefits-and-privileges-of-persons-with-disability-pwd/).
The existing child ages 2-12 policy is hotel policy, not represented as a statutory
entitlement. No automated accusation or fraud classification is made.

## Installation and Verification

Run the idempotent CLI migration after backing up the database:

```powershell
C:/xampp/php/php.exe migrations/20260920_discount_verification.php
```

The migration adds `reserva_discount_verifications` without updating existing
reservation/payment rows. Read-only pages tolerate an absent table; new claims
cannot be saved without it, and the reservation transaction rolls back.

```powershell
C:/xampp/php/php.exe tests/discount_verification_test.php
```

Tests use connection-local temporary tables. Optional `RESERVA_TEST_DSN`,
`RESERVA_TEST_USER`, and `RESERVA_TEST_PASSWORD` select an isolated MySQL instance.

PayMongo return handling now retrieves the checkout session using the secret key
and checks its ID, paid payment, PHP amount, and refund/dispute state. It records
the provider payment ID once under a reservation lock. A browser redirect alone
is no longer treated as proof of payment. The existing session-based return route
is retained; webhook delivery and abandoned-browser reconciliation remain
separate operational concerns. Provider schema reference:
[Checkout Session Resource](https://docs.paymongo.com/reference/checkout-session-resource).

No live gateway charge or email is required by the test suite. Browser acceptance
tests should use an isolated database and simulation mode, never real bookings.

## Operational Notes

Review decisions are final in this workflow. Any staff correction requires an
audited follow-up process; never silently edit payments or re-run a decision.
Payment collection is cash-only here. Existing payment methods elsewhere remain
unchanged.

During local testing on 2026-09-20, the existing XAMPP database crashed during
native asynchronous I/O startup. A runtime-only `--innodb-use-native-aio=0` startup
worked and all RESERVA tables passed integrity checks. `my.ini` was not changed;
a later XAMPP restart may need that separate startup issue addressed.
