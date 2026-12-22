<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Moyasar Invoices API (صفحة دفع مستضافة). المبالغ بالهللة.
 * العنوان والمصادقة من حزمة moyasar/moyasar-php الرسمية. secret_token في الإشعار: من مصادر مجتمعية
 * ولم يُقرأ من الوثائق الرسمية؛ يجب تأكيده في Sandbox.
 */
class Moyasar extends Gateway
{
    public static function label(): string
    {
        return 'Moyasar';
    }

    public static function fields(): array
    {
        return ['secret_key' => 'Secret API Key', 'webhook_secret' => 'Webhook Secret Token'];
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl('https://api.moyasar.com/v1')->withBasicAuth($this->need('secret_key'), '')
            ->acceptJson()->timeout(20);
    }

    public function create(Payment $payment, array $buyer, string $returnUrl, string $webhookUrl): array
    {
        $r = $this->http()->post('/invoices', [
            'amount' => $payment->total, 'currency' => $payment->currency,
            'description' => 'HADER CALL '.$payment->reference,
            'success_url' => $returnUrl, 'back_url' => $returnUrl,
            'metadata' => ['reference' => $payment->reference],
        ])->throw()->json();

        return ['id' => $r['id'], 'url' => $r['url']];
    }

    public function fetch(Payment $payment): Result
    {
        $r = $this->http()->get('/invoices/'.rawurlencode($payment->gateway_payment_id))->throw()->json();
        $status = match ($r['status'] ?? '') {
            'paid' => 'paid', 'failed', 'expired', 'canceled', 'voided' => 'failed', default => 'pending',
        };

        return new Result($status, (int) ($r['amount'] ?? 0), $r['currency'] ?? '', $r['metadata']['reference'] ?? null, $r['status'] ?? null);
    }

    public function webhook(Request $request): array
    {
        $secret = $this->need('webhook_secret');
        if (! hash_equals($secret, (string) $request->input('secret_token'))) {
            throw new InvalidSignature;
        }
        $data = (array) $request->input('data', []);

        return [
            'event' => (string) ($request->input('id') ?: hash('sha256', $request->getContent())),
            'reference' => $data['metadata']['reference'] ?? null,
            'gateway_id' => $data['invoice_id'] ?? null,
        ];
    }

    public function sampleWebhook(): array
    {
        return ['headers' => [], 'body' => json_encode(['id' => 'test-'.uniqid(), 'type' => 'payment_paid', 'secret_token' => $this->need('webhook_secret'), 'data' => []])];
    }

    public function testConnection(): void
    {
        $this->http()->get('/invoices', ['page' => 1])->throw();
    }
}
