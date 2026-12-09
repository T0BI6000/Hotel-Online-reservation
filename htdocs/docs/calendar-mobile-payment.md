# Mobile payment update for the current Downloads/htdocs version

This update was merged into `C:\Users\richly\Downloads\htdocs`. It does not restore the earlier project folder or calendar. Production deployment remains separate.

## Changes

- The mobile/tablet Booking Summary exposes Continue during the first four steps and **Pay Now with the payable amount** during checkout. Pay Now stays visible with the drawer collapsed, expanded, or scrolled. The new stay-duration/checkout text is preserved.
- Swiping the summary header and keyboard Escape continue to work. The payment button is separate from the drag handle. Hidden summary fields cannot receive keyboard focus. Help clears the payment bar, and submission is disabled while a checkout is opening.
- Existing date-calendar assets, layout assets, and quote controls are unchanged. The button uses the current booking colors and keeps the existing five-step form. The current restriction of online bookings to overnight stays is preserved; front-desk hourly stays are untouched.
- Guest manual payment verification is removed, including the self-reported-reference POST action. That retired action returns HTTP 410 and does not create payments.
- Pending online bookings with a stored unpaid PayMongo session can resume through Pay Now. Legacy bookings without a session, expired checkouts, and balances after a recorded payment require hotel assistance. A paid checkout is never reused for the remaining balance.
- Both payment-return and invoice pages use the shared server-side PayMongo confirmation and existing room-lock settlement. Opening a receipt no longer manufactures an in-system paid record. Unpaid and review bookings show their actual status without sending a successful booking-confirmation email. Review cases retain the payment received / do not pay again instruction.
- Confirmed payments still generate guest/admin notifications. Confirmation retries do not create another payment. Existing paid invoice presentation and PNG-download routing are preserved.

No schema migration or production configuration edit is required. Admin pages, account settings, calendar assets, receipt rendering, and existing stored bookings are not changed by this patch.

## Exact source-file changes

Updated:

- `user/book.php`
- `user/dashboard.php`
- `user/payment_success.php`
- `user/invoice.php`
- `includes/paymongo_checkout.php`
- `includes/stay_payment_return.php`

Added:

- `assets/css/booking-checkout.css`
- `assets/js/booking-checkout.js`
- `user/pay.php`
- `includes/guest_payment_status.php`
- `tests/paymongo_checkout_test.php`
- `docs/calendar-mobile-payment.md`

## Local validation

- PHP syntax checks passed for the eight affected application PHP files and the gateway fixture test; the new JavaScript passed its syntax check.
- 88 browser assertions passed against the current calendar version: actual calendar clicks select arrival/departure and drive availability; checkout steps and policy validation; mobile action visible at 320, 375, 390, 430, 768, 820, and 1024px; desktop actions at 1180 and 1440px; 390px landscape; collapse/expand/inert state; Help clearance; scrolling; advance minimum deposit and full amount; rejected manual verification; secure hosted-checkout redirect; unpaid booking creation; resume and ownership checks; unpaid invoice/payment-return views; exact payment confirmation; confirmation retries; refusal to reopen an already-paid checkout. No JavaScript exceptions were observed.
- Additional checks cover swipe up/down with the taller stay-details header, large amounts at 320px, readable dark-theme navigation, paid invoice layout, and an unchanged payment count on invoice revisit. Phone, dark-theme, and desktop previews were inspected.
- 26 gateway fixture checks passed, including unsafe checkout destinations, matching checkout IDs, actual paid status, amount/currency, refunds/disputes, processing state, and expired checkout handling.
- 27 existing booking-navigation regression checks passed.
- Hash comparison confirms the ten existing calendar, booking-visual, and stay-workspace files are unchanged. No production credentials or configuration are included in the archive.

Browser tests used synthetic users, a separate temporary QA database instance, a temporary copy of this current source tree, and a simulated PayMongo transport. No live payment or production database operation was performed. Real PayMongo integration and physical iPhone/iPad Safari were not exercised. The existing historical short-stay suite targets the older package-based guest flow, so its earlier results are not claimed for this newer hourly/front-desk version.

Run the included gateway tests with `php tests/paymongo_checkout_test.php`. Database suites require an isolated RESERVA_TEST_DSN whose database name contains `_qa_`; never run those against production.

## Install

Use `reserva-calendar-mobile-pay-update.zip` from Downloads. This is the patch for the current calendar version; do not upload the older mobile-payment ZIP over it.

1. Back up the live site files.
2. Open the existing live webroot containing the current `index.php`, `assets`, `includes`, and `user` folders.
3. Use Zip & Extract there, select the new ZIP, and leave the optional destination folder blank.
4. Merge folders and replace matching files. The ZIP contains these twelve changed/added paths directly, with no extra `htdocs` wrapper. Keep all unrelated files and your production `config/db.php`.
5. Reload the booking page. Check your updated calendar, select dates, proceed to checkout, and confirm Pay Now is visible with the summary both closed and open. Guest manual verification should be absent.

No phpMyAdmin SQL is needed. This patch assumes the current calendar/stay-policy version and previously installed short-stay schema already exist on the destination. Temporary fixtures, provider mocks, config files, uploads, and nested backup folders are excluded.
