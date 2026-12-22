<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\PosConnection;
use App\Models\User;
use App\Services\Orders;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مدير الفرع الأول ضد الفرع الثاني. كل الفحوص طلبات HTTP مباشرة (نماذج وJSON)
 * أو استعلامات خام على قاعدة البيانات: لا يعتمد أي منها على ما تعرضه الواجهة.
 */
class BranchIsolationTest extends TestCase
{
    private object $t;

    private Branch $second;

    private User $manager;

    private User $theirCashier;

    private Order $mine;

    private Order $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->makeTenant();
        $this->second = Branch::create(['tenant_id' => $this->t->id, 'name' => 'فرع الشمال', 'city' => 'الرياض',
            'public_token' => 'pt-second', 'screen_token' => 'st-second']);
        $this->manager = $this->staff($this->t, 'manager', $this->t->branch->id);
        $this->theirCashier = $this->staff($this->t, 'cashier', $this->second->id);
        $this->mine = $this->order($this->t->branch, '11');
        $this->theirs = $this->order($this->second, '22');
    }

    private function order(Branch $branch, string $number): Order
    {
        $this->inTenant($this->t);

        return app(Orders::class)->create($this->t->tenant, $branch, ['source' => 'manual', 'number' => $number]);
    }

    private function asManager(): static
    {
        return $this->loginAs($this->manager);
    }

    private function assertUntouched(): void
    {
        $this->inTenant($this->t);
        $this->assertSame('received', $this->theirs->fresh()->status);
        $this->assertSame(['فرع الشمال', 'st-second'], [$this->second->fresh()->name, $this->second->fresh()->screen_token]);
        $this->assertTrue($this->theirCashier->fresh()->is_active);
        $this->assertSame($this->second->id, $this->theirCashier->fresh()->branch_id);
        $this->assertSame(1, Order::where('branch_id', $this->second->id)->count());
    }

    public function test_manager_cannot_open_the_second_branch_by_changing_links(): void
    {
        $b = $this->second->id;
        foreach (["/app/orders?branch=$b", "/app/orders/board?branch=$b", "/app/kitchen?branch=$b", "/app/kitchen/board?branch=$b",
            "/app/reports?branch=$b", "/app/reports.csv?branch=$b"] as $url) {
            $this->asManager()->get($url)->assertNotFound();
            $this->asManager()->getJson($url)->assertNotFound();
        }
        // الصفحات بلا معامل تعرض فرعه فقط: لا اسم الفرع الثاني ولا رموزه ولا موظفوه.
        foreach (['/app', '/app/orders', '/app/kitchen', '/app/screens', '/app/branches', '/app/staff', '/app/qr',
            '/app/reports', '/app/ratings', '/app/pos'] as $url) {
            $this->asManager()->get($url)->assertOk()
                ->assertDontSee('فرع الشمال')->assertDontSee('st-second')->assertDontSee('pt-second')
                ->assertDontSee($this->theirCashier->email);
        }
    }

    public function test_manager_cannot_see_or_change_second_branch_orders(): void
    {
        $id = $this->theirs->id;
        $this->asManager()->get("/app/orders/$id")->assertNotFound();
        $this->asManager()->getJson("/app/orders/$id")->assertNotFound();
        $this->asManager()->postJson("/app/orders/$id/status", ['status' => 'cancelled'])->assertNotFound();
        $this->asManager()->postJson("/app/orders/$id/call")->assertNotFound();

        $board = $this->asManager()->getJson('/app/orders/board')->assertOk()->getContent();
        $this->assertStringContainsString('11', $board);
        $this->assertStringNotContainsString("/app/orders/$id", $board);

        $csv = $this->asManager()->get('/app/reports.csv')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('فرع الشمال', $csv);
        $this->assertSame(2, count(array_filter(explode("\n", trim($csv)))), 'ترويسة وطلب فرعه فقط');
        $this->asManager()->get('/app')->assertViewHas('total', 1);
        $this->assertUntouched();
    }

    public function test_manager_cannot_reach_second_branch_staff(): void
    {
        $id = $this->theirCashier->id;
        $this->asManager()->get('/app/staff')->assertOk()->assertDontSee($this->theirCashier->email)->assertDontSee($this->t->owner->email);
        $this->asManager()->postJson("/app/staff/$id", ['role' => 'cashier'])->assertNotFound();
        $this->asManager()->postJson("/app/staff/$id", ['role' => 'cashier', 'password' => 'Changed123', 'is_active' => 1])->assertNotFound();
        $this->asManager()->postJson("/app/staff/{$this->t->owner->id}", ['role' => 'cashier'])->assertNotFound();
        $this->assertUntouched();
    }

    public function test_manager_cannot_forge_branch_ids_to_get_around_the_limit(): void
    {
        $b = $this->second->id;
        $this->asManager()->postJson('/app/orders', ['branch' => $b])->assertNotFound();
        $this->asManager()->postJson("/app/branches/$b", ['name' => 'مخترق', 'city' => 'x'])->assertNotFound();
        $this->asManager()->postJson("/app/branches/$b", ['action' => 'rotate'])->assertNotFound();
        $this->asManager()->postJson('/app/branches', ['name' => 'ثالث', 'city' => 'x'])->assertForbidden();
        $this->assertUntouched();
    }

    public function test_manager_cannot_create_or_move_staff_outside_own_branch(): void
    {
        $base = ['name' => 'n', 'password' => 'Secret123', 'role' => 'cashier'];
        $this->asManager()->postJson('/app/staff', $base + ['email' => 'x1@example.test', 'branch_id' => $this->second->id])
            ->assertStatus(422)->assertJsonValidationErrors('branch_id');
        $this->asManager()->postJson('/app/staff', $base + ['email' => 'x2@example.test', 'branch_id' => 999999])->assertStatus(422);

        // بلا branch_id (أو فارغ) يُربط بفرع المدير تلقائيًا، للكاشير والمطبخ.
        $this->asManager()->post('/app/staff', $base + ['email' => 'c@example.test'])->assertSessionHasNoErrors();
        $this->asManager()->post('/app/staff', ['role' => 'kitchen', 'branch_id' => ''] + $base + ['email' => 'k@example.test'])->assertSessionHasNoErrors();
        $this->inTenant($this->t);
        $this->assertSame([$this->t->branch->id, $this->t->branch->id],
            User::whereIn('email', ['c@example.test', 'k@example.test'])->pluck('branch_id')->all());
        $this->assertSame(0, User::whereIn('email', ['x1@example.test', 'x2@example.test'])->count());

        // ولا ينقل موظف فرعه إلى فرع آخر، ولا يطلقه على «كل الفروع».
        $own = User::where('email', 'c@example.test')->first();
        $this->asManager()->postJson("/app/staff/{$own->id}", ['role' => 'cashier', 'branch_id' => $this->second->id, 'is_active' => 1])->assertStatus(422);
        $this->asManager()->post("/app/staff/{$own->id}", ['role' => 'cashier', 'branch_id' => '', 'is_active' => 1])->assertSessionHasNoErrors();
        $this->inTenant($this->t);
        $this->assertSame($this->t->branch->id, $own->fresh()->branch_id);
    }

    public function test_manager_cannot_escalate_roles_or_touch_billing_and_identity(): void
    {
        foreach (['manager', 'owner'] as $role) {
            $this->asManager()->postJson('/app/staff', ['name' => 'n', 'email' => "$role@x.test", 'password' => 'Secret123', 'role' => $role])
                ->assertStatus(422)->assertJsonValidationErrors('role');
            $this->asManager()->postJson("/app/staff/{$this->manager->id}", ['role' => $role])->assertForbidden();
        }
        $peer = $this->staff($this->t, 'manager', $this->t->branch->id);
        $this->asManager()->postJson("/app/staff/{$peer->id}", ['role' => 'cashier'])->assertForbidden();
        $own = $this->staff($this->t, 'cashier', $this->t->branch->id);
        $this->asManager()->postJson("/app/staff/{$own->id}", ['role' => 'owner', 'is_active' => 1])->assertStatus(422);

        $this->asManager()->get('/app/billing')->assertForbidden();
        $this->asManager()->postJson('/app/billing/checkout', ['plan' => $this->plan('basic')->id, 'period' => 'monthly'])->assertForbidden();
        $this->asManager()->postJson('/app/billing/cancel')->assertForbidden();
        $this->asManager()->get('/app/identity')->assertForbidden();
        $this->asManager()->postJson('/app/identity', ['trade_name' => 'x', 'brand_color' => '#000000', 'numbering' => 'daily'])->assertForbidden();
        $this->inTenant($this->t);
        $this->assertSame('manager', $this->manager->fresh()->role);
    }

    public function test_cashier_and_kitchen_bound_to_a_branch_are_limited_to_it(): void
    {
        $cashier = $this->staff($this->t, 'cashier', $this->t->branch->id);
        $kitchen = $this->staff($this->t, 'kitchen', $this->t->branch->id);
        foreach ([$cashier, $kitchen] as $user) {
            $this->loginAs($user)->getJson('/app/kitchen/board?branch='.$this->second->id)->assertNotFound();
            $this->loginAs($user)->postJson("/app/orders/{$this->theirs->id}/status", ['status' => 'preparing'])->assertNotFound();
            $this->loginAs($user)->postJson('/app/staff', [])->assertForbidden();
            $this->loginAs($user)->getJson('/app/billing')->assertForbidden();
        }
        $this->loginAs($kitchen)->postJson('/app/orders', ['branch' => $this->t->branch->id])->assertForbidden();
        $this->loginAs($cashier)->getJson("/app/orders/{$this->theirs->id}")->assertNotFound();
        $this->assertUntouched();
    }

    public function test_owner_sees_and_manages_all_branches(): void
    {
        $owner = fn () => $this->loginAs($this->t->owner);
        $b = $this->second->id;
        $owner()->get('/app/branches')->assertOk()->assertSee('فرع الشمال')->assertSee('الرئيسي');
        $owner()->get('/app/staff')->assertOk()->assertSee($this->theirCashier->email)->assertSee($this->manager->email);
        $owner()->get("/app/orders?branch=$b")->assertOk()->assertSee('فرع الشمال');
        $owner()->get("/app/orders/{$this->theirs->id}")->assertOk();
        $owner()->get('/app/reports')->assertOk()->assertViewHas('s', fn ($s) => $s->total === 2);
        $owner()->get("/app/reports?branch=$b")->assertOk()->assertViewHas('s', fn ($s) => $s->total === 1);
        $owner()->post("/app/orders/{$this->theirs->id}/status", ['status' => 'preparing'])->assertSessionHasNoErrors();
        $owner()->post("/app/branches/$b", ['name' => 'الشمال المحدث', 'city' => 'الرياض', 'is_active' => 1])->assertSessionHasNoErrors();
        $owner()->post("/app/staff/{$this->theirCashier->id}", ['role' => 'manager', 'branch_id' => $b, 'is_active' => 1])->assertSessionHasNoErrors();
        $owner()->post('/app/staff', ['name' => 'n', 'email' => 'owner-made@example.test', 'password' => 'Secret123', 'role' => 'manager', 'branch_id' => $b])
            ->assertSessionHasNoErrors();
        // مع أكثر من فرع، لا يُنشأ مدير بلا فرع.
        $owner()->post('/app/staff', ['name' => 'n', 'email' => 'loose@example.test', 'password' => 'Secret123', 'role' => 'manager'])
            ->assertSessionHasErrors('branch_id');
        $this->inTenant($this->t);
        $this->assertSame('preparing', $this->theirs->fresh()->status);
    }

    public function test_manager_without_a_branch_reaches_no_branch(): void
    {
        $this->inTenant($this->t);
        $loose = User::create(['tenant_id' => $this->t->id, 'name' => 'm', 'email' => 'nobranch@example.test', 'password' => 'Secret123', 'role' => 'manager'])->refresh();
        $this->loginAs($loose)->get('/app/orders')->assertNotFound();
        $this->loginAs($loose)->get("/app/orders/{$this->mine->id}")->assertNotFound();
        $this->loginAs($loose)->get('/app/staff')->assertOk()->assertDontSee($this->theirCashier->email)->assertDontSee($this->manager->email);
        $this->loginAs($loose)->postJson('/app/staff', ['name' => 'n', 'email' => 'z@example.test', 'password' => 'Secret123', 'role' => 'cashier'])->assertForbidden();
        $this->loginAs($loose)->get('/app/reports')->assertViewHas('s', fn ($s) => $s->total === 0);
    }

    /** حتى لو نُسي شرط في الكود: استعلام خام بسياق المدير لا يرى الفرع الثاني ولا يغيره. */
    public function test_database_itself_enforces_the_branch_limit(): void
    {
        $this->inTenant($this->t);
        DB::table('ratings')->insert(['tenant_id' => $this->t->id, 'branch_id' => $this->second->id, 'order_id' => $this->theirs->id, 'stars' => 1]);
        $pos = PosConnection::create(['tenant_id' => $this->t->id, 'branch_id' => $this->second->id, 'provider' => 'custom', 'public_id' => (string) Str::uuid()]);
        DB::table('pos_events')->insert(['tenant_id' => $this->t->id, 'connection_id' => $pos->id, 'dedupe_key' => 'k', 'payload' => '{}']);
        DB::table('pos_connection_logs')->insert(['tenant_id' => $this->t->id, 'branch_id' => $this->second->id, 'provider' => 'custom', 'event' => 'linked']);

        Tenancy::actAs($this->manager);
        $this->assertSame([$this->t->branch->id], DB::table('branches')->pluck('id')->all());
        $this->assertSame(['11'], DB::table('orders')->pluck('number')->all());
        $this->assertSame([$this->mine->id], DB::table('order_events')->distinct()->pluck('order_id')->all());
        foreach (['ratings', 'pos_connections', 'pos_events', 'pos_connection_logs'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame([$this->manager->id], DB::table('users')->pluck('id')->all(), 'لا المالك ولا موظفو الفرع الثاني');

        $this->assertSame(0, DB::table('orders')->where('id', $this->theirs->id)->update(['status' => 'cancelled']));
        $this->assertSame(0, DB::table('branches')->where('id', $this->second->id)->update(['name' => 'x']));
        $this->assertSame(0, DB::table('users')->where('id', $this->theirCashier->id)->update(['is_active' => false]));
        $this->assertDbDenies(fn () => DB::table('orders')->where('id', $this->mine->id)->update(['branch_id' => $this->second->id]));
        $this->assertDbDenies(fn () => DB::table('users')->insert(['tenant_id' => $this->t->id, 'branch_id' => $this->second->id,
            'name' => 'x', 'email' => 'db1@example.test', 'password' => 'x', 'role' => 'cashier']));
        $this->assertDbDenies(fn () => DB::table('users')->insert(['tenant_id' => $this->t->id, 'branch_id' => $this->t->branch->id,
            'name' => 'x', 'email' => 'db2@example.test', 'password' => 'x', 'role' => 'manager']));
        $this->assertDbDenies(fn () => DB::table('users')->where('id', $this->manager->id)->update(['role' => 'owner']));
        $this->assertDbDenies(fn () => DB::table('users')->where('id', $this->manager->id)->update(['branch_id' => $this->second->id]));
        $this->assertDbDenies(fn () => DB::table('tenants')->where('id', $this->t->id)->update(['trade_name' => 'x']));
        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertDbDenies(fn () => DB::table('payments')->insert(['tenant_id' => $this->t->id, 'reference' => 'r', 'purpose' => 'new',
            'list_price' => 1, 'net' => 1, 'total' => 1, 'gateway' => 'simulator', 'mode' => 'sandbox']));
        $this->assertUntouched();
    }

    public function test_branch_bound_users_can_still_edit_their_own_account(): void
    {
        foreach ([$this->manager, $this->theirCashier] as $user) {
            $this->loginAs($user)->post('/app/account', ['name' => 'اسم جديد', 'current_password' => 'Secret123',
                'password' => 'Fresh1234', 'password_confirmation' => 'Fresh1234'])->assertSessionHasNoErrors()->assertRedirect();
            $this->inTenant($this->t);
            $this->assertSame(['اسم جديد', 1], [$user->fresh()->name, $user->fresh()->session_version]);
        }
    }

    public function test_plan_limits_still_count_the_whole_business(): void
    {
        DB::connection('platform')->table('plans')->where('code', 'pro')->update(['max_staff' => 3, 'max_orders_month' => 2]);
        // المنشأة فيها 3 موظفين وطلبان؛ المدير لا يرى منهم إلا فرعه، لكن الحد على الجميع.
        $this->asManager()->post('/app/staff', ['name' => 'n', 'email' => 'over@example.test', 'password' => 'Secret123', 'role' => 'cashier'])
            ->assertSessionHasErrors('name');
        $this->asManager()->post('/app/orders', ['branch' => $this->t->branch->id])->assertSessionHasErrors('number');
    }

    private function assertDbDenies(\Closure $fn): void
    {
        try {
            $fn();
            $this->fail('كان يجب أن ترفض قاعدة البيانات العملية');
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/permission denied|row-level security/', $e->getMessage());
        }
    }
}
