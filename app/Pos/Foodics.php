<?php

namespace App\Pos;

class Foodics extends PendingVendor
{
    public static function label(): string
    {
        return 'Foodics';
    }

    public static function notes(): string
    {
        return 'بانتظار اعتماد المطور: يلزم طلب تطبيق وبيئة Sandbox من Foodics (OAuth وصلاحيات قراءة الطلبات وWebhook).';
    }
}
