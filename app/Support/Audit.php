<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class Audit
{
    public static function log(string $action, array $meta = [], ?string $tenantId = null): void
    {
        $admin = Auth::guard('platform')->hasUser() ? Auth::guard('platform')->id() : null;
        $user = $admin === null && Auth::guard('web')->hasUser() ? Auth::guard('web')->id() : null;

        DB::connection($admin ? 'platform' : 'pgsql')->table('audit_logs')->insert([
            'tenant_id' => $tenantId ?? Tenancy::id(),
            'actor_type' => $admin ? 'platform_admin' : ($user ? 'user' : 'system'),
            'actor_id' => $admin ?? $user,
            'action' => $action,
            'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            'ip' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),
        ]);
    }
}
