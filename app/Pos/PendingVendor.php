<?php

namespace App\Pos;

use App\Models\PosConnection;

/** مزود لم يُنفَّذ تكامله: يُعرض بمتطلباته ولا يمكن ربطه. */
abstract class PendingVendor extends Connector
{
    public const AVAILABILITY = 'pending_vendor';

    public function testConnection(PosConnection $c): string
    {
        throw new \RuntimeException('التكامل غير متاح بعد.');
    }
}
