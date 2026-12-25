<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrdersCallingTest extends TestCase
{
    private function create(object $t, array $data = []): Order
    {
        $this->loginAs($t->owner)->post('/app/orders', $data + ['branch' => $t->branch->id])->assertSessionHasNoErrors()->assertRedirect();
        $this->inTenant($t);

        return Order::orderByDesc('id')->firstOrFail();
    }

    private function announce(object $t, Order $o)
    {
        return $this->loginAs($t->owner)->postJson("/app/orders/{$o->id}/call");
    }

    private function notifications(object $t, Order $o): array
    {
        $this->inTenant($t);

        return DB::table('notifications')->where('order_id', $o->id)->orderBy('id')->get(['channel', 'status', 'detail'])
            ->map(fn ($n) => (array) $n)->all();
    }

    private function subscribePush(Order $o, string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc')
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->postJson('/t/'.$o->trackingToken().'/push', ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'k', 'auth' => 'a']]);
    }

    public function test_numbering_is_per_branch_and_resets_daily(): void
    {
        $t = $this->makeTenant();
        $this->assertSame('1', $this->create($t)->number);
        $this->assertSame('2', $this->create($t)->number);
        $this->assertSame('77', $this->create($t, ['number' => '77'])->number);
        $this->loginAs($t->owner)->post('/app/orders', ['branch' => $t->branch->id, 'number' => '77'])->assertSessionHasErrors('number');
        $this->travel(1)->days();
        $this->assertSame('1', $this->create($t)->number);
    }

    public function test_status_flow_records_times_and_rejects_illegal_moves(): void
    {
        $t = $this->makeTenant();
        $o = $this->create($t);
        $post = fn (string $s) => $this->loginAs($t->owner)->postJson("/app/orders/{$o->id}/status", ['status' => $s]);
        $post('preparing')->assertOk();
        $post('delivered')->assertStatus(422);
        $post('ready')->assertOk();
        $this->announce($t, $o)->assertOk();
        $post('delivered')->assertOk();
        $post('cancelled')->assertStatus(422);
        $this->announce($t, $o)->assertStatus(422);
        $this->inTenant($t);
        $o->refresh();
        foreach (['received_at', 'preparing_at', 'ready_at', 'called_at', 'delivered_at'] as $column) {
            $this->assertNotNull($o->$column, $column);
        }
        $this->assertSame(['received', 'preparing', 'ready', 'called', 'delivered'],
            DB::table('order_events')->where('order_id', $o->id)->orderBy('id')->pluck('type')->all());
    }

    public function test_14_recall_has_a_cooldown_and_every_attempt_is_recorded(): void
    {
        config(['hader.vapid.public' => null]);
        $t = $this->makeTenant();
        $o = $this->create($t);
        $this->subscribePush($o)->assertOk();

        $this->announce($t, $o)->assertOk();
        $this->announce($t, $o)->assertStatus(422); // نقرة مزدوجة
        $this->travel(31)->seconds();
        $this->announce($t, $o)->assertOk();

        $this->inTenant($t);
        $this->assertSame(2, $o->fresh()->call_count);
        $this->assertSame(['called', 'recalled'], DB::table('order_events')->where('order_id', $o->id)->whereIn('type', ['called', 'recalled'])->orderBy('id')->pluck('type')->all());
        // بلا مفاتيح VAPID لا ندّعي الإرسال.
        $this->assertSame(['skipped', 'skipped'], array_column($this->notifications($t, $o), 'status'));
    }

    public function test_sms_uses_credits_only_when_enabled_and_stops_at_zero(): void
    {
        $t = $this->makeTenant();
        $this->inTenant($t);
        $t->tenant->update(['settings' => array_merge($t->tenant->settings, ['sms_enabled' => true]), 'sms_credits' => 1]);
        $first = $this->create($t, ['phone' => '0551234567']);
        $second = $this->create($t, ['phone' => '0551234567']);
        $this->announce($t, $first)->assertOk();
        $this->announce($t, $second)->assertOk();

        $this->assertSame([['channel' => 'sms', 'status' => 'sent', 'detail' => 'pack']], $this->notifications($t, $first));
        $this->assertSame('skipped', $this->notifications($t, $second)[0]['status']);
        $this->assertSame(0, Tenant::find($t->id)->sms_credits);
        // الرقم مخزن مشفرًا.
        $this->assertStringNotContainsString('551234567', DB::table('customers')->value('phone'));
    }

    public function test_customer_tracking_page_push_rating_and_expiry(): void
    {
        $t = $this->makeTenant();
        $o = $this->create($t, ['phone' => '0551234567']);
        $token = $o->trackingToken();
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->get("/t/$token")->assertOk()->assertSee($o->number)->assertDontSee('551234567');
        $this->getJson("/t/$token/status")->assertOk()->assertJson(['status' => 'received', 'calls' => 0]);
        $this->getJson("/t/$token/manifest.webmanifest")->assertOk()->assertJsonPath('dir', 'rtl');
        $this->get('/t/not-a-real-token')->assertNotFound();

        // لا نرسل إلى أي عنوان يختاره المتصفح.
        foreach (['https://evil.example/x', 'http://fcm.googleapis.com/x', 'https://127.0.0.1/x', 'https://fcm.googleapis.com.evil.example/x'] as $bad) {
            $this->subscribePush($o, $bad)->assertStatus(422);
        }
        $this->subscribePush($o)->assertOk();
        $this->subscribePush($o)->assertOk();
        $this->inTenant($t);
        $this->assertSame(1, DB::table('push_subscriptions')->count());

        $this->post("/t/$token/rate", ['stars' => 5])->assertStatus(422); // لم يجهز بعد
        $this->announce($t, $o)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post("/t/$token/rate", ['stars' => 4, 'comment' => '<script>alert(1)</script>'])->assertRedirect();
        $this->post("/t/$token/rate", ['stars' => 1])->assertRedirect();
        $this->inTenant($t);
        $this->assertSame([4], DB::table('ratings')->pluck('stars')->all(), 'تقييم واحد لكل طلب');
        $this->loginAs($t->owner)->get('/app/ratings')->assertOk()->assertDontSee('<script>alert(1)</script>', false);

        $this->travel(3)->days();
        // الرابط المنتهي لا يعرض الطلب: يعيد لصفحة المنشأة، والحالة والاشتراك مرفوضان.
        $this->get("/t/$token")->assertRedirect("/q/{$t->branch->public_token}/home");
        $this->getJson("/t/$token/status")->assertStatus(410);
        $this->subscribePush($o)->assertStatus(410);
    }

    public function test_qr_lookup_and_call_screen_show_numbers_only(): void
    {
        $t = $this->makeTenant();
        $o = $this->create($t, ['number' => '15', 'phone' => '0551234567']);
        $this->announce($t, $o)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $qr = '/q/'.$t->branch->public_token;
        $this->get($qr)->assertOk();
        $this->post($qr, ['number' => '15'])->assertRedirect(route('track', $o->trackingToken()));
        $this->post($qr, ['number' => '999'])->assertSessionHasErrors('number');

        $screen = '/screen/'.$t->branch->screen_token;
        $this->get($screen)->assertOk();
        $data = $this->getJson("$screen/data")->assertOk()->assertJsonPath('called.0.n', '15')->getContent();
        $this->assertStringNotContainsString('551234567', $data);

        // تدوير رابط الشاشة يبطل القديم.
        $this->loginAs($t->owner)->post("/app/branches/{$t->branch->id}", ['action' => 'rotate'])->assertRedirect();
        $this->get($screen)->assertNotFound();
    }

    public function test_17_multiple_branches_are_limited_by_plan_and_stay_separate(): void
    {
        $t = $this->makeTenant();
        foreach (['الثاني', 'الثالث'] as $name) {
            $this->loginAs($t->owner)->post('/app/branches', ['name' => $name, 'city' => 'جدة'])->assertSessionHasNoErrors();
        }
        $this->loginAs($t->owner)->post('/app/branches', ['name' => 'الرابع', 'city' => 'جدة'])->assertSessionHasErrors('name');
        $this->inTenant($t);
        $second = Branch::where('name', 'الثاني')->firstOrFail();

        $a = $this->create($t);
        $b = $this->create($t, ['branch' => $second->id]);
        $this->assertSame(['1', '1'], [$a->number, $b->number]);
        $this->announce($t, $b)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->getJson('/screen/'.$t->branch->screen_token.'/data')->assertOk()->assertJsonCount(0, 'called');
        $this->getJson('/screen/'.$second->screen_token.'/data')->assertOk()->assertJsonCount(1, 'called');

        $this->loginAs($t->owner)->get('/app/reports?branch='.$second->id)->assertOk();
        $csv = $this->loginAs($t->owner)->get('/app/reports.csv?branch='.$second->id)->assertOk()->streamedContent();
        $this->assertSame(2, substr_count(trim($csv), "\n") + 1, $csv);
    }

    public function test_expired_tenant_cannot_create_orders_but_keeps_data(): void
    {
        $t = $this->makeTenant();
        $this->create($t);
        $cashier = $this->staff($t, 'cashier');
        $this->travel(31)->days();
        $this->loginAs($t->owner)->post('/app/orders', ['branch' => $t->branch->id])->assertRedirect('/app/billing');
        $this->loginAs($cashier)->post('/app/orders', ['branch' => $t->branch->id])->assertStatus(402);
        $this->inTenant($t);
        $this->assertSame(1, Order::count());
        $this->loginAs($t->owner)->get('/app/reports.csv?from='.now()->subDays(40)->toDateString())->assertOk();
    }

    public function test_all_business_pages_render(): void
    {
        $t = $this->makeTenant();
        $o = $this->create($t);
        foreach (['/app', '/app/orders', '/app/orders/board', '/app/kitchen', '/app/kitchen/board', "/app/orders/{$o->id}", '/app/screens',
            '/app/branches', '/app/staff', '/app/pos', '/app/qr', '/app/identity', '/app/reports', '/app/ratings', '/app/billing', '/app/account'] as $url) {
            $this->loginAs($t->owner)->get($url)->assertOk();
        }
    }

    public function test_order_service_rejects_more_than_the_monthly_limit(): void
    {
        $t = $this->makeTenant();
        $this->plan('pro')->setConnection('platform')->update(['max_orders_month' => 1]);
        $this->create($t);
        $this->loginAs($t->owner)->post('/app/orders', ['branch' => $t->branch->id])->assertSessionHasErrors('number');
    }

    /** يبني عميل الإرسال الفعلي: يكشف تغيّر واجهة المكتبة أو غياب امتداد gmp دون اتصال خارجي. */
    public function test_web_push_client_can_be_built_with_vapid_keys(): void
    {
        $keys = \Minishlink\WebPush\VAPID::createVapidKeys();
        config(['hader.vapid.public' => $keys['publicKey'], 'hader.vapid.private' => $keys['privateKey']]);
        $this->assertSame(['sent' => 0, 'expired' => [], 'error' => null], (new \App\Services\Push)->send([], ['title' => 'x']));
    }

    public function test_customers_sharing_one_wifi_address_do_not_throttle_each_other(): void
    {
        $t = $this->makeTenant();
        $tokens = array_map(fn () => $this->create($t)->trackingToken(), range(1, 3));
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ($tokens as $token) {
            foreach (range(1, 60) as $i) {
                $this->getJson("/t/$token/status")->assertOk();
            }
        }
        foreach (range(1, 30) as $i) {
            $this->getJson("/t/{$tokens[0]}/status")->assertOk();
        }
        $this->getJson("/t/{$tokens[0]}/status")->assertStatus(429);
        $this->getJson("/t/{$tokens[1]}/status")->assertOk();
    }

    public function test_ready_sms_always_fits_one_arabic_message(): void
    {
        $text = \App\Jobs\SendNotification::smsText(str_repeat('م', 80), str_repeat('9', 20));
        $this->assertSame(70, mb_strlen($text));
        $this->assertStringContainsString(str_repeat('9', 20), $text);
    }
}
