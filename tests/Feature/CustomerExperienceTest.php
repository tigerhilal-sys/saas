<?php

namespace Tests\Feature;

use App\Jobs\SendNotification;
use App\Models\Order;
use App\Models\PosConnection;
use App\Services\Orders;
use App\Services\Push;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * رمز الستاند الذكي، تثبيت صفحة العميل، الإشعارات، والعودة بعد الاستلام.
 * استلام الإشعار على جهاز فعلي لا يثبته أي اختبار هنا.
 */
class CustomerExperienceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['hader.vapid.public' => 'BPublicKeyForTests', 'hader.vapid.private' => 'private-key-for-tests']);
    }

    // ===== أدوات =====

    /** متصفح عميل جديد: بلا جلسة ولا دخول. */
    private function customer(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        Tenancy::set(null);

        return $this;
    }

    /** فاتورة من الكاشير عبر واجهة API الحقيقية. */
    private function invoice(string $key, string $externalId, array $extra = []): Order
    {
        $this->customer()->withHeaders(['Authorization' => "Bearer $key"])
            ->postJson('/api/v1/pos/orders', ['external_id' => $externalId] + $extra)->assertSuccessful();
        $this->withHeaders(['Authorization' => '']);

        return $this->order($this->tenant, $externalId);
    }

    private object $tenant;

    /** @return string مفتاح API */
    private function shop(): string
    {
        $this->tenant = $this->makeTenant();
        $this->loginAs($this->tenant->owner)->post('/app/pos', ['provider' => 'custom', 'branch' => $this->tenant->branch->id])
            ->assertSessionHasNoErrors();

        return session('secrets')['API Key'];
    }

    private function order(object $t, string $externalId): Order
    {
        $this->inTenant($t);

        return Order::where('external_id', $externalId)->firstOrFail();
    }

    private function sessions(?object $t = null): array
    {
        $this->inTenant($t ?? $this->tenant);

        return DB::table('qr_sessions')->orderBy('id')->get()->all();
    }

    private function stand(?object $t = null): string
    {
        return '/q/'.($t ?? $this->tenant)->branch->public_token;
    }

    /** ما يفعله جوال مسح الرمز: يفتح الصفحة، ثم يرسل رقم الجلسة المضمّن فيها. */
    private function scan(): ?string
    {
        $html = $this->customer()->get($this->stand())->assertOk()->getContent();

        return preg_match('/name="session" value="([0-9a-f-]{36})"/', $html, $m) ? $m[1] : null;
    }

    private function claim(string $session)
    {
        return $this->post($this->stand().'/claim', ['session' => $session]);
    }

    private function expire(): void
    {
        $this->inTenant($this->tenant);
        DB::table('qr_sessions')->where('status', 'active')->update(['expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
    }

    private function link(Order $o): string
    {
        return '/t/'.$o->trackingToken();
    }

    private function move(Order $o, string ...$statuses): void
    {
        foreach ($statuses as $status) {
            $this->loginAs($this->tenant->owner)->postJson("/app/orders/{$o->id}/status", ['status' => $status])->assertOk();
        }
    }

    private function callOrder(Order $o)
    {
        return $this->loginAs($this->tenant->owner)->postJson("/app/orders/{$o->id}/call");
    }

    private function subscribe(Order $o, string $device = 'a')
    {
        return $this->customer()->postJson($this->link($o).'/push', [
            'endpoint' => "https://fcm.googleapis.com/fcm/send/$device", 'keys' => ['p256dh' => 'k', 'auth' => 'a'],
        ]);
    }

    private function notes(Order $o): array
    {
        $this->inTenant($this->tenant);

        return DB::table('notifications')->where('order_id', $o->id)->where('channel', 'push')->orderBy('id')->get()->all();
    }

    /** خدمة دفع بديلة تسجل ما كان سيُرسل. */
    private function fakePush(array $expired = [], bool $throws = false): object
    {
        $fake = new class extends Push
        {
            public array $sent = [];

            public array $expire = [];

            public bool $throws = false;

            public function send(iterable $subs, array $payload): array
            {
                if ($this->throws) {
                    throw new \RuntimeException('خدمة الإشعارات متوقفة');
                }
                $ids = [];
                foreach ($subs as $s) {
                    $this->sent[] = ['endpoint' => $s->endpoint] + $payload;
                    if (in_array(basename($s->endpoint), $this->expire, true)) {
                        $ids[] = $s->id;
                    }
                }

                return ['sent' => count($this->sent) - count($ids), 'expired' => $ids, 'error' => $ids ? 'Gone' : null];
            }
        };
        $fake->expire = $expired;
        $fake->throws = $throws;
        $this->app->instance(Push::class, $fake);

        return $fake;
    }

    // ===== رمز الستاند (1–11) =====

    public function test_new_invoice_opens_a_twenty_second_session_and_a_scan_claims_it_once(): void
    {
        $key = $this->shop();
        $order = $this->invoice($key, 'F-1');

        [$s] = $this->sessions();
        $this->assertSame(['active', $order->id, $this->tenant->branch->id], [$s->status, $s->order_id, $s->branch_id]);
        $window = DB::selectOne('select extract(epoch from (expires_at - created_at)) as s from qr_sessions')->s;
        $this->assertEqualsWithDelta(20, $window, 2);

        $session = $this->scan();
        $this->assertSame($s->public_id, $session);
        $this->claim($session)->assertStatus(303)->assertRedirect($this->link($order));
        $this->assertSame('claimed', $this->sessions()[0]->status);

        // الرمز استُهلك: جوال ثانٍ لا يربط به، ولا تُعرض له جلسة.
        $this->assertNull($this->scan());
        $this->claim($session)->assertRedirect($this->stand().'/home')->assertSessionHas('error');
        $this->inTenant($this->tenant);
        $this->assertSame(1, DB::table('order_events')->where('type', 'qr_claimed')->count());
    }

    public function test_expiry_closes_linking_only_and_the_order_stays_callable(): void
    {
        $key = $this->shop();
        $order = $this->invoice($key, 'F-1');
        $session = $this->scan();
        $this->expire();

        $this->claim($session)->assertRedirect($this->stand().'/home')->assertSessionHas('error');
        $this->assertNull($this->scan());
        $this->assertSame('expired', $this->sessions()[0]->status);

        $this->assertSame('received', $this->order($this->tenant, 'F-1')->status);
        $this->loginAs($this->tenant->owner)->get('/app/orders')->assertOk()->assertSee($order->number);
        $this->callOrder($order)->assertOk();
        $this->assertSame('called', $this->order($this->tenant, 'F-1')->status);
        $this->customer()->getJson('/screen/'.$this->tenant->branch->screen_token.'/data')->assertOk()->assertSee($order->number);
    }

    public function test_successive_invoices_never_move_a_claim_or_bind_a_stale_session(): void
    {
        $key = $this->shop();
        $first = $this->invoice($key, 'F-1');
        $sessionA = $this->scan();
        $this->claim($sessionA)->assertRedirect($this->link($first));

        $second = $this->invoice($key, 'F-2');
        $sessionB = $this->scan();
        $this->assertNotSame($sessionA, $sessionB);

        // جلسة حلّت محلها فاتورة ثالثة لا تربط بالطلب الأحدث.
        $third = $this->invoice($key, 'F-3');
        $this->claim($sessionB)->assertRedirect($this->stand().'/home');
        $rows = $this->sessions();
        $this->assertSame(['claimed', 'expired', 'active'], array_column($rows, 'status'));
        $this->assertSame([$first->id, $second->id, $third->id], array_column($rows, 'order_id'));

        $this->claim($this->scan())->assertRedirect($this->link($third));
        // رابط العميل الأول ما زال يعرض طلبه هو.
        $this->customer()->get($this->link($first))->assertOk()->assertSee('طلب '.$first->number);
    }

    public function test_a_phone_with_an_open_order_is_not_bound_to_another_without_a_tap(): void
    {
        $key = $this->shop();
        $first = $this->invoice($key, 'F-1');
        $this->claim($this->scan())->assertRedirect($this->link($first));
        $phone = session()->all(); // ذاكرة هذا الجوال

        $second = $this->invoice($key, 'F-2');
        // نفس الجوال يرجع للرمز (زر الرجوع): لا ربط تلقائي.
        $this->customer()->withSession($phone)->get($this->stand())->assertOk()
            ->assertDontSee('data-auto', false)->assertSee('هذا طلبي الجديد')->assertSee('تابع طلبك رقم '.$first->number);
        // وصفحة المنشأة الرئيسية لا تعرض الربط أصلًا.
        $this->get($this->stand().'/home')->assertOk()->assertDontSee('name="session"', false);
        $this->assertSame(['claimed', 'active'], array_column($this->sessions(), 'status'));
    }

    public function test_repeated_pos_events_open_no_extra_session_and_late_finished_orders_open_none(): void
    {
        $key = $this->shop();
        $this->invoice($key, 'F-1');
        $session = $this->sessions()[0];
        $this->invoice($key, 'F-1');
        $this->invoice($key, 'F-1', ['status' => 'preparing']);
        $this->assertCount(1, $this->sessions());
        $this->assertSame($session->expires_at, $this->sessions()[0]->expires_at, 'التكرار لا يمدد المهلة');
        $this->assertSame(1, Order::count());

        $this->inTenant($this->tenant);
        app(\App\Pos\Hub::class)->ingest(PosConnection::sole(), new \App\Pos\NormalizedOrder('OLD', '9', 'delivered'));
        $this->assertCount(1, $this->sessions());
    }

    public function test_delivering_or_cancelling_closes_the_window_and_tenants_stay_isolated(): void
    {
        $key = $this->shop();
        $order = $this->invoice($key, 'F-1');
        $session = $this->scan();
        $this->move($order, 'cancelled');
        $this->claim($session)->assertRedirect($this->stand().'/home');

        $mine = $this->tenant;
        $otherKey = $this->shop();
        $this->invoice($otherKey, 'X-1');
        $foreign = $this->sessions()[0]->public_id;
        $this->assertCount(1, $this->sessions(), 'RLS: كل منشأة ترى جلساتها وحدها');

        // رقم جلسة منشأة أخرى لا يُستخدم على ستاند غيرها.
        $this->customer()->post($this->stand($mine).'/claim', ['session' => $foreign])->assertRedirect($this->stand($mine).'/home');
        $this->assertSame('active', $this->sessions()[0]->status);
        $this->customer()->post($this->stand($mine).'/claim', ['session' => 'not-a-uuid'])->assertRedirect();
    }

    public function test_owner_sets_window_and_switches_and_staff_cannot(): void
    {
        $key = $this->shop();
        $this->loginAs($this->staff($this->tenant, 'manager'))->get('/app/experience')->assertForbidden();
        $this->loginAs($this->staff($this->tenant, 'cashier'))->post('/app/experience', ['qr_window' => 99])->assertForbidden();
        $this->loginAs($this->tenant->owner)->post('/app/experience', ['qr_window' => 2])->assertSessionHasErrors('qr_window');
        $this->loginAs($this->tenant->owner)->post('/app/experience', ['qr_window' => 60, 'qr_smart' => 1, 'text_called' => 'تعال'])
            ->assertSessionHasNoErrors();
        $this->loginAs($this->tenant->owner)->get('/app/experience')->assertOk()->assertSee('value="60"', false);

        $this->invoice($key, 'F-1');
        $window = DB::selectOne('select extract(epoch from (expires_at - created_at)) as s from qr_sessions')->s;
        $this->assertEqualsWithDelta(60, $window, 2);

        // إيقاف الرمز الذكي: الفاتورة لا تفتح جلسة، وصفحة الرمز كما كانت (بحث برقم الطلب).
        $this->loginAs($this->tenant->owner)->post('/app/identity', ['trade_name' => 'م', 'brand_color' => '#4A2F1F', 'numbering' => 'daily', 'number_lookup' => 1]);
        $this->loginAs($this->tenant->owner)->post('/app/experience', ['qr_window' => 20]);
        $this->invoice($key, 'F-2');
        $this->assertCount(1, $this->sessions());
        $this->customer()->get($this->stand())->assertOk()->assertSee('اكتب رقم طلبك')->assertDontSee('name="session"', false);
    }

    public function test_manual_orders_follow_their_own_switch(): void
    {
        $this->shop();
        $this->loginAs($this->tenant->owner)->post('/app/orders', ['branch' => $this->tenant->branch->id])->assertRedirect();
        $this->assertCount(1, $this->sessions());
        $this->loginAs($this->tenant->owner)->post('/app/experience', ['qr_window' => 20, 'qr_smart' => 1]);
        $this->loginAs($this->tenant->owner)->post('/app/orders', ['branch' => $this->tenant->branch->id])->assertRedirect();
        $this->assertCount(1, $this->sessions());
    }

    // ===== التثبيت والإشعارات (12، 14، 16، 18–20) =====

    public function test_manifest_and_install_card(): void
    {
        $key = $this->shop();
        $order = $this->invoice($key, 'F-1');

        foreach ([$this->link($order).'/manifest.webmanifest' => $this->link($order), $this->stand().'/manifest.webmanifest' => $this->stand().'/home'] as $url => $start) {
            $this->customer()->get($url)->assertOk()->assertHeader('Content-Type', 'application/manifest+json')
                ->assertJson(['name' => 'حاضر نداء', 'short_name' => 'حاضر', 'display' => 'standalone', 'start_url' => $start, 'theme_color' => '#2A1A12']);
        }
        foreach ($this->getJson($this->link($order).'/manifest.webmanifest')->json('icons') as $icon) {
            [$w, $h] = getimagesize(public_path($icon['src']));
            $this->assertSame($icon['sizes'], "{$w}x{$h}");
        }
        $this->get($this->link($order))->assertOk()->assertSee('أضف حاضر نداء إلى الشاشة الرئيسية')
            ->assertSee('إضافة إلى الشاشة الرئيسية')->assertSee('apple-touch-icon.png')->assertSee('فعّل التنبيهات حتى يصلك النداء');

        $this->loginAs($this->tenant->owner)->post('/app/experience', ['qr_window' => 20]); // كل المفاتيح مطفأة
        $this->customer()->get($this->link($order))->assertOk()
            ->assertDontSee('id="install"', false)->assertDontSee('id="push-btn"', false);
        $this->subscribe($order)->assertForbidden();
    }

    public function test_call_notifies_every_device_with_the_configured_text_once_per_call(): void
    {
        $key = $this->shop();
        $order = $this->invoice($key, 'F-1');
        $this->subscribe($order, 'phone')->assertOk();
        $this->subscribe($order, 'watch')->assertOk();
        $push = $this->fakePush();

        $this->callOrder($order)->assertOk();
        $this->assertCount(2, $push->sent);
        $this->assertSame('حاضر! طلبك جاهز، تفضل لاستلامه.', $push->sent[0]['body']);
        $this->assertStringNotContainsString('551234567', json_encode($push->sent));
        $this->assertSame(['sent'], array_column($this->notes($order), 'status'));

        // إعادة تشغيل المهمة نفسها لا ترسل مرة ثانية، والحدث نفسه لا يُسجَّل مرتين.
        $this->app->call([new SendNotification($this->tenant->id, $this->notes($order)[0]->id), 'handle']);
        $this->assertCount(2, $push->sent);
        $this->callOrder($order)->assertStatus(422); // مهلة إعادة النداء
        $this->travel(2)->minutes();
        $this->callOrder($order)->assertOk();
        $this->assertSame(['called:1', 'called:2'], array_column($this->notes($order), 'event'));
        $this->assertCount(4, $push->sent);
    }

    public function test_status_events_are_opt_in_and_nothing_is_sent_after_delivery(): void
    {
        $key = $this->shop();
        $quiet = $this->invoice($key, 'F-1');
        $this->subscribe($quiet)->assertOk();
        $push = $this->fakePush();
        $this->move($quiet, 'preparing', 'ready');
        $this->assertSame([], $push->sent, 'تحديثات الحالة مطفأة افتراضيًا');

        $this->loginAs($this->tenant->owner)->post('/app/experience', ['qr_window' => 20, 'push_enabled' => 1, 'push_called' => 1,
            'push_preparing' => 1, 'push_ready' => 1]);
        $order = $this->invoice($key, 'F-2');
        $this->subscribe($order)->assertOk();
        $this->move($order, 'preparing', 'ready');
        $this->assertSame(['preparing', 'ready'], array_column($this->notes($order), 'event'));
        $this->assertSame('تم تحديث حالة طلبك، افتح حاضر نداء لمتابعته.', $push->sent[0]['body']);

        // نداء ينتظر في الطابور ثم يُسلَّم الطلب قبل إرساله.
        Queue::fake();
        $this->callOrder($order)->assertOk();
        $this->move($order, 'delivered');
        $queued = collect($this->notes($order))->firstWhere('event', 'called:1');
        $count = count($push->sent);
        $this->app->call([new SendNotification($this->tenant->id, $queued->id), 'handle']);
        $this->assertCount($count, $push->sent);
        $this->assertSame('skipped', collect($this->notes($order))->firstWhere('id', $queued->id)->status);
        $this->subscribe($order, 'late')->assertStatus(422);
    }

    public function test_expired_subscriptions_are_removed_and_failures_never_block_the_call(): void
    {
        $key = $this->shop();
        $order = $this->invoice($key, 'F-1');
        $this->subscribe($order, 'live')->assertOk();
        $this->subscribe($order, 'gone')->assertOk();
        $this->fakePush(expired: ['gone']);
        $this->callOrder($order)->assertOk();
        $this->inTenant($this->tenant);
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/live'], DB::table('push_subscriptions')->pluck('endpoint')->all());

        $this->fakePush(throws: true);
        $this->travel(2)->minutes();
        $this->callOrder($order)->assertOk();
        $this->assertSame('called', $this->order($this->tenant, 'F-1')->status);
        $this->assertSame('failed', collect($this->notes($order))->last()->status);

        // بلا اشتراك أصلًا: النداء يعمل ولا يُسجَّل إشعار.
        $plain = $this->invoice($key, 'F-2');
        $this->callOrder($plain)->assertOk();
        $this->assertSame([], $this->notes($plain));
    }

    // ===== بعد الاستلام (21–25) =====

    public function test_redirect_happens_only_after_final_delivery_and_keeps_every_record(): void
    {
        $key = $this->shop();
        $order = $this->invoice($key, 'F-1', ['number' => '501', 'items' => [['name' => 'قهوة', 'qty' => 2]]]);
        $this->claim($this->scan())->assertRedirect($this->link($order));
        $second = $this->invoice($key, 'F-2');

        // ما يقرأه المتصفح: لا توجيه إلا حين تصير الحالة delivered.
        $seen = [];
        $status = function () use ($order, &$seen) {
            $seen[] = $this->customer()->getJson($this->link($order).'/status')->assertOk()->json('status');
        };
        $status();
        $this->move($order, 'preparing');
        $status();
        $this->callOrder($order)->assertOk();
        $status();
        $this->move($order, 'delivered');
        $status();
        $this->assertSame(['received', 'preparing', 'called', 'delivered'], $seen);

        $this->get($this->link($order))->assertOk()->assertSee('data-status="delivered"', false)
            ->assertSee('data-home="'.url($this->stand().'/home').'"', false)->assertSee('شكرًا لك! سعدنا بخدمتك');
        // التقييم يبقى متاحًا ثم يعيد لصفحة المنشأة.
        $this->post($this->link($order).'/rate', ['stars' => 5])->assertRedirect($this->stand().'/home');
        // الصفحة الرئيسية لا تعرض الطلب السابق ولا تربط طلبًا جديدًا.
        $this->get($this->stand().'/home')->assertOk()->assertDontSee('501')->assertDontSee('name="session"', false);

        $this->inTenant($this->tenant);
        $this->assertSame('delivered', Order::findOrFail($order->id)->status);
        $this->assertSame([['qty' => 2, 'name' => 'قهوة']], array_map(fn ($i) => ['qty' => $i['qty'], 'name' => $i['name']], Order::findOrFail($order->id)->items));
        $this->assertGreaterThan(0, DB::table('order_events')->where('order_id', $order->id)->count());
        $this->assertSame('active', DB::table('qr_sessions')->where('order_id', $second->id)->value('status'));
        $this->loginAs($this->tenant->owner)->get('/app/reports')->assertOk();

        // طلب سُلّم لا ينقل لحالة أخرى.
        $this->loginAs($this->tenant->owner)->postJson("/app/orders/{$order->id}/status", ['status' => 'cancelled'])->assertStatus(422);
    }

    public function test_orders_service_is_the_only_writer_so_every_source_is_covered(): void
    {
        $this->shop();
        $this->inTenant($this->tenant);
        app(Orders::class)->create($this->tenant->tenant, $this->tenant->branch, ['source' => 'pos']);
        $this->assertCount(1, $this->sessions());
    }
}
