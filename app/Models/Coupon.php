<?php

namespace App\Models;

class Coupon extends Base
{
    protected $casts = ['auto_apply' => 'boolean', 'is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
}
