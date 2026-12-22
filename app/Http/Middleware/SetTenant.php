<?php

namespace App\Http\Middleware;

use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** يعمل بعد الجلسة وقبل المصادقة: استعلام المستخدم نفسه خاضع لـ RLS. */
class SetTenant
{
    public function handle(Request $request, Closure $next): mixed
    {
        Tenancy::set($request->hasSession() ? $request->session()->get('tenant_id') : null);
        $this->dropRevokedSession($request);

        return $next($request);
    }

    /** موظف عُطّل أو تغيرت كلمة مروره أو دوره أو فرعه: جلسته لاغية من هذا الطلب. */
    private function dropRevokedSession(Request $request): void
    {
        if (! Tenancy::id() || ! ($user = Auth::guard('web')->user())) {
            return;
        }
        if ($user->is_active && (int) $request->session()->get('sv', 0) === $user->session_version) {
            return;
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        Tenancy::set(null);
    }
}
