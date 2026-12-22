<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\Access;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;

class EnsureTenantUser
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = Auth::guard('web')->user();
        $tenant = $user ? Tenant::find(Tenancy::id()) : null;
        if (! $user || ! $tenant || $user->tenant_id !== $tenant->id) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthenticated.'], 401)
                : redirect()->route('login');
        }
        // من هنا فصاعدًا تقيد قاعدة البيانات نفسها كل استعلام بدور المستخدم وفرعه.
        Tenancy::actAs($user);
        $state = Access::state($tenant);
        if ($state === 'pending') {
            return redirect()->route('verify');
        }
        if ($state === 'suspended') {
            return response()->view('app.suspended', [], 403);
        }
        $request->attributes->set('tenant', $tenant);
        View::share(['tenant' => $tenant, 'accessState' => $state, 'daysLeft' => Access::daysLeft($tenant), 'me' => $user]);

        return $next($request);
    }
}
