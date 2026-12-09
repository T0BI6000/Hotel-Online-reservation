# Guest account deletion

Open **Profile & Settings → Account Information → Delete Account**.

Guests must type `DELETE` and either enter their current password or verify the
Google account already linked to their profile. Google verification lasts five
minutes. Keep My Account and Escape close the dialog without changing the account.

Deletion is blocked while a reservation is pending, confirmed, checked in, or
flagged for staff review, and while a refund is unresolved. Guests should cancel
eligible bookings or contact the hotel to resolve these cases first. Deletion does
not cancel bookings, alter payments, issue refunds, or change hotel policies.

## What deletion does

- Removes the account's name, email, phone, birthday, address, profile photo,
  Google link, preferences and loyalty points. Revokes its password and reset links.
- Ends the current session and rejects existing sessions on their next protected
  request, including sessions with no saved version number.
- Removes login history and the old address from password-reset request logs.
- Removes a locally stored avatar only when the file is clearly owned by that
  guest and its resolved path remains inside the uploads directory.
- Keeps an anonymous parent user row, labeled Deleted Guest, so foreign-key
  cascades cannot erase booking, payment, refund or hotel service history.
  Historical records and their amounts remain intact; this is not a deletion of
  all hotel records or of information already included in historical documents.
- Signing up later with the former email or Google account creates a new account.
  It does not restore access to the deleted profile or its old bookings.

The deletion request has a separate session token, explicit confirmation and a
transaction. Booking creation and profile updates lock the user row so they cannot
restore a deleted account's profile or create a booking after deletion wins the
lock. The internal anonymous email namespace is reserved from registration.

The Google callback verifies the same linked Google identity without switching
accounts, and verifies HTTPS certificates for the Google exchange. The hosting
environment needs a functioning CA certificate setup for Google verification.

## Feature files

Updated:

- `assets/css/guest.css` — responsive deletion dialog using existing profile styles.
- `assets/js/guest-profile.js` — open/close, focus, confirmation and submission UX.
- `google_callback.php` — same-account Google verification and account locking.
- `includes/auth.php` — deny deleted accounts and invalidate existing sessions.
- `includes/profile_update.php` — serialize legacy profile saves against deletion.
- `register.php` — reserve internal anonymous account identifiers.
- `user/book.php` — serialize guest booking creation against deletion.
- `user/profile.php` — account option, confirmation form and deletion handler.

Added:

- `includes/account_deletion.php` — transactional account removal and identity checks.
- `tests/account_deletion_test.php` — CLI-only tests against isolated QA tables.
- `docs/account-deletion.md` — this report.

## Verification

- 34 isolated database checks passed: password/confirmation, administrator guard,
  booking states, staff review, refunds, personal data removal, history preservation,
  reset tokens, session revocation, Google identity/expiry, and user locking.
- 37 local browser checks passed: dialog, Cancel, Escape/focus restoration, password
  error, CSRF, active booking rejection, typed confirmation, successful deletion,
  second-browser sign-out, login/replay rejection, Google verification initiation
  and cancellation, and layout/keyboard behavior.
- Browser sizes: 320x700, 390x844, 768x1024, 1024x768, 1440x1000, plus a 390x420
  reduced viewport. Fields use 16px text and controls have 44px touch targets.
- Existing 43 short-stay checks, 28 password-reset checks and the admin security
  regression suite passed in the isolated QA database.
- PHP and JavaScript syntax checks passed. No JavaScript exceptions were observed
  in the deletion browser checks.

Real Google sign-in was not completed against a production Google account. The
identity-checking helper, redirect and cancellation were tested with QA fixtures.
Physical iOS Safari and real mobile keyboards were not available. No real guest
account, production database or production website was changed during development.

## Upload

Use **reserva-delete-account-update.zip**. It combines this feature with the
previous focused guest UX update. Its companion install file lists every ZIP entry.

Back up existing files, open the website folder containing `index.php`, `assets`,
`includes`, `user` and `admin`, then upload and extract the ZIP there. Leave the
extraction subfolder blank, merge folders and replace matching files. There is no
extra `htdocs` wrapper. Upload the files together because the authentication,
booking and profile handlers depend on the new helper.

No SQL import or database migration is needed. Keep your existing `config/db.php`,
uploads and other website files. Refresh your browser cache after uploading.
