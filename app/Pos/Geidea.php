<?php

namespace App\Pos;

class Geidea extends PendingVendor
{
    public static function label(): string
    {
        return 'Geidea';
    }

    public static function notes(): string
    {
        return 'لم يتأكد وجود واجهة عامة لطلبات نقاط البيع (المعروف واجهات الدفع). يلزم تواصل مع Geidea.';
    }
}
