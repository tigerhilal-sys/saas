<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Tap Charges API. المبالغ عشرية.
 * تنبيه: صيغة hashstring هنا من مصادر مجتمعية متعارضة ولم تُقرأ من وثائق Tap الرسمية.
 * التفعيل لا يعتمد عليها (نستعلم دائمًا من البوابة)، لكن يجب تأكيدها في Sandbox.
 */
class Tap extends Gateway
{
    public static function label(): string
    {
        return 'Tap Payments';
    }

    public static function fields(): array
    {
        return ['secret_key' => 'Secret Key'];
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl('https://api.tap.company/v2')->withToken($this->need('secret_key'))->acceptJson()->timeout(20);
    }

    public function create(Payment $payment, array $buyer, string $returnUrl, string $webhookUrl): array
    {
        $r = $this->http()->post('/charges', [
            'amount' => (float) self::decimal($payment->total), 'currency' => $payment->currency,
            'customer' => [
                'first_name' => $buyer['name'], 'email' => $buyer['email'],
                'phone' => ['country_code' => '966', 'number' => substr($buyer['phone'], 4)],
            ],
            'source' => ['id' => 'src_all'],
            'reference' => ['transaction' => $payment->reference, 'order' => $payment->reference],
            'metadata' => ['reference' => $payment->reference],
            'redirect' => ['url' => $returnUrl],
            'post' => ['url' => $webhookUrl],
        ])->throw()->json();

        return ['id' => $r['id'], 'url' => $r['transaction']['url']];
    }

    public function fetch(Payment $payment): Result
    {
        $r = $this->http()->get('/charges/'.rawurlencode($payment->gateway_payment_id))->throw()->json();
        $status = match ($r['status'] ?? '') {
            'CAPTURED' => 'paid',
            'ABANDONED', 'CANCELLED', 'FAILED', 'DECLINED', 'RESTRICTED', 'VOID', 'TIMEDOUT' => 'failed',
            default => 'pending',
        };

        return new Result($status, self::toHalalas($r['amount'] ?? 0), $r['currency'] ?? '', $r['reference']['order'] ?? null, $r['response']['message'] ?? null);
    }

    public function webhook(Request $request): array
    {
        $d = $request->json()->all();
        $string = 'x_id'.($d['id'] ?? '')
            .'x_amount'.number_format((float) ($d['amount'] ?? 0), 2, '.', '')
            .'x_currency'.($d['currency'] ?? '')
            .'x_gateway_reference'.($d['reference']['gateway'] ?? '')
            .'x_payment_reference'.($d['reference']['payment'] ?? '')
            .'x_status'.($d['status'] ?? '')
            .'x_created'.($d['transaction']['created'] ?? '');
        if (! hash_equals(hash_hmac('sha256', $string, $this->need('secret_key')), (string) $request->header('hashstring'))) {
            throw new InvalidSignature;
        }

        return ['event' => ($d['id'] ?? '').':'.($d['status'] ?? ''), 'reference' => $d['reference']['order'] ?? null, 'gateway_id' => $d['id'] ?? null];
    }

    public function sampleWebhook(): array
    {
        $id = 'chg_test_'.uniqid();
        $string = "x_id{$id}x_amount0.00x_currencyx_gateway_referencex_payment_referencex_statusTESTx_created";

        return ['headers' => ['hashstring' => hash_hmac('sha256', $string, $this->need('secret_key'))], 'body' => json_encode(['id' => $id, 'status' => 'TEST'])];
    }

    public function testConnection(): void
    {
        $this->http()->post('/charges/list', ['limit' => 1])->throw();
    }
}
