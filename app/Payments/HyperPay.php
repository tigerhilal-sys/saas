<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * HyperPay COPYandPAY (منصة OPPWA). المبالغ عشرية.
 * تنبيه: العناوين وأنماط رموز النتائج وتشفير الإشعارات (AES-256-GCM) من مصادر غير رسمية لهذه
 * المنصة ولم تُقرأ من وثائق HyperPay. يجب تأكيدها بحساب اختبار قبل التفعيل.
 */
class HyperPay extends Gateway
{
    public static function label(): string
    {
        return 'HyperPay';
    }

    public static function fields(): array
    {
        return ['entity_id' => 'Entity ID', 'access_token' => 'Access Token', 'webhook_key' => 'Webhook Decryption Key (hex)'];
    }

    public function baseUrl(): string
    {
        return $this->mode === 'production' ? 'https://eu-prod.oppwa.com' : 'https://eu-test.oppwa.com';
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())->withToken($this->need('access_token'))->acceptJson()->asForm()->timeout(20);
    }

    public function create(Payment $payment, array $buyer, string $returnUrl, string $webhookUrl): array
    {
        $r = $this->http()->post('/v1/checkouts', [
            'entityId' => $this->need('entity_id'), 'amount' => self::decimal($payment->total),
            'currency' => $payment->currency, 'paymentType' => 'DB',
            'merchantTransactionId' => $payment->reference, 'customer.email' => $buyer['email'],
        ])->throw()->json();

        // صفحة الدفع هنا تضمّن أداة HyperPay داخل موقعنا.
        return ['id' => $r['id'], 'url' => route('app.billing.hyperpay', $payment->reference)];
    }

    public function fetch(Payment $payment): Result
    {
        $r = $this->http()->get('/v1/checkouts/'.rawurlencode($payment->gateway_payment_id).'/payment', [
            'entityId' => $this->need('entity_id'),
        ])->json() ?? [];
        $code = $r['result']['code'] ?? '';
        $status = match (true) {
            preg_match('/^(000\.000\.|000\.100\.1|000\.[36])/', $code) === 1 => 'paid',
            preg_match('/^(000\.400\.0[^3]|000\.400\.100)/', $code) === 1 => 'review',
            $code === '' || preg_match('/^(000\.200|200\.300\.404)/', $code) === 1 => 'pending',
            default => 'failed',
        };

        return new Result($status, self::toHalalas($r['amount'] ?? 0), $r['currency'] ?? '', $r['merchantTransactionId'] ?? null, $r['result']['description'] ?? null);
    }

    public function webhook(Request $request): array
    {
        $key = @hex2bin($this->need('webhook_key'));
        $iv = @hex2bin((string) $request->header('X-Initialization-Vector'));
        $tag = @hex2bin((string) $request->header('X-Authentication-Tag'));
        $body = @hex2bin(trim($request->getContent()));
        if (! $key || ! $iv || ! $tag || strlen($tag) !== 16 || ! $body) {
            throw new InvalidSignature;
        }
        $plain = openssl_decrypt($body, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new InvalidSignature;
        }
        $p = json_decode($plain, true)['payload'] ?? [];

        return [
            'event' => ($p['id'] ?? hash('sha256', $plain)).':'.($p['result']['code'] ?? ''),
            'reference' => $p['merchantTransactionId'] ?? null, 'gateway_id' => $p['ndc'] ?? null,
        ];
    }

    public function sampleWebhook(): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $plain = json_encode(['type' => 'PAYMENT', 'payload' => ['id' => 'test-'.uniqid()]]);
        $body = openssl_encrypt($plain, 'aes-256-gcm', (string) hex2bin($this->need('webhook_key')), OPENSSL_RAW_DATA, $iv, $tag);

        return ['headers' => ['X-Initialization-Vector' => bin2hex($iv), 'X-Authentication-Tag' => bin2hex($tag)], 'body' => bin2hex($body)];
    }

    public function testConnection(): void
    {
        $this->http()->post('/v1/checkouts', [
            'entityId' => $this->need('entity_id'), 'amount' => '1.00', 'currency' => 'SAR', 'paymentType' => 'DB',
        ])->throw();
    }
}
