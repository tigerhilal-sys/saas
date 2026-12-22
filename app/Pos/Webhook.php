<?php

namespace App\Pos;

use App\Models\PosConnection;
use Illuminate\Http\Request;

/** Webhook عام موقّع، مع ربط حقول قابل للضبط. */
class Webhook extends Connector
{
    public static function label(): string
    {
        return 'Webhook Integration';
    }

    public static function notes(): string
    {
        return 'يعمل الآن. التوقيع: X-Hader-Signature = sha256=HMAC(secret, timestamp + "." + body) مع X-Hader-Timestamp.';
    }

    public static function fields(): array
    {
        return [
            'map_id' => ['label' => 'مسار معرّف الطلب (مثال: order.id)'],
            'map_number' => ['label' => 'مسار رقم الطلب'],
            'map_status' => ['label' => 'مسار الحالة'],
            'map_phone' => ['label' => 'مسار جوال العميل'],
        ];
    }

    public static function auth(): string
    {
        return 'سر توقيع يولّده حاضر نداء لهذا الفرع';
    }

    public static function activeTest(): bool
    {
        return false;
    }

    public function testConnection(PosConnection $c): string
    {
        return $c->last_success_at
            ? 'آخر إشعار موقّع وصل: '.dt($c->last_success_at)
            : throw new PosError('لم يصل أي إشعار موقّع بعد.');
    }

    public function verify(Request $request, PosConnection $c): bool
    {
        $ts = (string) $request->header('X-Hader-Timestamp');
        if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300) {
            return false;
        }
        $expected = 'sha256='.hash_hmac('sha256', $ts.'.'.$request->getContent(), $c->credentials['secret'] ?? random_bytes(32));

        return hash_equals($expected, (string) $request->header('X-Hader-Signature'));
    }

    public function parse(array $payload, PosConnection $c): array
    {
        $get = function (string $key, string $default) use ($payload, $c) {
            $v = data_get($payload, ($c->settings[$key] ?? '') ?: $default);

            return is_scalar($v) ? (string) $v : null;
        };
        $id = $get('map_id', 'id');
        if ($id === null || $id === '') {
            throw new PosError('لا يوجد معرّف طلب في الحمولة.');
        }
        $status = strtolower((string) $get('map_status', 'status'));

        return [new NormalizedOrder(
            externalId: $id,
            number: $get('map_number', 'number'),
            status: in_array($status, ['received', 'preparing', 'ready', 'delivered', 'cancelled'], true) ? $status : null,
            phone: $get('map_phone', 'phone'),
        )];
    }
}
