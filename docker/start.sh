
#!/bin/bash

set -euo pipefail

echo "Starting MS Enterprises backend..."
echo "Startup time: $(date -u)"
echo "PHP version:"
php -v

echo "Container memory limit:"
if [ -r /sys/fs/cgroup/memory.max ]; then
    cat /sys/fs/cgroup/memory.max
fi

echo "Available disk space:"
df -h /var/lib/mysql

: "${APP_KEY:?APP_KEY is required}"
: "${DB_PASSWORD:?DB_PASSWORD is required}"
: "${ADMIN_EMAIL:?ADMIN_EMAIL is required}"
: "${ADMIN_PASSWORD:?ADMIN_PASSWORD is required}"
# phpMyAdmin security configuration
: "${PMA_AUTH_USER:?PMA_AUTH_USER is required}"
: "${PMA_AUTH_PASSWORD:?PMA_AUTH_PASSWORD is required}"
: "${PMA_BLOWFISH_SECRET:?PMA_BLOWFISH_SECRET is required}"

if [ "${#PMA_BLOWFISH_SECRET}" -ne 32 ]; then
    echo "PMA_BLOWFISH_SECRET must be exactly 32 characters."
    exit 1
fi

printf '%s\n' "$PMA_AUTH_PASSWORD" | htpasswd -ciB \
    /etc/apache2/.phpmyadmin-htpasswd "$PMA_AUTH_USER"

chown root:www-data /etc/apache2/.phpmyadmin-htpasswd
chmod 640 /etc/apache2/.phpmyadmin-htpasswd

# Restrict database credentials to SQL-safe characters.
if [[ ! "$DB_PASSWORD" =~ ^[a-zA-Z0-9_-]{16,}$ ]]; then
    echo "DB_PASSWORD must contain at least 16 letters, digits, underscores or hyphens."
    exit 1
fi

mkdir -p /run/mysqld
chown mysql:mysql /run/mysqld
chown -R mysql:mysql /var/lib/mysql

if [ ! -d /var/lib/mysql/mysql ]; then
    echo "Initializing database server..."
    mariadb-install-db --user=mysql --datadir=/var/lib/mysql
fi

echo "Starting temporary database server..."

mariadbd --user=mysql --bind-address=127.0.0.1 &
MYSQL_PID=$!

trap 'kill "$MYSQL_PID" 2>/dev/null || true' EXIT

READY=0

for i in $(seq 1 60); do
    if mariadb-admin --protocol=socket ping --silent; then
        READY=1
        break
    fi
    sleep 1
done

if [ "$READY" -ne 1 ]; then
    echo "Database startup failed."
    exit 1
fi

echo "Creating application database..."

mariadb --protocol=socket -u root <<SQL
CREATE DATABASE IF NOT EXISTS ms
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS 'ms_user'@'127.0.0.1'
IDENTIFIED BY '${DB_PASSWORD}';

ALTER USER 'ms_user'@'127.0.0.1'
IDENTIFIED BY '${DB_PASSWORD}';

GRANT ALL PRIVILEGES ON ms.* TO 'ms_user'@'127.0.0.1';

FLUSH PRIVILEGES;
SQL

cd /var/www/html

echo "Running Laravel migrations..."

php artisan config:clear
php artisan migrate --force

echo "Creating initial admin account..."

php artisan tinker --execute='
$user = \App\Models\User::firstOrNew([
    "email" => getenv("ADMIN_EMAIL")
]);

if (!$user->exists) {
    $user->name = "Super Administrator";
    $user->password = getenv("ADMIN_PASSWORD");
    $user->role = "super_admin";
    $user->is_active = true;
    $user->save();
}
'

if [ ! -L public/storage ]; then
    php artisan storage:link
fi
php artisan config:cache

chown -R www-data:www-data storage bootstrap/cache

echo "Stopping temporary database server..."

mariadb-admin --protocol=socket -u root shutdown
wait "$MYSQL_PID"
trap - EXIT
echo "Validating Apache configuration..."
apache2ctl configtest
echo "Starting application services..."

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/app.conf
