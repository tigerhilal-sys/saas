<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID as VapidKeys;

class Vapid extends Command
{
    protected $signature = 'hader:vapid';

    protected $description = 'توليد مفاتيح Web Push لإضافتها إلى .env';

    public function handle(): int
    {
        $keys = VapidKeys::createVapidKeys();
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);

        return self::SUCCESS;
    }
}
