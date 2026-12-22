<?php

namespace App\Http\Controllers\Admin;

use App\Models\PlatformAdmin;
use App\Support\Audit;
use App\Support\Totp;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** كلمة مرور ثم رمز TOTP إلزامي. */
class AuthController
{
    public function form()
    {
        return view('admin.login');
    }

    public function login(Request $request)
    {
        $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $email = Str::lower($request->input('email'));
        $key = 'admin-login:'.$email.'|'.$request->ip();
        $this->throttle($key);
        $admin = PlatformAdmin::whereRaw('lower(email) = ?', [$email])->where('is_active', true)->first();
        if (! $admin || ! Hash::check($request->input('password'), $admin->password)) {
            RateLimiter::hit($key, 900);
            Audit::log('admin.login_failed', ['email_hash' => substr(hmac($email), 0, 16)]);
            throw ValidationException::withMessages(['email' => 'بيانات الدخول غير صحيحة.']);
        }
        $request->session()->regenerate();
        $request->session()->put('admin_pending', ['id' => $admin->id, 'at' => now()->getTimestamp()]);

        return redirect()->route('admin.2fa');
    }

    private function throttle(string $key): void
    {
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'محاولات كثيرة. حاول بعد '.RateLimiter::availableIn($key).' ثانية.', 'code' => 'محاولات كثيرة.']);
        }
    }

    private function pending(Request $request): ?PlatformAdmin
    {
        $p = $request->session()->get('admin_pending');

        return $p && now()->getTimestamp() - $p['at'] < 600 ? PlatformAdmin::where('is_active', true)->find($p['id']) : null;
    }

    public function twoFactorForm(Request $request)
    {
        if (! $admin = $this->pending($request)) {
            return redirect()->route('admin.login');
        }
        $setup = null;
        if (! $admin->totp_confirmed_at) {
            if (! $admin->totp_secret) {
                $admin->update(['totp_secret' => Totp::secret()]);
            }
            $uri = 'otpauth://totp/HaderCall:'.rawurlencode($admin->email).'?secret='.$admin->totp_secret.'&issuer=HaderCall';
            $setup = ['secret' => $admin->totp_secret, 'qr' => (new QRCode(new QROptions(['outputBase64' => true])))->render($uri)];
        }

        return view('admin.2fa', compact('setup'));
    }

    public function twoFactor(Request $request)
    {
        if (! $admin = $this->pending($request)) {
            return redirect()->route('admin.login');
        }
        $request->validate(['code' => ['required', 'digits:6']]);
        $key = 'admin-2fa:'.$admin->id;
        $this->throttle($key);
        $step = Totp::verify($admin->totp_secret, $request->input('code'), $admin->totp_last_step);
        if ($step === null) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(['code' => 'الرمز غير صحيح.']);
        }
        RateLimiter::clear($key);
        $admin->update(['totp_last_step' => $step, 'totp_confirmed_at' => $admin->totp_confirmed_at ?? now(), 'last_login_at' => now()]);
        Auth::guard('platform')->login($admin);
        $request->session()->regenerate();
        $request->session()->forget('admin_pending');
        $request->session()->put(['admin_2fa' => $admin->id, 'admin_seen' => now()->getTimestamp()]);
        Audit::log('admin.login');

        return redirect()->route('admin.dashboard');
    }

    public function logout(Request $request)
    {
        Auth::guard('platform')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
