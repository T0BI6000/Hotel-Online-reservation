# Paid amenities and breakfast update

Implemented in `C:\Users\richly\Downloads\htdocs` on November 6, 2026.

## Install on the hosted website

1. Export a database backup and retain a copy of the matching website files.
2. In phpMyAdmin, select the website database, open **SQL**, and run the complete contents of `migrations/20261106_paid_amenities.sql`. It creates one new table, `reserva_amenity_requests`. It is safe to run again and does not change existing booking totals, payments, room rates, or stock.
3. Upload and extract `reserva-paid-amenities-update.zip` into the **current live website root**, alongside the existing `index.php`, `admin`, `user`, `assets`, and `includes`. Replace matching files and merge folders. The ZIP has no extra `htdocs` wrapper. Do not extract into an additional nested `htdocs` folder.
4. Reload the website and refresh cached assets. Keep the live configuration, credentials and uploaded photos.
5. Open **Admin → Add-ons**. Configure the real hotel prices and availability before offering paid extras.

This work was tested locally. It has not been deployed to the hosted website or applied to its database.

## Configure the items

- Create or edit **Extra Blanket** under Add-ons. Enter the hotel's actual price, select **per item** for a single charge per selected quantity, and set available stock (or the existing unlimited-stock option).
- Use **per night** / **per day** only for an item that should recur. Walk-in quotes multiply recurring items by the booked nights. For an already checked-in booking, recurring extras cover the remaining scheduled nights. Short-stay extras have one charge period, including stays crossing midnight.
- Keep the complimentary breakfast separate from the paid catalog. Every room displays **complimentary breakfast for two included**. A paid breakfast entry represents an **additional serving**, with its own configured price and quantity.
- Available items with positive prices and usable stock appear under **Request Service → Paid Extras**. Ordinary service-catalog requests retain their existing workflow. Use Paid Extras for chargeable items, rather than offering the same item as a free service-catalog entry.

No live amenity prices were invented or inserted by this update.

## Guest and staff workflow

Guests can request paid extras only for their own checked-in stay. They choose an item and quantity, see the total including the existing channel tax, review, and submit. An initial request does not change the booking total or reserve stock. It can be cancelled without charge before acceptance.

Staff use **Paid Amenities** in the admin menu or **Reservations → expanded booking → Add Items / Services & Settle Balance**. Staff can add an item to the review queue on behalf of a checked-in guest, review the quoted amount, accept it, and mark it delivered. Walk-in bookings retain their existing add-ons section for selecting extras before check-in.

- **Requested:** no charge; awaiting acceptance. Pending requests do not guarantee stock.
- **Accepted:** the quoted charge is added once to the existing total, stock is deducted, and any additional balance becomes due at the front desk.
- **Delivered:** the item has been handed over. No second charge is added.
- **Cancelled:** an unaccepted item has no charge. Staff may reverse an accepted, undelivered item only when this would not create an overpayment. Stock is restored on that reversal.

An already-paid charge or a delivered item needs the hotel's existing refund-review process. This update does not automatically issue refunds, add gateway payments, or rewrite old payment records.

Staff record only additional funds actually received and verified at the front desk. Non-cash entries require a terminal/receipt reference. Payment retries are idempotent. Existing checked-in status and original payments are retained. Resolve pending extras, deliver accepted items, and settle billed extras before checkout.

## Financial and data behavior

The new ledger stores item name, unit, quantity, number of charge periods, price, tax, total, and timestamps. Later catalog price/name edits do not change a submitted request's quote. Acceptance rechecks room/stay status and current stock under transactional locks. Repeated accept, deliver, cancel, and payment submissions do not create duplicate charges.

Existing room prices, discounts, and original payments are retained. Paid extras use the existing channel tax policy: online bookings use the configured tax, while front-desk/walk-in bookings retain their current channel policy. Receipt PNGs, invoices, payment confirmations, guest booking details, email line items, admin booking details and add-on sales counts include accepted extra items.

Viewing a previously paid gateway checkout does not try to verify it again against a later, larger amenity-adjusted booking total. Initial unrecorded checkout payments still require gateway verification.

The homepage includes the breakfast benefit on room cards and in the FAQ. The parking FAQ says parking is available and asks guests to check applicable charges; it no longer advertises complimentary parking. The current room calendar and booking navigation remain in use.

## Verification

- PHP syntax checks on all 20 changed/added PHP files, plus JavaScript syntax checks.
- 46 paid-amenities checks: tax/unit/quantity math, remaining nights, midnight short stays, stock limits, ownership, checked-in eligibility, stale prices, quote snapshots, repeat submissions, acceptance, cancellation/reversal, immutable original payments, additional settlement, checkout prerequisites, and paid-checkout receipt revisits.
- Existing suites: 24 guest-service checks, 26 PayMongo gateway checks, 18 check-in checks. All passed. No gateway network payments were made.
- Parallel approval test: two bookings requesting the same last unit of stock allowed exactly one acceptance.
- Browser workflow: guest requests two extras, reviews the correct price, submits without a charge, staff accepts and delivers, staff records the balance, and the guest sees the updated status and invoice.
- Actual walk-in endpoint: two nights plus one per-item extra charged that extra once. Staff also added and cancelled an extra after check-in.
- Layout checks at 320, 375, 390, 430, 768, 820, 1024 and 1440px. The new admin page passed in light/dark themes. The guest paid-request form had no horizontal page overflow. Mobile staff navigation opened and closed with Escape. Invalid staff CSRF and guest access to staff pages were rejected.
- Room-card breakfast text, breakfast/parking FAQ wording, existing reservations page, additional-item admin detail response, service-center queue link, authorized receipt PNG, and payment confirmation were checked in an isolated browser environment.

All database tests used a separate local `_qa_` database with synthetic records. The PHP GD extension was enabled only for the isolated receipt preview process. No production database, configuration or credentials were modified.

To rerun automated tests locally, set `RESERVA_TEST_DSN` to an isolated MySQL/MariaDB database whose name contains `_qa_`, plus `RESERVA_TEST_USER` / `RESERVA_TEST_PASSWORD` if needed. Run `php tests/amenities_test.php`. Its fixtures use connection-local temporary tables.
