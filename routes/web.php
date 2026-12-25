<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\Tenant;
use Illuminate\Support\Facades\Route;

Route::controller(PublicController::class)->group(function () {
    Route::get('/', 'landing')->name('home');
    Route::view('/terms', 'public.terms')->name('terms');
    Route::view('/privacy', 'public.privacy')->name('privacy');

    Route::get('/brand/{color}.css', 'brand')->where('color', '[0-9a-fA-F]{6}')->name('brand');

    Route::middleware('throttle:public')->group(function () {
        Route::get('/t/{token}', 'track')->name('track');
        Route::get('/t/{token}/status', 'trackStatus')->name('track.status');
        Route::get('/t/{token}/manifest.webmanifest', 'manifest')->name('track.manifest');
        Route::get('/q/{branch}', 'branch')->name('qr');
        Route::get('/q/{branch}/home', 'home')->name('qr.home');
        Route::get('/q/{branch}/manifest.webmanifest', 'branchManifest')->name('qr.manifest');
        Route::get('/screen/{token}', 'screen')->name('screen');
        Route::get('/screen/{token}/data', 'screenData')->name('screen.data');
    });
    Route::middleware('throttle:public-write')->group(function () {
        Route::post('/t/{token}/push', 'subscribe')->name('track.push');
        Route::post('/t/{token}/rate', 'rate')->name('track.rate');
        Route::post('/q/{branch}', 'find');
        Route::post('/q/{branch}/claim', 'claim')->name('qr.claim');
    });
});

Route::controller(AuthController::class)->group(function () {
    Route::get('/register', 'registerForm')->name('register');
    Route::post('/register', 'register')->middleware('throttle:register');
    Route::get('/login', 'loginForm')->name('login');
    Route::post('/login', 'login')->middleware('throttle:auth');
    Route::post('/logout', 'logout')->name('logout');
    Route::get('/verify', 'verifyForm')->name('verify');
    Route::post('/verify', 'verify')->middleware('throttle:auth');
    Route::post('/verify/resend', 'resend')->middleware('throttle:register')->name('verify.resend');
    Route::get('/forgot', 'forgotForm')->name('password.forgot');
    Route::post('/forgot', 'forgot')->middleware('throttle:register');
    Route::get('/reset', 'resetForm')->name('password.reset');
    Route::post('/reset', 'reset')->middleware('throttle:auth');
});

// ===== لوحة المنشأة =====
Route::prefix('/app')->name('app.')->middleware(['tenant', 'auth.session'])->group(function () {
    Route::get('/account', [Tenant\ManageController::class, 'account'])->name('account');
    Route::post('/account', [Tenant\ManageController::class, 'saveAccount']);

    Route::middleware('operational')->controller(Tenant\OrderController::class)->group(function () {
        Route::middleware('role:owner,manager,cashier')->group(function () {
            Route::get('/orders', 'index')->name('orders');
            Route::get('/orders/board', 'board')->name('orders.board');
            Route::post('/orders', 'store')->name('orders.store');
            Route::get('/orders/{id}', 'show')->whereNumber('id')->name('orders.show');
            Route::post('/orders/{id}/call', 'call')->whereNumber('id')->name('orders.call');
            Route::get('/screens', 'screens')->name('screens');
        });
        Route::get('/kitchen', 'kitchen')->name('kitchen');
        Route::get('/kitchen/board', 'kitchenBoard')->name('kitchen.board');
        Route::post('/orders/{id}/status', 'status')->whereNumber('id')->name('orders.status');
    });

    Route::middleware('role:owner,manager')->group(function () {
        Route::controller(Tenant\ManageController::class)->group(function () {
            Route::get('/', 'dashboard')->name('dashboard');
            Route::get('/branches', 'branches')->name('branches');
            Route::post('/branches', 'storeBranch');
            Route::post('/branches/{id}', 'updateBranch')->whereNumber('id')->name('branches.update');
            Route::get('/staff', 'staff')->name('staff');
            Route::post('/staff', 'storeStaff');
            Route::post('/staff/{id}', 'updateStaff')->whereNumber('id')->name('staff.update');
            Route::get('/qr', 'qr')->name('qr');
            // هوية المنشأة وإعداداتها تسري على كل الفروع: للمالك وحده.
            Route::get('/identity', 'identity')->middleware('role:owner')->name('identity');
            Route::post('/identity', 'saveIdentity')->middleware('role:owner');
            Route::get('/experience', 'experience')->middleware('role:owner')->name('experience');
            Route::post('/experience', 'saveExperience')->middleware('role:owner');
            Route::get('/reports', 'reports')->name('reports');
            Route::get('/reports.csv', 'reportsCsv')->name('reports.csv');
            Route::get('/ratings', 'ratings')->name('ratings');
        });
        // المدير يطّلع على حالة ربط فرعه؛ الربط والفصل والاختبار للمالك وحده.
        Route::middleware('operational')->controller(Tenant\PosController::class)->group(function () {
            Route::get('/pos', 'index')->name('pos');
            Route::middleware('role:owner')->group(function () {
                Route::post('/pos', 'store');
                Route::post('/pos/{id}/test', 'test')->whereNumber('id')->name('pos.test');
                Route::post('/pos/{id}/toggle', 'toggle')->whereNumber('id')->name('pos.toggle');
                Route::post('/pos/{id}/disconnect', 'disconnect')->whereNumber('id')->name('pos.disconnect');
                Route::post('/pos/{id}/reconnect', 'reconnect')->whereNumber('id')->name('pos.reconnect');
                Route::post('/pos/{id}/location', 'location')->whereNumber('id')->name('pos.location');
                Route::post('/pos/{id}/delete', 'destroy')->whereNumber('id')->name('pos.delete');
                Route::post('/pos/oauth/{provider}', 'oauthStart')->whereAlpha('provider')->name('pos.oauth');
                Route::get('/pos/oauth/{provider}/callback', 'oauthCallback')->whereAlpha('provider')->name('pos.oauth.callback');
            });
        });
    });

    Route::middleware('role:owner')->controller(Tenant\BillingController::class)->group(function () {
        Route::get('/billing', 'index')->name('billing');
        Route::post('/billing/checkout', 'checkout')->name('billing.checkout');
        Route::post('/billing/sms', 'sms')->name('billing.sms');
        Route::post('/billing/cancel', 'cancel')->name('billing.cancel');
        Route::post('/billing/resume', 'resume')->name('billing.resume');
        Route::get('/billing/return/{reference}', 'returned')->name('billing.return');
        Route::get('/billing/invoices/{id}', 'invoice')->whereNumber('id')->name('billing.invoice');
        Route::get('/billing/hyperpay/{reference}', 'hyperpay')->name('billing.hyperpay');
        Route::get('/billing/simulator/{reference}', 'simulator')->name('billing.simulator');
        Route::post('/billing/simulator/{reference}', 'simulate');
    });
});

