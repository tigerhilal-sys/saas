<?php

namespace App\Http\Middleware;

use App\Services\Access;
use Closure;
use Illuminate\Http\Request;

/** لا خدمات مدفوعة بعد انتهاء التجربة أو الاشتراك. البيانات تبقى محفوظة. */
class EnsureOperational
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (Access::operational($request->attributes->get('tenant'))) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'انتهى الاشتراك.'], 402);
        }

        return $request->user()->hasRole('owner')
            ? redirect()->route('app.billing')->with('error', 'انتهت الفترة. اختر باقة لمتابعة الخدمة؛ بياناتك محفوظة.')
            : response()->view('app.expired', [], 402);
    }
}
