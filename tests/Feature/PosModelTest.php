<?php

namespace Tests\Feature;

use App\Jobs\PollPosConnection;
use App\Models\Branch;
use App\Models\Order;
use App\Models\PlatformAdmin;
use App\Models\PosConnection;
use App\Support\Totp;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** نموذج ربط الكاشير: المنصة تُفعّل وتحدد الباقات، ومالك المنشأة يربط، ولا أحد يرى مفاتيح غيره. */
class PosModelTest extends TestCase
{
    private const ODOO = 'https://93.184.215.14';

    private function connect(object $t, string $provider, array $fields = [], ?int $branch = null): PosConnection
    {
        $this->loginAs($t->owner)->post('/app/pos', ['provider' => $provider, 'branch' => $branch ?? $t->branch->id, 'f' => $fields])
            ->assertSessionHasNoErrors();
        $this->inTenant($t);

        return PosConnection::orderByDesc('id')->firstOrFail();
    }

    private function custom(object $t, ?int $branch = null): array
    {
        $c = $this->connect($t, 'custom', [], $branch);

        return [$c, session('secrets')['API Key']];
    }

    private function api(string $key, string $method, string $path, array $body = [])
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->withHeaders(['Authorization' => "Bearer $key"])->json($method, "/api/v1/pos/$path", $body);
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->defaultHeaders = [];
        $this->travel(31)->seconds();
        $admin = PlatformAdmin::first() ?? PlatformAdmin::create(['name' => 'المالك', 'email' => 'root@example.test', 'password' => 'Very-Secret-12345']);
        $path = '/'.config('hader.admin_path');
        $this->post("$path/login", ['email' => $admin->email, 'password' => 'Very-Secret-12345']);
        $this->get("$path/2fa");
        $this->post("$path/2fa", ['code' => Totp::code($admin->fresh()->totp_secret, intdiv(now()->getTimestamp(), 30))])->assertRedirect($path);

