<?php

namespace Tests\Feature;

use App\Jobs\PollPosConnection;
use App\Models\Order;
use App\Models\PosConnection;
use App\Pos\Hub;
use App\Pos\SafeUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PosHubTest extends TestCase
{
    /** عنوان عام ثابت حتى يعبر فحص SSRF دون DNS؛ الطلبات نفسها مزيفة بـ Http::fake. */
    private const ODOO = 'https://93.184.215.14';

    /** @return array{0: PosConnection, 1: array<string,string>} */
    private function connect(object $t, string $provider, array $fields = [], array $extra = []): array
    {
        $response = $this->loginAs($t->owner)->post('/app/pos', ['provider' => $provider, 'branch' => $t->branch->id, 'f' => $fields] + $extra);
        $response->assertSessionHasNoErrors()->assertRedirect('/app/pos');
        $secrets = session('secrets') ?? [];
        $this->inTenant($t);

        return [PosConnection::orderByDesc('id')->firstOrFail(), $secrets];
    }

    private function api(string $key, string $method, string $path, array $body = [])
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->withHeaders(['Authorization' => "Bearer $key"])->json($method, "/api/v1/pos/$path", $body);
    }

    private function deliver(PosConnection $c, string $body, array $headers)
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $server = $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json']);

        return $this->call('POST', "/webhooks/pos/{$c->public_id}", [], [], [], $server, $body);
    }

    private function signed(string $secret, array $payload, ?int $ts = null): array
    {
        $body = json_encode($payload);
        $ts ??= time();

        return [$body, ['X-Hader-Timestamp' => (string) $ts, 'X-Hader-Signature' => 'sha256='.hash_hmac('sha256', "$ts.$body", $secret)]];
    }

    private function odoo(object $t, string $version = '19', string $url = self::ODOO): PosConnection
    {
        return $this->connect($t, 'odoo', ['url' => $url, 'database' => 'db', 'username' => 'u', 'api_key' => 'odoo-secret-key', 'version' => $version])[0];
    }

    private function row(int $id, string $state, array $extra = []): array
    {
        return $extra + ['id' => $id, 'pos_reference' => "Order $id", 'tracking_number' => (string) (100 + $id),
            'state' => $state, 'mobile' => false, 'write_date' => '2030-01-01 10:00:0'.($id % 10)];
    }

    public function test_12_13_custom_api_connects_and_receives_orders_idempotently(): void
    {
        $t = $this->makeTenant();
        [$c, $secrets] = $this->connect($t, 'custom');
        $key = $secrets['API Key'];
        $this->assertStringNotContainsString($key, json_encode(DB::table('pos_connections')->first()));
        $this->loginAs($t->owner)->get('/app/pos')->assertOk()->assertDontSee($key);

        $this->api($key, 'GET', 'ping')->assertOk();
        $body = ['external_id' => 'A-1', 'number' => '501', 'customer' => ['phone' => '0551234567'], 'items' => [['name' => 'قهوة', 'qty' => 2]]];
        $this->api($key, 'POST', 'orders', $body)->assertCreated()->assertJson(['number' => '501', 'status' => 'received']);
        $this->api($key, 'POST', 'orders', $body)->assertOk();
        $this->api($key, 'POST', 'orders/A-1/status', ['status' => 'ready'])->assertOk()->assertJson(['status' => 'ready']);
        $this->api($key, 'POST', 'orders/A-1/status', ['status' => 'preparing'])->assertOk()->assertJson(['status' => 'ready']);
        $this->api($key, 'GET', 'orders/A-1')->assertOk()->assertJsonStructure(['tracking_url']);
        $this->api($key, 'POST', 'orders', ['number' => '1'])->assertStatus(422);
        $this->api('hc_wrong', 'POST', 'orders', $body)->assertUnauthorized();
        $this->inTenant($t);
        $this->assertSame(1, Order::count());

        // مفتاح منشأة أخرى لا يصل إلى هذا الطلب.
        $other = $this->makeTenant();
        [, $otherSecrets] = $this->connect($other, 'custom');
        $this->api($otherSecrets['API Key'], 'GET', 'orders/A-1')->assertNotFound();

        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/test")->assertSessionHas('ok');
        $this->travel(31)->days();
        $this->api($key, 'POST', 'orders', ['external_id' => 'A-2'])->assertStatus(402);
    }

    public function test_signed_webhook_is_verified_deduplicated_and_can_auto_call(): void
    {
        $t = $this->makeTenant();
        [$c, $secrets] = $this->connect($t, 'webhook', ['map_id' => 'order.ref', 'map_status' => 'order.state', 'map_number' => 'order.no'], ['auto_call' => '1']);
        $secret = $secrets['Webhook Secret'];
        $payload = ['order' => ['ref' => 'W1', 'no' => '9', 'state' => 'ready']];

        [$body, $headers] = $this->signed($secret, $payload);
        $this->deliver($c, $body, $headers)->assertStatus(202)->assertJson(['duplicate' => false]);
        $this->deliver($c, $body, $headers)->assertStatus(202)->assertJson(['duplicate' => true]);
        $this->deliver($c, $body.' ', $headers)->assertUnauthorized();
        $this->deliver($c, ...$this->signed('wrong', $payload))->assertUnauthorized();
        $this->deliver($c, ...$this->signed($secret, $payload, time() - 3600))->assertUnauthorized();

        $this->inTenant($t);
        $this->assertSame(1, Order::count());
        $order = Order::first();
        $this->assertSame(['9', 'called', 'pos'], [$order->number, $order->status, $order->source]);
        $this->assertSame('connected', $c->fresh()->status);
    }

    public function test_square_signature_and_order_fetch(): void
    {
        $t = $this->makeTenant();
        [$c] = $this->connect($t, 'square', ['access_token' => 'tok', 'signature_key' => 'sig', 'location_id' => 'L1', 'sandbox' => '1']);
        Http::fake(['connect.squareupsandbox.com/v2/orders/O1' => Http::response(['order' => [
            'id' => 'O1', 'ticket_name' => 'A7', 'state' => 'OPEN', 'fulfillments' => [['state' => 'PREPARED']],
        ]])]);
        $body = json_encode(['type' => 'order.updated', 'event_id' => 'e1', 'data' => ['object' => ['order_updated' => ['order_id' => 'O1', 'location_id' => 'L1']]]]);
        $signature = base64_encode(hash_hmac('sha256', route('webhooks.pos', $c->public_id).$body, 'sig', true));

        $this->deliver($c, $body, ['x-square-hmacsha256-signature' => 'bad'])->assertUnauthorized();
        $this->deliver($c, $body, ['x-square-hmacsha256-signature' => $signature])->assertStatus(202);
        $this->inTenant($t);
        $this->assertSame(['A7', 'ready'], [Order::first()->number, Order::first()->status]);
    }

    public function test_odoo_19_uses_json2_and_polls_only_paid_orders(): void
    {
        $t = $this->makeTenant();
        Http::fake([
            '*/json/2/pos.order/search_count' => Http::response('3'),
            '*/json/2/pos.order/search_read' => Http::sequence()
                ->push([$this->row(1, 'paid', ['mobile' => '0551234567']), $this->row(2, 'draft'), $this->row(3, 'cancel')])
                ->push([$this->row(1, 'done')]),
        ]);
        $c = $this->odoo($t);
        $this->assertStringNotContainsString('odoo-secret-key', DB::table('pos_connections')->value('credentials'));
        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/test")->assertSessionHas('ok');

        PollPosConnection::dispatchSync($t->id, $c->id);
        PollPosConnection::dispatchSync($t->id, $c->id);

        $this->inTenant($t);
        $this->assertSame(['101' => 'received', '103' => 'cancelled'], Order::orderBy('id')->pluck('status', 'number')->all());
        $this->assertSame('2030-01-01 10:00:03', $c->fresh()->cursor);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer odoo-secret-key') && $r->hasHeader('X-Odoo-Database', 'db'));
    }

    public function test_odoo_before_19_uses_jsonrpc(): void
    {
        $t = $this->makeTenant();
        Http::fake(['*/jsonrpc' => Http::sequence()->push(['result' => 7])->push(['result' => [$this->row(4, 'paid')]])]);
        $c = $this->odoo($t, '18');
        PollPosConnection::dispatchSync($t->id, $c->id);
        $this->inTenant($t);
        $this->assertSame('104', Order::value('number'));
    }

    public function test_one_failing_connector_does_not_affect_another_and_is_disabled_after_repeats(): void
    {
        $t = $this->makeTenant();
        $broken = $this->odoo($t, '19', 'https://93.184.215.15');
        $healthy = $this->odoo($t);
        Http::fake([
            'https://93.184.215.15/*' => Http::response('boom', 500),
            self::ODOO.'/*' => Http::response([$this->row(5, 'paid')]),
        ]);
        foreach (range(1, Hub::MAX_FAILURES) as $i) {
            PollPosConnection::dispatchSync($t->id, $broken->id);
        }
        PollPosConnection::dispatchSync($t->id, $healthy->id);
        $this->inTenant($t);
        $this->assertSame('disabled', $broken->fresh()->status);
        $this->assertNotNull($broken->fresh()->last_error);
        $this->assertSame('connected', $healthy->fresh()->status);
        $this->assertSame(1, Order::count());
    }

    public function test_scheduler_polls_each_tenant_in_its_own_context(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $this->odoo($a);
        $this->odoo($b);
        Http::fake(['*' => Http::response([$this->row(6, 'paid')])]);
        $this->artisan('hader:tick pos')->assertSuccessful();
        foreach ([$a, $b] as $t) {
            $this->inTenant($t);
            $this->assertSame(1, Order::count());
        }
    }

    public function test_user_supplied_urls_cannot_reach_internal_hosts(): void
    {
        foreach (['http://93.184.215.14', 'https://127.0.0.1', 'https://10.0.0.5', 'https://192.168.1.1', 'https://169.254.169.254',
            'https://localhost', 'https://[::1]', 'https://user:pw@93.184.215.14', 'https://93.184.215.14:22'] as $url) {
            try {
                SafeUrl::check($url);
                $this->fail("قُبل عنوان خطر: $url");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/pos', ['provider' => 'odoo', 'branch' => $t->branch->id,
            'f' => ['url' => 'https://127.0.0.1', 'database' => 'db', 'api_key' => 'k', 'version' => '19']])->assertSessionHasErrors('f.url');
    }

    public function test_vendors_without_an_official_integration_cannot_be_connected(): void
    {
        $t = $this->makeTenant();
        foreach (['foodics', 'geidea', 'yalla'] as $provider) {
            $this->loginAs($t->owner)->post('/app/pos', ['provider' => $provider, 'branch' => $t->branch->id])->assertSessionHasErrors('provider');
        }
        $this->inTenant($t);
        $this->assertSame(0, PosConnection::count());
    }

    public function test_basic_plan_has_no_pos_and_connections_can_be_toggled_and_deleted(): void
    {
        $t = $this->makeTenant();
        [$c, $secrets] = $this->connect($t, 'custom');
        $this->api($secrets['API Key'], 'POST', 'orders', ['external_id' => 'Z'])->assertCreated();
        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/toggle")->assertRedirect();
        $this->api($secrets['API Key'], 'GET', 'ping')->assertForbidden();
        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/delete")->assertSessionHas('ok');
        $this->inTenant($t);
        $this->assertSame([0, 1], [PosConnection::count(), Order::count()], 'تبقى الطلبات بعد حذف الاتصال');

        config(['hader.payment_simulator' => true]);
        $this->simulatorGateway();
        $this->travel(31)->days();
        $this->pay($t, 'basic');
        $this->loginAs($t->owner)->post('/app/pos', ['provider' => 'custom', 'branch' => $t->branch->id])->assertSessionHasErrors('provider');
    }
}
