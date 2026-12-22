<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Registration;
use App\Support\Audit;
use App\Support\Sessions;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController
{
    public function registerForm()
    {
        return view('auth.register', ['trialDays' => Settings::get('trial_days')]);
    }

    public function register(Request $request, Registration $registration)
    {
        // حقل فخ للبرامج الآلية: يبقى فارغًا عند البشر.
        if ($request->filled('website')) {
            return redirect()->route('register');
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'trade_name' => ['required', 'string', 'max:80'],
            'owner_name' => ['required', 'string', 'max:80'], 'email' => ['required', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:20'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers(), 'max:72'],
            'activity_type' => ['required', 'in:'.implode(',', array_keys(ACTIVITY_AR))],
            'branch_name' => ['required', 'string', 'max:80'], 'city' => ['required', 'string', 'max:60'],
            'terms' => ['accepted'],
        ], attributes: [
            'name' => 'اسم المنشأة', 'trade_name' => 'الاسم التجاري', 'owner_name' => 'اسم المسؤول', 'email' => 'البريد',
            'phone' => 'الجوال', 'password' => 'كلمة المرور', 'activity_type' => 'نوع النشاط', 'branch_name' => 'اسم الفرع',
            'city' => 'المدينة', 'terms' => 'الموافقة على الشروط',
        ]);
        [, $user] = $registration->register($data);
        $this->signIn($request, $user);

        return redirect()->route('verify');
    }

    private function signIn(Request $request, User $user): void
    {
        Tenancy::set($user->tenant_id);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(['tenant_id' => $user->tenant_id, 'sv' => (int) $user->session_version]);
    }

    public function verifyForm()
    {
        $user = Auth::guard('web')->user();
        if (! $user) {
            return redirect()->route('login');
        }
        if (Tenant::find($user->tenant_id)->status !== 'pending') {
            return redirect($user->home());
        }

        return view('auth.verify', ['email' => $user->email]);
    }

    public function verify(Request $request, Registration $registration)
    {
        $user = Auth::guard('web')->user();
        abort_unless($user !== null, 403);
        $request->validate(['code' => ['required', 'digits:6']]);
        if (! $registration->verify($user, $request->string('code'))) {
            throw ValidationException::withMessages(['code' => 'الرمز غير صحيح أو منتهي. بعد 5 محاولات اطلب رمزًا جديدًا.']);
        }

        return redirect()->route('app.dashboard')->with('ok', 'تم التحقق. أهلًا بك في حاضر نداء.');
    }

    public function resend(Registration $registration)
    {
        $user = Auth::guard('web')->user();
        abort_unless($user !== null, 403);
        $registration->sendCode($user);

        return back()->with('ok', 'أرسلنا رمزًا جديدًا.');
    }

    public function loginForm()
    {
        return Auth::guard('web')->user() ? redirect(Auth::guard('web')->user()->home()) : view('auth.login');
    }

    public function login(Request $request)
    {
        $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $email = Str::lower(trim($request->input('email')));
        $key = 'login:'.$email.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'محاولات كثيرة. حاول بعد '.RateLimiter::availableIn($key).' ثانية.']);
        }
        $tenantId = Tenancy::lookup('hc_lookup_login', $email);
        Tenancy::set($tenantId);
        $user = $tenantId ? User::where('email', $email)->where('is_active', true)->first() : null;
        // مقارنة دائمًا لتسوية زمن الاستجابة بين بريد موجود وغير موجود.
        $hash = $user->password ?? self::dummyHash();
        if (! Hash::check($request->input('password'), $hash) || ! $user) {
            RateLimiter::hit($key, 300);
            Audit::log('login.failed', ['email_hash' => substr(hmac($email), 0, 16)], $tenantId);
            throw ValidationException::withMessages(['email' => 'البريد أو كلمة المرور غير صحيحة.']);
        }
        RateLimiter::clear($key);
        $this->signIn($request, $user);
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log('login.ok');

        return redirect()->intended($user->home());
    }

    private static function dummyHash(): string
    {
        static $hash;

        return $hash ??= Hash::make('dummy-password-for-timing');
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function forgotForm()
    {
        return view('auth.forgot');
    }

    public function forgot(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);
        $email = Str::lower(trim($request->input('email')));
        if ($tenantId = Tenancy::lookup('hc_lookup_login', $email)) {
            Tenancy::run($tenantId, function () use ($email) {
                if ($user = User::where('email', $email)->where('is_active', true)->first()) {
                    // رابط موقّع يبطل بعد 30 دقيقة أو عند تغير كلمة المرور.
                    $url = URL::temporarySignedRoute('password.reset', now()->addMinutes(30),
                        ['u' => $user->id, 't' => $user->tenant_id, 'h' => substr(hmac($user->password), 0, 20)]);
                    Mail::raw("لإعادة تعيين كلمة المرور:\n{$url}", fn ($m) => $m->to($user->email)->subject('إعادة تعيين كلمة المرور — حاضر نداء'));
                }
            });
        }

        return back()->with('ok', 'إن كان البريد مسجلًا فستصلك رسالة.');
    }

    private function resetUser(Request $request): User
    {
        abort_unless($request->hasValidSignature() && Str::isUuid($request->query('t')), 403, 'الرابط منتهي أو غير صالح.');
        Tenancy::set($request->query('t'));
        $user = User::find((int) $request->query('u'));
        abort_unless($user && $user->is_active && hash_equals(substr(hmac($user->password), 0, 20), (string) $request->query('h')), 403, 'الرابط مستخدم.');

        return $user;
    }

    public function resetForm(Request $request)
    {
        $this->resetUser($request);

        return view('auth.reset');
    }

    public function reset(Request $request)
    {
        $user = $this->resetUser($request);
        $request->validate(['password' => ['required', 'confirmed', Password::min(8)->letters()->numbers(), 'max:72']]);
        $user->update(['password' => $request->input('password')]);
        Sessions::revoke($user);
        Audit::log('password.reset', [], $user->tenant_id);

        return redirect()->route('login')->with('ok', 'تم تغيير كلمة المرور.');
    }
}
