<?php

namespace App\Services;

use App\Jobs\SendNotification;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tenant;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** نموذج الطلب الموحد؛ كل المصادر (يدوي، POS، API) تمر من هنا. تفترض ضبط سياق المنشأة. */
final class Orders
{
    /** الانتقالات المسموحة. النداء له دالة مستقلة. */
    public const NEXT = [
        'received' => ['preparing', 'ready', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['delivered', 'cancelled'],
        'called' => ['delivered', 'cancelled'],
        'delivered' => [],
        'cancelled' => [],
    ];

    /**
     * @param  array{number?:?string,phone?:?string,name?:?string,source:string,connection_id?:?int,external_id?:?string,items?:?array}  $d
     */
    public function create(Tenant $tenant, Branch $branch, array $d): Order
    {
        if (! Access::operational($tenant)) {
            throw ValidationException::withMessages(['number' => 'انتهى الاشتراك. جدّده لاستقبال طلبات جديدة.']);
        }
        $limit = Access::plan($tenant)?->max_orders_month;
        // حد الباقة على المنشأة كلها، لا على فرع المستخدم.
        if ($limit && Tenancy::unscoped(fn () => Order::where('created_at', '>=', now()->startOfMonth())->count()) >= $limit) {
            throw ValidationException::withMessages(['number' => "بلغت حد الطلبات الشهري في باقتك ({$limit})."]);
        }

        return DB::transaction(function () use ($tenant, $branch, $d) {
            // قفل الفرع يسلسل الترقيم.
            $b = Branch::where('id', $branch->id)->lockForUpdate()->firstOrFail();
            $today = now()->toDateString();
            $continuous = $tenant->setting('numbering') === 'continuous';
            $counter = (! $continuous && $b->counter_date !== $today) ? 0 : $b->counter_value;
            $wanted = trim((string) ($d['number'] ?? ''));
            $taken = fn (string $n) => Order::where('branch_id', $b->id)->where('business_date', $today)->where('number', $n)->exists();

            if ($wanted === '') {
                do {
                    $number = (string) ++$counter;
                } while ($taken($number));
                $b->update(['counter_date' => $today, 'counter_value' => $counter]);
            } elseif (! $taken($wanted)) {
                $number = $wanted;
            } elseif ($d['source'] === 'manual') {
                throw ValidationException::withMessages(['number' => "رقم الطلب {$wanted} مستخدم اليوم في هذا الفرع."]);
            } else {
                // رقم مكرر من الكاشير (مثل إعادة ضبط ترقيمه): لا نرفض الطلب.
                for ($i = 2; $taken($number = $wanted.'-'.$i); $i++);
            }

            $customerId = null;
            if ($phone = saudi_phone($d['phone'] ?? null)) {
                $hash = hmac('customer:'.$tenant->id.':'.$phone);
                $customerId = (Customer::where('phone_hash', $hash)->first()
                    ?? Customer::create(['tenant_id' => $tenant->id, 'phone' => $phone, 'phone_hash' => $hash, 'name' => $d['name'] ?? null]))->id;
            }

            $order = Order::create([
                'tenant_id' => $tenant->id, 'branch_id' => $b->id, 'customer_id' => $customerId,
                'pos_connection_id' => $d['connection_id'] ?? null, 'external_id' => $d['external_id'] ?? null,
                'number' => $number, 'business_date' => $today, 'source' => $d['source'],
                'items' => $d['items'] ?? null, 'tracking_hash' => Str::random(64), 'received_at' => now(),
            ]);
            $order->update(['tracking_hash' => hash('sha256', $order->trackingToken())]);
            $this->event($order, 'received', ['source' => $d['source']]);

            return $order->refresh();
        });
    }

    public function transition(Order $order, string $to): Order
    {
        return DB::transaction(function () use ($order, $to) {
            $o = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();
            if ($o->status === $to) {
                return $o;
            }
            if (! in_array($to, self::NEXT[$o->status], true)) {
                throw ValidationException::withMessages(['status' => 'لا يمكن نقل الطلب من «'.STATUS_AR[$o->status].'» إلى «'.(STATUS_AR[$to] ?? $to).'».']);
            }
            $o->update(['status' => $to, $to.'_at' => now()]);
            $this->event($o, $to);

            return $o;
        });
    }

    /**
     * نداء أو إعادة نداء. مهلة قصيرة تمنع التكرار غير المقصود (نقرة مزدوجة أو جهازان).
     *
     * @return array<int,int> معرّفات الإشعارات المنشأة
     */
    public function call(Tenant $tenant, Order $order): array
    {
        $ids = DB::transaction(function () use ($tenant, $order) {
            $o = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();
            if (in_array($o->status, ['delivered', 'cancelled'], true)) {
                throw ValidationException::withMessages(['status' => 'لا يمكن نداء طلب مُسلَّم أو ملغي.']);
            }
            $cooldown = (int) Settings::get('recall_cooldown');
            if ($o->last_called_at && $o->last_called_at->diffInSeconds(now()) < $cooldown) {
                throw ValidationException::withMessages(['status' => "نودي هذا الطلب قبل قليل. أعد المحاولة بعد {$cooldown} ثانية."]);
            }
            $o->update([
                'status' => 'called', 'ready_at' => $o->ready_at ?? now(), 'called_at' => $o->called_at ?? now(),
                'last_called_at' => now(), 'call_count' => $o->call_count + 1,
            ]);
            $this->event($o, $o->call_count > 1 ? 'recalled' : 'called', ['count' => $o->call_count]);

            $channels = [];
            if (DB::table('push_subscriptions')->where('order_id', $o->id)->exists()) {
                $channels[] = 'push';
            }
            if ($o->customer_id && $tenant->setting('sms_enabled')) {
                $channels[] = 'sms';
            }

            return array_map(fn ($c) => DB::table('notifications')->insertGetId(
                ['tenant_id' => $o->tenant_id, 'order_id' => $o->id, 'channel' => $c]
            ), $channels);
        });

        foreach ($ids as $id) {
            SendNotification::dispatch($tenant->id, $id)->afterCommit();
        }

        return $ids;
    }

    private function event(Order $o, string $type, array $meta = []): void
    {
        DB::table('order_events')->insert([
            'tenant_id' => $o->tenant_id, 'order_id' => $o->id, 'type' => $type,
            'user_id' => Auth::guard('web')->hasUser() ? Auth::guard('web')->id() : null,
            'meta' => json_encode($meta),
        ]);
    }
}
