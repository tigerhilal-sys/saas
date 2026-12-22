<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Subscription;
use App\Payments\Gateways;
use App\Payments\HyperPay;
use App\Payments\Simulator;
use App\Services\Billing;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BillingController extends TenantController
{
    public function __construct(private Billing $billing) {}

    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $published = (bool) Settings::get('pricing_published');
        $plans = $published ? Plan::where('is_active', true)->orderBy('sort')->get() : collect();
        $code = $request->query('coupon');
        $quotes = [];
        $couponError = null;
        foreach ($plans as $plan) {
            foreach (array_keys(Billing::PERIODS) as $period) {
                try {
                    $quotes[$plan->id][$period] = $this->billing->quote($tenant, $plan, $period, $code);
                } catch (ValidationException $e) {
                    $couponError = $e->getMessage();
                    $quotes[$plan->id][$period] = $this->billing->quote($tenant, $plan, $period);
                }
            }
        }
        $sub = Subscription::where('tenant_id', $tenant->id)->first();

        return view('app.billing', [
            'plans' => $plans, 'quotes' => $quotes, 'sub' => $sub, 'coupon' => $code, 'couponError' => $couponError,
            'plan' => $sub ? Plan::find($sub->plan_id) : null,
            'nextPlan' => $sub?->next_plan_id ? Plan::find($sub->next_plan_id) : null,
            'payments' => Payment::orderByDesc('id')->limit(20)->get(),
            'invoices' => Invoice::orderByDesc('id')->limit(50)->get(),
            'gateway' => Gateways::default(),
            'canAutoRenew' => ($g = Gateways::default()) && Gateways::make($g->driver)->supportsRecurring(),
            'smsPack' => Settings::get('sms_pack_size'), 'smsPrice' => Billing::tax((int) Settings::get('sms_pack_price'))['total'],
        ]);
    }

    public function checkout(Request $request)
    {
        $d = $request->validate([
            'plan' => ['required', 'integer'], 'period' => ['required', 'in:monthly,yearly'],
            'coupon' => ['nullable', 'string', 'max:40'],
        ]);
        $plan = Plan::where('is_active', true)->findOrFail($d['plan']);

        return redirect()->away($this->billing->checkout($this->tenant($request), $request->user(), $plan, $d['period'],
            $d['coupon'] ?? null, $request->boolean('auto_renew')));
    }

    public function sms(Request $request)
    {
        return redirect()->away($this->billing->buySmsPack($this->tenant($request), $request->user()));
    }

    public function cancel(Request $request)
    {
        $this->billing->cancel($this->tenant($request));

        return back()->with('ok', 'أُلغي التجديد. تبقى الخدمة حتى نهاية المدة المدفوعة.');
    }

    public function resume(Request $request)
    {
        $this->billing->resume($this->tenant($request));

        return back()->with('ok', 'استؤنف الاشتراك.');
    }

    private function payment(string $reference): Payment
    {
        return Payment::where('reference', $reference)->firstOrFail();
    }

    /** رابط الرجوع لا يُثبت شيئًا: يستعلم الخادم من البوابة قبل عرض النتيجة. */
    public function returned(string $reference)
    {
        $payment = $this->payment($reference);
        $status = $this->billing->settle($payment);
        [$kind, $message] = match ($status) {
            'paid' => ['ok', 'تم الدفع وتفعيل طلبك. الفاتورة أدناه.'],
            'failed' => ['error', 'لم تكتمل عملية الدفع ولم يتغير اشتراكك.'],
            'review' => ['error', 'العملية قيد المراجعة. تواصل مع الدعم ومعك المرجع '.$reference.'.'],
            default => ['ok', 'بانتظار تأكيد البوابة. سنفعّل اشتراكك فور وصوله.'],
        };

        return redirect()->route('app.billing')->with($kind, $message);
    }

    public function invoice(int $id)
    {
        $invoice = Invoice::findOrFail($id);

        return view('shared.invoice', ['invoice' => $invoice, 'back' => route('app.billing'),
            'qr' => $invoice->qr ? ManageController::qrSvg($invoice->qr) : null]);
    }

    public function hyperpay(string $reference)
    {
        $payment = $this->payment($reference);
        abort_unless($payment->gateway === 'hyperpay' && $payment->status === 'pending', 404);
        /** @var HyperPay $gateway */
        $gateway = Gateways::make('hyperpay', $payment->mode);

        return view('app.hyperpay', ['payment' => $payment, 'script' => $gateway->baseUrl().'/v1/paymentWidgets.js?checkoutId='.urlencode($payment->gateway_payment_id)]);
    }

    public function simulator(string $reference)
    {
        abort_unless(Gateways::simulatorAllowed(), 404);

        return view('app.simulator', ['payment' => $this->payment($reference)]);
    }

    public function simulate(Request $request, string $reference)
    {
        abort_unless(Gateways::simulatorAllowed(), 404);
        $payment = $this->payment($reference);
        abort_unless($payment->gateway === 'simulator', 404);
        Simulator::decide($payment, $request->input('result') === 'paid' ? 'paid' : 'failed');

        return redirect()->route('app.billing.return', $reference);
    }
}
