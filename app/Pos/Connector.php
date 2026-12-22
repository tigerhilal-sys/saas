<?php

namespace App\Pos;

use App\Models\PosConnection;
use Illuminate\Http\Request;

/**
 * واجهة موحدة لكل أنظمة الكاشير. إضافة نظام = صنف جديد وسطر في Hub::CONNECTORS.
 */
abstract class Connector
{
    /** available: منفَّذ ويمكن ربطه. pending_vendor: لا يمكن ربطه قبل اعتماد المزود. */
    public const AVAILABILITY = 'available';

    abstract public static function label(): string;

    /** ما يلزم من المزود، وحالة التحقق من التكامل. */
    abstract public static function notes(): string;

    /** @return array<string,array{label:string,type?:string,required?:bool}> */
    public static function fields(): array
    {
        return [];
    }

    /** طريقة وصول الطلبات: push (المزود يرسل) أو poll (نستعلم). */
    public static function mode(): string
    {
        return 'push';
    }

    /** مفاتيح تطبيق مركزية يديرها مالك المنصة (ليست بيانات حساب المنشأة). @return array<string,string> */
    public static function appFields(): array
    {
        return [];
    }

    /** مصادقة المنشأة كما يعتمدها المزود. */
    public static function auth(): string
    {
        return 'مفتاح API من المزود';
    }

    /** هل يختبر testConnection المزود نفسه؟ false: الدليل الوحيد هو وصول طلب حقيقي. */
    public static function activeTest(): bool
    {
        return true;
    }

    public function polls(PosConnection $c): bool
    {
        return static::mode() === 'poll';
    }

    abstract public function testConnection(PosConnection $c): string;

    /** التحقق من أصالة الإشعار الوارد. */
    public function verify(Request $request, PosConnection $c): bool
    {
        return false;
    }

    public function dedupeKey(Request $request): string
    {
        return hash('sha256', $request->getContent());
    }

    /**
     * يحوّل حمولة خام إلى الطلبات الموحدة.
     *
     * @return list<NormalizedOrder>
     */
    public function parse(array $payload, PosConnection $c): array
    {
        return [];
    }

    /** @return array{orders: list<NormalizedOrder>, cursor: ?string} */
    public function poll(PosConnection $c): array
    {
        return ['orders' => [], 'cursor' => $c->cursor];
    }
}
