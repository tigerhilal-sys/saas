<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        if ($proxies = config('hader.trusted_proxies')) {
            \Illuminate\Http\Middleware\TrustProxies::at($proxies);
        }
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
        $limit = fn (string $name, int $perMinute, ?callable $by = null) => RateLimiter::for($name,
            fn (Request $r) => Limit::perMinute($perMinute)->by($name.':'.($by ? $by($r) : $r->ip())));
        $limit('auth', 10);
        $limit('register', 5);
        // عملاء المقهى يشتركون عادةً في عنوان IP واحد (شبكته)، فالحد لكل رابط مع سقف أوسع للعنوان.
        foreach (['public' => [90, 1500], 'public-write' => [20, 200]] as $name => [$perLink, $perIp]) {
            RateLimiter::for($name, fn (Request $r) => [
                Limit::perMinute($perLink)->by($name.':'.$r->ip().'|'.$r->route('token').$r->route('branch')),
                Limit::perMinute($perIp)->by($name.':'.$r->ip()),
            ]);
        }
        $limit('pos-api', 300, fn (Request $r) => hash('sha256', (string) $r->bearerToken().$r->route('publicId').$r->ip()));
        $limit('payment-webhook', 120);

        // العامل طويل العمر: لا ينتقل سياق منشأة من مهمة إلى التالية.
        Event::listen([JobProcessing::class, JobProcessed::class], function ($e) {
            if ($e->connectionName !== 'sync') {
                \App\Support\Tenancy::set(null);
            }
        });
    }
}
