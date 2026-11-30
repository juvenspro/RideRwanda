# Ride Rwanda

Ride Rwanda combines a public React website with Laravel dispatch, a driver portal, and MySQL records. The package includes a compiled frontend, the React source, and a clean SQL database with one initial administrator. All drivers, vehicles, and trips are entered through the app.

## Install on AMMPS

1. In AMMPS, select PHP 8.2 or newer and enable PDO MySQL, Mbstring, OpenSSL, DOM, XML, Fileinfo and cURL. Start Apache and MySQL. Use MySQL 8.0+ or MariaDB 10.6+. Install Composer for Windows and point it to the same PHP interpreter if Composer asks for one.
2. Extract the ZIP. For an AMMPS virtual host, set its document root to the extracted `RideRwanda/public` directory and enable Apache's `mod_rewrite` and `AllowOverride All` for that directory. For a local subfolder test, put `RideRwanda` under the AMMPS `www` directory and open `http://localhost/RideRwanda/public/`. Keep the trailing slash. Enable Apache rewrite rules for the project directory.
3. Open AMMPS phpMyAdmin and import `database/ride_rwanda.sql`. The file creates `ride_rwanda`. Import it once into a fresh installation. If the MySQL user cannot create a database, first create the database in phpMyAdmin with an account that can, then select it and import the file with its first two statements removed.
4. Open Command Prompt inside the extracted `RideRwanda` folder. Run:

   ```bat
   copy .env.example .env
   composer install --no-dev
   php artisan key:generate
   ```

Configure account and database credentials locally before running the application.
Configure account and database credentials locally before running the application.

The browser serves the built frontend from `public/ui`. Node is needed only if editing React. To rebuild, open `frontend` and run `npm ci`, then `npm run build`.

## First trip walkthrough

1. In **Drivers and cars**, register a driver and a vehicle. Use a driver license expiry in the future. Open that driver's card, select the car, and save.
2. In a private browsing window, open **Book your trip**. Enter a passenger phone number, pickup, destination, and preferred time. Save the resulting code and open **My Trip**. The booking begins as **Booking received**.
3. Back in the admin portal, refresh **Dispatch** and assign that booking to the driver. Open the driver account in a separate browser profile to keep sessions separate. Accept the booking. The passenger can now see the driver and vehicle.
4. From the driver portal select **On my way**, share location if using a supported browser context, then select **I’m nearby** and **Arrived**. Check that My Trip follows along. It polls every 15 seconds while visible and has a manual refresh button.
5. Agree on the fare directly with the passenger and record it. Start the trip. Complete it with a collected amount, payment method, and optional transaction reference. This records a payment manually. Cash, MTN Mobile Money and Airtel Money are supported as recorded methods.
6. Under the driver's **Reports**, select the completion date and submit the report. In the admin's **Reports**, open the same date, review the submission, and export the trip table as CSV.
7. Test a second booking by cancelling from My Trip before pickup. Try a wrong phone number in lookup and check that the trip details stay private.

## Operational rules

- The admin assigns bookings. Driver acceptance confirms the trip. Declining with a reason returns the request to dispatch. Before the trip starts, dispatch can cancel or assign a replacement driver. Active assignments are screened for capacity, current license, and overlapping pickups within an estimated 60-minute booking window.
- My Trip updates on the website. The passenger can look up a trip using a booking code and the phone number supplied at booking. Manual location sharing requires browser permission and a secure origin. Use localhost on the driver’s own machine or use HTTPS. A phone opening a plain LAN IP typically cannot share its location.
- Reports use Rwanda local time. They include bookings requested, scheduled, or completed on the selected date. Financial totals count trips completed that day. When counts or payment totals change after submission, the driver can resubmit and the admin can review the new totals.
Configure account and database credentials locally before running the application.

## Project layout

| Path | Purpose |
|---|---|
| `frontend/src/` | Public website and passenger, admin and driver screens |
| `routes/web.php` | Web entry point and API routes |
| `app/Http/Controllers/` | Booking, staff sessions, dispatch, payments, and reporting |
| `database/ride_rwanda.sql` | Complete importable schema and initial admin |
| `public/` | Apache document root and built frontend |

[Laravel server requirements](https://laravel.com/docs/12.x/deployment)
