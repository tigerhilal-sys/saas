<?php

namespace App\Models;

class Customer extends Base
{
    protected $casts = ['phone' => 'encrypted'];
}
