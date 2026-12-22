#!/usr/bin/env bash
# استعادة نسخة إلى قاعدة فارغة. لا يكتب أبدًا فوق قاعدة فيها جداول.
# الاستخدام: BACKUP_PASSPHRASE_FILE=... scripts/restore.sh <ملف> <اسم القاعدة>
# أنشئ القاعدة أولًا: database/setup/roles.sql مع -v db=<اسم القاعدة>
set -euo pipefail
source "$(dirname "$0")/_env.sh"

file="${1:?ملف النسخة}"
db="${2:?اسم القاعدة الهدف}"
: "${BACKUP_PASSPHRASE_FILE:?حدد BACKUP_PASSPHRASE_FILE}"
export PGPASSWORD="$(env_get DB_OWNER_PASSWORD)"
conn=(-h "$(env_get DB_HOST 127.0.0.1)" -p "$(env_get DB_PORT 5432)" -U "$(env_get DB_OWNER_USERNAME hc_owner)")

tables="$(psql "${conn[@]}" -d "$db" -Atc "select count(*) from pg_tables where schemaname = 'public'")"
if [ "$tables" != "0" ]; then
  echo "القاعدة $db ليست فارغة ($tables جدولًا). أنشئ قاعدة جديدة." >&2
  exit 1
fi
gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$BACKUP_PASSPHRASE_FILE" -d "$file" \
  | pg_restore "${conn[@]}" -d "$db" --exit-on-error --single-transaction
echo "تمت الاستعادة إلى $db"
