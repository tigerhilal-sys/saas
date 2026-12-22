<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\PosConnection;
use App\Services\Orders;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IsolationAndRolesTest extends TestCase
{
    private function order(object $t, array $d = []): Order
    {
        $this->inTenant($t);

        return app(Orders::class)->create($t->tenant, $t->branch, $d + ['source' => 'manual']);
    }

    public function test_10a_one_business_cannot_reach_another_through_the_web(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $theirs = $this->order($b, ['phone' => '0509999999']);
        $this->inTenant($b);
        $staffB = $this->staff($b, 'cashier');
        $posB = PosConnection::create(['tenant_id' => $b->id, 'branch_id' => $b->branch->id, 'provider' => 'custom', 'public_id' => '11111111-1111-1111-1111-111111111111']);

        $as = fn () => $this->loginAs($a->owner);
        $as()->get("/app/orders/{$theirs->id}")->assertNotFound();
        $as()->post("/app/orders/{$theirs->id}/status", ['status' => 'cancelled'])->assertNotFound();
        $as()->post("/app/orders/{$theirs->id}/call")->assertNotFound();
        $as()->post('/app/orders', ['branch' => $b->branch->id])->assertNotFound();
        $as()->post("/app/branches/{$b->branch->id}", ['name' => 'x', 'city' => 'x'])->assertNotFound();
        $as()->post("/app/staff/{$staffB->id}", ['role' => 'cashier'])->assertNotFound();
        $as()->post("/app/pos/{$posB->id}/delete")->assertNotFound();
        $as()->post('/app/staff', ['name' => 'n', 'email' => 'x1@example.test', 'password' => 'Secret123', 'role' => 'cashier', 'branch_id' => $b->branch->id])
            ->assertSessionHasErrors('branch_id');
        $as()->get('/app/orders?branch='.$b->branch->id)->assertNotFound();
        $as()->get('/app/orders')->assertOk()->assertDontSee($b->branch->screen_token);
        $as()->get('/app/staff')->assertDontSee($staffB->email);
        $this->inTenant($b);
        $this->assertSame('received', $theirs->fresh()->status);
    }

    public function test_10b_database_itself_blocks_cross_tenant_access(): void
    {
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $this->order($b, ['phone' => '0509999999']);

        // حتى استعلام خام بلا أي شرط لا يرى غير منشأته.
        $this->inTenant($a);
        foreach (['orders', 'customers', 'order_events'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame([$a->id], DB::table('tenants')->pluck('id')->all());
        $this->assertSame(0, DB::table('users')->where('tenant_id', $b->id)->count());
        $this->assertSame(0, DB::table('branches')->where('id', $b->branch->id)->update(['name' => 'مخترق']));

        $this->assertDbDenies(fn () => DB::table('branches')->insert(['tenant_id' => $b->id, 'name' => 'x', 'city' => 'x', 'public_token' => 'p1', 'screen_token' => 's1']));
        // المرجع المركب يمنع ربط طلب منشأة بفرع منشأة أخرى.
        $this->assertDbDenies(fn () => DB::table('orders')->insert(['tenant_id' => $a->id, 'branch_id' => $b->branch->id, 'number' => '999',
            'business_date' => today(), 'source' => 'manual', 'tracking_hash' => 'zz']));

        Tenancy::set(null);
        $this->assertSame(0, DB::table('orders')->count(), 'بلا سياق = لا شيء');
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_10c_platform_owner_role_cannot_read_operational_data(): void
    {
        $t = $this->makeTenant();
        $this->order($t, ['phone' => '0509999999']);
        $platform = DB::connection('platform');

        foreach (['orders', 'customers', 'order_events', 'notifications', 'push_subscriptions', 'ratings', 'pos_events', 'sessions', 'verification_codes'] as $table) {
            $this->assertDbDenies(fn () => $platform->table($table)->count(), "platform must not read $table");
        }
        $this->assertDbDenies(fn () => $platform->table('users')->pluck('password'));
        $this->assertDbDenies(fn () => $platform->table('branches')->pluck('screen_token'));
        $this->assertDbDenies(fn () => $platform->table('pos_connections')->pluck('credentials'));
        $this->assertDbDenies(fn () => $platform->table('tenants')->update(['name' => 'x']));
        $this->assertDbDenies(fn () => $platform->table('tenants')->pluck('settings'));

        // ومن المستخدمين يرى المالك فقط.
        $this->staff($t, 'cashier');
        $this->assertSame(['owner'], $platform->table('users')->pluck('role')->all());
        $this->assertSame(1, $platform->selectOne('select * from hc_platform_usage()')->orders_30d);
    }

    public function test_10d_audit_log_and_invoices_are_append_only(): void
    {
        $this->makeTenant();
        $this->assertDbDenies(fn () => DB::table('audit_logs')->delete());
        $this->assertDbDenies(fn () => DB::connection('platform')->table('audit_logs')->update(['action' => 'x']));
        $this->assertDbDenies(fn () => DB::connection('owner')->table('audit_logs')->delete());
    }

    private function assertDbDenies(\Closure $fn, string $message = ''): void
    {
        try {
            $fn();
            $this->fail($message ?: 'كان يجب أن ترفض قاعدة البيانات العملية');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/permission denied|row-level security|foreign key|append-only/', $e->getMessage());
        }
    }

    public function test_11_staff_cannot_use_manager_or_owner_powers(): void
    {
        $t = $this->makeTenant();
        $cashier = $this->staff($t, 'cashier');
        $kitchen = $this->staff($t, 'kitchen');
        $manager = $this->staff($t, 'manager');
        $order = $this->order($t);

        foreach (['/app', '/app/staff', '/app/branches', '/app/reports', '/app/pos', '/app/billing', '/app/identity', '/app/ratings', '/app/qr'] as $url) {
            $this->loginAs($cashier)->get($url)->assertForbidden();
            $this->loginAs($kitchen)->get($url)->assertForbidden();
        }
        $this->loginAs($cashier)->get('/app/orders')->assertOk();
        $this->loginAs($kitchen)->get('/app/kitchen')->assertOk();
        $this->loginAs($kitchen)->get('/app/orders')->assertForbidden();
        $this->loginAs($kitchen)->post("/app/orders/{$order->id}/call")->assertForbidden();
        $this->loginAs($kitchen)->post("/app/orders/{$order->id}/status", ['status' => 'cancelled'])->assertForbidden();
        $this->loginAs($kitchen)->post("/app/orders/{$order->id}/status", ['status' => 'preparing'])->assertRedirect();

        $this->loginAs($manager)->get('/app/billing')->assertForbidden();
        $this->loginAs($manager)->post('/app/staff', ['name' => 'n', 'email' => 'm2@example.test', 'password' => 'Secret123', 'role' => 'manager'])
            ->assertSessionHasErrors('role');
        // المالك خارج نطاق فرع المدير: غير موجود بالنسبة له.
        $this->loginAs($manager)->post("/app/staff/{$t->owner->id}", ['role' => 'cashier'])->assertNotFound();
    }

    public function test_11b_staff_bound_to_a_branch_sees_only_that_branch(): void
    {
        $t = $this->makeTenant();
        $this->inTenant($t);
        $second = Branch::create(['tenant_id' => $t->id, 'name' => 'الثاني', 'city' => 'الرياض', 'public_token' => 'pt2', 'screen_token' => 'st2']);
        $order = $this->order($t);
        $cashier = $this->staff($t, 'cashier', $second->id);
        $this->loginAs($cashier)->get("/app/orders/{$order->id}")->assertNotFound();
        $this->loginAs($cashier)->post('/app/orders', ['branch' => $t->branch->id])->assertNotFound();
        $this->loginAs($cashier)->post('/app/orders', ['branch' => $second->id])->assertRedirect();
    }

    public function test_11c_deactivated_staff_loses_access(): void
    {
        $t = $this->makeTenant();
        $cashier = $this->staff($t, 'cashier');
        $this->loginAs($t->owner)->post("/app/staff/{$cashier->id}", ['role' => 'cashier'])->assertRedirect();
        $this->inTenant($t);
        $this->loginAs($cashier->fresh())->get('/app/orders')->assertRedirect('/login');
    }
}
