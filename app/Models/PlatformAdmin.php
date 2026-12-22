<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class PlatformAdmin extends Authenticatable
{
    protected $connection = 'platform';

    protected $guarded = ['id'];

    protected $hidden = ['password', 'totp_secret'];

    protected $casts = ['password' => 'hashed', 'totp_secret' => 'encrypted', 'is_active' => 'boolean'];

    public function getRememberTokenName()
    {
        return '';
    }
}
