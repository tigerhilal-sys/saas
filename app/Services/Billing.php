<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Payments\GatewayException;
use App\Payments\Gateways;
use App\Payments\Result;
use App\Support\Audit;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** كل الدوال تفترض أن سياق المنشأة مضبوط (Tenancy). */
final class Billing
{
    public const PERIODS = ['monthly' => 'شهري', 'yearly' => 'سنوي'];

    /**
     * يحسب العملية المطلوبة دون أي تغيير.
     *
     * @return array{purpose:string,list_price:int,discount:int,credit:int,unused_credit:int,net:int,vat_rate:float,vat:int,total:int,coupon_id:?int}
     */
    public function quote(Tenant $t, Plan $plan, string $period, ?string $code = null): array
    {
        $sub = Subscription::where('tenant_id', $t->id)->first();
        $running = $sub && $sub->ends_at->isFuture();
        $purpose = 'new';
        $credit = 0;
        // التجديد يمتد من نهاية مدة حالية أو في فترة السماح فقط؛ مدة منتهية قديمة (ولو مُددت التجربة) اشتراك جديد.
        if ($sub && in_array(Access::state($t, $sub), ['active', 'grace'], true)) {
            $purpose = 'renew';
        }
        if ($running && ($sub->plan_id !== $plan->id || $sub->period !== $period)) {
            $current = Plan::findOrFail($sub->plan_id);
            $isUpgrade = $plan->price_monthly > $current->price_monthly
                || ($plan->id === $current->id && $period === 'yearly');
            if (! $isUpgrade) {
                $purpose = 'downgrade';
            } else {
                $purpose = 'upgrade';
                // المتبقي يُحسب من بداية المدة المدفوعة إن لم تبدأ بعد (دفعٌ أثناء التجربة)، فلا يتجاوز المدفوع.
                $span = max(1, $sub->starts_at->diffInSeconds($sub->ends_at));
                $from = now()->max($sub->starts_at);
                $credit = (int) min($sub->paid_net, floor($sub->paid_net * $from->diffInSeconds($sub->ends_at) / $span));
            }
        }

        $list = $plan->price($period);
        $coupon = $this->coupon($t, $plan, $period, $code);
        $discount = 0;
        if ($coupon) {
            $discount = $coupon->type === 'percent' ? intdiv($list * $coupon->value, 100) : min($list, $coupon->value);
        }
        $amount = max(0, $list - $discount - $credit);

        return ['purpose' => $purpose, 'list_price' => $list, 'discount' => $discount, 'credit' => min($credit, $list - $discount),
            'unused_credit' => max(0, $credit - ($list - $discount)), 'coupon_id' => $coupon?->id] + self::tax($amount);
    }

    /** لا ضريبة دون رقم تسجيل ضريبي للمشغّل. */
    public static function tax(int $amount): array
    {
        $rate = Settings::get('seller_vat_number') ? 15.0 : 0.0;
        if ($rate > 0 && Settings::get('prices_include_vat')) {
            $net = (int) round($amount * 100 / (100 + $rate));

            return ['net' => $net, 'vat_rate' => $rate, 'vat' => $amount - $net, 'total' => $amount];
        }
        $vat = (int) round($amount * $rate / 100);

        return ['net' => $amount, 'vat_rate' => $rate, 'vat' => $vat, 'total' => $amount + $vat];
    }

    /** الكوبون المدخل، وإلا أفضل عرض تلقائي ساري. */
    private function coupon(Tenant $t, Plan $plan, string $period, ?string $code): ?Coupon
    {
        $code = trim((string) $code);
        $query = Coupon::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('plan_id')->orWhere('plan_id', $plan->id))
            ->where(fn ($q) => $q->whereNull('period')->orWhere('period', $period));
        $usable = fn (Coupon $c) => ($c->max_redemptions === null || DB::selectOne('select hc_coupon_uses(?) as n', [$c->id])->n < $c->max_redemptions)
            && ! Payment::where('coupon_id', $c->id)->where('status', 'paid')->exists();

