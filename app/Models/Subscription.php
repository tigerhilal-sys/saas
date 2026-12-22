<?php

namespace App\Models;

class Subscription extends Base
{
    protected $hidden = ['card_token'];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'cancel_at_period_end' => 'boolean',
        'auto_renew' => 'boolean', 'auto_renew_consent_at' => 'datetime', 'card_token' => 'encrypted',
    ];
}
