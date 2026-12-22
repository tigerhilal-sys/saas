<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class Settings
{
    public const DEFAULTS = [
        'trial_days' => 30,
        'trial_plan' => 'pro',
        'grace_days' => 5,
        'reminder_days' => [7, 3, 1],
        'pricing_published' => false,
        'prices_include_vat' => false,
        'seller_name' => 'حاضر',
        'seller_vat_number' => '',
        'seller_cr_number' => '',
        'seller_address' => '',
        'support_email' => 'support@ihader.com',
        'sms_pack_size' => 500,
        'sms_pack_price' => 8900,
        'recall_cooldown' => 30,
    ];

    public static function get(string $key, ?string $connection = null): mixed
    {
        $row = DB::connection($connection)->table('platform_settings')->where('key', $key)->value('value');

        return $row === null ? (self::DEFAULTS[$key] ?? null) : json_decode($row, true);
    }

    public static function set(string $key, mixed $value): void
    {
        DB::connection('platform')->table('platform_settings')->updateOrInsert(
            ['key' => $key], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]
        );
    }
}
