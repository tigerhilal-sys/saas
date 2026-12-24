<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * عين (payment.aeen.sa): أمر دفع بصفحة مستضافة، ثم تحقق خادم-لخادم.
 * مبني على توثيق OpenAPI «dashboard_AeenPayment v1» ولم يُجرَّب مع الخدمة الحقيقية. التوثيق لا يذكر:
 * - قيم حالة الدفع: لا يُفعَّل إلا بحالة paid، وغيرها مع تاريخ دفع يذهب للمراجعة اليدوية.
 * - صيغة إشعار Webhook وتوقيعه: كل إشعار وارد مرفوض، والتأكيد بالاستعلام (رابط الرجوع ومهمة المطابقة).
 * - هل المعرّف المقبول في التحقق هو معرّف الأمر: إن رُفض نبحث عن الفاتورة برقمنا المرجعي.
 */
class Aeen extends Gateway
{
    private const BASE = 'https://payment.aeen.sa/api/v1';

    public static function label(): string
    {
        return 'عين (Aeen)';
    }

    public static function fields(): array
    {
        return ['api_token' => 'API Token', 'client_id' => 'Client ID (apc_…)'];
    }

    public static function supportsWebhook(): bool
    {
        return false;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::BASE)->withToken($this->need('api_token'))->acceptJson()->timeout(20);
    }

    public function create(Payment $payment, array $buyer, string $returnUrl, string $webhookUrl): array
    {
        $r = $this->http()->post('/aeen-payment/orders', [
            'client_id' => $this->need('client_id'),
            'amount' => (float) self::decimal($payment->total),
            'customer_name' => $buyer['name'],
            'customer_phone_country_code' => '+966',
            'customer_phone_number' => substr((string) $buyer['phone'], 4),
            'customer_email' => $buyer['email'],
            'external_reference' => $payment->reference,
            'item_name' => 'HADER CALL '.$payment->reference,
            'callback_url' => $returnUrl,
            'locale' => 'ar',
        ])->throw()->json();

        $data = self::first($r);
        $order = (array) ($data['order'] ?? []);
        $id = (string) (($order['reference'] ?? null) ?: ($order['uuid'] ?? null) ?: ($order['id'] ?? ''));
        $url = (string) ($data['checkout_url'] ?? '');
        if ($id === '' || ! str_starts_with($url, 'https://')) {
            throw new GatewayException('رد عين لا يحوي رقم الأمر ورابط الدفع.');
        }

        return ['id' => $id, 'url' => $url];
    }

    public function fetch(Payment $payment): Result
    {
        $response = $this->verify((string) $payment->gateway_payment_id);
        if (in_array($response->status(), [404, 422], true) && ($found = $this->findInvoice($payment->reference))) {
            $response = $this->verify($found);
        }
        $invoice = self::first($response->throw()->json());

        $state = strtolower((string) ($invoice['status'] ?? ''));
        $testEnvironment = preg_match('/sandbox|test/i', (string) ($invoice['environment'] ?? '')) === 1;
        [$status, $reason] = match (true) {
            (float) ($invoice['refunded_amount'] ?? 0) > 0 => ['review', 'عملية عليها استرداد'],
            $state === 'paid' && $this->mode === 'production' && $testEnvironment => ['review', 'دفعة تجريبية والبوابة على وضع Production'],
            $state === 'paid' => ['paid', null],
            in_array($state, ['failed', 'expired', 'cancelled', 'canceled', 'declined'], true) => ['failed', $state],
            ! empty($invoice['paid_at']) => ['review', 'حالة غير معروفة من عين: '.mb_substr($state, 0, 40)],
            default => ['pending', $state],
        };

        return new Result($status, self::toHalalas($invoice['amount'] ?? 0), (string) ($invoice['currency'] ?? ''),
            $invoice['external_reference'] ?? null, $reason);
    }

    private function verify(string $id): \Illuminate\Http\Client\Response
    {
        return $this->http()->post('/aeen-payment/invoices/verify', ['payment_id' => $id, 'client_id' => $this->need('client_id')]);
    }

    /** يحتاج صلاحية view على المفتاح؛ يطابق رقمنا المرجعي حرفيًا. */
    private function findInvoice(string $reference): ?string
    {
        $rows = (array) $this->http()->get('/modules/aeen-payment/invoices', ['q' => $reference])->throw()->json('data');
        foreach ($rows as $row) {
            if (($row['external_reference'] ?? null) === $reference) {
                return (string) ($row['uuid'] ?? $row['reference'] ?? '') ?: null;
            }
        }

        return null;
    }

    /** التوثيق يصف data قائمةً؛ نقبل الكائن المفرد أيضًا. */
    private static function first(mixed $body): array
    {
        $data = (array) (((array) $body)['data'] ?? []);

        return array_is_list($data) ? (array) ($data[0] ?? []) : $data;
    }

    public function webhook(Request $request): array
    {
        throw new InvalidSignature;
    }

    public function sampleWebhook(): array
    {
        throw new GatewayException('توثيق عين لا يصف الإشعارات؛ التأكيد يتم بالاستعلام.');
    }

    /** يتحقق من صحة المفتاح فقط، لا من Client ID ولا من صلاحياته. */
    public function testConnection(): void
    {
        $this->need('client_id');
        $this->http()->get('/profile')->throw();
    }
}
