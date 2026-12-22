<?php

namespace App\Models;

class PaymentGateway extends Base
{
    protected $hidden = ['credentials_sandbox', 'credentials_production'];

    protected $casts = [
        'is_enabled' => 'boolean', 'is_default' => 'boolean', 'connection_ok' => 'boolean',
        'credentials_sandbox' => 'encrypted:array', 'credentials_production' => 'encrypted:array',
        'connection_checked_at' => 'datetime', 'last_success_at' => 'datetime',
        'last_error_at' => 'datetime', 'last_webhook_at' => 'datetime',
    ];

    public function credentials(): array
    {
        return $this->{'credentials_'.$this->mode} ?? [];
    }
}
