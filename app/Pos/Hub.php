<?php

namespace App\Pos;

use App\Models\Branch;
use App\Models\Order;
use App\Models\PosConnection;
use App\Models\Tenant;
use App\Services\Orders;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** HADER POS HUB: يوحّد الطلبات ويعزل أعطال كل موصل عن غيره. */
final class Hub
{
    public const CONNECTORS = [
        'custom' => CustomApi::class,
        'webhook' => Webhook::class,
        'odoo' => Odoo::class,
        'square' => Square::class,
        'foodics' => Foodics::class,
        'geidea' => Geidea::class,
        'yalla' => YallaPlus::class,
    ];

    public const MAX_FAILURES = 10;

    public static function make(string $provider): Connector
    {
        $class = self::CONNECTORS[$provider] ?? throw new \InvalidArgumentException('مزود غير معروف');

        return new $class;
    }

    /** إدراج أو تحديث بلا تكرار. الحالة تتقدم ولا ترجع. */
    public function ingest(PosConnection $c, NormalizedOrder $n): Order
    {
        $orders = app(Orders::class);
        $tenant = Tenant::findOrFail($c->tenant_id);
        $externalId = Str::limit($n->externalId, 100, '');
        $find = fn () => Order::where('pos_connection_id', $c->id)->where('external_id', $externalId)->first();

        $order = $find();
        if (! $order) {
            try {
                $order = $orders->create($tenant, Branch::findOrFail($c->branch_id), [
                    'source' => $c->provider === 'custom' ? 'api' : 'pos', 'connection_id' => $c->id,
                    'external_id' => $externalId, 'number' => $n->number === null ? null : Str::limit($n->number, 20, ''),
                    'phone' => $n->phone, 'name' => $n->customerName, 'items' => $n->items,
                    // طلب يصل منتهيًا (مزامنة متأخرة) لا يفتح رمز الستاند.
                    'qr' => ! in_array($n->status, ['delivered', 'cancelled'], true),
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                $order = $find() ?? throw new \RuntimeException('تعارض أثناء إدراج الطلب.');
            }
        }

        if ($n->status && $n->status !== 'received' && in_array($n->status, Orders::NEXT[$order->status], true)) {
            $order = $orders->transition($order, $n->status);
            if ($n->status === 'ready' && ($c->settings['auto_call'] ?? false)) {
                try {
                    $orders->call($tenant, $order);
                } catch (ValidationException) {
                }
            }
        }

        return $order->refresh();
    }

    /** لا يُستدعى إلا بعد اختبار ناجح أو طلب موثّق وصل فعلًا: هنا وحده يصير «متصل». */
    public function succeeded(PosConnection $c): void
    {
        // يُسجَّل التحول لا كل مزامنة: آخر نجاح محفوظ في الاتصال نفسه.
        if ($c->status !== 'connected') {
            self::log($c, 'connected');
        }
        $c->update(['status' => 'connected', 'failures' => 0, 'last_success_at' => now(), 'last_error' => null]);
    }

    public function failed(PosConnection $c, \Throwable $e): string
    {
        [$code, $message] = self::safeError($e);
        $failures = $c->failures + 1;
        $disabled = $failures >= self::MAX_FAILURES;
        $last = DB::table('pos_connection_logs')->where('connection_id', $c->id)->orderByDesc('id')->first();
        if (! $last || $last->event !== 'error' || $last->code !== $code) {
            self::log($c, 'error', $code, $message);
        }
        if ($disabled && $c->status !== 'disabled') {
            self::log($c, 'auto_disabled', $code, 'أُوقف الاتصال بعد '.self::MAX_FAILURES.' محاولات فاشلة متتالية.');
        }
        $c->update([
            'failures' => $failures, 'last_error' => $message, 'last_error_at' => now(),
            'status' => $disabled ? 'disabled' : 'error',
        ]);

        return $message;
    }

    /**
     * رمز ورسالة آمنان للحفظ. رد المزود واستثناء قاعدة البيانات قد يحملان أرقام العملاء،
     * فلا يُنقل نصهما أبدًا.
     *
     * @return array{0:string,1:string}
     */
    public static function safeError(\Throwable $e): array
    {
        if ($e instanceof PosError) {
            return ['provider', Str::limit($e->getMessage(), 300)];
        }
        if ($e instanceof RequestException) {
            return ['http_'.$e->response->status(), 'رد خادم المزود بالحالة '.$e->response->status().'.'];
        }
        if ($e instanceof ConnectionException) {
            return ['unreachable', 'تعذر الوصول إلى خادم المزود.'];
        }
        if ($e instanceof ValidationException) {
            return ['rejected', Str::limit($e->getMessage(), 300)];
        }
        if ($e instanceof \InvalidArgumentException) {
            return ['config', Str::limit($e->getMessage(), 300)];
        }
        report($e);

        return ['internal', 'خطأ داخلي أثناء المعالجة.'];
    }

    public static function log(PosConnection $c, string $event, ?string $code = null, ?string $message = null): void
    {
        DB::table('pos_connection_logs')->insert([
            'tenant_id' => $c->tenant_id, 'branch_id' => $c->branch_id, 'connection_id' => $c->id,
            'provider' => $c->provider, 'event' => $event, 'code' => $code, 'message' => $message,
        ]);
    }
}
