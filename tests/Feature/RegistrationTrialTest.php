<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationTrialTest extends TestCase
{
    private function form(array $o = []): array
    {
        return $o + ['name' => 'مقهى الركن', 'trade_name' => 'الركن', 'owner_name' => 'سالم', 'email' => 'New.Owner@Example.test',
            'phone' => '0551234567', 'password' => 'Secret123', 'password_confirmation' => 'Secret123',
            'activity_type' => 'cafe', 'branch_name' => 'العليا', 'city' => 'الرياض', 'terms' => '1'];
    }

    private function codeFromMail(): string
    {
        $messages = Mail::getSymfonyTransport()->messages();
        preg_match('/\b(\d{6})\b/', $messages->last()->getOriginalMessage()->getTextBody(), $m);

        return $m[1];
    }

    public function test_01_new_business_registers_verifies_and_gets_owner_branch_and_30_day_trial(): void
    {
        $this->post('/register', $this->form())->assertRedirect('/verify');
        $tenantId = session('tenant_id');
        Tenancy::set($tenantId);
        $tenant = Tenant::find($tenantId);
        $this->assertSame('pending', $tenant->status);
        $this->assertNull($tenant->trial_ends_at, 'التجربة لا تبدأ قبل التحقق');
        $this->get('/app')->assertRedirect('/verify');

        $this->post('/verify', ['code' => '000000' === $this->codeFromMail() ? '111111' : '000000'])->assertSessionHasErrors('code');
        $this->post('/verify', ['code' => $this->codeFromMail()])->assertRedirect('/app');

        Tenancy::set($tenantId);
        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame(30, (int) round($tenant->trial_starts_at->diffInDays($tenant->trial_ends_at)));
        $this->assertSame('+966551234567', $tenant->contact_phone);
        $this->assertSame(['العليا'], Branch::pluck('name')->all());
        $this->assertSame(['owner'], User::pluck('role')->all());
        $this->assertSame('new.owner@example.test', User::value('email'));
        $this->get('/app')->assertOk()->assertSee('تجربة مجانية');
        $this->assertSame(30, Access::daysLeft($tenant));
    }

    public function test_02_duplicate_email_or_phone_is_rejected_and_bots_are_ignored(): void
    {
        $this->makeTenant(['email' => 'dup@example.test', 'phone' => '0550000001']);
        $this->flushSession();
        $this->post('/register', $this->form(['email' => 'DUP@example.test']))->assertSessionHasErrors('email');
        $this->post('/register', $this->form(['phone' => '+966550000001']))->assertSessionHasErrors('email');
        $this->post('/register', $this->form(['website' => 'http://spam']))->assertRedirect('/register');
        Tenancy::set(null);
        $this->assertCount(1, Tenancy::all());
    }

    public function test_03_trial_cannot_be_repeated_with_alias_email_or_same_business(): void
    {
        $a = $this->makeTenant(['email' => 'chain.owner@gmail.com', 'trade_name' => 'بيت البن', 'city' => 'جدة']);
        $this->assertNotNull($a->tenant->trial_ends_at);
        $b = $this->makeTenant(['email' => 'chainowner+2@gmail.com', 'trade_name' => 'اسم آخر']);
        $c = $this->makeTenant(['trade_name' => 'بيت  البن', 'city' => 'جدة']);
        foreach ([$b, $c] as $again) {
            $this->assertNull($again->tenant->trial_ends_at);
            Tenancy::set($again->id);
            $this->assertSame('expired', Access::state($again->tenant));
        }
    }

    public function test_04_verification_code_locks_after_five_attempts(): void
    {
        $this->post('/register', $this->form())->assertRedirect('/verify');
        $code = $this->codeFromMail();
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->post('/verify', ['code' => $wrong])->assertSessionHasErrors('code');
        }
        $this->post('/verify', ['code' => $code])->assertSessionHasErrors('code');
    }

    public function test_05_trial_expiry_stops_paid_services_but_keeps_data(): void
    {
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/orders', ['branch' => $t->branch->id])->assertRedirect();

        $this->travel(31)->days();
        $this->inTenant($t);
        $this->assertSame('expired', Access::state($t->tenant->fresh()));
        $this->loginAs($t->owner)->get('/app/orders')->assertRedirect('/app/billing');
        $this->loginAs($t->owner)->post('/app/orders', ['branch' => $t->branch->id])->assertRedirect('/app/billing');
        $this->loginAs($t->owner)->get('/app/billing')->assertOk();
        $this->loginAs($this->staff($t, 'cashier'))->get('/app/orders')->assertStatus(402);
        $this->get('/screen/'.$t->branch->screen_token)->assertStatus(402);
        $this->inTenant($t);
        $this->assertSame(1, Order::count(), 'البيانات لا تُحذف');
    }

    public function test_06_reminders_before_trial_end_are_sent_once_each(): void
    {
        $t = $this->makeTenant();
        $this->travel(23)->days();
        $this->artisan('hader:tick billing')->assertSuccessful();
        $this->artisan('hader:tick billing')->assertSuccessful();
        $this->inTenant($t);
        $this->assertSame(1, DB::table('subscription_events')->where('type', 'trial_reminder_7')->count());
        $this->travel(8)->days();
        $this->artisan('hader:tick billing')->assertSuccessful();
        $this->inTenant($t);
        $this->assertSame(1, DB::table('subscription_events')->where('type', 'trial_ended')->count());
    }

    public function test_07_abandoned_unverified_signup_is_pruned(): void
    {
        $this->post('/register', $this->form())->assertRedirect('/verify');
        $this->travel(49)->hours();
        $this->artisan('hader:tick prune')->assertSuccessful();
        Tenancy::set(null);
        $this->assertCount(0, Tenancy::all());
    }

    public function test_08_login_is_rate_limited_and_failures_are_audited(): void
    {
        $t = $this->makeTenant();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $t->owner->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => $t->owner->email, 'password' => 'Secret123'])->assertSessionHasErrors('email');
        $this->inTenant($t);
        $this->assertSame(5, DB::table('audit_logs')->where('action', 'login.failed')->count());
    }

    public function test_09_owner_can_sign_in_and_reset_password(): void
    {
        $t = $this->makeTenant();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post('/forgot', ['email' => $t->owner->email])->assertSessionHas('ok');
        preg_match('/http\S+/', Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody(), $m);
        $this->post($m[0], ['password' => 'Changed456', 'password_confirmation' => 'Changed456'])->assertRedirect('/login');
        $this->get($m[0])->assertForbidden();
        $this->post('/login', ['email' => $t->owner->email, 'password' => 'Changed456'])->assertRedirect('/app');
    }
}
