# Mobile checkout and guest payments

Local update, 26 October 2026. Production has not been changed.

## Behavior

- At widths up to 1024px, the bottom Booking Summary always exposes an action. It reads Continue during the first four steps and Pay Now with the amount payable on the final step.
- Pay Now remains accessible when the summary is opened, swiped, or scrolled. The header independently toggles the details; Escape closes them and restores focus. Hidden details cannot receive keyboard focus.
- The amount follows the existing full-payment/deposit rules, including the existing minimum deposit. Required details, current availability, and policy acceptance are checked before checkout. The action locks during submission.
- Help clears the bottom action and is hidden while the drawer is expanded. Existing appearance and desktop payment placement are retained. Short-stay summary pricing now identifies the package, and duplicate fixed overnight times are removed from the review.
- Guest manual payment-verification forms and the path that accepted self-reported references as paid are removed. The retired POST action returns HTTP 410 without creating a payment.
- Unpaid online bookings with a stored PayMongo checkout can resume it through Pay Now. The hotel must assist with legacy bookings without a checkout, expired checkouts, and remaining balances after a recorded payment. The original paid checkout is never reused for a balance.
- PayMongo automatically confirms the expected checkout, paid amount, and PHP currency. Receipt/payment-return settlement remains idempotent and still routes paid availability conflicts to staff review. Payment received / do not pay again messages remain.
- No database migration or production configuration change is included. Admin payment operations are unchanged.

## Files changed for this update

Updated:

1. `user/book.php`
2. `user/dashboard.php`
3. `user/payment_success.php`
4. `includes/paymongo_checkout.php`
5. `includes/stay_payment_return.php`

Added:

1. `assets/css/booking-checkout.css`
2. `assets/js/booking-checkout.js`
3. `user/pay.php`
4. `tests/paymongo_checkout_test.php`
5. `docs/mobile-payment.md`

The accompanying combined ZIP also contains the earlier focused guest UX, Delete Account, and Book Now fixes. Its exact complete file list is in `reserva-mobile-pay-manifest.json` outside the ZIP.

## Verification

- PHP syntax checks passed for all six affected application PHP files and the new gateway test. JavaScript syntax check passed.
- 90 browser assertions passed using synthetic guests, an isolated local database, and a simulated provider. Coverage: 320, 375, 390, 430, 768, 820, 1024, 1180, and 1440px widths, a short landscape viewport, collapsed/expanded/scrolling summary, swipe up/down, Escape, Help placement, policy validation, large amounts, advance deposit/full amount, short stays across midnight, and desktop action retention. Light/dark previews were visually inspected.
- Hosted-checkout redirect, unpaid reservation creation, authorized checkout continuation, rejected unknown booking, removed manual verification, exact deposit confirmation, confirmation retries, and refusal to reopen a recorded deposit checkout passed. No browser JavaScript exceptions were observed in the main run.
- 26 gateway fixture checks passed: HTTPS destination validation, matching checkout identity, paid amount/currency, refunds/disputes, processing/paid status, expired checkout, and refusal to treat unpaid responses as payment.
- 43 existing short-stay regression checks passed, including cleaning boundaries, expired holds, overlapping stays, payment retries, and staff-review conflicts.
- 27 existing booking navigation checks passed.

Run the gateway fixture checks with `php tests/paymongo_checkout_test.php`. Existing database suites require RESERVA_TEST_DSN pointing to an isolated database with `_qa_` in its name. They must not target production.

Browser tests used a temporary QA copy with fake credentials, a separate database instance, and a simulated PayMongo transport. These fixtures, credentials, and overrides are excluded from the release. No real provider charge, real email, or production change was performed. Real PayMongo integration and physical iPhone/iPad Safari have not been exercised in this local run; verify them in a test environment before accepting live payments. Missing favicon requests in the QA copy were unrelated to checkout.

## Upload

1. Back up the current website files.
2. Open the existing live webroot: the folder containing the working `index.php`, `google_callback.php`, `assets`, `includes`, and `user` paths.
3. Upload `reserva-mobile-pay-update.zip` there using Zip & Extract. Leave the optional extract-folder field empty when already in that webroot.
4. Allow replacement of matching files and merge the existing folders. The archive has no outer `htdocs` or project folder. Do not move or delete existing unrelated files.
5. Refresh the site and reload the booking page. Confirm both new booking-checkout assets load, Pay Now appears on the final step with the summary closed/open, and the guest manual-verification form is gone.

No phpMyAdmin SQL is needed. The archive excludes `config/db.php`, uploads, production credentials, and all temporary QA files. It assumes the previously installed short-stay schema and application files are already present. Keep the existing production database and PayMongo settings.
