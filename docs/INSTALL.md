# التشغيل والتثبيت والتحديث

## المتطلبات
- PHP 8.3 مع: `pdo_pgsql`, `gmp` (إلزامي لإشعارات الويب), `mbstring`, `xml`, `curl`, `openssl`
- PostgreSQL 16، Composer 2، ‏nginx + PHP-FPM، ‏`gpg` و`pg_dump` للنسخ الاحتياطي
- نطاق فرعي مستقل بشهادة TLS (مثل `call.example.com`). ‏Web Push لا يعمل دون HTTPS.

## تشغيل محلي للتطوير
```bash
composer install
cp .env.example .env    # ثم: APP_ENV=local, APP_DEBUG=true, APP_URL=http://127.0.0.1:8000,
                        # SESSION_SECURE_COOKIE=false, MAIL_MAILER=log, HADER_PAYMENT_SIMULATOR=true
php artisan key:generate
psql -U postgres -v owner_pw="'...'" -v app_pw="'...'" -v platform_pw="'...'" -v db=hader_call -f database/setup/roles.sql
php artisan migrate --database=owner
php artisan db:seed                      # مسودة الباقات (غير منشورة)
php artisan hader:vapid                  # انسخ الناتج إلى .env
php artisan hader:super-admin            # حساب مالك المنصة
PHP_CLI_SERVER_WORKERS=4 php artisan serve --no-reload
php artisan queue:work                   # في طرفية ثانية
php artisan schedule:work                # في طرفية ثالثة
```
رمز التحقق عند التسجيل محليًا يُكتب في `storage/logs/laravel.log`.

## تثبيت على خادم
> لا يُنفَّذ على الإنتاج دون موافقة مالك المشروع. ثبّت على خادم تجريبي أولًا.

### إنشاء الخادم في Oracle Cloud (من Cloud Shell)
```bash
bash <(curl -fsSL https://raw.githubusercontent.com/tigerhilal-sys/saas/main/deploy/oracle-create.sh) nd.example.com
```
ينشئ شبكة وخادمًا ضمن المجاني الدائم، ثم يثبّت الخادم النظام بنفسه بعد توجيه النطاق إليه.

### بأمر واحد (خادم Ubuntu 24.04 مخصص)
وجّه سجل DNS للنطاق إلى الخادم وافتح المنفذين 80 و443، ثم:
```bash
curl -fsSL https://raw.githubusercontent.com/tigerhilal-sys/saas/main/deploy/install.sh | sudo bash -s -- nd.example.com you@example.com
```
ينفذ السكربت الخطوات 1–9 أدناه ويطبع ما بقي. إعادة تشغيله آمنة ولا تغيّر المفاتيح ولا البيانات.

### يدويًا
1. انسخ المشروع إلى `/var/www/hader-call` ثم `composer install --no-dev --optimize-autoloader`.
2. أنشئ `.env` من `.env.example` واملأه، ثم `php artisan key:generate`. **احفظ `APP_KEY` خارج الخادم.**
3. أنشئ الأدوار والقاعدة بـ `database/setup/roles.sql` بكلمات مرور قوية مختلفة.
4. `php artisan migrate --database=owner --force && php artisan db:seed --force`
5. `chown -R www-data storage bootstrap/cache`، و`chmod 640 .env`.
6. `deploy/nginx.conf` ← إعدادات nginx (عدّل النطاق والشهادة).
7. `deploy/hader-call-queue.service` ← `/etc/systemd/system/` ثم `systemctl enable --now hader-call-queue`.
8. `deploy/crontab` ← `/etc/cron.d/hader-call`، وأنشئ `/etc/hader-call/backup.pass` (صلاحية 600).
9. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
10. `php artisan hader:super-admin` ثم ادخل `/admin/login` وأعدّ التحقق الثنائي.

## الإعداد بعد التثبيت (من لوحة المالك)
1. **إعدادات المنصة:** بيانات البائع، الرقم الضريبي إن وُجد، مدة التجربة، السماح.
2. **الباقات:** راجع الأسعار، ثم فعّل «نشر الأسعار» بعد اعتمادها.
3. **بوابات الدفع:** أضف البوابة وأدخل مفاتيح Sandbox، اختبر الاتصال واستقبال Webhook، وسجّل عنوان الإشعار في لوحة المزود، وأتمّ دورة دفع تجريبية، ثم أدخل مفاتيح Production وغيّر الوضع.
4. **تكاملات POS:** عطّل ما لا تريد إتاحته، ووزّع الأنظمة على الباقات من «الباقات»، وأدخل تطبيق Square إن أردت OAuth.
5. **SMS:** ‏`SMS_DRIVER=taqnyat` مع المفتاح واسم المرسل، وجرّب رسالة فعلية.

## التحديث
```bash
git pull   # أو انسخ الإصدار الجديد
BACKUP_PASSPHRASE_FILE=/etc/hader-call/backup.pass deploy/update.sh
```

## النسخ الاحتياطي والاستعادة
```bash
BACKUP_PASSPHRASE_FILE=... scripts/backup.sh                      # يطبع مسار الملف المشفر
psql -U postgres ... -v db=hader_call_new -f database/setup/roles.sql   # بنفس كلمات المرور الحالية
BACKUP_PASSPHRASE_FILE=... scripts/restore.sh <file> hader_call_new    # ثم وجّه DB_DATABASE إليها
bash tests/backup_restore_test.sh                                 # اختبار استعادة كامل (تطوير)
```
تنبيه: `roles.sql` يضبط كلمات مرور الأدوار؛ مرّر الحالية نفسها وإلا توقف التطبيق. وللاستعادة تحتاج ملف النسخة وعبارة التشفير و`APP_KEY` معًا.
