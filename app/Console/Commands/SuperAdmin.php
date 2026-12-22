<?php

namespace App\Console\Commands;

use App\Models\PlatformAdmin;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/** إنشاء حساب مالك المنصة من الخادم فقط؛ لا يوجد مسار ويب لذلك. */
class SuperAdmin extends Command
{
    protected $signature = 'hader:super-admin {--reset-2fa : إعادة ضبط رمز التحقق الثنائي لحساب موجود}';

    protected $description = 'إنشاء أو استعادة حساب مالك المنصة (Super Admin)';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->ask('البريد الإلكتروني')));
        $existing = PlatformAdmin::whereRaw('lower(email) = ?', [$email])->first();
        if ($this->option('reset-2fa')) {
            if (! $existing) {
                $this->error('لا يوجد حساب بهذا البريد.');

                return self::FAILURE;
            }
            $existing->update(['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null]);
            Audit::log('admin.2fa_reset', ['id' => $existing->id]);
            $this->info('سيُطلب إعداد رمز التحقق عند الدخول القادم.');

            return self::SUCCESS;
        }
        if ($existing) {
            $this->error('الحساب موجود.');

            return self::FAILURE;
        }
        $data = ['name' => $this->ask('الاسم'), 'email' => $email, 'password' => $this->secret('كلمة المرور (12 حرفًا على الأقل، حروف وأرقام)')];
        $v = Validator::make($data, ['name' => ['required'], 'email' => ['required', 'email'], 'password' => ['required', Password::min(12)->letters()->numbers(), 'max:72']]);
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }
        if ($this->secret('أعد كتابة كلمة المرور') !== $data['password']) {
            $this->error('غير متطابقتين.');

            return self::FAILURE;
        }
        $admin = PlatformAdmin::create($data);
        Audit::log('admin.created', ['id' => $admin->id]);
        $this->info('أُنشئ الحساب. ادخل من /'.config('hader.admin_path').'/login وأعد إعداد التحقق الثنائي.');

        return self::SUCCESS;
    }
}
