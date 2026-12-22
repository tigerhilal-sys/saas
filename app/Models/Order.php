<?php

namespace App\Models;

class Order extends Base
{
    protected $casts = [
        'items' => 'array', 'received_at' => 'datetime', 'preparing_at' => 'datetime', 'ready_at' => 'datetime',
        'called_at' => 'datetime', 'last_called_at' => 'datetime', 'delivered_at' => 'datetime', 'cancelled_at' => 'datetime',
    ];

    /** رمز التتبع مشتق من المعرّف، فلا يُخزن نصه؛ القاعدة تحفظ بصمته فقط. */
    public function trackingToken(): string
    {
        return rtrim(strtr(base64_encode(substr(hex2bin(hmac('track:'.$this->id.':'.$this->tenant_id)), 0, 18)), '+/', '-_'), '=');
    }

    public function trackingUrl(): string
    {
        return route('track', $this->trackingToken());
    }
}
