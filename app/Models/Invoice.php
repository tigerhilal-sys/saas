<?php

namespace App\Models;

class Invoice extends Base
{
    public $timestamps = false;

    protected $casts = [
        'seller' => 'array', 'buyer' => 'array', 'lines' => 'array', 'issued_at' => 'datetime',
        'is_tax_invoice' => 'boolean', 'vat_rate' => 'float',
    ];
}
