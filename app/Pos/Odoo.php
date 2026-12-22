<?php

namespace App\Pos;

use App\Models\PosConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Odoo POS بالاستعلام الدوري عن pos.order (لا توجد Webhooks أصلية).
 * الإصدار 19+: JSON-2 بمفتاح API. الأقدم: JSON-RPC.
 */
class Odoo extends Connector
{
    private const FIELDS = ['id', 'pos_reference', 'tracking_number', 'state', 'mobile', 'write_date'];

    public static function label(): string
    {
        return 'Odoo POS';
    }

    public static function notes(): string
    {
        return 'يحتاج رابط Odoo (https) واسم قاعدة البيانات ومستخدمًا بمفتاح API وصلاحية قراءة نقاط البيع. تصل الطلبات بعد دفعها بالاستعلام كل دقيقة. اختُبرت القراءة على خادم Odoo 19 فعلي؛ الإصدارات الأقدم لم تُختبر على خادم أقدم.';
    }

    public static function fields(): array
    {
        return [
            'url' => ['label' => 'رابط Odoo', 'required' => true],
            'database' => ['label' => 'قاعدة البيانات', 'required' => true],
            'username' => ['label' => 'اسم المستخدم (للإصدارات قبل 19)'],
            'api_key' => ['label' => 'API Key', 'type' => 'password', 'required' => true],
            'config_id' => ['label' => 'رقم نقطة البيع pos.config (اختياري)'],
            'version' => ['label' => 'إصدار Odoo (مثل 19 أو 18)', 'required' => true],
        ];
    }

    public static function mode(): string
    {
        return 'poll';
    }

    /** @return array{0: PendingRequest, 1: string} */
    protected function http(PosConnection $c): array
    {
        $safe = SafeUrl::check($c->settings['url'] ?? '');

        return [Http::withOptions($safe['curl'])->acceptJson()->timeout(20), $safe['url']];
    }

    private function call(PosConnection $c, string $model, string $method, array $kwargs): mixed
    {
        [$http, $url] = $this->http($c);
        $key = $c->credentials['api_key'] ?? '';
        $db = $c->settings['database'] ?? '';

        if ((int) ($c->settings['version'] ?? 19) >= 19) {
            return $http->withToken($key)->withHeaders(['X-Odoo-Database' => $db])
                ->post("{$url}/json/2/{$model}/{$method}", $kwargs)->throw()->json();
        }

        $rpc = function (string $service, string $m, array $args) use ($http, $url) {
            $r = $http->post("{$url}/jsonrpc", [
                'jsonrpc' => '2.0', 'method' => 'call', 'id' => 1,
                'params' => ['service' => $service, 'method' => $m, 'args' => $args],
            ])->throw()->json();
            if (isset($r['error'])) {
                // نص خطأ Odoo قد يحمل بيانات سجلات؛ لا يُحفظ.
                throw new PosError('رفض Odoo الطلب. تحقق من صلاحيات المستخدم واسم قاعدة البيانات.');
            }

            return $r['result'];
        };
        $uid = $rpc('common', 'authenticate', [$db, $c->settings['username'] ?? '', $key, (object) []]);
        if (! $uid) {
            throw new PosError('رفض Odoo بيانات الدخول.');
        }

        return $rpc('object', 'execute_kw', [$db, $uid, $key, $model, $method, [], $kwargs]);
    }

    private function domain(PosConnection $c): array
    {
        return empty($c->settings['config_id']) ? [] : [['config_id', '=', (int) $c->settings['config_id']]];
    }

    public function testConnection(PosConnection $c): string
    {
        $n = $this->call($c, 'pos.order', 'search_count', ['domain' => $this->domain($c)]);

        return "متصل. عدد طلبات نقطة البيع في Odoo: {$n}";
    }

    public function poll(PosConnection $c): array
    {
        // أول مزامنة تبدأ من الآن تقريبًا، لا من تاريخ المنشأة كله. تواريخ Odoo بتوقيت UTC.
        $since = $c->cursor ?: now('UTC')->subMinutes(10)->format('Y-m-d H:i:s');
        $rows = $this->call($c, 'pos.order', 'search_read', [
            'domain' => [...$this->domain($c), ['write_date', '>=', $since]],
            'fields' => self::FIELDS, 'order' => 'write_date asc', 'limit' => 100,
        ]);
        $orders = [];
        $cursor = $since;
        foreach ($rows as $r) {
            $cursor = max($cursor, substr((string) $r['write_date'], 0, 19));
            if (! in_array($r['state'], ['paid', 'done', 'cancel'], true)) {
                continue;
            }
            $orders[] = new NormalizedOrder(
                externalId: (string) $r['id'],
                number: ($r['tracking_number'] ?: null) ?? ($r['pos_reference'] ?: null),
                status: $r['state'] === 'cancel' ? 'cancelled' : 'received',
                phone: $r['mobile'] ?: null,
            );
        }

        return ['orders' => $orders, 'cursor' => $cursor];
    }
}
