# Ateneo de Iloilo Projector Reservations

A lightweight PHP and MySQL reservation app with Google Workspace sign-in, a responsive booking form, live projector availability, individual projector status tracking, and a monthly reservation calendar.

## Requirements

- PHP 8.1+ with PDO MySQL and mbstring extensions
- PHP cURL and OpenSSL extensions
- MySQL 8.0+ or MariaDB 10.4+ with InnoDB

## Setup

1. Create a database named `adi_reservation` (or set `DB_DATABASE` to an existing database).
2. Apply the migrations in order:
   - `mysql -u root -p adi_reservation < migrations/001_create_projector_reservations.sql`
   - `mysql -u root -p adi_reservation < migrations/002_add_google_login_and_projector_assets.sql`
   - `mysql -u root -p adi_reservation < migrations/003_add_reservation_cancellation.sql`
   - `mysql -u root -p adi_reservation < migrations/004_reservation_projector_date_ranges.sql`
3. Configure the database and Google OAuth variables in the root `.env` file. `.env.example` contains the expected keys.
4. In Google Cloud Console, create a Google OAuth web client and add these authorized redirect URIs:
   - Production: `https://adi.edu.ph/reservation/auth/complete.php`
   - Local XAMPP: `http://localhost/reservation/auth/callback.php`
   
   Add both origins as authorized JavaScript origins if desired (`https://adi.edu.ph` and `http://localhost`). Configure:
   - `GOOGLE_CLIENT_ID`
   - `GOOGLE_CLIENT_SECRET`
   - `GOOGLE_REDIRECT_URI` (must exactly match the authorized redirect URI)
5. Set `RESERVATION_ADMIN_EMAILS` in `.env` to a comma-separated list of staff Google Workspace accounts that can manage inventory (for example, `av.staff@adi.edu.ph`).
6. Serve this directory through HTTPS and open the app on its configured domain. Google sign-in requires the public HTTPS callback URL.

### XAMPP environment setup

For local development, edit the root `.env` file. The provided file already contains the Client ID you supplied and the local callback URI; add the Client Secret from Google Cloud Console:

```dotenv
GOOGLE_CLIENT_SECRET=your-client-secret
```

In Google Cloud Console, add the exact localhost URL under **Authorized redirect URIs**. For production, set `GOOGLE_REDIRECT_URI` to the HTTPS callback URL for your domain. Keep the Client Secret private; `.env` is excluded by `.gitignore` and direct Apache access is denied by `.htaccess`. For non-Apache hosting, configure the web server to deny access to `.env`. Clicking “Sign in with Google” reports the names of any required variables PHP still cannot read.

When sign-in begins over HTTPS and the configured callback URI is HTTPS, the app requests Google's `form_post` response mode and uses a secure `SameSite=None` session cookie so OAuth state is available on Google's cross-site POST. Local HTTP sign-in keeps the default query response and `SameSite=Lax` cookie.

Run migrations in order. Migration 002 avoids stored procedures and `DELIMITER`, and can be safely re-imported if an earlier attempt already created its tables, reservation link, or projector rows. Migration 003 is a one-time migration; do not rerun it after `reservations.status` exists. Migration 004 preserves existing bookings as single-day reservations and adds projector assignments and inclusive date ranges.

The second migration creates individual projector assets from the existing inventory quantity, preserving current reservations. Its projector seeding uses regular SQL and does not require `DELIMITER` or stored procedures. Staff listed in `RESERVATION_ADMIN_EMAILS` can add, rename, delete, and change the status of projector assets. Only projectors marked Available contribute to booking capacity. The legacy `projector_inventory` row is retained as migration history; manage stock through the staff inventory page after migration.

## Reservation rules

- The earliest reservable date is one calendar day from today, based on the `Asia/Manila` timezone.
- Booking submissions are open daily from 7:00 AM up to (but not including) 5:00 PM PHT. The server enforces this even if a booking form was opened earlier.
- A reservation selects one available projector from inventory and can cover an inclusive start-to-end date range. The selected projector is reserved for the same daily time window on each date in the range.
- Reservation start and end times must be valid times, with the end later than the start.
- Only verified Google Workspace accounts with the `adi.edu.ph` domain can sign in. Users must be logged in to submit a reservation.
- Users can edit or cancel their own upcoming confirmed reservations. Edits follow the booking hours and one-day notice rules; cancellation is allowed at any time before the reservation start date.
- Projectors marked unavailable or on repair are excluded from booking. Reservations are checked for date and time overlap, and availability is rechecked in a database transaction before saving.
