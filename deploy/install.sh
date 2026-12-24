#!/usr/bin/env bash
# تثبيت «حاضر نداء» على خادم Ubuntu 24.04 مخصص له (x86 أو ARM).
#
#   curl -fsSL https://raw.githubusercontent.com/tigerhilal-sys/saas/main/deploy/install.sh | sudo bash -s -- nd.example.com you@example.com
#
# المعامل الأول: النطاق. الثاني (اختياري): بريد تنبيهات شهادة Let's Encrypt.
# يمكن إعادة تشغيله بأمان: لا يغيّر المفاتيح ولا كلمات المرور ولا البيانات الموجودة.
# لا يحتوي أي سر؛ كل الأسرار تُولَّد على الخادم وتبقى فيه.

# كل شيء داخل دالة: عند التشغيل بـ curl | bash يُقرأ الملف كاملًا قبل أن يبدأ.
main() {
    set -euo pipefail
    local domain="${1:-}" le_email="${2:-}"
    local repo="${REPO_URL:-https://github.com/tigerhilal-sys/saas.git}"
    local app=/var/www/hader-call

    [ "$(id -u)" = 0 ] || die "شغّله بـ sudo."
    [[ "$domain" =~ ^([a-z0-9-]+\.)+[a-z]{2,}$ ]] || die "اكتب النطاق، مثل: sudo bash install.sh nd.example.com"
    . /etc/os-release
    [ "$ID" = ubuntu ] && [ "$VERSION_ID" = 24.04 ] || die "هذا السكربت لـ Ubuntu 24.04 فقط (الموجود: $PRETTY_NAME)."

    # خادم مخصص فقط: لا نلمس خادمًا عليه مواقع أخرى.
    local other
    other="$(ls /etc/nginx/sites-enabled 2>/dev/null | grep -vxE 'default|hader-call' || true)"
    [ -z "$other" ] || die "على هذا الخادم مواقع أخرى ($other). ثبّت على خادم مستقل."

    add_swap

    step "تثبيت الحزم"
    export DEBIAN_FRONTEND=noninteractive COMPOSER_ALLOW_SUPERUSER=1
    apt-get update -qq </dev/null
    apt-get install -y -qq nginx postgresql postgresql-client cron certbot git unzip gnupg openssl curl ca-certificates composer \
        php8.3-fpm php8.3-cli php8.3-pgsql php8.3-gmp php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl </dev/null >/dev/null

    open_firewall

    step "جلب الكود"
    if [ -d "$app/.git" ]; then
        echo "الكود موجود. للتحديث استخدم deploy/update.sh."
    else
        git clone -q "$repo" "$app" </dev/null
    fi
    cd "$app"
    # صلاحية التنفيذ التي يضيفها المثبّت لا تُعد تعديلًا، حتى لا يتعطل git pull لاحقًا.
    git config core.fileMode false
    composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress -q </dev/null

    systemctl enable -q --now postgresql

    step "الإعدادات وقاعدة البيانات"
    if [ ! -f .env ]; then
        install -m 640 -o root -g www-data .env.example .env
        set_env APP_URL "https://$domain"
        set_env DB_PASSWORD "$(openssl rand -hex 24)"
        set_env DB_PLATFORM_PASSWORD "$(openssl rand -hex 24)"
        set_env DB_OWNER_PASSWORD "$(openssl rand -hex 24)"
        set_env HADER_ADMIN_PATH "admin-$(openssl rand -hex 4)"
        # لا يُرسل أي بريد إلى أن تُضبط بيانات SMTP. عنوان المرسل لازم حتى لا تتعطل الصفحات.
        set_env MAIL_MAILER log
        set_env MAIL_FROM_ADDRESS "no-reply@$domain"
        set_env VAPID_SUBJECT "https://$domain"
    fi
    chown root:www-data .env
    chmod 640 .env
    [ -n "$(env_value APP_KEY)" ] || php artisan key:generate --force -q </dev/null
    if [ -z "$(env_value VAPID_PRIVATE_KEY)" ]; then
        local keys
        keys="$(php artisan hader:vapid </dev/null)"
        set_env VAPID_PUBLIC_KEY "$(sed -n 's/^VAPID_PUBLIC_KEY=//p' <<<"$keys")"
        set_env VAPID_PRIVATE_KEY "$(sed -n 's/^VAPID_PRIVATE_KEY=//p' <<<"$keys")"
    fi

    # كلمات المرور تمر بالإدخال القياسي لا بسطر الأوامر، فلا تظهر في قائمة العمليات.
    {
        printf "\\\\set owner_pw '''%s'''\n" "$(env_value DB_OWNER_PASSWORD)"
        printf "\\\\set app_pw '''%s'''\n" "$(env_value DB_PASSWORD)"
        printf "\\\\set platform_pw '''%s'''\n" "$(env_value DB_PLATFORM_PASSWORD)"
        printf "\\\\set db %s\n" "$(env_value DB_DATABASE)"
        cat database/setup/roles.sql
    } | runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 -d postgres >/dev/null

    mkdir -p storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
    chown -R www-data:www-data storage bootstrap/cache
    artisan migrate --database=owner --force
    artisan db:seed --force
    artisan config:cache
    artisan route:cache
    artisan view:cache

    step "النسخ الاحتياطي والمهام"
    install -d -m 700 /etc/hader-call
    [ -f /etc/hader-call/backup.pass ] || (umask 077 && openssl rand -base64 32 >/etc/hader-call/backup.pass)
    chmod +x scripts/*.sh deploy/*.sh
    install -m 644 deploy/crontab /etc/cron.d/hader-call
    install -m 644 deploy/hader-call-queue.service /etc/systemd/system/hader-call-queue.service
    systemctl daemon-reload
    systemctl enable -q --now cron php8.3-fpm hader-call-queue
    systemctl restart php8.3-fpm hader-call-queue

    step "nginx وشهادة HTTPS"
    local ready=1
    rm -f /etc/nginx/sites-enabled/default
    mkdir -p /var/www/letsencrypt
    if [ ! -f "/etc/letsencrypt/live/$domain/fullchain.pem" ]; then
        # مؤقتًا: يخدم تحقق الشهادة فقط. لا يعمل النظام دون HTTPS.
        cat >/etc/nginx/sites-available/hader-call <<CONF
server {
    listen 80;
    server_name $domain;
    location /.well-known/acme-challenge/ { root /var/www/letsencrypt; }
    location / { return 503; }
}
CONF
        enable_site
        local account=(--register-unsafely-without-email)
        [ -z "$le_email" ] || account=(-m "$le_email" --no-eff-email)
        certbot certonly --webroot -w /var/www/letsencrypt -d "$domain" --agree-tos -n "${account[@]}" \
            --deploy-hook 'systemctl reload nginx' </dev/null || ready=0
    fi

    if [ "$ready" = 0 ]; then
        cat <<MSG

⚠️  التثبيت تم، لكن شهادة HTTPS لم تصدر. تأكد من:
    1) سجل DNS من نوع A لـ $domain يشير إلى عنوان هذا الخادم.
    2) المنفذان 80 و443 مفتوحان في Oracle (Security List في شبكة VCN).
ثم أعد تشغيل الأمر نفسه.
MSG
        return 1
    fi
    sed "s/call\.example\.com/$domain/g" deploy/nginx.conf >/etc/nginx/sites-available/hader-call
    enable_site

    cat <<MSG

✅ تم التثبيت.

الموقع:       https://$domain
لوحة المالك:  https://$domain/$(env_value HADER_ADMIN_PATH)/login    ← احفظ هذا الرابط، لا يُنشر

بقي عليك:
 1) أنشئ حساب مالك المنصة:
      cd $app && sudo -u www-data php artisan hader:super-admin
 2) احفظ خارج الخادم (بدونهما تضيع البيانات المشفرة والنسخ):
      sudo grep ^APP_KEY $app/.env
      sudo cat /etc/hader-call/backup.pass
 3) البريد: اكتب بيانات SMTP في $app/.env (MAIL_MAILER=smtp وما بعدها) ثم:
      cd $app && sudo -u www-data php artisan config:cache && sudo systemctl restart hader-call-queue
    قبل ذلك لا يصل رمز التحقق لأحد، فلا يكتمل تسجيل أي منشأة.
MSG
}

die() { echo "خطأ: $*" >&2; exit 1; }
step() { echo; echo "==> $*"; }
artisan() { runuser -u www-data -- php artisan "$@" -q </dev/null; }
env_value() { sed -n "s/^$1=//p" .env | tail -1 | sed 's/[[:space:]]*#.*//; s/^"//; s/"$//'; }

# القيم مولدة (أرقام وحروف) أو روابط؛ الفاصل | لا يظهر فيها.
set_env() {
    if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else echo "$1=$2" >>.env; fi
}

# الخوادم الصغيرة (أقل من 2 جيجا) تحتاج swap وإلا توقف التثبيت أو قاعدة البيانات.
add_swap() {
    [ "$(awk '/^MemTotal:/{print $2}' /proc/meminfo)" -lt 1900000 ] || return 0
    [ -z "$(swapon --show --noheadings)" ] || return 0
    step "ذاكرة إضافية (swap)"
    [ -f /swapfile ] || fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap -q /swapfile
    swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >>/etc/fstab
}

# صور Ubuntu من Oracle تحجب كل المنافذ عدا SSH بقواعد iptables.
open_firewall() {
    command -v iptables >/dev/null || return 0
    iptables -S INPUT 2>/dev/null | grep -qE -- '-j (REJECT|DROP)|-P INPUT DROP' || return 0
    local p
    for p in 80 443; do
        iptables -C INPUT -p tcp --dport "$p" -j ACCEPT 2>/dev/null || iptables -I INPUT -p tcp --dport "$p" -j ACCEPT
    done
    if command -v netfilter-persistent >/dev/null; then netfilter-persistent save >/dev/null; fi
}

enable_site() {
    ln -sfn /etc/nginx/sites-available/hader-call /etc/nginx/sites-enabled/hader-call
    nginx -t -q
    systemctl enable -q --now nginx
    systemctl reload nginx
}

main "$@"
