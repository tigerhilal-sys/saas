<?php

namespace App\Models;

class Tenant extends Base
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'settings' => 'array', 'verified_at' => 'datetime', 'trial_starts_at' => 'datetime',
        'trial_ends_at' => 'datetime', 'terms_accepted_at' => 'datetime', 'onboarded_at' => 'datetime',
    ];

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }
}
