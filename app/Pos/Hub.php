<?php

namespace App\Pos;

use App\Models\Branch;
use App\Models\Order;
use App\Models\PosConnection;
use App\Models\Tenant;
use App\Services\Orders;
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

    public function succeeded(PosConnection $c): void
    {
        $c->update(['status' => 'connected', 'failures' => 0, 'last_success_at' => now(), 'last_error' => null]);
    }

    public function failed(PosConnection $c, string $error): void
    {
        $failures = $c->failures + 1;
        $c->update([
            'failures' => $failures, 'last_error' => Str::limit($error, 300), 'last_error_at' => now(),
            'status' => $failures >= self::MAX_FAILURES ? 'disabled' : 'error',
        ]);
    }
}
