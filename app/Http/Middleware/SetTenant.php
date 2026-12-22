<?php

namespace App\Http\Middleware;

use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;

/** يعمل بعد الجلسة وقبل المصادقة: استعلام المستخدم نفسه خاضع لـ RLS. */
class SetTenant
{
    public function handle(Request $request, Closure $next): mixed
    {
        Tenancy::set($request->hasSession() ? $request->session()->get('tenant_id') : null);

        return $next($request);
    }
}