        if ($code !== '') {
            $c = $query->whereRaw('upper(code) = ?', [Str::upper($code)])->first();
            if (! $c || ! $usable($c)) {
                throw ValidationException::withMessages(['coupon' => 'الكوبون غير صالح أو انتهى أو استُخدم.']);
            }

            return $c;
        }

        return $query->where('auto_apply', true)->get()->filter($usable)
            ->sortByDesc(fn ($c) => $c->type === 'percent' ? intdiv($plan->price($period) * $c->value, 100) : $c->value)->first();
    }

    /** يمنع الانتقال لباقة حدودها أقل من الاستخدام الحالي. */
    private function assertFits(Tenant $t, Plan $plan): void
    {
        $branches = Branch::where('is_active', true)->count();
        $staff = User::where('tenant_id', $t->id)->where('is_active', true)->count();
        if ($branches > $plan->max_branches || $staff > $plan->max_staff) {
            throw ValidationException::withMessages(['plan' => "استخدامك الحالي ({$branches} فرع، {$staff} موظف) يتجاوز حدود باقة {$plan->name}. عطّل الزائد أولًا."]);
        }
    }

    /** @return string رابط الانتقال التالي */
    public function checkout(Tenant $t, User $user, Plan $plan, string $period, ?string $code = null, bool $autoRenew = false): string
    {
        if (! Settings::get('pricing_published') || ! $plan->is_active) {
            throw ValidationException::withMessages(['plan' => 'الاشتراك غير متاح بعد.']);
        }
        $this->assertFits($t, $plan);
        $q = $this->quote($t, $plan, $period, $code);
        if ($q['unused_credit'] > 0) {
            // لا نُسقط رصيدًا دفعه العميل.
            throw ValidationException::withMessages(['plan' => 'رصيدك المتبقي أكبر من سعر هذه المدة. اختر الدورة السنوية لتستفيد منه كاملًا.']);
        }

        if ($q['purpose'] === 'downgrade') {
            $sub = Subscription::where('tenant_id', $t->id)->firstOrFail();
            $sub->update(['next_plan_id' => $plan->id, 'next_period' => $period]);
            $this->event($t->id, 'downgrade_scheduled', ['plan' => $plan->code, 'period' => $period]);

            return route('app.billing', ['done' => 'downgrade']);
        }

        unset($q['unused_credit']); // ليس عمودًا في الدفعة

        return $this->startPayment($t, $user, $q + ['plan_id' => $plan->id, 'period' => $period], $autoRenew);
    }

    public function buySmsPack(Tenant $t, User $user): string
    {
        // لا نبيع رسائل لا يمكن إرسالها.
        if (! Settings::get('pricing_published') || ! Sms::configured()) {
            throw ValidationException::withMessages(['plan' => 'الشراء غير متاح بعد.']);
        }
        $price = (int) Settings::get('sms_pack_price');

        return $this->startPayment($t, $user, ['purpose' => 'sms_pack', 'plan_id' => null, 'period' => null,
            'list_price' => $price, 'discount' => 0, 'credit' => 0, 'coupon_id' => null] + self::tax($price), false);
    }

    private function startPayment(Tenant $t, User $user, array $q, bool $autoRenew): string
    {
        $gatewayRow = Gateways::default();
        if (! $gatewayRow && $q['total'] > 0) {
            throw ValidationException::withMessages(['plan' => 'لا توجد بوابة دفع مفعّلة حاليًا. تواصل مع الدعم.']);
        }
        $payment = Payment::create($q + [
            'tenant_id' => $t->id, 'reference' => 'HC'.now()->format('ymd').Str::upper(Str::random(10)),
            'gateway' => $gatewayRow?->driver ?? 'none', 'mode' => $gatewayRow?->mode ?? 'sandbox',
            'auto_renew' => $autoRenew, 'status' => 'created',
        ]);

        if ($payment->total === 0) {
            $this->complete($payment, null);

            return route('app.billing', ['done' => 'paid']);
        }

        try {
            $gateway = Gateways::make($payment->gateway, $payment->mode);
            $checkout = $gateway->create(
                $payment,
                ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone ?: $t->contact_phone],
                route('app.billing.return', $payment->reference),
                route('webhooks.payment', $payment->gateway),
            );
        } catch (\Throwable $e) {
            $this->gatewayError($payment->gateway, $e);
            $payment->update(['status' => 'failed', 'failure_reason' => 'تعذر إنشاء صفحة الدفع']);
            throw ValidationException::withMessages(['plan' => 'تعذر الاتصال ببوابة الدفع. لم يُخصم أي مبلغ.']);
        }
        $payment->update(['gateway_payment_id' => $checkout['id'], 'checkout_url' => $checkout['url'], 'status' => 'pending']);

        return $checkout['url'];
    }

    /**
     * يستعلم من البوابة ويطبّق النتيجة مرة واحدة فقط مهما تكرر الاستدعاء
     * (إشعار، رابط رجوع، مطابقة دورية).
     */
    public function settle(Payment $payment): string
    {
        if (in_array($payment->status, ['paid', 'refunded'], true) || ! $payment->gateway_payment_id) {
            return $payment->status;
        }
        try {
            $result = Gateways::make($payment->gateway, $payment->mode)->fetch($payment);
        } catch (\Throwable $e) {
            $this->gatewayError($payment->gateway, $e);

            return $payment->status;
        }

        return match ($result->status) {
            'paid' => $this->matches($payment, $result)
                ? $this->complete($payment, $result)
                : $this->flag($payment, 'عدم تطابق المبلغ أو العملة أو المرجع'),
            'failed' => $this->fail($payment, $result->reason),
            'review' => $this->flag($payment, $result->reason ?? 'مراجعة من البوابة'),
            default => $payment->status,
        };
    }

    private function matches(Payment $p, Result $r): bool
    {
        return $r->amount === $p->total && $r->currency === $p->currency && $r->reference === $p->reference;
    }

    private function flag(Payment $p, string $reason): string
    {
        $p->update(['status' => 'review', 'failure_reason' => $reason]);
        Audit::log('payment.review', ['reference' => $p->reference, 'reason' => $reason], $p->tenant_id);

        return 'review';
    }

    private function fail(Payment $p, ?string $reason): string
    {
        $changed = Payment::where('id', $p->id)->whereIn('status', ['created', 'pending'])
            ->update(['status' => 'failed', 'failure_reason' => Str::limit((string) $reason, 200), 'updated_at' => now()]);
        if ($changed) {
            if ($p->purpose === 'renew') {
                Subscription::where('tenant_id', $p->tenant_id)->increment('renew_failures');
            }
            $this->event($p->tenant_id, 'payment_failed', ['reference' => $p->reference]);
            $this->notify($p->tenant_id, 'تعذر إتمام الدفع', "لم تكتمل عملية الدفع {$p->reference}. لم يتغير اشتراكك، ويمكنك المحاولة من صفحة الاشتراك.");
        }
        $p->status = 'failed';

        return 'failed';
    }

    private function complete(Payment $payment, ?Result $result): string
    {
        $invoice = DB::transaction(function () use ($payment, $result) {
            $p = Payment::where('id', $payment->id)->lockForUpdate()->firstOrFail();
            if ($p->status === 'paid') {
                return null;
            }
            $p->update(['status' => 'paid', 'paid_at' => now(), 'failure_reason' => null]);
            $this->apply($p, $result);
            PaymentGateway::where('driver', $p->gateway)->update(['last_success_at' => now()]);

            return $this->invoice($p);
        });
        $payment->refresh();
        if ($invoice) {
            $this->notify($payment->tenant_id, 'تأكيد الدفع — '.$invoice->number,
                'استلمنا '.money($invoice->total)." وتم تفعيل طلبك. رقم الفاتورة {$invoice->number} وتجدها في صفحة الاشتراك والفواتير.");
        }

        return 'paid';
    }

    private function apply(Payment $p, ?Result $result): void
    {
        if ($p->purpose === 'sms_pack') {
            Tenant::where('id', $p->tenant_id)->increment('sms_credits', (int) Settings::get('sms_pack_size'));
            $this->event($p->tenant_id, 'sms_pack', ['reference' => $p->reference]);

            return;
        }
        $sub = Subscription::where('tenant_id', $p->tenant_id)->lockForUpdate()->first();
        $tenant = Tenant::findOrFail($p->tenant_id);
        // التجديد يمتد من نهاية المدة الحالية (بما فيها فترة السماح). الاشتراك أثناء التجربة يبدأ بعدها.
        $from = match (true) {
            $p->purpose === 'renew' && $sub !== null => $sub->ends_at->copy(),
            $p->purpose === 'new' && $tenant->trial_ends_at?->isFuture() => $tenant->trial_ends_at->copy(),
            // ترقية مدة لم تبدأ بعد تبقى على موعد بدايتها، فلا تأكل أيام التجربة.
            $p->purpose === 'upgrade' && $sub?->starts_at->isFuture() => $sub->starts_at->copy(),
            default => now(),
        };
        $end = $p->period === 'yearly' ? $from->copy()->addYearNoOverflow() : $from->copy()->addMonthNoOverflow();
        $keepStart = $p->purpose === 'renew' && $sub && $sub->ends_at->isFuture();

        $values = [
            'plan_id' => $p->plan_id, 'period' => $p->period, 'status' => 'active',
            'starts_at' => $keepStart ? $sub->starts_at : ($from->isFuture() ? $from : now()),
            'ends_at' => $end,
            'paid_net' => $keepStart ? $sub->paid_net + $p->net : $p->net + $p->credit,
            'cancel_at_period_end' => false, 'next_plan_id' => null, 'next_period' => null,
            'gateway' => $p->gateway, 'renew_failures' => 0,
        ];
        if ($p->auto_renew && $result?->cardToken) {
            $values += ['auto_renew' => true, 'auto_renew_consent_at' => now(), 'card_token' => $result->cardToken];
        }
        $sub ? $sub->update($values) : Subscription::create(['tenant_id' => $p->tenant_id] + $values);
        $this->event($p->tenant_id, $p->purpose, ['reference' => $p->reference, 'ends_at' => $end->toDateString()]);
    }

    private function invoice(Payment $p): Invoice
    {
        $t = Tenant::findOrFail($p->tenant_id);
        $vatNo = (string) Settings::get('seller_vat_number');
        $taxed = $p->vat_rate > 0 && $vatNo !== '';
        $seq = DB::selectOne("select nextval('invoice_number_seq') as n")->n;
        $now = now();
        $plan = $p->plan_id ? Plan::find($p->plan_id) : null;
        $title = $p->purpose === 'sms_pack'
            ? 'حزمة رسائل نصية ('.Settings::get('sms_pack_size').')'
            : 'اشتراك حاضر نداء — '.$plan?->name.' ('.self::PERIODS[$p->period].')';

        return Invoice::create([
            'tenant_id' => $p->tenant_id, 'payment_id' => $p->id,
            'number' => sprintf('HC-%d-%06d', $now->year, $seq), 'uuid' => (string) Str::uuid(),
            'is_tax_invoice' => $taxed,
            'seller' => ['name' => Settings::get('seller_name'), 'vat_number' => $vatNo,
                'cr_number' => Settings::get('seller_cr_number'), 'address' => Settings::get('seller_address')],
            'buyer' => ['name' => $t->name, 'email' => $t->contact_email, 'phone' => $t->contact_phone],
            'lines' => [['title' => $title, 'list_price' => $p->list_price, 'discount' => $p->discount, 'credit' => $p->credit, 'net' => $p->net]],
            'net' => $p->net, 'vat_rate' => $p->vat_rate, 'vat' => $p->vat, 'total' => $p->total,
            'qr' => $taxed ? self::zatcaQr((string) Settings::get('seller_name'), $vatNo, $now->toIso8601String(), $p->total, $p->vat) : null,
            'issued_at' => $now,
        ]);
    }

    /** رمز QR للمرحلة الأولى من الفوترة الإلكترونية (TLV). لا يشمل الربط بمنصة فاتورة (المرحلة الثانية). */
    public static function zatcaQr(string $seller, string $vatNo, string $at, int $total, int $vat): string
    {
        $out = '';
        foreach ([$seller, $vatNo, $at, number_format($total / 100, 2, '.', ''), number_format($vat / 100, 2, '.', '')] as $i => $v) {
            $out .= chr($i + 1).chr(strlen($v)).$v;
        }

        return base64_encode($out);
    }

    public function cancel(Tenant $t): void
    {
        $sub = Subscription::where('tenant_id', $t->id)->firstOrFail();
        $sub->update(['cancel_at_period_end' => true, 'auto_renew' => false, 'card_token' => null]);
        $this->event($t->id, 'canceled', ['effective' => $sub->ends_at->toDateString()]);
        Audit::log('subscription.canceled', [], $t->id);
    }

    public function resume(Tenant $t): void
    {
        Subscription::where('tenant_id', $t->id)->firstOrFail()->update(['cancel_at_period_end' => false]);
        $this->event($t->id, 'resumed');
    }

    /** خصم التجديد التلقائي، لمن وافق صراحة فقط. يُستدعى من المهمة المجدولة. */
    public function autoRenew(Tenant $t, Subscription $sub): ?string
    {
        if (! $sub->auto_renew || $sub->cancel_at_period_end || ! $sub->card_token || $sub->renew_failures >= 3
            || Payment::where('tenant_id', $t->id)->where('purpose', 'renew')->where('created_at', '>', now()->subDay())->exists()) {
            return null;
        }
        $plan = Plan::findOrFail($sub->next_plan_id ?? $sub->plan_id);
        $period = $sub->next_period ?? $sub->period;
        $gateway = Gateways::make($sub->gateway);
        if (! $gateway->supportsRecurring()) {
            return null;
        }
        $price = $plan->price($period);
        $payment = Payment::create([
            'tenant_id' => $t->id, 'reference' => 'HC'.now()->format('ymd').Str::upper(Str::random(10)),
            'purpose' => 'renew', 'plan_id' => $plan->id, 'period' => $period, 'list_price' => $price,
            'gateway' => $sub->gateway, 'mode' => PaymentGateway::where('driver', $sub->gateway)->value('mode'),
            'auto_renew' => true, 'status' => 'created',
        ] + self::tax($price));
        try {
            $charge = $gateway->charge($payment, $sub->card_token);
        } catch (GatewayException|\Illuminate\Http\Client\RequestException $e) {
            return $this->fail($payment, $e->getMessage());
        }
        $payment->update(['gateway_payment_id' => $charge['id'], 'status' => 'pending']);

        return $this->settle($payment);
    }

    public function event(string $tenantId, string $type, array $meta = []): void
    {
        DB::table('subscription_events')->insert(['tenant_id' => $tenantId, 'type' => $type, 'meta' => json_encode($meta)]);
    }

    public function notify(string $tenantId, string $subject, string $body): void
    {
        $to = Tenancy::run($tenantId, fn () => Tenant::find($tenantId)?->contact_email);
        if (! $to) {
            return;
        }
        try {
            Mail::raw($body."\n\nحاضر نداء", fn ($m) => $m->to($to)->subject($subject));
        } catch (\Throwable $e) {
            Log::warning('billing mail failed', ['error' => $e->getMessage()]);
        }
    }

    private function gatewayError(string $driver, \Throwable $e): void
    {
        Log::error('payment gateway error', ['gateway' => $driver, 'error' => $e->getMessage()]);
        PaymentGateway::where('driver', $driver)->update(['last_error' => Str::limit($e->getMessage(), 300), 'last_error_at' => now()]);
    }
}
