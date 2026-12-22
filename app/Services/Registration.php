<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Registration
{
    /** @return array{0: Tenant, 1: User} */
    public function register(array $d): array
    {
        $email = Str::lower(trim($d['email']));
        $phone = saudi_phone($d['phone']);
        if (! $phone) {
            throw ValidationException::withMessages(['phone' => 'أدخل رقم جوال سعودي صحيح (05XXXXXXXX).']);
        }
        $this->releaseAbandoned($email, $phone);
        if (Tenancy::lookup('hc_lookup_login', $email) || Tenancy::lookup('hc_lookup_phone', $phone)) {
            throw ValidationException::withMessages(['email' => 'البريد أو الجوال مسجل مسبقًا. استخدم تسجيل الدخول.']);
        }

        $id = (string) Str::uuid();

        return Tenancy::run($id, fn () => DB::transaction(function () use ($d, $id, $email, $phone) {
            $tenant = Tenant::create([
                'id' => $id, 'name' => $d['name'], 'trade_name' => $d['trade_name'],
                'activity_type' => $d['activity_type'], 'contact_email' => $email, 'contact_phone' => $phone,
                'status' => 'pending', 'terms_accepted_at' => now(),
                'settings' => ['numbering' => 'daily', 'sms_enabled' => false, 'number_lookup' => true, 'brand_color' => '#4A2F1F', 'city' => $d['city']],
            ]);
            Branch::create([
                'tenant_id' => $id, 'name' => $d['branch_name'], 'city' => $d['city'],
                'public_token' => Str::random(24), 'screen_token' => Str::random(32),
            ]);
            $user = User::create([
                'tenant_id' => $id, 'name' => $d['owner_name'], 'email' => $email,
                'phone' => $phone, 'password' => $d['password'], 'role' => 'owner',
            ]);
            $this->sendCode($user);
            Audit::log('tenant.registered', [], $id);

            return [$tenant, $user->refresh()];
        }));
    }

    /** تسجيل لم يُتحقق منه خلال 48 ساعة لا يحجز البريد أو الجوال. */
    public function releaseAbandoned(string $email, string $phone): void
    {
        $ids = array_filter([Tenancy::lookup('hc_lookup_login', $email), Tenancy::lookup('hc_lookup_phone', $phone)]);
        foreach (array_unique($ids) as $id) {
            Tenancy::run($id, fn () => Tenant::where('id', $id)->where('status', 'pending')
                ->where('created_at', '<', now()->subHours(48))->delete());
        }
    }

    public function sendCode(User $user): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::table('verification_codes')->where('user_id', $user->id)->where('purpose', 'signup')->delete();
        DB::table('verification_codes')->insert([
            'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'purpose' => 'signup',
            'code_hash' => hmac('code:'.$user->id.':'.$code), 'expires_at' => now()->addMinutes(15),
        ]);
        Mail::raw("رمز التحقق في حاضر نداء: {$code}\nصالح لمدة 15 دقيقة.", fn ($m) => $m->to($user->email)->subject('رمز التحقق — حاضر نداء'));
    }

    public function verify(User $user, string $code): bool
    {
        // العداد يُزاد خارج معاملة التحقق حتى لا يُلغى مع فشلها.
        $row = DB::table('verification_codes')->where('user_id', $user->id)->where('purpose', 'signup')
            ->where('expires_at', '>', now())->first();
        if (! $row || ! DB::table('verification_codes')->where('id', $row->id)->where('attempts', '<', 5)->increment('attempts')) {
            return false;
        }
        if (! hash_equals($row->code_hash, hmac('code:'.$user->id.':'.$code))) {
            return false;
        }
        DB::transaction(function () use ($user, $row) {
            DB::table('verification_codes')->where('id', $row->id)->delete();
            $this->activate(Tenant::lockForUpdate()->findOrFail($user->tenant_id));
        });

        return true;
    }

    /** يفعّل المنشأة ويبدأ التجربة إن لم تُستهلك سابقًا بالبيانات نفسها. */
    private function activate(Tenant $t): void
    {
        if ($t->status !== 'pending') {
            return;
        }
        [$local, $domain] = explode('@', $t->contact_email, 2);
        $local = explode('+', $local)[0];
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            [$local, $domain] = [str_replace('.', '', $local), 'gmail.com'];
        }
        $claims = [
            'email' => hmac("trial:email:{$local}@{$domain}"),
            'phone' => hmac("trial:phone:{$t->contact_phone}"),
            'name' => hmac('trial:name:'.Str::lower(preg_replace('/\s+/u', '', $t->trade_name.'|'.$t->setting('city')))),
        ];
        // الإدراج هو الفحص: المفتاح الأساسي يمنع سباق تسجيلين متزامنين.
        $fresh = true;
        foreach ($claims as $kind => $fingerprint) {
            $fresh = (DB::table('trial_claims')->insertOrIgnore(['fingerprint' => $fingerprint, 'kind' => $kind, 'tenant_id' => $t->id]) === 1) && $fresh;
        }
        $days = (int) Settings::get('trial_days');
        $t->update([
            'status' => 'active', 'verified_at' => now(),
            'trial_starts_at' => $fresh ? now() : null,
            'trial_ends_at' => $fresh ? now()->addDays($days) : null,
        ]);
        Audit::log($fresh ? 'trial.started' : 'trial.denied_duplicate', ['days' => $days], $t->id);
    }
}
