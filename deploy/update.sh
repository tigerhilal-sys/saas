#!/usr/bin/env bash
# تحديث على الخادم بعد جلب الإصدار الجديد. يأخذ نسخة احتياطية أولًا ويتوقف عند أي خطأ.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${BACKUP_PASSPHRASE_FILE:?حدد BACKUP_PASSPHRASE_FILE}"
scripts/backup.sh
php artisan down --retry=30
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan migrate --database=owner --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
chown -R www-data:www-data storage bootstrap/cache
php artisan queue:restart
php artisan up
