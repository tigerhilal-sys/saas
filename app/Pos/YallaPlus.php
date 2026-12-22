<?php

namespace App\Pos;

class YallaPlus extends PendingVendor
{
    public static function label(): string
    {
        return 'Yalla Plus';
    }

    public static function notes(): string
    {
        return 'لم نعثر على توثيق API منشور. يلزم الحصول على التوثيق وصلاحية وصول من المزود.';
    }
}
