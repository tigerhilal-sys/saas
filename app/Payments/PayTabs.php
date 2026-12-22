<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * PayTabs Hosted Payment Page (السعودية). العنوان والحقول وتوقيع IPN
 * (HMAC-SHA256 للمحتوى الخام بمفتاح الخادم) من حزمة paytabscom/laravel_paytabs الرسمية 1.10.0.
 */
class PayTabs extends Gateway
{
    public static function label(): string
    {
        return 'PayTabs';
    }

    public static function fields(): array
    {
        return ['profile_id' => 'Profile ID', 'server_key' => 'Server Key'];
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl('https://secure.paytabs.sa')->withHeaders(['authorization' => $this->need('server_key')])
            ->acceptJson()->timeout(20);
    }

    public function create(Payment $payment, array $buyer, string $returnUrl, string $webhookUrl): array
    {
        $r = $this->http()->post('/payment/request', [
            'profile_id' => (int) $this->need('profile_id'), 'tran_type' => 'sale', 'tran_class' => 'ecom',
            'cart_id' => $payment->reference, 'cart_currency' => $payment->currency,
            'cart_amount' => (float) self::decimal($payment->total),
            'cart_description' => 'HADER CALL '.$payment->reference,
            'return' => $returnUrl, 'callback' => $webhookUrl, 'paypage_lang' => 'ar', 'hide_shipping' => true,
        ])->throw()->json();
        if (empty($r['redirect_url'])) {
            throw new GatewayException($r['message'] ?? 'PayTabs لم تُرجع رابط دفع.');
        }

        return ['id' => $r['tran_ref'], 'url' => $r['redirect_url']];
    }

    public function fetch(Payment $payment): Result
    {
        $r = $this->http()->post('/payment/query', [
            'profile_id' => (int) $this->need('profile_id'), 'tran_ref' => $payment->gateway_payment_id,
        ])->throw()->json();
        $code = $r['payment_result']['response_status'] ?? '';
        $status = match ($code) {
            'A' => 'paid', 'D', 'E', 'V', 'X' => 'failed', default => 'pending',
        };

        return new Result($status, self::toHalalas($r['cart_amount'] ?? 0), $r['cart_currency'] ?? '', $r['cart_id'] ?? null, $r['payment_result']['response_message'] ?? null);
    }

    public function webhook(Request $request): array
    {
        $expected = hash_hmac('sha256', $request->getContent(), $this->need('server_key'));
        if (! hash_equals($expected, (string) $request->header('signature'))) {
            throw new InvalidSignature;
        }
        $d = $request->json()->all();

        return [
            'event' => ($d['tran_ref'] ?? '').':'.($d['payment_result']['response_status'] ?? ''),
            'reference' => $d['cart_id'] ?? null, 'gateway_id' => $d['tran_ref'] ?? null,
        ];
    }

    public function sampleWebhook(): array
    {
        $body = json_encode(['tran_ref' => 'TEST'.uniqid()]);

        return ['headers' => ['signature' => hash_hmac('sha256', $body, $this->need('server_key'))], 'body' => $body];
    }

    public function testConnection(): void
    {
        // استعلام عن مرجع غير موجود: الاعتماد الخاطئ يعيد 401/403، والصحيح يعيد خطأ "غير موجود".
        $r = $this->http()->post('/payment/query', ['profile_id' => (int) $this->need('profile_id'), 'tran_ref' => 'TST0000000000000']);
        if (in_array($r->status(), [401, 403], true) || str_contains(strtolower((string) $r->json('message')), 'authenti')) {
            throw new GatewayException('رفضت PayTabs بيانات الاعتماد.');
        }
    }
}