        return $this;
    }

    private function saveProvider(string $provider, array $data)
    {
        return $this->asAdmin()->post('/'.config('hader.admin_path')."/pos/$provider", $data)->assertSessionHasNoErrors();
    }

    private function odooFields(string $url = self::ODOO): array
    {
        return ['url' => $url, 'database' => 'db', 'username' => 'u', 'api_key' => 'odoo-secret-key', 'version' => '19'];
    }

    public function test_platform_owner_controls_which_systems_exist_and_it_is_enforced_server_side(): void
    {
        $t = $this->makeTenant();
        [$c, $key] = $this->custom($t);
        $this->api($key, 'GET', 'ping')->assertOk();

        $this->saveProvider('custom', []); // بلا is_enabled = تعطيل
        $this->api($key, 'GET', 'ping')->assertForbidden();
        $this->api($key, 'POST', 'orders', ['external_id' => 'X'])->assertForbidden();
        $this->loginAs($t->owner)->post('/app/pos', ['provider' => 'custom', 'branch' => $t->branch->id])->assertSessionHasErrors('provider');
        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/test")->assertSessionHasErrors('provider');
        $this->loginAs($t->owner)->get('/app/pos')->assertOk()->assertSee('غير مفعّل في المنصة')->assertSee('متوقف من المنصة');
        $this->inTenant($t);
        $this->assertSame(0, Order::count());

        $this->saveProvider('custom', ['is_enabled' => '1']);
        $this->api($key, 'GET', 'ping')->assertOk();

        // مزود بلا تكامل رسمي لا يُفعّل من اللوحة.
        $this->asAdmin()->post('/'.config('hader.admin_path').'/pos/foodics', ['is_enabled' => '1'])->assertNotFound();
    }

    public function test_plan_decides_which_systems_a_business_may_use(): void
    {
        $t = $this->makeTenant();
        [, $key] = $this->custom($t);
        $plan = $this->plan('pro');
        $this->asAdmin()->post('/'.config('hader.admin_path').'/plans', [
            'id' => $plan->id, 'code' => 'pro', 'name' => $plan->name, 'price_monthly' => 129, 'price_yearly' => 1290,
            'max_branches' => 3, 'max_staff' => 20, 'sms_month' => 200, 'sort' => 2, 'f_pos' => '1', 'f_providers' => ['odoo', 'bogus'], 'is_active' => '1',
        ])->assertSessionHas('ok');
        $this->assertSame(['odoo'], $this->plan('pro')->features['pos_providers']);

        $this->api($key, 'GET', 'ping')->assertForbidden();
        $this->loginAs($t->owner)->post('/app/pos', ['provider' => 'custom', 'branch' => $t->branch->id])->assertSessionHasErrors('provider');
        $this->loginAs($t->owner)->post('/app/pos', ['provider' => 'odoo', 'branch' => $t->branch->id, 'f' => $this->odooFields()])->assertSessionHasNoErrors();
    }

    public function test_only_the_business_owner_links_and_unlinks_and_managers_see_their_branch_only(): void
    {
        $t = $this->makeTenant();
        $this->inTenant($t);
        $second = Branch::create(['tenant_id' => $t->id, 'name' => 'فرع الشمال', 'city' => 'الرياض', 'public_token' => 'p2', 'screen_token' => 's2']);
        [$mine] = $this->custom($t);
        [$theirs, $theirKey] = $this->custom($t, $second->id);
        $manager = $this->staff($t, 'manager', $t->branch->id);

        foreach (['/app/pos', "/app/pos/{$mine->id}/test", "/app/pos/{$mine->id}/toggle", "/app/pos/{$mine->id}/disconnect",
            "/app/pos/{$mine->id}/reconnect", "/app/pos/{$mine->id}/delete", "/app/pos/{$mine->id}/location", '/app/pos/oauth/square'] as $url) {
            $this->loginAs($manager)->postJson($url, ['provider' => 'custom', 'branch' => $t->branch->id])->assertForbidden();
        }
        $this->loginAs($manager)->get('/app/pos')->assertOk()
            ->assertSee('عرض فقط')
            ->assertDontSee('فرع الشمال')->assertDontSee("/app/pos/{$theirs->id}/")->assertDontSee("/app/pos/{$mine->id}/disconnect");
        $this->inTenant($t);
        $this->assertSame(2, PosConnection::count());
        $this->assertSame('pending', $theirs->fresh()->status);
    }

    public function test_one_business_cannot_touch_another_businesss_integrations(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        [$theirs, $theirKey] = $this->custom($b);
        foreach (['test', 'toggle', 'disconnect', 'reconnect', 'delete', 'location'] as $action) {
            $this->loginAs($a->owner)->postJson("/app/pos/{$theirs->id}/$action", ['location_id' => 'x'])->assertNotFound();
        }
        $this->loginAs($a->owner)->postJson('/app/pos', ['provider' => 'custom', 'branch' => $b->branch->id])->assertNotFound();
        $this->loginAs($a->owner)->get('/app/pos')->assertDontSee($theirs->public_id);
        $this->api($theirKey, 'GET', 'ping')->assertOk();
        $this->inTenant($a);
        $this->assertSame(0, DB::table('pos_connections')->count());
        $this->assertSame(0, DB::table('pos_connection_logs')->count());
    }

    public function test_credentials_are_encrypted_per_branch_and_hidden_from_the_platform_owner(): void
    {
        $t = $this->makeTenant();
        $this->inTenant($t);
        $second = Branch::create(['tenant_id' => $t->id, 'name' => 'الثاني', 'city' => 'الرياض', 'public_token' => 'p2', 'screen_token' => 's2']);
        $this->connect($t, 'odoo', $this->odooFields());
        $this->connect($t, 'odoo', ['api_key' => 'second-branch-key'] + $this->odooFields(), $second->id);

        $stored = DB::table('pos_connections')->orderBy('id')->pluck('credentials')->all();
        $this->assertCount(2, array_unique($stored));
        foreach ($stored as $value) {
            $this->assertStringNotContainsString('secret', $value);
            $this->assertStringNotContainsString('branch-key', $value);
        }
        $this->loginAs($t->owner)->get('/app/pos')->assertOk()->assertDontSee('odoo-secret-key')->assertDontSee('second-branch-key');

        $platform = DB::connection('platform');
        foreach (['credentials', 'api_key_hash', 'settings', 'last_error'] as $column) {
            $this->assertDbDenies(fn () => $platform->table('pos_connections')->pluck($column));
        }
        $this->assertDbDenies(fn () => $platform->table('pos_connection_logs')->pluck('message'));
        $this->assertSame(2, $platform->table('pos_connection_logs')->where('event', 'linked')->count('id'));

        $page = $this->asAdmin()->get('/'.config('hader.admin_path').'/pos')->assertOk()->getContent();
        foreach (['odoo-secret-key', 'second-branch-key', self::ODOO] as $secret) {
            $this->assertStringNotContainsString($secret, $page);
        }
    }

    public function test_nothing_is_connected_until_a_real_test_succeeds_and_errors_carry_no_customer_data(): void
    {
        $t = $this->makeTenant();
        [$custom, $key] = $this->custom($t);
        $this->loginAs($t->owner)->post("/app/pos/{$custom->id}/test")->assertSessionHas('error');
        $this->inTenant($t);
        $this->assertSame('pending', $custom->fresh()->status);

        $c = $this->connect($t, 'odoo', $this->odooFields());
        $this->assertSame('pending', $c->status);
        Http::fake(['*/search_count' => Http::sequence()
            ->push(['message' => 'customer 0551234567 secret-row'], 500)->push('4')]);
        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/test")->assertSessionHas('error');
        $this->inTenant($t);
        $this->assertSame(['error', 'رد خادم المزود بالحالة 500.'], [$c->fresh()->status, $c->fresh()->last_error]);
        $log = json_encode(DB::table('pos_connection_logs')->get(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('0551234567', $log);
        $this->assertStringNotContainsString('secret-row', $log);
        $this->assertStringContainsString('http_500', $log);

        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/test")->assertSessionHas('ok');
        $this->inTenant($t);
        $this->assertSame('connected', $c->fresh()->status);
        $this->assertSame(['linked', 'error', 'connected', 'test_ok'],
            DB::table('pos_connection_logs')->where('connection_id', $c->id)->orderBy('id')->pluck('event')->all());
        $this->loginAs($t->owner)->get('/app/pos')->assertSee('سجل الاتصال')->assertSee('رد خادم المزود بالحالة 500.')->assertDontSee('0551234567');
    }

    public function test_disconnect_destroys_keys_and_reconnect_issues_new_ones(): void
    {
        $t = $this->makeTenant();
        [$c, $old] = $this->custom($t);
        $this->api($old, 'POST', 'orders', ['external_id' => 'A'])->assertCreated();

        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/disconnect")->assertSessionHas('ok');
        $this->inTenant($t);
        $this->assertSame(['disconnected', null, null], [$c->fresh()->status, $c->fresh()->credentials, $c->fresh()->api_key_hash]);
        $this->api($old, 'GET', 'ping')->assertUnauthorized();
        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/toggle")->assertSessionHas('error');

        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/reconnect")->assertSessionHasNoErrors();
        $new = session('secrets')['API Key'];
        $this->assertNotSame($old, $new);
        $this->inTenant($t);
        $this->assertSame('pending', $c->fresh()->status);
        $this->api($old, 'GET', 'ping')->assertUnauthorized();
        $this->api($new, 'GET', 'ping')->assertOk();
        $this->inTenant($t);
        $this->assertSame('connected', $c->fresh()->status);
        $this->assertSame(1, Order::count());
    }

    private function squareApp(): void
    {
        $this->saveProvider('square', ['is_enabled' => '1', 'mode' => 'sandbox',
            'keys' => ['client_id' => 'sq-app-id', 'client_secret' => 'sq-app-secret']]);
    }

    private function fakeSquare(array $locations): void
    {
        Http::fake([
            'connect.squareupsandbox.com/oauth2/token' => Http::response(['access_token' => 'tenant-access', 'refresh_token' => 'tenant-refresh',
                'expires_at' => now()->addDays(30)->toIso8601String(), 'merchant_id' => 'M1']),
            'connect.squareupsandbox.com/oauth2/revoke' => Http::response(['success' => true]),
            'connect.squareupsandbox.com/v2/locations' => Http::response(['locations' => $locations]),
            'connect.squareupsandbox.com/v2/locations/*' => Http::response(['location' => ['id' => 'L1', 'name' => 'Main']]),
            'connect.squareupsandbox.com/v2/orders/search' => Http::response(['orders' => [
                ['id' => 'SQ1', 'ticket_name' => 'B4', 'state' => 'OPEN', 'updated_at' => '2030-01-01T10:00:00Z'],
            ]]),
        ]);
    }

    /** @return string قيمة state من رابط الموافقة */
    private function startOAuth(object $t): string
    {
        $response = $this->loginAs($t->owner)->post('/app/pos/oauth/square', ['branch' => $t->branch->id]);
        $url = $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://connect.squareupsandbox.com/oauth2/authorize?', $url);
        $this->assertStringNotContainsString('sq-app-secret', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(['sq-app-id', 'MERCHANT_PROFILE_READ ORDERS_READ', route('app.pos.oauth.callback', 'square')],
            [$q['client_id'], $q['scope'], $q['redirect_uri']]);

        return $q['state'];
    }

    public function test_oauth_links_the_tenants_own_account_without_exposing_any_secret(): void
    {
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/pos/oauth/square', ['branch' => $t->branch->id])->assertNotFound(); // قبل ضبط المنصة
        $this->squareApp();
        $platformPage = $this->asAdmin()->get('/'.config('hader.admin_path').'/pos')->assertOk()->getContent();
        $this->assertStringNotContainsString('sq-app-secret', $platformPage);
        $this->assertStringNotContainsString('sq-app-secret', DB::table('pos_providers')->where('provider', 'square')->value('credentials'));

        $this->fakeSquare([['id' => 'L1', 'name' => 'Main']]);
        $state = $this->startOAuth($t);
        $session = session()->all();

        // حالة مزورة أو معاد استخدامها مرفوضة.
        $this->get('/app/pos/oauth/square/callback?code=abc&state=forged')->assertForbidden();
        $this->get("/app/pos/oauth/square/callback?code=abc&state=$state")->assertForbidden();
        $this->withSession(['pos_oauth' => $session['pos_oauth']])
            ->get("/app/pos/oauth/square/callback?code=abc&state=$state")->assertRedirect('/app/pos');

        $this->inTenant($t);
        $c = PosConnection::firstOrFail();
        $this->assertSame(['connected', 'L1', 'tenant-access'], [$c->status, $c->settings['location_id'], $c->credentials['access_token']]);
        $this->assertStringNotContainsString('tenant-access', DB::table('pos_connections')->value('credentials'));
        $this->loginAs($t->owner)->get('/app/pos')->assertDontSee('tenant-access')->assertDontSee('tenant-refresh')->assertDontSee('sq-app-secret');

        // اتصال OAuth يُزامَن دوريًا من Orders API.
        $this->artisan('hader:tick pos')->assertSuccessful();
        $this->inTenant($t);
        $this->assertSame('B4', Order::value('number'));
        $this->assertSame('2030-01-01T10:00:00Z', $c->fresh()->cursor);

        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/disconnect")->assertSessionHas('ok');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/oauth2/revoke') && $r->hasHeader('Authorization', 'Client sq-app-secret'));
        $this->inTenant($t);
        $this->assertSame(['disconnected', null], [$c->fresh()->status, $c->fresh()->credentials]);
        PollPosConnection::dispatchSync($t->id, $c->id);
        $this->inTenant($t);
        $this->assertSame('disconnected', $c->fresh()->status);
    }

    public function test_oauth_with_several_locations_waits_for_the_owner_to_choose_one_of_theirs(): void
    {
        $t = $this->makeTenant();
        $this->squareApp();
        $this->fakeSquare([['id' => 'L1', 'name' => 'Main'], ['id' => 'L2', 'name' => 'North']]);
        $state = $this->startOAuth($t);
        $this->get("/app/pos/oauth/square/callback?code=abc&state=$state")->assertRedirect('/app/pos');
        $this->inTenant($t);
        $c = PosConnection::firstOrFail();
        $this->assertSame('pending', $c->status);

        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/location", ['location_id' => 'SOMEONE-ELSE'])->assertSessionHasErrors('location_id');
        $this->loginAs($t->owner)->post("/app/pos/{$c->id}/location", ['location_id' => 'L2'])->assertSessionHas('ok');
        $this->inTenant($t);
        $this->assertSame(['connected', 'L2'], [$c->fresh()->status, $c->fresh()->settings['location_id']]);
    }

    private function assertDbDenies(\Closure $fn): void
    {
        try {
            $fn();
            $this->fail('كان يجب أن ترفض قاعدة البيانات العملية');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/permission denied/', $e->getMessage());
        }
    }
}
