<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * جلسات حقيقية (POST /login ومخزن قاعدة البيانات)، كل «جهاز» بكوكي خاص به.
 */
class SessionRevocationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
    }

    /** عميل جديد بلا أي حالة متبقية من طلب سابق. */
    private function device(?string $cookie = null): static
    {
        $this->app['auth']->forgetGuards();
        // مثل طلب جديد في الإنتاج: لا حارس ولا جلسة محفوظان من طلب سابق.
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        // طلبات JSON ترسل الكوكي أيضًا، وإلا كان رفضها بلا معنى.
        $this->withCredentials();
        $this->defaultCookies = $cookie === null ? [] : [config('session.cookie') => $cookie];

        return $this;
    }

    private function signIn(User $user, string $password = 'Secret123'): string
    {
        $response = $this->device()->post('/login', ['email' => $user->email, 'password' => $password]);
        $response->assertSessionHasNoErrors()->assertRedirect();

        return $response->getCookie(config('session.cookie'))->getValue();
    }

    private function sessionsOf(User $user): int
    {
        return DB::table('sessions')->where('user_id', $user->id)->count();
    }

    private function assertSignedOut(string $cookie): void
    {
        $this->device($cookie)->get('/app/orders')->assertRedirect('/login');
        $this->device($cookie)->getJson('/app/orders/board')->assertUnauthorized();
    }

    private function cashier(object $t): User
    {
        return $this->staff($t, 'cashier', $t->branch->id);
    }

    public function test_disabling_a_staff_member_signs_out_every_device_immediately(): void
    {
        $t = $this->makeTenant();
        $cashier = $this->cashier($t);
        $till = $this->signIn($cashier);
        $phone = $this->signIn($cashier);
        $owner = $this->signIn($t->owner);
        $this->device($till)->get('/app/orders')->assertOk();
        $this->device($phone)->get('/app/orders')->assertOk();
        $this->assertSame(2, $this->sessionsOf($cashier));

        $this->device($owner)->post("/app/staff/{$cashier->id}", ['role' => 'cashier', 'branch_id' => $t->branch->id])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->sessionsOf($cashier));
        $this->assertSignedOut($till);
        $this->assertSignedOut($phone);
        $this->device($owner)->get('/app/orders')->assertOk();
        $this->device()->postJson('/login', ['email' => $cashier->email, 'password' => 'Secret123'])->assertJsonValidationErrors('email');

        // وإعادة التفعيل لا تُحيي الجلسات القديمة.
        $this->device($owner)->post("/app/staff/{$cashier->id}", ['role' => 'cashier', 'branch_id' => $t->branch->id, 'is_active' => 1]);
        $this->assertSignedOut($till);
    }

    /** لا يعتمد الإبطال على حذف صفوف الجلسات: حتى لو بقيت الجلسة، ترفض في أول طلب. */
    public function test_a_surviving_session_row_is_still_rejected(): void
    {
        $t = $this->makeTenant();
        $cashier = $this->cashier($t);
        $cookie = $this->signIn($cashier);
        $this->inTenant($t);
        DB::table('users')->where('id', $cashier->id)->update(['session_version' => 7]);
        $this->assertSame(1, $this->sessionsOf($cashier));
        $this->assertSignedOut($cookie);
    }

    public function test_password_change_by_the_owner_invalidates_old_sessions(): void
    {
        $t = $this->makeTenant();
        $cashier = $this->cashier($t);
        $old = $this->signIn($cashier);
        $owner = $this->signIn($t->owner);

        $this->device($owner)->post("/app/staff/{$cashier->id}", ['role' => 'cashier', 'branch_id' => $t->branch->id, 'is_active' => 1, 'password' => 'Fresh1234'])
            ->assertSessionHasNoErrors();

        $this->assertSignedOut($old);
        $this->device()->postJson('/login', ['email' => $cashier->email, 'password' => 'Secret123'])->assertJsonValidationErrors('email');
        $this->device($this->signIn($cashier, 'Fresh1234'))->get('/app/orders')->assertOk();
    }

    public function test_changing_own_password_keeps_this_device_and_drops_the_others(): void
    {
        $t = $this->makeTenant();
        $cashier = $this->cashier($t);
        $here = $this->signIn($cashier);
        $there = $this->signIn($cashier);
        $token = DB::table('users')->where('id', $cashier->id)->value('remember_token');

        $response = $this->device($here)->post('/app/account', ['name' => 'x', 'current_password' => 'Secret123',
            'password' => 'Fresh1234', 'password_confirmation' => 'Fresh1234']);
        $response->assertSessionHasNoErrors();
        $here = $response->getCookie(config('session.cookie'))->getValue();

        $this->device($here)->get('/app/orders')->assertOk();
        $this->assertSignedOut($there);
        $this->assertSame(1, $this->sessionsOf($cashier));
        $this->inTenant($t);
        $this->assertNotSame($token, DB::table('users')->where('id', $cashier->id)->value('remember_token'));
    }

    public function test_password_reset_link_invalidates_sessions_and_is_refused_when_disabled(): void
    {
        Mail::fake();
        $t = $this->makeTenant();
        $cashier = $this->cashier($t);
        $old = $this->signIn($cashier);
        $link = fn (User $u) => URL::temporarySignedRoute('password.reset', now()->addMinutes(30),
            ['u' => $u->id, 't' => $u->tenant_id, 'h' => substr(hmac($u->password), 0, 20)]);

        $this->inTenant($t);
        $this->device()->post($link($cashier->fresh()), ['password' => 'Fresh1234', 'password_confirmation' => 'Fresh1234'])->assertRedirect('/login');
        $this->assertSignedOut($old);

        $this->inTenant($t);
        DB::table('users')->where('id', $cashier->id)->update(['is_active' => false]);
        $this->device()->get($link($cashier->fresh()))->assertForbidden();
    }

    public function test_moving_a_manager_or_changing_a_role_signs_them_out(): void
    {
        $t = $this->makeTenant();
        $this->inTenant($t);
        $other = \App\Models\Branch::create(['tenant_id' => $t->id, 'name' => 'ب', 'city' => 'ج', 'public_token' => 'p9', 'screen_token' => 's9']);
        $manager = $this->staff($t, 'manager', $t->branch->id);
        $cookie = $this->signIn($manager);
        $owner = $this->signIn($t->owner);
        $this->device($cookie)->get('/app/orders')->assertOk();

        $this->device($owner)->post("/app/staff/{$manager->id}", ['role' => 'manager', 'branch_id' => $other->id, 'is_active' => 1])->assertSessionHasNoErrors();
        $this->assertSignedOut($cookie);
    }
}
