#!/usr/bin/env bash
# ينشئ خادم «حاضر نداء» في Oracle Cloud ضمن الموارد المجانية الدائمة، من Cloud Shell:
#
#   bash <(curl -fsSL https://raw.githubusercontent.com/tigerhilal-sys/saas/main/deploy/oracle-create.sh) nd.example.com
#
# ينشئ شبكة جديدة (المنافذ 22 و80 و443) وخادم Ubuntu 24.04 ‏ARM، ويجعل الخادم يثبّت النظام
# بنفسه حين يشير النطاق إليه. لا يعدّل ولا يحذف أي شيء موجود، وإعادة تشغيله آمنة.

NAME=hader-nd

main() {
    set -euo pipefail
    local domain="${1:-}"
    [[ "$domain" =~ ^([a-z0-9-]+\.)+[a-z]{2,}$ ]] || die "اكتب النطاق بعد الأمر، مثل: nd.example.com"
    command -v oci >/dev/null || die "شغّل هذا الأمر في Cloud Shell داخل موقع Oracle."
    C="${OCI_TENANCY:?شغّل هذا الأمر في Cloud Shell داخل موقع Oracle.}"

    local id
    id="$(find_one compute instance list --display-name "$NAME" \
        --query "data[?\"lifecycle-state\"!='TERMINATED' && \"lifecycle-state\"!='TERMINATING'] | [0].id")"
    if [ -n "$id" ]; then
        echo "الخادم $NAME موجود من قبل، فلن أنشئ غيره."
        finish "$id" "$domain"
        return
    fi

    cat <<MSG
سيُنشأ في حسابك (المنطقة: ${OCI_REGION:-الحالية}):
  - شبكة جديدة $NAME-vcn، مفتوح فيها: 22 (الدخول) و80 و443 (الموقع)
  - خادم $NAME: Ubuntu 24.04، معالجان و12 جيجا (ضمن المجاني الدائم)
    وإن كانت سعته ممتلئة: معالج و6 جيجا، ثم المجاني الصغير (1 جيجا، يكفي للتجربة)
  - وسيُنشر عليه «حاضر نداء» على $domain تلقائيًا بعد توجيه النطاق إليه
MSG
    # سطر فارغ (لصق زائد أو Enter) يعيد السؤال ولا يلغي.
    local answer=""
    while [ -z "$answer" ]; do
        read -r -p "اكتب yes أو نعم للمتابعة: " answer || break
    done
    case "${answer,,}" in
        yes | y | نعم | غثس) ;; # «غثس» هي yes ولوحة المفاتيح عربية
        *) die "أُلغي، ولم يُنشأ شيء. المكتوب: «$answer». للمتابعة أعد الأمر واكتب yes." ;;
    esac

    step "الشبكة"
    local vcn igw rt sl subnet
    vcn="$(find_one network vcn list --display-name "$NAME-vcn" --query 'data[0].id')"
    [ -n "$vcn" ] || vcn="$(create network vcn create --display-name "$NAME-vcn" --cidr-blocks '["10.20.0.0/16"]' --dns-label hadernd)"

    igw="$(find_one network internet-gateway list --vcn-id "$vcn" --query 'data[0].id')"
    [ -n "$igw" ] || igw="$(create network internet-gateway create --vcn-id "$vcn" --display-name "$NAME-igw" --is-enabled true)"

    # القواعد تُضبط على الشبكة التي أنشأها هذا السكربت فقط.
    rt="$(oci network vcn get --vcn-id "$vcn" --query 'data."default-route-table-id"' --raw-output)"
    sl="$(oci network vcn get --vcn-id "$vcn" --query 'data."default-security-list-id"' --raw-output)"
    oci network route-table update --rt-id "$rt" --force \
        --route-rules "[{\"destination\":\"0.0.0.0/0\",\"destinationType\":\"CIDR_BLOCK\",\"networkEntityId\":\"$igw\"}]" >/dev/null
    oci network security-list update --security-list-id "$sl" --force \
        --ingress-security-rules "[$(tcp 22),$(tcp 80),$(tcp 443)]" \
        --egress-security-rules '[{"destination":"0.0.0.0/0","protocol":"all"}]' >/dev/null

    subnet="$(find_one network subnet list --vcn-id "$vcn" --query 'data[0].id')"
    [ -n "$subnet" ] || subnet="$(create network subnet create --vcn-id "$vcn" --display-name "$NAME-subnet" --cidr-block 10.20.1.0/24 --dns-label web)"

    step "الخادم"
    local ad
    ad="$(oci iam availability-domain list --compartment-id "$C" --query 'data[0].name' --raw-output)"

    mkdir -p ~/.ssh
    # RSA لا ed25519: ‏Cloud Shell يعمل بوضع FIPS ويرفض ed25519.
    [ -f ~/.ssh/nd.pub ] || ssh-keygen -q -t rsa -b 4096 -N "" -f ~/.ssh/nd

    BOOT="$(mktemp)"
    trap 'rm -f "$BOOT"' EXIT
    boot_script "$domain" >"$BOOT"

    local plan shape ocpu gb
    for plan in 'VM.Standard.A1.Flex 2 12' 'VM.Standard.A1.Flex 1 6' 'VM.Standard.E2.1.Micro'; do
        read -r shape ocpu gb <<<"$plan"
        if [ -n "$ocpu" ]; then echo "محاولة: $ocpu معالج و$gb جيجا..."; else echo "محاولة: المجاني الصغير (1 جيجا)..."; fi
        id="$(launch "$shape" "$ocpu" "$gb")" || die "تعذر إنشاء الخادم. أرسل صورة الرسالة."
        [ -z "$id" ] || break
    done
    [ -n "$id" ] || die "لم يُنشأ الخادم: السعة المجانية ممتلئة الآن أو طلب Oracle التمهل. أعد الأمر نفسه بعد ساعة."
    finish "$id" "$domain"
}

