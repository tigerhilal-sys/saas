<?php

namespace Tests;

use App\Models\Branch;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Registration;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    private static bool $migrated = false;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = DB::connection('owner');
        if (! str_ends_with($owner->getDatabaseName(), '_test')) {
            throw new \RuntimeException('الاختبارات تمسح القاعدة: يجب أن ينتهي اسمها بـ _test');
        }
        if (! self::$migrated) {
            $owner->unprepared('DROP SCHEMA public CASCADE; CREATE SCHEMA public; GRANT USAGE ON SCHEMA public TO hc_app, hc_platform;');
            $this->artisan('migrate', ['--database' => 'owner', '--force' => true])->assertSuccessful();
            self::$migrated = true;
        }
        $tables = $owner->table('pg_tables')->where('schemaname', 'public')->where('tablename', '<>', 'migrations')->pluck('tablename');
        $owner->statement('TRUNCATE '.$tables->implode(', ').' RESTART IDENTITY CASCADE');
        Tenancy::set(null);
        $this->seed();
        Settings::set('pricing_published', true);
    }

    protected function simulatorGateway(): PaymentGateway
    {
        return PaymentGateway::on('platform')->create([
            'driver' => 'simulator', 'is_enabled' => true, 'is_default' => true,
            'credentials_sandbox' => ['webhook_secret' => 'sim-secret'],
        ]);
    }

    /** منشأة متحققة ببداية تجربة، عبر خدمة التسجيل الحقيقية. */
    protected function makeTenant(array $overrides = []): object
    {
        $n = ++self::$seq;
        $registration = app(Registration::class);
        [$tenant, $user] = $registration->register($overrides + [
            'name' => "مطعم $n", 'trade_name' => "مطعم $n", 'owner_name' => "مالك $n", 'email' => "owner$n@example.test",
            'phone' => '05'.str_pad((string) (10000000 + $n), 8, '0', STR_PAD_LEFT), 'password' => 'Secret123',
            'activity_type' => 'restaurant', 'branch_name' => 'الرئيسي', 'city' => 'الرياض',
        ]);
        Tenancy::set($tenant->id);
        DB::table('verification_codes')->where('user_id', $user->id)->update(['code_hash' => hmac('code:'.$user->id.':123456')]);
        $this->assertTrue($registration->verify($user, '123456'));
        $tenant = Tenant::findOrFail($tenant->id);

        return (object) ['tenant' => $tenant, 'owner' => $user->fresh(), 'branch' => Branch::firstOrFail(), 'id' => $tenant->id];
    }

    protected function staff(object $t, string $role, ?int $branch = null): User
    {
        Tenancy::set($t->id);
        // المدير لا يكون بلا فرع: الافتراضي هو الفرع الرئيسي.
        $branch ??= $role === 'manager' ? $t->branch->id : null;

        return User::create(['tenant_id' => $t->id, 'branch_id' => $branch, 'name' => $role,
            'email' => $role.(++self::$seq).'@example.test', 'password' => 'Secret123', 'role' => $role])->refresh();
    }

    protected function loginAs(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAs($user)->withSession(['tenant_id' => $user->tenant_id]);
    }

    protected function inTenant(object $t): void
    {
        Tenancy::set($t->id);
    }

    protected function plan(string $code): Plan
    {
        return Plan::where('code', $code)->firstOrFail();
    }

    /** يشترك عبر المسار الحقيقي ثم يحاكي نتيجة البوابة. */
    protected function pay(object $t, string $code = 'pro', string $period = 'monthly', string $result = 'paid', array $extra = []): Payment
    {
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan($code)->id, 'period' => $period] + $extra)->assertRedirect();
        $this->inTenant($t);
        $payment = Payment::orderByDesc('id')->firstOrFail();
        if ($payment->status === 'pending') {
            $this->loginAs($t->owner)->post('/app/billing/simulator/'.$payment->reference, ['result' => $result])->assertRedirect();
            $this->loginAs($t->owner)->get('/app/billing/return/'.$payment->reference)->assertRedirect('/app/billing');
            $this->inTenant($t);
        }

        return $payment->fresh();
    }
}
