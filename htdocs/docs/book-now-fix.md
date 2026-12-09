# Book Now navigation fix

Implemented locally. No production files or production database were changed.

## Causes and changes

1. Signed-out room-card and Details buttons previously linked directly to login
   without retaining the room. Login and registration then returned to the homepage.
   Both buttons now link to the selected room's booking page. A guest who needs to
   authenticate has the validated room selection retained in the session, and
   successful login, registration or the normal Google callback resumes that room.
2. The automatic first-visit tour could cover Book Now and scroll back to the hero,
   reproducing the apparent jump to the top. It now starts only when Take a Tour is
   requested. The explicit tour button and `?tour=1` link remain available.
3. Missing or maintenance rooms previously redirected silently to the homepage.
   Invalid room links now return to the Rooms section with a visible explanation.

The handoff accepts a positive, existing room ID, never a user-supplied redirect
URL. It expires after 30 minutes and is consumed after authentication. Room status
is checked again before resuming. Admin sign-in retains its staff destination.
Ordinary login/registration destinations are preserved when no room was selected.
This fix does not create a reservation or hold during login, change room rates,
redesign the interface, or bypass booking availability/payment checks.

## Files for this fix

Replace:

- `index.php`
- `login.php`
- `register.php`
- `google_callback.php`
- `user/book.php`

Add:

- `includes/booking_navigation.php`
- `tests/booking_navigation_test.php` (CLI-only QA checks)
- `docs/book-now-fix.md` (this report)

## Verification

- 27 isolated database checks passed for room validation, expired/corrupt selections,
  consumed selections, unavailable rooms, admin routing, ordinary auth destinations
  and external redirect rejection. Connection-local temporary tables were used.
- 50 local browser checks passed at 320, 390, 768 and 1440 pixels. Covered room-card
  and Details actions, signed-in and signed-out guests, incorrect then correct
  password, registration continuation, exact room IDs in the booking form, invalid
  links, the nonblocking first visit, and the explicit Take a Tour action.
- No JavaScript exceptions were observed in those browser checks.
- PHP syntax checks passed for all seven changed/added PHP files.
- Google uses the same tested destination helper in both successful callback
  branches. A real Google-provider round trip was not exercised; it requires the
  configured hosting OAuth redirect. Tests used local Edge and synthetic accounts.

## Upload

Use `reserva-book-now-fix.zip`. This combined ZIP includes this fix plus your
previous guest UX and account-deletion updates, so the required helpers are present.
The companion `reserva-book-now-install.txt` lists all 25 archive entries.

Back up current files. Open the actual website directory containing `index.php`,
`assets`, `includes`, `user` and `admin`. Upload the ZIP there with Zip & Extract,
leave the extraction subfolder blank, and merge/overwrite matching files.
There is no extra `htdocs` wrapper. Keep existing configuration, uploads and other
site files; they are not included in the ZIP. No SQL import or migration is needed.

After refreshing the browser cache, test Book Now while signed out, sign in, and
confirm that the booking form shows the room that was selected.
