<?php

namespace App\Pos;

use App\Models\Tenant;
use App\Services\Access;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * إتاحة الموصلات: تنفيذ معتمد + تفعيل من مالك المنصة + ضمن باقة المنشأة.
 * تُقرأ من الخادم عند الربط وعند كل استقبال أو مزامنة.
 */
final class Providers
{
    public static function row(string $provider): ?object
    {
        return DB::table('pos_providers')->where('provider', $provider)->first();
    }

    public static function enabled(string $provider): bool
    {
        $class = Hub::CONNECTORS[$provider] ?? null;

        return $class && $class::AVAILABILITY === Connector::AVAILABILITY && (bool) self::row($provider)?->is_enabled;
    }

    /** مفاتيح التطبيق المركزية للمنصة (مثل OAuth client) وبيئتها. لا تُعرض لأي منشأة. */
    public static function app(string $provider): array
    {
        $row = self::row($provider);
        $keys = $row?->credentials ? json_decode(Crypt::decryptString($row->credentials), true) : [];

        return $keys + ['mode' => $row->mode ?? 'sandbox'];
    }

    public static function inPlan(Tenant $tenant, string $provider): bool
    {
        $features = Access::plan($tenant)?->features ?? [];
        if (empty($features['pos'])) {
            return false;
        }

        // باقة لم تُحدَّد لها قائمة تشمل كل الأنظمة المفعلة.
        return ! isset($features['pos_providers']) || in_array($provider, $features['pos_providers'], true);
    }

    public static function usable(Tenant $tenant, string $provider): bool
    {
        return self::enabled($provider) && self::inPlan($tenant, $provider);
    }

    public static function oauthReady(string $provider): bool
    {
        $class = Hub::CONNECTORS[$provider] ?? null;
        if (! $class || ! is_subclass_of($class, OAuthConnector::class)) {
            return false;
        }
        $app = self::app($provider);

        return ! empty($app['client_id']) && ! empty($app['client_secret']);
    }
}
