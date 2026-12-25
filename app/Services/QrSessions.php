<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\Experience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * جلسة ربط الجوال من رمز الستاند. انتهاؤها يغلق الربط فقط ولا يمس الطلب.
 * الوقت كله من ساعة قاعدة البيانات، لا من المتصفح.
 */
final class QrSessions
{
    /** تُستدعى داخل معاملة إنشاء الطلب: قفل الفرع يسلسل الفواتير المتتالية. */
    public function open(Tenant $tenant, Order $order): void
    {
        DB::table('qr_sessions')->where('branch_id', $order->branch_id)->where('status', 'active')->update(['status' => 'expired']);
        $seconds = (int) Experience::get($tenant, 'qr_window');
        DB::table('qr_sessions')->insert([
            'tenant_id' => $order->tenant_id, 'branch_id' => $order->branch_id, 'order_id' => $order->id,
            'expires_at' => DB::raw("clock_timestamp() + interval '{$seconds} seconds'"),
        ]);
    }

    /** الجلسة الفعّالة للفرع إن وُجدت. ويُعلَّم ما انتهت مهلته. */
    public function active(Branch $branch): ?object
    {
        DB::table('qr_sessions')->where('branch_id', $branch->id)->where('status', 'active')
            ->whereRaw('expires_at <= clock_timestamp()')->update(['status' => 'expired']);

        return DB::table('qr_sessions')->where('branch_id', $branch->id)->where('status', 'active')->first();
    }

    /**
     * يستهلك الجلسة المحددة بعينها. تحديث ذري واحد: من طلبين متزامنين يفوز واحد،
     * وجلسة حلّت محلها أخرى لا تربط بالطلب الأحدث.
     */
    public function claim(Branch $branch, string $publicId): ?Order
    {
        if (! Str::isUuid($publicId)) {
            return null;
        }

        return DB::transaction(function () use ($branch, $publicId) {
            $row = DB::selectOne("UPDATE qr_sessions s SET status = 'claimed', claimed_at = clock_timestamp()
                FROM orders o
                WHERE s.public_id = ? AND s.branch_id = ? AND s.status = 'active' AND s.expires_at > clock_timestamp()
                  AND o.id = s.order_id AND o.status NOT IN ('delivered', 'cancelled')
                RETURNING s.order_id", [$publicId, $branch->id]);
            if (! $row) {
                return null;
            }
            $order = Order::findOrFail($row->order_id);
            DB::table('order_events')->insert([
                'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'type' => 'qr_claimed', 'meta' => '{}',
            ]);

            return $order;
        });
    }

    /** طلب سُلّم أو أُلغي لا يُربط به أحد. */
    public function close(Order $order): void
    {
        DB::table('qr_sessions')->where('order_id', $order->id)->where('status', 'active')->update(['status' => 'expired']);
    }
}
