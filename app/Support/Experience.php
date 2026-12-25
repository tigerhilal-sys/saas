<?php

namespace App\Support;

use App\Models\Tenant;

/** إعدادات تجربة العميل لكل منشأة، مع قيمها الافتراضية. */
final class Experience
{
    public const DEFAULTS = [
        'qr_smart' => true,
        'qr_window' => 20,
        'qr_manual' => true,
        'pwa_install' => true,
        'push_enabled' => true,
        'push_preparing' => false,
        'push_ready' => false,
        'push_called' => true,
        'text_called' => 'حاضر! طلبك جاهز، تفضل لاستلامه.',
        'text_update' => 'تم تحديث حالة طلبك، افتح حاضر نداء لمتابعته.',
        'text_thanks' => 'شكرًا لك! سعدنا بخدمتك',
    ];

    public static function get(Tenant $tenant, string $key): mixed
    {
        $value = $tenant->setting($key);

        return $value === null || $value === '' ? self::DEFAULTS[$key] : $value;
    }
}