// ===== لوحة مالك المنصة =====
Route::prefix('/'.config('hader.admin_path'))->name('admin.')->group(function () {
    Route::controller(Admin\AuthController::class)->group(function () {
        Route::get('/login', 'form')->name('login');
        Route::post('/login', 'login')->middleware('throttle:auth');
        Route::get('/2fa', 'twoFactorForm')->name('2fa');
        Route::post('/2fa', 'twoFactor')->middleware('throttle:auth');
        Route::post('/logout', 'logout')->name('logout');
    });
    Route::middleware('platform')->group(function () {
        Route::controller(Admin\ReportController::class)->group(function () {
            Route::get('/', 'dashboard')->name('dashboard');
            Route::get('/tenants', 'tenants')->name('tenants');
            Route::get('/tenants.csv', 'tenantsCsv')->name('tenants.csv');
            Route::get('/tenants/{id}', 'tenant')->whereUuid('id')->name('tenant');
            Route::post('/tenants/{id}', 'updateTenant')->whereUuid('id');
            Route::get('/subscriptions', 'subscriptions')->name('subscriptions');
            Route::get('/subscriptions.csv', 'subscriptionsCsv')->name('subscriptions.csv');
            Route::get('/payments', 'payments')->name('payments');
            Route::get('/invoices', 'invoices')->name('invoices');
            Route::get('/invoices/{id}', 'invoice')->whereNumber('id')->name('invoice');
            Route::get('/pos', 'pos')->name('pos');
            Route::get('/revenue', 'revenue')->name('revenue');
            Route::get('/audit', 'audit')->name('audit');
        });
        Route::controller(Admin\ConfigController::class)->group(function () {
            Route::get('/plans', 'plans')->name('plans');
            Route::post('/plans', 'savePlan');
            Route::post('/coupons', 'saveCoupon')->name('coupons');
            Route::post('/coupons/{id}/toggle', 'toggleCoupon')->whereNumber('id')->name('coupons.toggle');
            Route::post('/pos/{provider}', 'saveProvider')->whereAlpha('provider')->name('pos.save');
            Route::get('/gateways', 'gateways')->name('gateways');
            Route::post('/gateways', 'addGateway');
            Route::post('/gateways/{id}', 'saveGateway')->whereNumber('id')->name('gateways.save');
            Route::post('/gateways/{id}/test', 'testGateway')->whereNumber('id')->name('gateways.test');
            Route::get('/settings', 'settings')->name('settings');
            Route::post('/settings', 'saveSettings');
            Route::post('/password', 'password')->name('password');
        });
    });
});
