#!/bin/ash
### Install/Update Scheduler Dependencies
### Safe to run on existing systems - uses idempotent operations

set -e  # Exit on error

PHP_VERSION="84"

echo "=== pi-encoder-scheduler Installation/Update ==="

### 1. Package Installation (idempotent) ###
echo " Installing packages..."
apk add --no-cache \
    nginx \
    certbot \
    certbot-nginx \
    "php${PHP_VERSION}-fpm" \
    "php${PHP_VERSION}-pdo_mysql" \
    "php${PHP_VERSION}-mbstring" \
    "php${PHP_VERSION}-json" \
    "php${PHP_VERSION}-session" \
    "php${PHP_VERSION}-pdo" \
    tailscale \
    mariadb \
    mariadb-client \
    rrdtool \
    screen \
    "php${PHP_VERSION}-gd" \
    "php${PHP_VERSION}-cli" \
    "php${PHP_VERSION}-curl" \
    "php${PHP_VERSION}-openssl"

# Symlink unversioned php CLI to the configured PHP version (e.g. /usr/bin/php -> /usr/bin/php84)
PHP_VERSIONED_BIN="$(command -v "php${PHP_VERSION}" 2>/dev/null || true)"
PHP_LINK=""
if [ -n "$PHP_VERSIONED_BIN" ]; then
    PHP_LINK="$(dirname "$PHP_VERSIONED_BIN")/php"
    if [ -L "$PHP_LINK" ] || [ ! -e "$PHP_LINK" ]; then
        ln -sfn "$PHP_VERSIONED_BIN" "$PHP_LINK"
        echo " Linked $PHP_LINK -> $PHP_VERSIONED_BIN"
    else
        echo " WARNING: $PHP_LINK already exists and is not a symlink; skipping symlink creation."
    fi
else
    echo " WARNING: php${PHP_VERSION} binary not found; skipping php symlink creation."
fi

SCRIPT_DIR=$(dirname "$0")

### 2. Service Registration (idempotent) ###
echo " Registering services..."
rc-update add tailscale default    2>/dev/null || true
rc-update add nginx default        2>/dev/null || true
rc-update add "php-fpm${PHP_VERSION}" default    2>/dev/null || true
rc-update add mariadb default      2>/dev/null || true

mkdir -p /etc/scheduler/data
chmod 775 /etc/scheduler/data 2>/dev/null || true

if [ -f "$SCRIPT_DIR/etc/init.d/stats" ]; then
    echo " Installing stats poller service..."
    cp "$SCRIPT_DIR/etc/init.d/stats" /etc/init.d/stats
    chmod 755 /etc/init.d/stats
    rc-update add stats default 2>/dev/null || true
fi

if [ -f "$SCRIPT_DIR/etc/periodic/daily/hofstra-sports-sync" ]; then
    echo " Installing daily Hofstra sports sync cron job..."
    mkdir -p /etc/periodic/daily
    cp "$SCRIPT_DIR/etc/periodic/daily/hofstra-sports-sync" /etc/periodic/daily/hofstra-sports-sync
    chmod 755 /etc/periodic/daily/hofstra-sports-sync
fi

if [ -f "$SCRIPT_DIR/etc/periodic/daily/islanders-sync" ]; then
    echo " Installing daily NY Islanders sync cron job..."
    mkdir -p /etc/periodic/daily
    cp "$SCRIPT_DIR/etc/periodic/daily/islanders-sync" /etc/periodic/daily/islanders-sync
    chmod 755 /etc/periodic/daily/islanders-sync
fi

if [ -f "$SCRIPT_DIR/etc/periodic/daily/long-island-nets-sync" ]; then
    echo " Installing daily Long Island Nets sync cron job..."
    mkdir -p /etc/periodic/daily
    cp "$SCRIPT_DIR/etc/periodic/daily/long-island-nets-sync" /etc/periodic/daily/long-island-nets-sync
    chmod 755 /etc/periodic/daily/long-island-nets-sync
fi

### 3. Nginx Configuration ###
echo " Configuring nginx..."

# Create snippets directory
mkdir -p /etc/nginx/snippets/

# Backup existing config if it exists
if [ -f /etc/nginx/http.d/default.conf ]; then
    echo " Backing up existing nginx config..."
    cp /etc/nginx/http.d/default.conf /etc/nginx/http.d/default.conf.bak.$(date +%Y%m%d%H%M%S)
fi

# Copy new config
cp "$SCRIPT_DIR/nginx_default.conf" /etc/nginx/http.d/default.conf

# Copy fastcgi-php.conf from repo
if [ -f "$SCRIPT_DIR/fastcgi-php.conf" ]; then
    echo " Installing fastcgi-php.conf..."
    cp "$SCRIPT_DIR/fastcgi-php.conf" /etc/nginx/snippets/fastcgi-php.conf
