<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Services\Access;
use App\Support\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlatformAdminTest extends TestCase
{
    private const PASSWORD = 'Very-Secret-12345';

    private function admin(): PlatformAdmin
    {
        return PlatformAdmin::create(['name' => 'المالك', 'email' => 'root@example.test', 'password' => self::PASSWORD]);
    }

    private function path(string $p = ''): string
    {
        return '/'.config('hader.admin_path').$p;
    }

    private function code(PlatformAdmin $admin): string
    {
        return Totp::code($admin->fresh()->totp_secret, intdiv(now()->getTimestamp(), 30));
    }

    private function signIn(): PlatformAdmin
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->travel(31)->seconds(); // رمز التحقق لا يُستخدم مرتين
        $admin = PlatformAdmin::first() ?? $this->admin();
        $this->post($this->path('/login'), ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect($this->path('/2fa'));
        $this->get($this->path('/2fa'))->assertOk();
        $this->post($this->path('/2fa'), ['code' => $this->code($admin)])->assertRedirect($this->path());

        return $admin;
    }

    public function test_owner_account_is_created_from_the_server_only(): void
    {
        $this->artisan('hader:super-admin')
            ->expectsQuestion('البريد الإلكتروني', 'boss@example.test')->expectsQuestion('الاسم', 'Boss')
            ->expectsQuestion('كلمة المرور (12 حرفًا على الأقل، حروف وأرقام)', 'short')
            ->assertFailed();
        $this->artisan('hader:super-admin')
            ->expectsQuestion('البريد الإلكتروني', 'boss@example.test')->expectsQuestion('الاسم', 'Boss')
            ->expectsQuestion('كلمة المرور (12 حرفًا على الأقل، حروف وأرقام)', self::PASSWORD)
            ->expectsQuestion('أعد كتابة كلمة المرور', self::PASSWORD)
            ->assertSuccessful();
        $this->assertNotSame(self::PASSWORD, PlatformAdmin::first()->password);
        $this->get($this->path('/register'))->assertNotFound();
    }

    public function test_login_requires_password_then_totp_and_codes_are_single_use(): void
    {
        $admin = $this->admin();
        $this->get($this->path())->assertRedirect($this->path('/login'));
        $this->post($this->path('/login'), ['email' => $admin->email, 'password' => 'nope'])->assertSessionHasErrors('email');
        $this->post($this->path('/login'), ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->get($this->path())->assertRedirect($this->path('/login')); // كلمة المرور وحدها لا تكفي
        $this->get($this->path('/2fa'))->assertOk();
        $this->post($this->path('/2fa'), ['code' => '000000'])->assertSessionHasErrors('code');
        $code = $this->code($admin);
        $this->post($this->path('/2fa'), ['code' => $code])->assertRedirect($this->path());
        $this->get($this->path())->assertOk();

        $this->post($this->path('/logout'))->assertRedirect();
        $this->post($this->path('/login'), ['email' => $admin->email, 'password' => self::PASSWORD])->assertRedirect();
        $this->post($this->path('/2fa'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertSame(1, DB::connection('platform')->table('audit_logs')->where('action', 'admin.login_failed')->count());
    }

    public function test_idle_owner_session_expires(): void
    {
        $this->signIn();
        $this->travel(31)->minutes();
        $this->get($this->path())->assertRedirect($this->path('/login'));
    }

    public function test_tenant_users_and_the_owner_cannot_cross_into_each_others_panels(): void
    {
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->get($this->path())->assertRedirect($this->path('/login'));
        $this->loginAs($t->owner)->get($this->path('/tenants'))->assertRedirect($this->path('/login'));
        $this->signIn();
        $this->get('/app')->assertRedirect('/login');
        $this->get('/app/orders')->assertRedirect('/login');
    }

    public function test_every_owner_page_and_export_shows_accounts_but_never_operational_data(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant(['name' => '=HYPERLINK("x")', 'trade_name' => 'مقهى الاختبار']);
        $payment = $this->pay($t, extra: ['auto_renew' => '1']);
        $this->loginAs($t->owner)->post('/app/orders', ['branch' => $t->branch->id, 'number' => 'ZX-4471', 'phone' => '0557778899']);
        $this->inTenant($t);
        $order = Order::firstOrFail();
        $this->signIn();

        $invoice = DB::connection('platform')->table('invoices')->value('id');
        $html = '';
        foreach (['', '/tenants', "/tenants/{$t->id}", '/subscriptions', '/plans', '/payments', '/invoices', "/invoices/$invoice",
            '/gateways', '/pos', '/revenue', '/settings', '/audit'] as $page) {
            $html .= $this->get($this->path($page))->assertOk()->getContent();
        }
        $csv = $this->get($this->path('/tenants.csv'))->assertOk()->streamedContent();
        $html .= $csv.$this->get($this->path('/subscriptions.csv'))->assertOk()->streamedContent();

        foreach (['مقهى الاختبار', $t->owner->email, $payment->reference] as $visible) {
            $this->assertStringContainsString($visible, $html);
        }
        foreach (['ZX-4471', '557778899', $order->trackingToken(), $t->branch->public_token, $t->branch->screen_token, 'simtok_'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html, "ظهرت بيانات محجوبة: $hidden");
        }
        $this->assertStringContainsString("'=HYPERLINK", $csv, 'تحييد معادلات CSV');

        $this->get($this->path('/tenants?q=nothing-matches'))->assertOk()->assertDontSee($t->owner->email);
        $this->get($this->path('/tenants?state=active'))->assertOk()->assertSee($t->owner->email);
        $this->get($this->path('/tenants?state=expired'))->assertOk()->assertDontSee($t->owner->email);
    }

    public function test_owner_manages_subscription_state_but_not_business_data(): void
    {
        $t = $this->makeTenant();
        $this->signIn();
        $act = fn (array $d) => $this->post($this->path("/tenants/{$t->id}"), $d + ['reason' => 'اختبار']);
        $act(['action' => 'suspend'])->assertSessionHas('ok');
        $this->loginAs($t->owner)->get('/app')->assertForbidden();
        $this->signIn();
        $act(['action' => 'activate'])->assertSessionHas('ok');
        $before = $t->tenant->trial_ends_at;
        $act(['action' => 'extend_trial', 'days' => 10])->assertSessionHas('ok');
        $this->inTenant($t);
        $this->assertTrue($t->tenant->fresh()->trial_ends_at->equalTo($before->copy()->addDays(10)));
        $act(['action' => 'delete'])->assertSessionHasErrors('action');
        $this->inTenant($t); // طلب لوحة المالك لا يحمل سياق أي منشأة
        $this->assertSame('trial', Access::state($t->tenant->fresh()));
        $this->assertNull(Subscription::first());
    }

    public function test_gateway_secrets_are_encrypted_masked_and_tested_server_side(): void
    {
        $this->signIn();
        $this->post($this->path('/gateways'), ['driver' => 'moyasar'])->assertSessionHas('ok');
        $g = PaymentGateway::on('platform')->where('driver', 'moyasar')->firstOrFail();
        $secret = 'sk_test_'.str_repeat('s', 30);
        $keys = ['sandbox' => ['secret_key' => $secret, 'webhook_secret' => 'whk-123456']];
        $this->post($this->path("/gateways/{$g->id}"), ['mode' => 'sandbox', 'keys' => $keys, 'is_enabled' => '1', 'is_default' => '1'])
            ->assertSessionHas('ok');

        $raw = DB::connection('owner')->table('payment_gateways')->where('id', $g->id)->value('credentials_sandbox');
        $this->assertStringNotContainsString($secret, $raw);
        $this->get($this->path('/gateways'))->assertOk()->assertDontSee($secret)->assertDontSee('whk-123456');
        $this->assertStringNotContainsString($secret, json_encode(DB::connection('platform')->table('audit_logs')->get()));

        // حقل فارغ يبقي المفتاح المحفوظ.
        $this->post($this->path("/gateways/{$g->id}"), ['mode' => 'sandbox', 'keys' => ['sandbox' => ['secret_key' => '']], 'is_enabled' => '1']);
        $this->assertSame($secret, $g->fresh()->credentials_sandbox['secret_key']);

        Http::fake(['api.moyasar.com/*' => Http::sequence()->push(['invoices' => []])->push(['message' => 'bad key'], 401)]);
        $this->post($this->path("/gateways/{$g->id}/test"))->assertSessionHas('ok');
        $this->assertTrue((bool) $g->fresh()->connection_ok);
        $this->post($this->path("/gateways/{$g->id}/test"))->assertSessionHas('error');
        $this->assertFalse((bool) $g->fresh()->connection_ok);
        $this->assertNotNull($g->fresh()->last_error);
    }

    public function test_plans_coupons_and_settings_are_editable(): void
    {
        $this->signIn();
        $pro = $this->plan('pro');
        $this->post($this->path('/plans'), ['id' => $pro->id, 'code' => 'pro', 'name' => 'احترافي', 'price_monthly' => '139.50', 'price_yearly' => '1390',
            'max_branches' => 4, 'max_staff' => 25, 'sms_month' => 100, 'sort' => 2, 'f_pos' => '1', 'is_active' => '1'])->assertSessionHas('ok');
        $this->assertSame([13950, 139000, 4], [$pro->fresh()->price_monthly, $pro->fresh()->price_yearly, $pro->fresh()->max_branches]);

        $this->post($this->path('/coupons'), ['code' => 'launch', 'type' => 'percent', 'value' => 20])->assertSessionHas('ok');
        $this->post($this->path('/coupons'), ['code' => 'LAUNCH', 'type' => 'percent', 'value' => 20])->assertSessionHasErrors('code');
        $this->post($this->path('/coupons'), ['code' => 'big', 'type' => 'percent', 'value' => 150])->assertSessionHasErrors('value');

        $settings = ['trial_days' => 14, 'trial_plan' => 'pro', 'grace_days' => 3, 'reminder_days' => '5,2', 'seller_name' => 'حاضر',
            'support_email' => 'support@example.test', 'sms_pack_size' => 500, 'sms_pack_price' => '89', 'recall_cooldown' => 45];
        $this->post($this->path('/settings'), $settings)->assertSessionHas('ok');
        // الأسعار غير منشورة: لا تظهر في الصفحة العامة.
        $this->get('/')->assertOk()->assertDontSee('139.50');
        $this->post($this->path('/settings'), $settings + ['pricing_published' => '1'])->assertSessionHas('ok');
        $this->get('/')->assertOk()->assertSee('139.50');

        $t = $this->makeTenant();
        $this->assertSame(14, (int) round($t->tenant->trial_starts_at->diffInDays($t->tenant->trial_ends_at)));

        $this->signIn();
        $this->post($this->path('/password'), ['current_password' => 'wrong', 'password' => 'Another-Secret-99', 'password_confirmation' => 'Another-Secret-99'])
            ->assertSessionHasErrors('current_password');
    }

    public function test_public_pages_render_with_security_headers(): void
    {
        foreach (['/', '/terms', '/privacy', '/register', '/login', '/forgot', $this->path('/login')] as $url) {
            $response = $this->get($url)->assertOk()->assertHeader('X-Frame-Options', 'DENY');
            $this->assertStringContainsString("script-src 'self';", $response->headers->get('Content-Security-Policy'));
        }
    }
}
