#!/usr/bin/env bash
# اختبار حقيقي: ينسخ قاعدة، يستعيدها في قاعدة جديدة، ويقارن البيانات والعزل وفك التشفير.
# يحتاج psql بحساب postgres (PGSUPER، الافتراضي: su postgres -c psql). للتطوير والاختبار فقط.
set -euo pipefail
cd "$(dirname "$0")/.."
source scripts/_env.sh
SRC="${1:-$(env_get DB_DATABASE hader_call)}"
DST="${SRC}_restore_check"
work="$(mktemp -d)"
super() { su postgres -c "psql -v ON_ERROR_STOP=1 -Atq -d $1" ; }
cleanup() { echo "DROP DATABASE IF EXISTS $DST;" | super postgres; rm -rf "$work"; }
trap cleanup EXIT

head -c 32 /dev/urandom | base64 > "$work/pass"
printf 'DROP DATABASE IF EXISTS %s;\nCREATE DATABASE %s OWNER hc_owner ENCODING %s TEMPLATE template0;\n' "$DST" "$DST" "'UTF8'" | super postgres
printf 'REVOKE ALL ON SCHEMA public FROM PUBLIC;\nALTER SCHEMA public OWNER TO hc_owner;\nGRANT USAGE ON SCHEMA public TO hc_app, hc_platform;\n' | super "$DST"

file="$(DB_NAME="$SRC" BACKUP_DIR="$work" BACKUP_PASSPHRASE_FILE="$work/pass" scripts/backup.sh)"
echo "PASS نسخة مشفرة: $(du -h "$file" | cut -f1)"
if head -c 5 "$file" | grep -q PGDMP; then echo "FAIL النسخة غير مشفرة"; exit 1; fi
BACKUP_PASSPHRASE_FILE="$work/pass" scripts/restore.sh "$file" "$DST" >/dev/null
echo "PASS استعادة في قاعدة جديدة"
if BACKUP_PASSPHRASE_FILE="$work/pass" scripts/restore.sh "$file" "$DST" >/dev/null 2>&1; then
  echo "FAIL كتب فوق قاعدة غير فارغة"; exit 1
else echo "PASS يرفض الكتابة فوق قاعدة غير فارغة"; fi
echo wrong-passphrase > "$work/bad"
if gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$work/bad" -d "$file" >/dev/null 2>&1; then
  echo "FAIL فُكت بعبارة خاطئة"; exit 1
else echo "PASS لا تُفك بعبارة خاطئة"; fi

counts() {
  echo "select format('%s=%s', tablename, (xpath('/row/c/text()', query_to_xml(format('select count(*) as c from public.%I', tablename), false, true, '')))[1]) from pg_tables where schemaname='public' order by 1;" | super "$1"
}
diff <(counts "$SRC") <(counts "$DST") && echo "PASS عدد الصفوف مطابق في كل جدول ($(counts "$DST" | wc -l) جدولًا)"
counts "$DST" | grep -E '^(tenants|orders|invoices)=' | tr '\n' ' '; echo

objects() { echo "select (select count(*) from pg_policies) || '/' || (select count(*) from pg_trigger where not tgisinternal) || '/' || (select count(*) from pg_proc where proname like 'hc\_%');" | super "$1"; }
[ "$(objects "$SRC")" = "$(objects "$DST")" ] && echo "PASS السياسات والمشغلات والدوال مطابقة: $(objects "$DST")"

n="$(PGPASSWORD="$(env_get DB_PASSWORD)" psql -h 127.0.0.1 -U hc_app -d "$DST" -Atc 'select count(*) from orders')"
[ "$n" = "0" ] && echo "PASS العزل فعّال بعد الاستعادة (بلا سياق منشأة: صفر صفوف)" || { echo "FAIL العزل: $n"; exit 1; }
if PGPASSWORD="$(env_get DB_PLATFORM_PASSWORD)" psql -h 127.0.0.1 -U hc_platform -d "$DST" -Atc 'select count(*) from orders' >/dev/null 2>&1; then
  echo "FAIL دور المنصة يقرأ الطلبات"; exit 1
else echo "PASS دور المنصة محجوب عن الطلبات"; fi

DB_DATABASE="$DST" php artisan tinker --execute '
  $id = App\Support\Tenancy::all()[0] ?? null;
  App\Support\Tenancy::set($id);
  $c = App\Models\Customer::first();
  echo $c === null ? "SKIP لا يوجد عملاء لفحص فك التشفير\n" : (str_starts_with($c->phone, "+966") ? "PASS فك تشفير الجوال بمفتاح APP_KEY\n" : "FAIL فك التشفير\n");
'
