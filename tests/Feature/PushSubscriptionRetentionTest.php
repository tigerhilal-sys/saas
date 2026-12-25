<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\Orders;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * تنظيف اشتراكات الإشعارات يحذف بحسب created_at، وتجديد الاشتراك لا يحدّثه.
 * هذا سليم ما دام رابط الطلب ينتهي قبل موعد الحذف؛ هذه الاختبارات تحرس هذا الشرط.
 * إن فشلت: لا تعدّل الأرقام هنا فقط، بل راجع مهمة التنظيف (Tick::prune) معها.
 */
class PushSubscriptionRetentionTest extends TestCase
{
    private const LINK_DAYS = 2;

    private const CLEANUP_DAYS = 3;

    private object $tenant;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hader.vapid.public' => 'BPublicKeyForTests', 'hader.vapid.private' => 'private-key-for-tests']);
        $this->tenant = $this->makeTenant();
        $this->inTenant($this->tenant);
        $this->order = app(Orders::class)->create($this->tenant->tenant, $this->tenant->branch, ['source' => 'manual']);
        $this->subscribe()->assertOk();
    }

    private function subscribe()
    {
        return $this->postJson('/t/'.$this->order->trackingToken().'/push', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/device', 'keys' => ['p256dh' => 'k', 'auth' => 'a'],
        ]);
    }

    private function linkStatus()
    {
        return $this->getJson('/t/'.$this->order->trackingToken().'/status');
    }

    private function prune(): void
    {
        $this->artisan('hader:tick', ['task' => 'prune'])->assertSuccessful();
    }

    private function subscriptions(): int
    {
        $this->inTenant($this->tenant);

        return DB::table('push_subscriptions')->count();
    }

    public function test_tracking_link_lives_two_days_at_most(): void
    {
        $this->travel(self::LINK_DAYS * 24 * 60 - 1)->minutes();
        $this->linkStatus()->assertOk();

        $this->travel(2)->minutes();
        $this->linkStatus()->assertStatus(410);
        $this->subscribe()->assertStatus(410);
    }

    public function test_cleanup_keeps_the_subscription_of_a_link_that_still_works(): void
    {
        // آخر لحظة صلاحية، مع تجديد الاشتراك كما يفعل جوال العميل.
        $this->travel(self::LINK_DAYS * 24 * 60 - 1)->minutes();
        $this->subscribe()->assertOk();
        $this->prune();

        $this->assertSame(1, $this->subscriptions());
        $this->linkStatus()->assertOk();
    }

    public function test_cleanup_only_ever_removes_subscriptions_of_dead_links(): void
    {
        // أول لحظة يحذف فيها التنظيف: يجب أن يكون الرابط منتهيًا قبلها.
        $this->travel(self::CLEANUP_DAYS * 24 * 60 + 1)->minutes();
        $this->prune();

        $this->assertSame(0, $this->subscriptions(), 'تغيرت مدة التنظيف: راجع هذا الاختبار.');
        $this->assertSame(410, $this->linkStatus()->getStatusCode(),
            'صلاحية رابط الطلب تجاوزت مدة تنظيف الاشتراكات: سيفقد العميل إشعاراته والرابط ما زال يعمل.');
    }
}
