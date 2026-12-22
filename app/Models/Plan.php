<?php

namespace App\Models;

class Plan extends Base
{
    protected $casts = ['features' => 'array', 'is_active' => 'boolean'];

    public function price(string $period): int
    {
        return $period === 'yearly' ? $this->price_yearly : $this->price_monthly;
    }
}
