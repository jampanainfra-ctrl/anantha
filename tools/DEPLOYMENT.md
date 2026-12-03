# Anantha Event Lawns setup

The application uses Apache with PHP 8.2 or newer, MariaDB or MySQL, and the PHP PDO MySQL, mbstring, cURL and Fileinfo extensions. Enable Apache rewrite rules and allow the application's `.htaccess` files.

1. Extract the application into the site's document root or an Apache subdirectory. Keep the `.htaccess` files, including those in `storage` and `uploads/clients`.
2. Copy `.env.example` to `.env` in the application root. Set `ANANTHA_DB_HOST` to the database server address and `ANANTHA_DB_NAME` to the database name selected in phpMyAdmin. Set `ANANTHA_DB_USER` and `ANANTHA_DB_PASS` to the credentials for a user with access to that database. The hosting environment takes precedence over `.env` values. Set `ANANTHA_APP_ORIGIN` to the site's HTTPS origin for customer links. Set `ANANTHA_BASE_PATH` when hosting in a subdirectory or running the email worker with a subdirectory deployment.
3. For a fresh local installation, import `database.sql`. It creates the `anantha` database by default. For a fresh hosted installation with a pre-created database, remove the `CREATE DATABASE` and `USE` statements at the top of a copy of the SQL file, select the hosted database in phpMyAdmin, and import that copy. For an existing installation, back up the database and preserve the existing database and upload files. The app adds missing feature columns when the corresponding screens or jobs run.
4. Keep PHP's `storage` and `uploads` directories writable by the web server. The release includes the Composer dependencies. If replacing them, run `composer install --no-dev`.
5. On a fresh database, the initial administrator is `admin@anantha.local` with the password `admin123`. Before exposing the site publicly, set a real administrator email and replace the initial password with a strong unique password using a PHP `password_hash` value in `admin_users`.

## Dummy data

Import `database.sample-data.sql` only into a separate demo database after importing the schema. It adds clearly marked demo bookings, leads, reviews and pending payment records. The website is at the application root, admin sign-in is at `/ceoadmin/`, and customer sign-in is at `/client-login/`.

## Live integrations

- Set the Razorpay keys to enable online checkout. Verify Razorpay end to end in test mode before enabling live payments.
- Configure the sender in **Admin → Email** and schedule `tools/process_email_queue.php`. The worker processes the email queue and queues eligible balance reminders. See [Email setup](EMAIL.md).
- Configure the Google Places connection for live Google reviews and MSG91 where OTP delivery is used.
- Clients sign in with the 10-digit mobile number on their booking as their client ID and initial password. They can change their password in the client panel.
- WhatsApp share buttons open WhatsApp with the message ready to send.
