<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class SecurityHeaders
{
    /** صفحات الدفع قد تُحوَّل إليها النماذج (CSP form-action يشمل التحويلات). */
    private const CHECKOUT_HOSTS = 'https://checkout.moyasar.com https://api.moyasar.com https://*.tap.company https://secure.paytabs.sa https://*.oppwa.com https://payment.aeen.sa https://*.aeen.sa https://*.myfatoorah.com';

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        $script = "'self'";
        $extra = '';
        if ($request->routeIs('app.billing.hyperpay')) {
            $hp = 'https://eu-test.oppwa.com https://eu-prod.oppwa.com';
            $script .= ' '.$hp;
            $extra = "; frame-src $hp; connect-src 'self' $hp; style-src 'self' 'unsafe-inline' $hp; img-src 'self' data: $hp";
        }
        $formAction = match (true) {
            $request->routeIs('app.billing*') => "'self' ".self::CHECKOUT_HOSTS,
            // زر الربط عبر OAuth يُحوَّل من صفحة أنظمة الكاشير إلى صفحة الموافقة لدى المزود.
            $request->routeIs('app.pos*') => "'self' https://connect.squareup.com https://connect.squareupsandbox.com",
            default => "'self'",
        };
        $csp = "default-src 'self'; script-src $script; img-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; object-src 'none'; form-action $formAction";
        if ($extra) {
            $csp = "default-src 'self'; script-src $script; frame-ancestors 'none'; base-uri 'self'; object-src 'none'$extra";
        }
        $response->headers->set('Content-Security-Policy', $csp);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        // روابط التتبع والشاشة تحمل رموزًا: لا تُسرَّب لمواقع أخرى.
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
