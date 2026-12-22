<?php

namespace App\Pos;

use App\Models\PosConnection;

/** نظامك يستدعي واجهة حاضر نداء REST بمفتاح خاص بالاتصال. */
class CustomApi extends Connector
{
    public static function label(): string
    {
        return 'Custom POS API';
    }

    public static function notes(): string
    {
        return 'يعمل الآن. يرسل نظام الكاشير الطلبات إلى واجهة REST بمفتاح API (انظر توثيق API).';
    }

    public function testConnection(PosConnection $c): string
    {
        return $c->last_success_at
            ? 'آخر طلب وصل: '.dt($c->last_success_at)
            : throw new \RuntimeException('لم يصل أي طلب بعد. أرسل طلبًا تجريبيًا من نظام الكاشير.');
    }
}
