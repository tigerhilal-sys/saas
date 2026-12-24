<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * اختبارات عقد محلية بردود مصطنعة (Http::fake) تطابق الصيغ التي بُني عليها كل موصل.
 * لا تثبت توافقها مع البوابة الحقيقية: ذلك يحتاج حساب Sandbox لكل مزود.
 */
class GatewayAdaptersTest extends TestCase
{
    private function gateway(string $driver, array $creds): void
    {
        PaymentGateway::on('platform')->create(['driver' => $driver, 'is_enabled' => true, 'is_default' => true, 'credentials_sandbox' => $creds]);
    }

    private function start(object $t): Payment
    {
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('pro')->id, 'period' => 'monthly'])->assertSessionHasNoErrors()->assertRedirect();
        $this->inTenant($t);

        return Payment::sole();
    }

    private function send(string $driver, string $body, array $headers = [])
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('POST', "/webhooks/payments/$driver", server: $server, content: $body);
    }

    private function assertActivated(object $t, Payment $p): void
    {
        $this->inTenant($t);
        $this->assertSame('paid', $p->fresh()->status);
        $this->assertSame('active', Subscription::sole()->status);
    }

    public function test_moyasar(): void
    {
        $this->gateway('moyasar', ['secret_key' => 'sk_test_x', 'webhook_secret' => 'whs']);
        $t = $this->makeTenant();
        $ref = null;
        Http::fake(function (Request $r) use (&$ref) {
            if ($r->method() === 'POST') {
                $ref = $r['metadata']['reference'];

                return Http::response(['id' => 'inv_1', 'url' => 'https://checkout.moyasar.com/invoices/inv_1'], 201);
            }

            return Http::response(['id' => 'inv_1', 'status' => 'paid', 'amount' => 12900, 'currency' => 'SAR', 'metadata' => ['reference' => $ref]]);
        });
        $p = $this->start($t);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.moyasar.com/v1/invoices' && $r['amount'] === 12900
            && $r->header('Authorization')[0] === 'Basic '.base64_encode('sk_test_x:'));
        $body = ['id' => 'e1', 'secret_token' => 'bad', 'data' => ['metadata' => ['reference' => $p->reference], 'invoice_id' => 'inv_1']];
        $this->send('moyasar', json_encode($body))->assertStatus(401);
        $this->send('moyasar', json_encode(['secret_token' => 'whs'] + $body))->assertOk();
        $this->assertActivated($t, $p);
    }

    public function test_tap(): void
    {
        $this->gateway('tap', ['secret_key' => 'sk_test_tap']);
        $t = $this->makeTenant();
        $ref = null;
        Http::fake(function (Request $r) use (&$ref) {
            if ($r->method() === 'POST') {
                $ref = $r['reference']['order'];

                return Http::response(['id' => 'chg_1', 'transaction' => ['url' => 'https://checkout.tap.company/x']]);
            }

            return Http::response(['id' => 'chg_1', 'status' => 'CAPTURED', 'amount' => 129.0, 'currency' => 'SAR', 'reference' => ['order' => $ref]]);
        });
        $p = $this->start($t);
        $body = json_encode(['id' => 'chg_1', 'amount' => 129.0, 'currency' => 'SAR', 'status' => 'CAPTURED', 'reference' => ['gateway' => 'g', 'payment' => 'p', 'order' => $p->reference], 'transaction' => ['created' => '1']]);
        $this->send('tap', $body, ['hashstring' => 'nope'])->assertStatus(401);
        $hash = hash_hmac('sha256', 'x_idchg_1x_amount129.00x_currencySARx_gateway_referencegx_payment_referencepx_statusCAPTUREDx_created1', 'sk_test_tap');
        $this->send('tap', $body, ['hashstring' => $hash])->assertOk();
        $this->assertActivated($t, $p);
    }

    public function test_paytabs(): void
    {
        $this->gateway('paytabs', ['profile_id' => '123', 'server_key' => 'SKEY']);
        $t = $this->makeTenant();
        $ref = null;
        Http::fake(function (Request $r) use (&$ref) {
            if (str_ends_with($r->url(), '/payment/request')) {
                $ref = $r['cart_id'];

                return Http::response(['tran_ref' => 'TST1', 'redirect_url' => 'https://secure.paytabs.sa/payment/page/x']);
            }

            return Http::response(['tran_ref' => 'TST1', 'cart_id' => $ref, 'cart_amount' => '129.00', 'cart_currency' => 'SAR', 'payment_result' => ['response_status' => 'A']]);
        });
        $p = $this->start($t);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://secure.paytabs.sa/payment/request' && $r->header('authorization')[0] === 'SKEY' && $r['cart_amount'] == 129.0);
        $body = json_encode(['tran_ref' => 'TST1', 'cart_id' => $p->reference, 'payment_result' => ['response_status' => 'A']]);
        $this->send('paytabs', $body, ['signature' => 'nope'])->assertStatus(401);
        $this->send('paytabs', $body, ['signature' => hash_hmac('sha256', $body, 'SKEY')])->assertOk();
        $this->assertActivated($t, $p);
    }

    public function test_hyperpay(): void
    {
        $key = str_repeat('ab', 32);
        $this->gateway('hyperpay', ['entity_id' => 'e', 'access_token' => 'tok', 'webhook_key' => $key]);
        $t = $this->makeTenant();
        $ref = null;
        Http::fake(function (Request $r) use (&$ref) {
            if ($r->method() === 'POST') {
                $ref = $r['merchantTransactionId'];

                return Http::response(['id' => 'chk_1']);
            }

            return Http::response(['amount' => '129.00', 'currency' => 'SAR', 'merchantTransactionId' => $ref, 'result' => ['code' => '000.100.110']]);
        });
        $p = $this->start($t);
        $this->loginAs($t->owner)->get('/app/billing/hyperpay/'.$p->reference)->assertOk()
            ->assertSee('https://eu-test.oppwa.com/v1/paymentWidgets.js?checkoutId=chk_1', false);
        $iv = random_bytes(12);
        $enc = openssl_encrypt(json_encode(['payload' => ['id' => 'x', 'merchantTransactionId' => $p->reference, 'ndc' => 'chk_1']]), 'aes-256-gcm', hex2bin($key), OPENSSL_RAW_DATA, $iv, $tag);
        $this->send('hyperpay', bin2hex($enc), ['X-Initialization-Vector' => bin2hex($iv), 'X-Authentication-Tag' => bin2hex(random_bytes(16))])->assertStatus(401);
        $this->send('hyperpay', bin2hex($enc), ['X-Initialization-Vector' => bin2hex($iv), 'X-Authentication-Tag' => bin2hex($tag)])->assertOk();
        $this->assertActivated($t, $p);
    }

    public function test_gateway_outage_charges_nothing_and_is_reported(): void
    {
        $this->gateway('moyasar', ['secret_key' => 'sk_test_x', 'webhook_secret' => 'whs']);
        $t = $this->makeTenant();
        Http::fake(['*' => Http::response('down', 500)]);
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('pro')->id, 'period' => 'monthly'])->assertSessionHasErrors('plan');
        $this->inTenant($t);
        $this->assertSame('failed', Payment::sole()->status);
        $this->assertNotNull(PaymentGateway::sole()->last_error);
    }

    public function test_simulator_is_impossible_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->assertArrayNotHasKey('simulator', \App\Payments\Gateways::available());
        $this->app['env'] = 'testing';
    }

    public function test_aeen(): void
    {
        $this->gateway('aeen', ['api_token' => '1|tok', 'client_id' => 'apc_test']);
        $t = $this->makeTenant();
        $ref = null;
        $state = ['status' => 'pending', 'paid_at' => null];
        Http::fake(function (Request $r) use (&$ref, &$state) {
            if (str_ends_with($r->url(), '/aeen-payment/orders')) {
                $ref = $r['external_reference'];

                return Http::response(['success' => true, 'data' => [['order' => ['id' => '7', 'uuid' => 'ord-uuid', 'reference' => 'AE-1'], 'checkout_url' => 'https://payment.aeen.sa/checkout/x']]]);
            }

            return Http::response(['success' => true, 'data' => [['external_reference' => $ref, 'amount' => 129, 'currency' => 'SAR', 'environment' => 'live'] + $state]]);
        });
        $p = $this->start($t);
        $this->assertSame('AE-1', $p->gateway_payment_id);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://payment.aeen.sa/api/v1/aeen-payment/orders'
            && $r['amount'] == 129 && $r['client_id'] === 'apc_test' && $r['customer_phone_country_code'] === '+966'
            && preg_match('/^5\d{8}$/', $r['customer_phone_number']) === 1 && str_contains($r['callback_url'], $r['external_reference'])
            && $r->header('Authorization')[0] === 'Bearer 1|tok');

        // لا إشعار موثقًا: أي طلب وارد مرفوض ولا يفعّل شيئًا.
        $this->send('aeen', json_encode(['reference' => $p->reference, 'status' => 'paid']))->assertStatus(401);

        $this->loginAs($t->owner)->get('/app/billing/return/'.$p->reference)->assertRedirect();
        $this->inTenant($t);
        $this->assertSame('pending', $p->fresh()->status);

        $state = ['status' => 'Paid', 'paid_at' => '2026-12-24T10:00:00Z'];
        $this->loginAs($t->owner)->get('/app/billing/return/'.$p->reference)->assertRedirect();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/aeen-payment/invoices/verify') && $r['payment_id'] === 'AE-1' && $r['client_id'] === 'apc_test');
        $this->assertActivated($t, $p);

        // صفحة المالك: تعرض عين دون عنوان Webhook ولا زر اختباره.
        $admin = PlatformAdmin::create(['name' => 'المالك', 'email' => 'root@example.test', 'password' => 'Secret123pass']);
        $this->actingAs($admin->fresh(), 'platform')->withSession(['admin_2fa' => $admin->id, 'admin_seen' => now()->timestamp])->get('/'.config('hader.admin_path').'/gateways')->assertOk()
            ->assertSee('عين (Aeen)')->assertSee('لا يلزم Webhook')->assertDontSee('اختبار استقبال Webhook');
    }

    public function test_aeen_finds_the_invoice_by_our_reference_and_holds_unknown_states(): void
    {
        $this->gateway('aeen', ['api_token' => '1|tok', 'client_id' => 'apc_test']);
        $t = $this->makeTenant();
        $ref = null;
        Http::fake(function (Request $r) use (&$ref) {
            if (str_ends_with($r->url(), '/aeen-payment/orders')) {
                $ref = $r['external_reference'];

                return Http::response(['data' => ['order' => ['reference' => 'ORD-9'], 'checkout_url' => 'https://payment.aeen.sa/checkout/y']]);
            }
            if (str_contains($r->url(), '/modules/aeen-payment/invoices')) {
                return Http::response(['data' => [['external_reference' => 'someone-else', 'uuid' => 'no'], ['external_reference' => $ref, 'uuid' => 'inv-uuid']]]);
            }
            if ($r['payment_id'] === 'ORD-9') {
                return Http::response(['success' => false], 404);
            }

            return Http::response(['data' => [['external_reference' => $ref, 'amount' => 129, 'currency' => 'SAR', 'status' => 'settled', 'paid_at' => '2026-12-24T10:00:00Z']]]);
        });
        $p = $this->start($t);
        $this->loginAs($t->owner)->get('/app/billing/return/'.$p->reference)->assertRedirect();
        $this->inTenant($t);
        $this->assertSame('review', $p->fresh()->status);
        $this->assertStringContainsString('settled', $p->fresh()->failure_reason);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/invoices/verify') && $r['payment_id'] === 'inv-uuid');
    }
}
