# Staging / demo site

A copy of the live site at a subdomain (for example `staging.<your-domain>`) for client demos and test orders. It runs the same code, but:

- has its **own database**, filled from a copy of production and then cleaned by `staging:prepare` (no real customers, orders or staff logins survive)
- takes **sandbox payments only** (Square sandbox, PayPal sandbox): nothing is ever charged
- **sends no emails**: order emails are written to `storage/logs/laravel.log`
- is hidden from search engines (`robots.txt` disallows everything when `APP_ENV` is not `production`)
- shows a "Demo site" strip at the bottom of every storefront page with the test card number

## One-time setup on the server

Paths below assume production lives in `/var/www/tutus-foods`. Adjust to your server.

1. **DNS**: add an `A` record `staging` pointing to the same IP as the main site.

2. **Code**: clone the repo into its own folder, never inside the production folder.
   ```bash
   cd /var/www
   git clone <repo-url> tutus-staging
   cd tutus-staging
   composer install --no-dev --optimize-autoloader
   npm ci && npm run build
   ```

3. **Database**: create a separate database and user.
   ```sql
   CREATE DATABASE tutus_foods_staging;
   CREATE USER 'tutus_staging'@'localhost' IDENTIFIED BY '<strong password>';
   GRANT ALL ON tutus_foods_staging.* TO 'tutus_staging'@'localhost';
   ```

4. **Environment**: `cp .env.staging.example .env`, then fill in `APP_URL`, `DB_PASSWORD` and the Square/PayPal **sandbox** keys (the same sandbox keys used for local testing). Then:
   ```bash
   php artisan key:generate
   ```

5. **Copy the live catalog** (products, categories, settings, blogs) and images:
   ```bash
   mysqldump -u <prod user> -p tutus_foods > /tmp/prod.sql
   mysql -u tutus_staging -p tutus_foods_staging < /tmp/prod.sql
   rm /tmp/prod.sql
   rsync -a /var/www/tutus-foods/storage/app/public/ storage/app/public/
   php artisan migrate --force
   php artisan storage:link
   ```

6. **Clean it and create your admin login** (this wipes real customer data from the staging copy and adds demo orders, visits and subscribers):
   ```bash
   php artisan staging:prepare --admin-email=you@yourdomain.com
   ```
   It prints the admin password once. Log in at `https://staging.<domain>/dashboard`.

7. **Web server**: point a new site/vhost for `staging.<domain>` at `/var/www/tutus-staging/public` (copy the production nginx/Apache config and change `server_name` and `root`), then add HTTPS (`certbot --nginx -d staging.<domain>`). Make sure the web user can write `storage/` and `bootstrap/cache/`.

8. **Cache**: `php artisan config:cache && php artisan view:clear`

## Safety checks built in

`staging:prepare` refuses to run if `APP_ENV` is `production`, if `SQUARE_MODE` or `PAYPAL_MODE` is `live`, or if `MAIL_MAILER` is anything other than `log`. It also asks for confirmation unless given `--force`.

## Everyday use

- **Reset to a fresh demo** (e.g. before a client call): `php artisan staging:prepare --admin-email=you@yourdomain.com --force`. This removes everything done during previous demos, including extra admin users.
- **Options**: `--orders=80` (more orders), `--days=90` (spread over more days), `--password=...` (choose the password), `--admin-name="..."`.
- **Give a client their own login**: create it in the admin panel under Users, or run the command again with their email (this replaces all logins with just that one).
- **Update the code**: `git pull && composer install --no-dev && npm run build && php artisan migrate --force && php artisan config:cache && php artisan view:clear`
- **Refresh the catalog from live**: repeat step 5, then step 6.

## Test payments

- **Card (Square sandbox)**: `4111 1111 1111 1111`, any future expiry, CVV `111`, any postcode.
- **PayPal**: log in with a sandbox *personal* account from developer.paypal.com > Testing Tools > Sandbox Accounts.

Demo orders placed this way show up in the admin exactly like real ones.
