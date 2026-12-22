<?php

namespace App\Models;

class PosConnection extends Base
{
    protected $hidden = ['credentials', 'api_key_hash'];

    protected $casts = [
        'credentials' => 'encrypted:array', 'settings' => 'array',
        'last_success_at' => 'datetime', 'last_error_at' => 'datetime',
    ];
}
