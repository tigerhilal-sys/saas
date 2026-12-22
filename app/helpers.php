<?php

use Illuminate\Support\Carbon;

/** المبالغ تُخزن بالهللة (عدد صحيح). */
function money(?int $halalas): string
{
    return number_format(($halalas ?? 0) / 100, 2).' ر.س';
}

function dt(mixed $value, string $format = 'Y-m-d H:i'): string
{
    return $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($format) : '—';
}

/** يوحّد أرقام الجوال السعودية إلى +9665XXXXXXXX، ويعيد null لغير الصالح. */
function saudi_phone(?string $input): ?string
{
    $d = strtr((string) $input, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    $d = preg_replace('/[\s\-()]/', '', $d);

    return preg_match('/^(?:\+966|00966|966|0)?(5\d{8})$/', $d, $m) ? '+966'.$m[1] : null;
}

function hmac(string $value): string
{
    return hash_hmac('sha256', $value, (string) config('app.key'));
}

/** يمنع تنفيذ الصيغ عند فتح ملفات CSV في Excel. */
function csv_safe(mixed $v): string
{
    $v = (string) $v;

    return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'".$v : $v;
}

const STATUS_AR = [
    'received' => 'مستلم', 'preparing' => 'قيد التجهيز', 'ready' => 'جاهز',
    'called' => 'تم النداء', 'delivered' => 'تم التسليم', 'cancelled' => 'ملغي',
];

const STATE_AR = [
    'pending' => 'بانتظار التحقق', 'trial' => 'تجربة مجانية', 'active' => 'اشتراك فعال',
    'grace' => 'فترة سماح', 'expired' => 'منتهي', 'suspended' => 'موقوف',
];

const ROLE_AR = ['owner' => 'مالك المنشأة', 'manager' => 'مدير', 'cashier' => 'كاشير', 'kitchen' => 'مطبخ'];

const ACTIVITY_AR = ['restaurant' => 'مطعم', 'cafe' => 'كافيه', 'bakery' => 'مخبز وحلويات', 'foodtruck' => 'عربة طعام', 'other' => 'أخرى'];
