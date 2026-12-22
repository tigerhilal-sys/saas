<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** جلسة لوحة المالك منفصلة بكوكي خاص محصور بمسارها، ومقيد SameSite=Strict. */
class AdminCookie
{
    public function handle(Request $request, Closure $next): mixed
    {
        $path = config('hader.admin_path');
        if ($request->is($path, $path.'/*')) {
            config(['session.cookie' => 'hc_admin_session', 'session.path' => '/'.$path, 'session.same_site' => 'strict']);
        }

        return $next($request);
    }
}
