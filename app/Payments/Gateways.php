<?php

namespace App\Payments;

use App\Models\PaymentGateway;

final class Gateways
{
    public const DRIVERS = [
        'moyasar' => Moyasar::class,
        'tap' => Tap::class,
        'paytabs' => PayTabs::class,
        'hyperpay' => HyperPay::class,
        'aeen' => Aeen::class,
        'simulator' => Simulator::class,
    ];

    public static function simulatorAllowed(): bool
    {
        return config('hader.payment_simulator') && ! app()->isProduction();
    }

    /** @return array<string, class-string<Gateway>> */
    public static function available(): array
    {
        $all = self::DRIVERS;
        if (! self::simulatorAllowed()) {
            unset($all['simulator']);
        }

        return $all;
    }

    public static function make(string $driver, ?string $mode = null): Gateway
    {
        $class = self::available()[$driver] ?? throw new GatewayException('بوابة دفع غير معروفة أو غير متاحة.');
        $row = PaymentGateway::where('driver', $driver)->firstOrFail();
        $mode ??= $row->mode;

        return new $class($row->{'credentials_'.$mode} ?? [], $mode);
    }

    public static function default(): ?PaymentGateway
    {
        return PaymentGateway::where('is_enabled', true)->whereIn('driver', array_keys(self::available()))
            ->orderByDesc('is_default')->orderBy('id')->first();
    }
}