elif [ -f /etc/nginx/snippets/fastcgi-php.conf ]; then
    echo " fastcgi-php.conf already exists, skipping..."
else
    echo " WARNING: fastcgi-php.conf not found, creating basic version..."
    cat > /etc/nginx/snippets/fastcgi-php.conf << 'FASTCGI'
fastcgi_param  SCRIPT_FILENAME    $document_root$fastcgi_script_name;
fastcgi_param  QUERY_STRING       $query_string;
fastcgi_param  REQUEST_METHOD     $request_method;
fastcgi_param  CONTENT_TYPE       $content_type;
fastcgi_param  CONTENT_LENGTH     $content_length;

fastcgi_param  SCRIPT_NAME        $fastcgi_script_name;
fastcgi_param  REQUEST_URI        $request_uri;
fastcgi_param  DOCUMENT_URI       $document_uri;
fastcgi_param  DOCUMENT_ROOT      $document_root;
fastcgi_param  SERVER_PROTOCOL    $server_protocol;
fastcgi_param  REQUEST_SCHEME     $scheme;
fastcgi_param  HTTPS              $https if_not_empty;

fastcgi_param  GATEWAY_INTERFACE  CGI/1.1;
fastcgi_param  SERVER_SOFTWARE    nginx/$nginx_version;

fastcgi_param  REMOTE_ADDR        $remote_addr;
fastcgi_param  REMOTE_PORT        $remote_port;
fastcgi_param  SERVER_ADDR        $server_addr;
fastcgi_param  SERVER_PORT        $server_port;
fastcgi_param  SERVER_NAME        $server_name;

# PHP only, required if PHP was built with --enable-force-cgi-redirect
fastcgi_param  REDIRECT_STATUS    200;
FASTCGI
    echo " Created fallback fastcgi-php.conf"
fi

### 4. SSL Certificate ###
echo " Checking SSL certificate..."
# Extract first real server_name from nginx config using BusyBox-compatible awk
DOMAIN=$(awk '$1 == "server_name" { gsub(/[;\r]/, "", $2); if ($2 != "" && $2 != "_" && $2 != "localhost") { print $2; exit } }' /etc/nginx/http.d/default.conf 2>/dev/null || true)

case "$DOMAIN" in
    ""|example.com|*.example.com)
        echo " WARNING: No valid domain configured in /etc/nginx/http.d/default.conf (got '${DOMAIN:-none}'). Skipping certbot."
        echo " NOTE: Update server_name in nginx_default.conf and run certbot manually."
        ;;
    *)
        # Check if certificate already exists
        if [ -f "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" ] || certbot certificates 2>/dev/null | grep -Fq "$DOMAIN"; then
            echo " Certificate for $DOMAIN already exists, skipping certbot..."
        else
            echo " Requesting certificate for $DOMAIN..."
            if [ -n "${CERTBOT_EMAIL:-}" ]; then
                certbot certonly --nginx -d "$DOMAIN" -m "$CERTBOT_EMAIL" --non-interactive --agree-tos || \
                    echo " WARNING: Certificate request failed. Please run certbot manually."
            else
                certbot certonly --nginx -d "$DOMAIN" --register-unsafely-without-email --non-interactive --agree-tos || \
                    echo " WARNING: Certificate request failed. Please run certbot manually."
            fi
        fi
        ;;
esac

### 5. Start Services ###
echo " Starting services..."
if /etc/init.d/nginx status >/dev/null 2>&1; then
    if nginx -t >/dev/null 2>&1; then
        /etc/init.d/nginx reload 2>/dev/null || true
    else
        echo " WARNING: nginx config test failed; skipping reload. Run 'nginx -t' to inspect."
    fi
else
    /etc/init.d/nginx start 2>/dev/null || true
fi

if ! "/etc/init.d/php-fpm${PHP_VERSION}" status >/dev/null 2>&1; then
    "/etc/init.d/php-fpm${PHP_VERSION}" start 2>/dev/null || true
fi

STATS_WAS_RUNNING=0
if [ -x /etc/init.d/stats ] && /etc/init.d/stats status >/dev/null 2>&1; then
    STATS_WAS_RUNNING=1
fi

