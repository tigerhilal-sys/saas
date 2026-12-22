<?php

namespace App\Models;

class Payment extends Base
{
    protected $casts = ['paid_at' => 'datetime', 'auto_renew' => 'boolean', 'vat_rate' => 'float'];
}
