#!/bin/bash
# One-time setup of the staging/demo site. Run as root on the server:
#   sudo bash staging-setup.sh you@yourdomain.com   (email for your admin login)
# Needs: DNS A record staging.tutusfoods.com -> this server, and the code pushed to GitHub main.
# Afterwards the `claude` user can run `sudo tutus-staging deploy|prepare <email>` itself.
set -euo pipefail

DOMAIN=staging.tutusfoods.com
DIR=/var/www/tutus-staging
PROD=/var/www/tutusfoods
DB=tutus_foods_staging
DBUSER=tutus_staging
DBPASS=$(openssl rand -hex 16)
EMAIL=${1:?Usage: sudo bash staging-setup.sh <admin-email>}

[ "$(id -u)" = 0 ] || { echo "Run as root (sudo)."; exit 1; }
getent hosts "$DOMAIN" >/dev/null || { echo "DNS for $DOMAIN does not resolve yet. Add the A record first."; exit 1; }
[ -e "$DIR" ] && { echo "$DIR already exists. Nothing done."; exit 1; }

prodenv() { grep -E "^$1=" "$PROD/.env" | head -1 | cut -d= -f2-; }
asapache() { sudo -u apache -H GIT_SSH_COMMAND='ssh -i /etc/tutus-deploy/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/tutus-deploy/known_hosts' COMPOSER_HOME=/etc/tutus-deploy/composer npm_config_cache=/tmp/tutus-npm-cache "$@"; }

echo "== Code"
mkdir "$DIR" && chown apache:apache "$DIR"
REMOTE=$(sudo -u apache git -c safe.directory=$PROD -C $PROD remote get-url origin)
asapache git clone "$REMOTE" "$DIR"
cd "$DIR"
asapache /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --no-scripts
asapache npm ci --no-audit --no-fund
asapache npm run build

echo "== Database (copy of production, cleaned later by staging:prepare)"
PRODDB=$(prodenv DB_DATABASE); PRODUSER=$(prodenv DB_USERNAME); PRODPASS=$(prodenv DB_PASSWORD)
MYSQL_PWD="$PRODPASS" mysql -u"$PRODUSER" <<SQL
CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER '$DBUSER'@'localhost' IDENTIFIED BY '$DBPASS';
GRANT ALL ON \`$DB\`.* TO '$DBUSER'@'localhost';
FLUSH PRIVILEGES;
SQL
MYSQL_PWD="$PRODPASS" mysqldump -u"$PRODUSER" --single-transaction "$PRODDB" | MYSQL_PWD="$DBPASS" mysql -u"$DBUSER" "$DB"

echo "== .env (sandbox payments, emails to log)"
cp .env.staging.example .env
set_env() { sed -i "s|^$1=.*|$1=$2|" .env; }
set_env APP_URL "https://$DOMAIN"
set_env DB_DATABASE "$DB"; set_env DB_USERNAME "$DBUSER"; set_env DB_PASSWORD "$DBPASS"
for k in SQUARE_SANDBOX_APP_ID SQUARE_SANDBOX_ACCESS_TOKEN SQUARE_SANDBOX_LOCATION_ID PAYPAL_SANDBOX_CLIENT_ID PAYPAL_SANDBOX_CLIENT_SECRET; do
  set_env "$k" "$(prodenv $k)"
done
chown apache:apache .env && chmod 640 .env

echo "== Images"
rsync -a "$PROD/storage/app/public/" storage/app/public/
chown -R apache:apache storage bootstrap/cache

asapache php artisan key:generate --force
asapache php artisan package:discover --ansi
asapache php artisan migrate --force
asapache php artisan storage:link
asapache php artisan optimize

echo "== Remove real customer data, add demo data, create admin login"
asapache php artisan staging:prepare --admin-email="$EMAIL" --force

echo "== Apache + HTTPS"
cat > /etc/httpd/conf.d/tutus-staging.conf <<CONF
<VirtualHost *:80>
    ServerName $DOMAIN
    DocumentRoot $DIR/public
    <Directory $DIR/public>
        AllowOverride All
        Require all granted
    </Directory>
    ErrorLog /var/log/httpd/tutus-staging_error.log
    CustomLog /var/log/httpd/tutus-staging_access.log combined
</VirtualHost>
CONF
apachectl configtest
systemctl reload httpd
certbot --apache -d "$DOMAIN" --non-interactive --agree-tos --redirect --register-unsafely-without-email || certbot --apache -d "$DOMAIN" --non-interactive --redirect

echo "== Helper so the claude user can manage staging (staging only)"
cat > /usr/local/bin/tutus-staging <<'HELPER'
#!/bin/bash
set -euo pipefail
cd /var/www/tutus-staging
run() { sudo -u apache -H GIT_SSH_COMMAND='ssh -i /etc/tutus-deploy/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/tutus-deploy/known_hosts' COMPOSER_HOME=/etc/tutus-deploy/composer npm_config_cache=/tmp/tutus-npm-cache "$@"; }
case "${1:-}" in
  deploy)
    run git -c safe.directory=/var/www/tutus-staging pull --ff-only origin main
    run /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --no-scripts
    run npm ci --no-audit --no-fund && run npm run build
    run php artisan package:discover --ansi
    run php artisan migrate --force
    run php artisan optimize:clear && run php artisan optimize && run php artisan filament:optimize
    echo "Staging deployed: $(run git -c safe.directory=/var/www/tutus-staging log --oneline -1)" ;;
  prepare)
    [[ "${2:-}" =~ ^[^[:space:]@]+@[^[:space:]@]+$ ]] || { echo "Usage: tutus-staging prepare <admin-email>"; exit 1; }
    run php artisan staging:prepare --admin-email="$2" --force ;;
  *) echo "Usage: tutus-staging deploy | prepare <admin-email>"; exit 1 ;;
esac
HELPER
chmod 755 /usr/local/bin/tutus-staging
echo 'claude ALL=(root) NOPASSWD: /usr/local/bin/tutus-staging' > /etc/sudoers.d/tutus-staging
chmod 440 /etc/sudoers.d/tutus-staging
visudo -cf /etc/sudoers.d/tutus-staging

echo
echo "Done: https://$DOMAIN is up. Admin: https://$DOMAIN/dashboard (password shown above)."
