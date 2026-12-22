<?php

namespace Tests\Integration;

use App\Models\Order;
use App\Models\PosConnection;
use App\Pos\Hub;
use App\Pos\Odoo;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * اختبار ضد خادم Odoo حقيقي (لا ردود مزيفة). يُتخطى ما لم تُضبط:
 * ODOO_LIVE_URL, ODOO_LIVE_DB, ODOO_LIVE_USER, ODOO_LIVE_KEY
 * يتجاوز فحص SSRF وحده لأن الخادم التجريبي محلي؛ بقية الموصل كما هي.
 */
class OdooLiveTest extends TestCase
{
    public static function versions(): array
    {
        return ['JSON-2 (19+)' => ['19'], 'JSON-RPC (الأقدم)' => ['18']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('versions')]
    public function test_reads_real_pos_orders(string $version): void
    {
        if (! getenv('ODOO_LIVE_URL')) {
            $this->markTestSkipped('لا يوجد خادم Odoo للاختبار.');
        }
        $t = $this->makeTenant();
        $this->inTenant($t);
        $c = PosConnection::create([
            'tenant_id' => $t->id, 'branch_id' => $t->branch->id, 'provider' => 'odoo', 'public_id' => (string) Str::uuid(),
            'credentials' => ['api_key' => getenv('ODOO_LIVE_KEY')],
            'settings' => ['url' => getenv('ODOO_LIVE_URL'), 'database' => getenv('ODOO_LIVE_DB'), 'username' => getenv('ODOO_LIVE_USER'), 'version' => $version],
        ])->refresh();
        $odoo = new class extends Odoo
        {
            protected function http(PosConnection $c): array
            {
                return [Http::acceptJson()->timeout(20), $c->settings['url']];
            }
        };

        $this->assertStringContainsString('متصل', $odoo->testConnection($c));
        $c->cursor = '2000-01-01 00:00:00';
        $result = $odoo->poll($c);
        foreach ($result['orders'] as $order) {
            app(Hub::class)->ingest($c, $order);
        }

        $statuses = Order::pluck('status')->countBy()->all();
        $this->assertSame(1, $statuses['received'] ?? 0, 'الطلب المدفوع');
        $this->assertSame(1, $statuses['cancelled'] ?? 0, 'الطلب الملغى');
        $this->assertSame(2, Order::count(), 'المسودة لا تُستورد');
        $this->assertGreaterThan('2000-01-01 00:00:00', $result['cursor']);
    }
}
