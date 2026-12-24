<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * إضافة بوابة جديدة = صنف واحد يطبّق هذه الواجهة وسطر في Gateways::DRIVERS.
 * محرك الاشتراكات لا يعرف أي تفصيل عن المزود.
 */
abstract class Gateway
{
    public function __construct(protected array $credentials, protected string $mode) {}

    abstract public static function label(): string;

    /** @return array<string,string> اسم الحقل => عنوانه */
    abstract public static function fields(): array;

    /** ينشئ صفحة دفع مستضافة. @return array{id: string, url: string} */
    abstract public function create(Payment $payment, array $buyer, string $returnUrl, string $webhookUrl): array;

    /** استعلام خادم-لخادم: المرجع الوحيد لنتيجة العملية. */
    abstract public function fetch(Payment $payment): Result;

    /**
     * يتحقق من أصالة الإشعار. يرمي InvalidSignature عند الفشل.
     *
     * @return array{event: string, reference: ?string, gateway_id: ?string}
     */
    abstract public function webhook(Request $request): array;

    abstract public function testConnection(): void;

    /** إشعار تجريبي موقّع بالإعدادات المحفوظة، بمرجع لا وجود له. @return array{headers: array, body: string} */
    abstract public function sampleWebhook(): array;

    /** بوابة لا تُرسل إشعارات موثقة تُؤكَّد دفعاتها بالاستعلام وحده. */
    public static function supportsWebhook(): bool
    {
        return true;
    }

    public function supportsRecurring(): bool
    {
        return false;
    }

    /** يخصم من بطاقة محفوظة بموافقة العميل. */
    public function charge(Payment $payment, string $token): array
    {
        throw new \LogicException('التجديد التلقائي غير مفعّل لهذه البوابة.');
    }

    protected function need(string $key): string
    {
        $v = $this->credentials[$key] ?? '';
        if ($v === '') {
            throw new GatewayException("لم تُضبط قيمة {$key} لوضع {$this->mode}.");
        }

        return $v;
    }

    protected static function toHalalas(mixed $decimal): int
    {
        return (int) round(((float) $decimal) * 100);
    }

    protected static function decimal(int $halalas): string
    {
        return number_format($halalas / 100, 2, '.', '');
    }
}
