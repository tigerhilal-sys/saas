<?php

namespace App\Http\Controllers\Admin;

use App\Models\Coupon;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Payments\Gateways;
use App\Pos\Connector;
use App\Pos\Hub;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ConfigController
{
    public function plans()
    {
        return view('admin.plans', [
            'plans' => Plan::on('platform')->orderBy('sort')->get(),
            'coupons' => Coupon::on('platform')->orderByDesc('id')->get(),
            'published' => (bool) Settings::get('pricing_published', 'platform'),
        ]);
    }

    public function savePlan(Request $request)
    {
        $d = $request->validate([
            'id' => ['nullable', 'integer'], 'code' => ['required', 'alpha_dash', 'max:30'], 'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:200'],
            'price_monthly' => ['required', 'numeric', 'min:0', 'max:100000'], 'price_yearly' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'max_branches' => ['required', 'integer', 'min:1'], 'max_staff' => ['required', 'integer', 'min:1'],
            'max_orders_month' => ['nullable', 'integer', 'min:1'], 'sms_month' => ['required', 'integer', 'min:0'],
            'sort' => ['required', 'integer'],
        ]);
        $values = array_merge(collect($d)->except('id')->all(), [
            'price_monthly' => (int) round($d['price_monthly'] * 100), 'price_yearly' => (int) round($d['price_yearly'] * 100),
            'features' => [
                'pos' => $request->boolean('f_pos'), 'reports_export' => true,
                // الأنظمة المتاحة في هذه الباقة (من المنفَّذة فعلًا).
                'pos_providers' => array_values(array_intersect(self::connectorKeys(), (array) $request->input('f_providers', []))),
            ],
            'is_active' => $request->boolean('is_active'),
        ]);
        $plan = $request->filled('id') ? Plan::on('platform')->findOrFail($d['id']) : (new Plan)->setConnection('platform');
        if (Plan::on('platform')->where('code', $d['code'])->where('id', '<>', $plan->id ?? 0)->exists()) {
            throw ValidationException::withMessages(['code' => 'الرمز مستخدم.']);
        }
        $before = $plan->only(['price_monthly', 'price_yearly']);
        $plan->fill($values)->save();
        Audit::log('admin.plan_saved', ['code' => $plan->code, 'before' => $before, 'monthly' => $plan->price_monthly, 'yearly' => $plan->price_yearly]);

        return back()->with('ok', 'حُفظت الباقة. لا يتأثر أي اشتراك مدفوع حتى نهاية مدته.');
    }

    public function saveCoupon(Request $request)
    {
        $d = $request->validate([
            'code' => ['required', 'alpha_dash', 'max:40'], 'description' => ['nullable', 'string', 'max:120'],
            'type' => ['required', 'in:percent,fixed'], 'value' => ['required', 'numeric', 'min:1', $request->input('type') === 'percent' ? 'max:100' : 'max:100000'],
            'plan_id' => ['nullable', 'integer'], 'period' => ['nullable', 'in:monthly,yearly'],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'], 'max_redemptions' => ['nullable', 'integer', 'min:1'],
        ]);
        $d['code'] = Str::upper($d['code']);
        if (Coupon::on('platform')->whereRaw('upper(code) = ?', [$d['code']])->exists()) {
            throw ValidationException::withMessages(['code' => 'الرمز مستخدم.']);
        }
        $d['value'] = $d['type'] === 'percent' ? (int) $d['value'] : (int) round($d['value'] * 100);
        Coupon::on('platform')->create($d + ['auto_apply' => $request->boolean('auto_apply')]);
        Audit::log('admin.coupon_created', ['code' => $d['code']]);

        return back()->with('ok', 'أضيف.');
    }

    public function toggleCoupon(int $id)
    {
        $c = Coupon::on('platform')->findOrFail($id);
        $c->update(['is_active' => ! $c->is_active]);
        Audit::log('admin.coupon_toggled', ['code' => $c->code, 'active' => $c->is_active]);

        return back();
    }

    // ===== موصلات الكاشير =====

    /** @return list<string> الموصلات المنفَّذة والقابلة للربط. */
    public static function connectorKeys(): array
    {
        return array_keys(array_filter(Hub::CONNECTORS, fn ($class) => $class::AVAILABILITY === Connector::AVAILABILITY));
    }

    /**
     * تفعيل الموصل ومفاتيح تطبيق المنصة المركزية. لا تمس هذه الصفحة بيانات
     * حسابات المنشآت لدى المزودين، ولا صلاحية لدور المنصة على قراءتها.
     */
    public function saveProvider(Request $request, string $provider)
    {
        abort_unless(in_array($provider, self::connectorKeys(), true), 404);
        $class = Hub::CONNECTORS[$provider];
        $d = $request->validate(['mode' => ['nullable', 'in:sandbox,production'], 'keys' => ['array'], 'keys.*' => ['nullable', 'string', 'max:300']]);
        $table = DB::connection('platform')->table('pos_providers');
        $row = (clone $table)->where('provider', $provider)->first();
        $keys = $row?->credentials ? json_decode(Crypt::decryptString($row->credentials), true) : [];
        $changed = [];
        foreach (array_keys($class::appFields()) as $field) {
            // الحقل الفارغ يُبقي القيمة المحفوظة؛ القيم لا تعود إلى المتصفح.
            $v = trim((string) ($d['keys'][$field] ?? ''));
            if ($v !== '') {
                $keys[$field] = $v;
                $changed[] = $field;
            }
        }
        $table->updateOrInsert(['provider' => $provider], [
            'is_enabled' => $request->boolean('is_enabled'), 'mode' => $d['mode'] ?? $row->mode ?? 'sandbox',
            'credentials' => $keys ? Crypt::encryptString(json_encode($keys)) : null, 'updated_at' => now(),
        ]);
        Audit::log('admin.pos_provider_saved', ['provider' => $provider, 'enabled' => $request->boolean('is_enabled'), 'changed' => $changed]);

        return back()->with('ok', 'حُفظ.');
    }

    // ===== Payment Gateway Settings =====

    public function gateways()
    {
        $rows = PaymentGateway::on('platform')->orderBy('id')->get();
        $available = Gateways::available();

        return view('admin.gateways', [
            'rows' => $rows, 'drivers' => $available,
            'addable' => array_diff_key($available, $rows->keyBy('driver')->all()),
            'webhooks' => DB::connection('platform')->table('payment_webhooks')->orderByDesc('id')->limit(15)->get(),
        ]);
    }

    public function addGateway(Request $request)
    {
        $d = $request->validate(['driver' => ['required', Rule::in(array_keys(Gateways::available()))]]);
        PaymentGateway::on('platform')->firstOrCreate(['driver' => $d['driver']]);
        Audit::log('admin.gateway_added', $d);

        return back()->with('ok', 'أضيفت البوابة. أدخل مفاتيحها ثم اختبر الاتصال.');
    }

    private function gateway(int $id): PaymentGateway
    {
        $g = PaymentGateway::on('platform')->findOrFail($id);
        abort_unless(isset(Gateways::available()[$g->driver]), 404);

        return $g;
    }

    public function saveGateway(Request $request, int $id)
    {
        $g = $this->gateway($id);
        $d = $request->validate(['mode' => ['required', 'in:sandbox,production'], 'keys' => ['array'], 'keys.*.*' => ['nullable', 'string', 'max:300']]);
        $class = Gateways::available()[$g->driver];
        $changed = [];
        foreach (['sandbox', 'production'] as $mode) {
            $creds = $g->{"credentials_$mode"} ?? [];
            foreach (array_keys($class::fields()) as $field) {
                // الحقل الفارغ يُبقي القيمة المحفوظة؛ القيم لا تعود إلى المتصفح أبدًا.
                $v = trim((string) ($d['keys'][$mode][$field] ?? ''));
                if ($v !== '') {
                    $creds[$field] = $v;
                    $changed[] = "$mode.$field";
                }
            }
            $g->{"credentials_$mode"} = $creds ?: null;
        }
        if ($changed || $g->mode !== $d['mode']) {
            $g->connection_ok = null;
        }
        $g->mode = $d['mode'];
        $g->is_enabled = $request->boolean('is_enabled');
        DB::connection('platform')->transaction(function () use ($g, $request) {
            $g->is_default = $request->boolean('is_default') && $g->is_enabled;
            if ($g->is_default) {
                PaymentGateway::on('platform')->where('id', '<>', $g->id)->update(['is_default' => false]);
            }
            $g->save();
        });
        Audit::log('admin.gateway_saved', ['driver' => $g->driver, 'mode' => $g->mode, 'enabled' => $g->is_enabled, 'changed' => $changed]);

        return back()->with('ok', 'حُفظت إعدادات البوابة.');
    }

    public function testGateway(Request $request, int $id)
    {
        $g = $this->gateway($id);
        $webhook = $request->input('kind') === 'webhook';
        try {
            $gateway = Gateways::make($g->driver);
            if ($webhook) {
                // طلب HTTP حقيقي إلى عنوان الإشعار العام: يختبر الوصول والتوقيع معًا.
                $sample = $gateway->sampleWebhook();
                $r = Http::withHeaders($sample['headers'])->withBody($sample['body'], 'application/json')->timeout(8)
                    ->post(route('webhooks.payment', $g->driver));
                if ($r->status() !== 202) {
                    throw new \RuntimeException('رد العنوان بالحالة '.$r->status());
                }

                return back()->with('ok', 'وصل الإشعار التجريبي إلى العنوان العام واجتاز التحقق من التوقيع.');
            }
            $gateway->testConnection();
            $g->update(['connection_ok' => true, 'connection_checked_at' => now()]);

            return back()->with('ok', 'الاتصال ناجح.');
        } catch (\Throwable $e) {
            $message = Str::limit($e->getMessage(), 250);
            $g->update(($webhook ? [] : ['connection_ok' => false, 'connection_checked_at' => now()]) + ['last_error' => $message, 'last_error_at' => now()]);

            return back()->with('error', 'فشل الاختبار: '.$message);
        }
    }

    // ===== إعدادات المنصة =====

    public function settings()
    {
        $values = [];
        foreach (array_keys(Settings::DEFAULTS) as $key) {
            $values[$key] = Settings::get($key, 'platform');
        }

        return view('admin.settings', ['s' => $values, 'plans' => Plan::on('platform')->orderBy('sort')->get()]);
    }

    public function saveSettings(Request $request)
    {
        $d = $request->validate([
            'trial_days' => ['required', 'integer', 'between:0,365'], 'trial_plan' => ['required', Rule::in(Plan::on('platform')->pluck('code'))],
            'grace_days' => ['required', 'integer', 'between:0,60'], 'reminder_days' => ['required', 'regex:/^\s*\d+(\s*,\s*\d+)*\s*$/'],
            'seller_name' => ['required', 'string', 'max:120'], 'seller_vat_number' => ['nullable', 'regex:/^3\d{13}3$/'],
            'seller_cr_number' => ['nullable', 'string', 'max:20'], 'seller_address' => ['nullable', 'string', 'max:200'],
            'support_email' => ['required', 'email'], 'sms_pack_size' => ['required', 'integer', 'min:1'],
            'sms_pack_price' => ['required', 'numeric', 'min:0'], 'recall_cooldown' => ['required', 'integer', 'between:5,600'],
        ], ['seller_vat_number.regex' => 'الرقم الضريبي 15 رقمًا يبدأ وينتهي بـ 3.']);
        $values = array_merge($d, [
            'trial_days' => (int) $d['trial_days'], 'grace_days' => (int) $d['grace_days'], 'recall_cooldown' => (int) $d['recall_cooldown'],
            'reminder_days' => array_map('intval', explode(',', $d['reminder_days'])), 'sms_pack_size' => (int) $d['sms_pack_size'],
            'sms_pack_price' => (int) round($d['sms_pack_price'] * 100), 'seller_vat_number' => $d['seller_vat_number'] ?? '',
            'seller_cr_number' => $d['seller_cr_number'] ?? '', 'seller_address' => $d['seller_address'] ?? '',
            'pricing_published' => $request->boolean('pricing_published'), 'prices_include_vat' => $request->boolean('prices_include_vat'),
        ]);
        $changed = [];
        foreach ($values as $key => $value) {
            if (Settings::get($key, 'platform') !== $value) {
                Settings::set($key, $value);
                $changed[] = $key;
            }
        }
        Audit::log('admin.settings_saved', ['changed' => $changed]);

        return back()->with('ok', 'حُفظت الإعدادات.');
    }

    public function password(Request $request)
    {
        $admin = Auth::guard('platform')->user();
        $d = $request->validate(['current_password' => ['required'], 'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers(), 'max:72']]);
        if (! Hash::check($d['current_password'], $admin->password)) {
            throw ValidationException::withMessages(['current_password' => 'غير صحيحة.']);
        }
        $admin->update(['password' => $d['password']]);
        Audit::log('admin.password_changed');

        return back()->with('ok', 'تغيرت كلمة المرور.');
    }
}
