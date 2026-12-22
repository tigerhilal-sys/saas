#!/usr/bin/env bash
# نسخة احتياطية مشفرة (AES-256) لقاعدة حاضر نداء.
# المطلوب: BACKUP_PASSPHRASE_FILE (ملف 0600 يحوي عبارة التشفير، يُحفظ خارج الخادم أيضًا).
# اختياري: BACKUP_DIR، RETENTION_DAYS (30).
# تنبيه: احتفظ بقيمة APP_KEY منفصلة؛ بدونها لا تُفك الحقول المشفرة (الجوالات والمفاتيح).
set -euo pipefail
source "$(dirname "$0")/_env.sh"

: "${BACKUP_PASSPHRASE_FILE:?حدد BACKUP_PASSPHRASE_FILE}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/hader-call}"
RETENTION_DAYS="${RETENTION_DAYS:-30}"
DB="${DB_NAME:-$(env_get DB_DATABASE hader_call)}"
umask 077
mkdir -p "$BACKUP_DIR"
out="$BACKUP_DIR/$DB-$(date +%Y%m%d-%H%M%S).dump.gpg"
trap 'rm -f "$out.part"' EXIT

# يعمل بمالك الجداول: يقرأ كل الصفوف، ويفشل pg_dump صراحةً إن حجبت RLS شيئًا.
PGPASSWORD="$(env_get DB_OWNER_PASSWORD)" pg_dump -Fc \
  -h "$(env_get DB_HOST 127.0.0.1)" -p "$(env_get DB_PORT 5432)" -U "$(env_get DB_OWNER_USERNAME hc_owner)" "$DB" \
  | gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$BACKUP_PASSPHRASE_FILE" --symmetric --cipher-algo AES256 -o "$out.part"

# تحقق أن الملف يُفك ويُقرأ قبل اعتماده.
gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$BACKUP_PASSPHRASE_FILE" -d "$out.part" | pg_restore --list >/dev/null
mv "$out.part" "$out"
find "$BACKUP_DIR" -name "$DB-*.dump.gpg" -mtime +"$RETENTION_DAYS" -delete
echo "$out"
