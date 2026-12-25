<?php

namespace App\Jobs;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tenant;
use App\Services\Access;
use App\Services\Push;
use App\Services\Sms;
use App\Support\Experience;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SendNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $tenantId, public int $notificationId) {}

    public function handle(Push $push, Sms $sms): void
    {
        Tenancy::run($this->tenantId, function () use ($push, $sms) {
            $n = DB::table('notifications')->where('id', $this->notificationId)->where('status', 'queued')->first();
            if (! $n) {
                return;
            }
            $order = Order::findOrFail($n->order_id);
            $tenant = Tenant::findOrFail($this->tenantId);
            $branch = Branch::findOrFail($order->branch_id);
            try {
                // لا إشعارات لطلب انتهى، ولو بقيت مهمته في الطابور.
                [$status, $detail] = match (true) {
                    in_array($order->status, ['delivered', 'cancelled'], true) => ['skipped', 'انتهى الطلب'],
                    $n->channel === 'push' => $this->push($push, $order, $tenant, $branch, (string) $n->event),
                    default => $this->sms($sms, $order, $tenant),
                };
            } catch (\Throwable $e) {
                [$status, $detail] = ['failed', Str::limit($e->getMessage(), 200)];
            }
            DB::table('notifications')->where('id', $n->id)->update([
                'status' => $status, 'detail' => $detail, 'sent_at' => $status === 'sent' ? now() : null,
            ]);
        });
    }

    /** رسالة عربية واحدة (70 حرفًا)؛ الرابط أو الاسم الطويل يضاعف تكلفتها. */
    public static function smsText(string $tradeName, string $number): string
    {
        $tail = ": طلبك رقم {$number} جاهز للاستلام.";

        return mb_substr($tradeName, 0, max(0, 70 - mb_strlen($tail))).$tail;
    }

    private function push(Push $push, Order $order, Tenant $tenant, Branch $branch, string $event): array
    {
        if (! Experience::get($tenant, 'push_enabled')) {
            return ['skipped', 'الإشعارات معطلة للمنشأة'];
        }
        if (! Push::configured()) {
            return ['skipped', 'مفاتيح VAPID غير مضبوطة'];
        }
        $subs = DB::table('push_subscriptions')->where('order_id', $order->id)->get();
        $called = $event === '' || str_starts_with($event, 'called');
        $r = $push->send($subs, [
            'title' => $tenant->trade_name.' — '.$branch->name,
            'body' => Experience::get($tenant, $called ? 'text_called' : 'text_update'),
            'url' => $order->trackingUrl(), 'tag' => 'order-'.$order->id,
        ]);
        if ($r['expired']) {
            DB::table('push_subscriptions')->whereIn('id', $r['expired'])->delete();
        }

        return $r['sent'] > 0 ? ['sent', "{$r['sent']}/{$subs->count()}"] : ['failed', Str::limit((string) $r['error'], 200)];
    }

    private function sms(Sms $sms, Order $order, Tenant $tenant): array
    {
        if (! Sms::configured()) {
            return ['skipped', 'خدمة SMS غير مفعلة في المنصة'];
        }
        $phone = $order->customer_id ? Customer::find($order->customer_id)?->phone : null;
        if (! $phone) {
            return ['skipped', 'لا يوجد رقم للعميل'];
        }
        // قفل المنشأة حتى لا يتجاوز عاملان الحصة معًا.
        $source = DB::transaction(function () use ($tenant) {
            $t = Tenant::where('id', $tenant->id)->lockForUpdate()->first();
            $used = DB::table('notifications')->where('channel', 'sms')->where('status', 'sent')->where('detail', 'plan')
                ->where('created_at', '>=', now()->startOfMonth())->count();
            if (Access::state($t) !== 'trial' && $used < (Access::plan($t)?->sms_month ?? 0)) {
                return 'plan';
            }

            return $t->sms_credits > 0 && $t->decrement('sms_credits') ? 'pack' : null;
        });
        if (! $source) {
            return ['skipped', 'انتهى رصيد الرسائل'];
        }
        try {
            $sms->send($phone, self::smsText($tenant->trade_name, $order->number));
        } catch (\Throwable $e) {
            if ($source === 'pack') {
                Tenant::where('id', $tenant->id)->increment('sms_credits');
            }
            throw $e;
        }

        return ['sent', $source];
    }
}