# Migrate existing stats/RRD data from legacy repo-local directory if present
if [ -d "$SCRIPT_DIR/root/data" ]; then
    if [ "$STATS_WAS_RUNNING" -eq 1 ]; then
        /etc/init.d/stats stop 2>/dev/null || true
        STATS_WAS_RUNNING=0
    fi
    migrated=0
    for f in "$SCRIPT_DIR/root/data"/*; do
        [ -e "$f" ] || continue
        base=$(basename "$f")
        if [ ! -e "/etc/scheduler/data/$base" ]; then
            mv "$f" "/etc/scheduler/data/$base"
            migrated=1
        fi
    done
    if [ "$migrated" -eq 1 ]; then
        echo " Migrated existing stats data from $SCRIPT_DIR/root/data to /etc/scheduler/data"
    fi
    rmdir "$SCRIPT_DIR/root/data" 2>/dev/null || true
fi

if [ -x /etc/init.d/stats ]; then
    if [ "$STATS_WAS_RUNNING" -eq 1 ]; then
        /etc/init.d/stats restart 2>/dev/null || true
    else
        /etc/init.d/stats start 2>/dev/null || true
    fi
fi

### 6. Database Setup (only if not already initialized) ###
echo " Checking database..."
if /etc/init.d/mariadb status >/dev/null 2>&1; then
    echo " MariaDB is already running, skipping setup..."
elif [ -d /var/lib/mysql/mysql ]; then
    echo " MariaDB already initialized, skipping setup..."
    /etc/init.d/mariadb start 2>/dev/null || true
else
    echo " Initializing MariaDB..."
    /etc/init.d/mariadb setup
    /etc/init.d/mariadb start 2>/dev/null || true
fi

### 7. phpMyAdmin Setup (if installed) ###
if [ -d /usr/share/webapps/phpmyadmin ]; then
    echo " Configuring phpMyAdmin..."
    mkdir -p /usr/share/webapps/phpmyadmin/tmp/
    chown -R nginx:nginx /usr/share/webapps/phpmyadmin
    find /usr/share/webapps/phpmyadmin -type d -exec chmod 755 {} \;
    find /usr/share/webapps/phpmyadmin -type f -exec chmod 644 {} \;
fi

### 8. Upload Directory ###
echo " Setting up upload directory..."
mkdir -p /uploads/
chown -R nginx:nginx /uploads 2>/dev/null || true
chmod -R 777 /uploads

### 9. Database Timezone Data ###
echo " Loading timezone data..."
TZ_COUNT=$(mariadb -u root -Nse "SELECT COUNT(*) FROM mysql.time_zone_name;" 2>/dev/null || echo "")
case "$TZ_COUNT" in
    ''|*[!0-9]*)
        TZ_IS_NUM=0
        ;;
    *)
        TZ_IS_NUM=1
        ;;
esac
if [ "$TZ_IS_NUM" -eq 1 ] && [ "$TZ_COUNT" -gt 0 ]; then
    echo " Timezone data already loaded ($TZ_COUNT entries), skipping..."
elif [ ! -d /usr/share/zoneinfo ]; then
    echo " Warning: /usr/share/zoneinfo not found (install tzdata package to load timezone data)"
elif [ "$TZ_IS_NUM" -eq 1 ]; then
    mariadb-tzinfo-to-sql /usr/share/zoneinfo 2>/dev/null | mariadb -u root mysql 2>/dev/null || \
        echo " Warning: Could not load timezone data"
else
    echo " Warning: Could not connect to MariaDB as root without password; skipping timezone load."
    echo " Run manually: mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -u root -p mysql"
fi

### 10. Asset Scan & Preview Repair ###
echo " Scanning and repairing assets..."
PHP_BIN="$(command -v php 2>/dev/null || command -v "php${PHP_VERSION}" 2>/dev/null || true)"
if [ -n "$PHP_BIN" ] && [ -f "$SCRIPT_DIR/root/repair_assets.php" ] && [ -f /etc/scheduler/db_info.conf ]; then
    "$PHP_BIN" "$SCRIPT_DIR/root/repair_assets.php" || \
        echo " Warning: Asset repair check encountered an error (is the database initialized?)."
else
    echo " Skipping asset repair (requires configured /etc/scheduler/db_info.conf and PHP CLI)."
fi

### 11. Final Status ###
echo ""
echo "=== Installation/Update Complete ==="
echo ""
echo " Services configured:"
echo "   - Nginx: /etc/nginx/http.d/default.conf"
echo "   - PHP-FPM: php${PHP_VERSION}-fpm"
echo "   - PHP CLI: ${PHP_LINK:-/usr/bin/php} -> ${PHP_VERSIONED_BIN:-php${PHP_VERSION}}"
echo "   - MariaDB: /var/lib/mysql"
echo "   - Stats Poller: /etc/init.d/stats"
echo "   - Stats Data: /etc/scheduler/data"
echo "   - Certbot: ${DOMAIN:-not configured}"
echo ""
echo " Next steps:"
echo "   1. Update db_info.conf with database credentials"
echo "   2. Run: mysql -u root -p < initialize.sql"
echo "   3. Run: php root/create_admin.php"
echo "   4. Configure Tailscale: tailscale up --accept-routes"
echo ""
