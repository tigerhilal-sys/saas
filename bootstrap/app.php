<?php

use App\Http\Middleware\AdminCookie;
use App\Http\Middleware\EnsureOperational;
use App\Http\Middleware\EnsureTenantUser;
use App\Http\Middleware\PlatformAuth;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetTenant;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // الواجهات الآلية (POS وبوابات الدفع): بلا جلسة ولا CSRF، وكل منها يصادق على نفسه.
        then: fn () => Route::middleware(SecurityHeaders::class)->group(__DIR__.'/../routes/machine.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [AdminCookie::class], append: [SetTenant::class, SecurityHeaders::class]);
        $middleware->appendToPriorityList(StartSession::class, SetTenant::class);
        $middleware->alias([
            'tenant' => EnsureTenantUser::class,
            'role' => RequireRole::class,
            'operational' => EnsureOperational::class,
            'platform' => PlatformAuth::class,
        ]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->trustProxies(at: env('TRUSTED_PROXIES'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('webhooks/*') || $request->expectsJson(),
        );
    })->create();
