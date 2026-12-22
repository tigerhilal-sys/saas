<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Settings;
use App\Support\Tenancy;

/** المصدر الوحيد لقرار: هل تعمل الخدمة المدفوعة لهذه المنشأة الآن؟ */
final class Access
{
    public const OPERATIONAL = ['trial', 'active', 'grace'];

    public static function state(Tenant $t, ?Subscription $sub = null): string
    {
        if ($t->status === 'suspended') {
            return 'suspended';
        }
        if ($t->status === 'pending') {
            return 'pending';
        }
        $sub ??= Subscription::where('tenant_id', $t->id)->first();
        if ($sub && $sub->ends_at->isFuture()) {
            return 'active';
        }
        if ($t->trial_ends_at?->isFuture()) {
            return 'trial';
        }
        if ($sub && ! $sub->cancel_at_period_end && $sub->ends_at->copy()->addDays((int) Settings::get('grace_days'))->isFuture()) {
            return 'grace';
        }

        return 'expired';
    }

    public static function operational(Tenant $t): bool
    {
        return in_array(self::state($t), self::OPERATIONAL, true);
    }

    /** الباقة التي تسري حدودها الآن. */
    public static function plan(Tenant $t): ?Plan
    {
        $sub = Subscription::where('tenant_id', $t->id)->first();
        if ($sub && self::state($t, $sub) !== 'trial') {
            return Plan::find($sub->plan_id);
        }

        return Plan::where('code', Settings::get('trial_plan'))->first() ?? Plan::orderBy('sort')->first();
    }

    public static function daysLeft(Tenant $t): int
    {
        $sub = Subscription::where('tenant_id', $t->id)->first();
        $end = match (self::state($t, $sub)) {
            'trial' => $t->trial_ends_at,
            'active' => $sub->ends_at,
            'grace' => $sub->ends_at->copy()->addDays((int) Settings::get('grace_days')),
            default => null,
        };

        return $end ? max(0, (int) ceil(now()->diffInSeconds($end) / 86400)) : 0;
    }

    public static function canAddBranch(Tenant $t): bool
    {
        return Tenancy::unscoped(fn () => Branch::where('is_active', true)->count()) < (self::plan($t)?->max_branches ?? 1);
    }

    public static function canAddStaff(Tenant $t): bool
    {
        return Tenancy::unscoped(fn () => User::where('tenant_id', $t->id)->where('is_active', true)->count()) < (self::plan($t)?->max_staff ?? 1);
    }

    public static function hasFeature(Tenant $t, string $feature): bool
    {
        return (bool) (self::plan($t)?->features[$feature] ?? false);
    }
}