die() { echo "خطأ: $*" >&2; exit 1; }
step() { echo; echo "==> $*"; }
tcp() { echo "{\"source\":\"0.0.0.0/0\",\"protocol\":\"6\",\"tcpOptions\":{\"destinationPortRange\":{\"min\":$1,\"max\":$1}}}"; }

# يطبع معرّف الخادم الجديد، أو لا شيء إن لم تتوفر سعة. يرجع 1 لأي خطأ آخر.
launch() {
    local shape="$1" image out id attempt
    local size=()
    [ -z "$2" ] || size=(--shape-config "{\"ocpus\":$2,\"memoryInGBs\":$3}")
    image="$(find_one compute image list --operating-system "Canonical Ubuntu" --operating-system-version 24.04 \
        --shape "$shape" --sort-by TIMECREATED --sort-order DESC \
        --query "data[?!contains(\"display-name\", 'Minimal')] | [0].id")" || return 1
    [ -n "$image" ] || return 0

    for attempt in 1 2 3 4; do
        if out="$(oci compute instance launch --compartment-id "$C" --availability-domain "$ad" \
            --display-name "$NAME" --shape "$shape" "${size[@]}" \
            --image-id "$image" --subnet-id "$subnet" --assign-public-ip true \
            --ssh-authorized-keys-file ~/.ssh/nd.pub --user-data-file "$BOOT" \
            --wait-for-state RUNNING --query 'data.id' --raw-output 2>&1)"; then
            grep -o 'ocid1\.instance\.[^"[:space:]]*' <<<"$out" | tail -1
            return 0
        fi
        if grep -qiE 'TooManyRequests|too many requests' <<<"$out"; then
            echo "  Oracle يطلب التمهل، أنتظر دقيقتين... (لا تقفل النافذة)" >&2
            sleep 120
            # ربما أُنشئ الخادم فعلًا: لا ننشئ ثانيًا.
            id="$(find_one compute instance list --display-name "$NAME" \
                --query "data[?\"lifecycle-state\"!='TERMINATED' && \"lifecycle-state\"!='TERMINATING'] | [0].id")"
            [ -z "$id" ] || { echo "$id"; return 0; }
            continue
        fi
        if grep -qiE 'out of (host )?capacity|OutOfCapacity|OutOfHostCapacity|LimitExceeded' <<<"$out"; then
            echo "  غير متاح الآن." >&2
            sleep 20
            return 0
        fi
        echo "$out" >&2
        return 1
    done
}

# يطبع المعرّف أو لا شيء.
find_one() {
    local v
    v="$(oci "$@" --compartment-id "$C" --raw-output)" || return 1
    [ "$v" = null ] || [ "$v" = None ] || printf '%s' "$v"
}
create() {
    oci "$@" --compartment-id "$C" --wait-for-state AVAILABLE --query 'data.id' --raw-output
}

# يعمل على الخادم عند أول إقلاع: ينتظر توجيه النطاق ثم يشغّل المثبّت، ويعيد المحاولة عند الفشل.
boot_script() {
    cat <<BOOT
#!/bin/bash
exec >>/var/log/hader-install.log 2>&1
domain=$1
until ip=\$(curl -4 -fsS --max-time 10 https://api.ipify.org) && getent ahostsv4 "\$domain" | awk '{print \$1}' | grep -qxF "\$ip"; do
    echo "\$(date -Is) بانتظار توجيه \$domain إلى \$ip"
    sleep 60
done
until curl -fsSL https://raw.githubusercontent.com/tigerhilal-sys/saas/main/deploy/install.sh | bash -s -- "\$domain"; do
    echo "\$(date -Is) لم يكتمل، إعادة المحاولة بعد 15 دقيقة"
    sleep 900
done
BOOT
}

finish() {
    local ip
    ip="$(oci compute instance list-vnics --instance-id "$1" --query 'data[0]."public-ip"' --raw-output)"
    cat <<MSG

✅ الخادم جاهز. عنوانه: $ip

بقي عليك خطوة واحدة: في إعدادات نطاقك أضف سجلًا:
    النوع A   |   الاسم ${2%%.*}   |   القيمة $ip

بعدها بنحو 10 دقائق يفتح https://$2
لمتابعة التثبيت:
    ssh -i ~/.ssh/nd ubuntu@$ip 'tail -f /var/log/hader-install.log'
MSG
}

main "$@"
