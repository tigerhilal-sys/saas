<?php

namespace App\Models;

class Payment extends Base
{
    // القيمة الافتراضية في النموذج أيضًا: التسوية تقارن العملة على الكائن المُنشأ قبل إعادة قراءته.
    protected $attributes = ['currency' => 'SAR'];

    protected $casts = ['paid_at' => 'datetime', 'auto_renew' => 'boolean', 'vat_rate' => 'float'];
}
