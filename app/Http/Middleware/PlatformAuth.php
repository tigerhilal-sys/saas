<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PlatformAuth
{
    public const IDLE_MINUTES = 30;

    public function handle(Request $request, Closure $next): mixed
    {
        $guard = Auth::guard('platform');
        $admin = $guard->user();
        $seen = (int) $request->session()->get('admin_seen', 0);
        if (! $admin || ! $admin->is_active || $request->session()->get('admin_2fa') !== $admin->id
            || now()->getTimestamp() - $seen > self::IDLE_MINUTES * 60) {
            $guard->logout();
            $request->session()->forget(['admin_2fa', 'admin_seen']);

            return redirect()->route('admin.login');
        }
        $request->session()->put('admin_seen', now()->getTimestamp());

        return $next($request);
    }
}
