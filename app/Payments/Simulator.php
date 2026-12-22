<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * محاكي محلي لاختبار دورة الاشتراك دون مفاتيح ولا أموال. ليس بوابة دفع،
 * ويرفض Gateways إنشاءه في بيئة الإنتاج.
 */
class Simulator extends Gateway
{
    public static function label(): string
    {
        return 'محاكي دفع (للاختبار فقط)';
    }

    public static function fields(): array
    {
        return ['webhook_secret' => 'سر الإشعار'];
    }

    public function create(Payment $payment, array $buyer, string $returnUrl, string $webhookUrl): array
    {
        return ['id' => 'sim_'.$payment->reference, 'url' => route('app.billing.simulator', $payment->reference)];
    }

    public static function decide(Payment $payment, string $status, ?int $amount = null): void
    {
        Cache::put('sim:'.$payment->gateway_payment_id, ['status' => $status, 'amount' => $amount ?? $payment->total], 86400);
    }

    public function fetch(Payment $payment): Result
    {
        $s = Cache::get('sim:'.$payment->gateway_payment_id);

        return $s
            ? new Result($s['status'], $s['amount'], 'SAR', $payment->reference, 'simulated', $payment->auto_renew ? 'simtok_'.$payment->tenant_id : null)
            : new Result('pending', $payment->total, 'SAR', $payment->reference);
    }

    public function webhook(Request $request): array
    {
        $expected = hash_hmac('sha256', $request->getContent(), $this->need('webhook_secret'));
        if (! hash_equals($expected, (string) $request->header('X-Simulator-Signature'))) {
            throw new InvalidSignature;
        }

        return ['event' => (string) $request->input('id'), 'reference' => $request->input('reference'), 'gateway_id' => null];
    }

    public function sampleWebhook(): array
    {
        $body = json_encode(['id' => 'test-'.uniqid()]);

        return ['headers' => ['X-Simulator-Signature' => hash_hmac('sha256', $body, $this->need('webhook_secret'))], 'body' => $body];
    }

    public function testConnection(): void {}

    public function supportsRecurring(): bool
    {
        return true;
    }

    public function charge(Payment $payment, string $token): array
    {
        $payment->gateway_payment_id = 'sim_'.$payment->reference;
        self::decide($payment, str_contains($token, 'declined') ? 'failed' : 'paid');

        return ['id' => $payment->gateway_payment_id];
    }
}
