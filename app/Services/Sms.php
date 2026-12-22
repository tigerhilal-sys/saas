<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Sms
{
    public static function configured(): bool
    {
        return match (config('hader.sms.driver')) {
            'log' => ! app()->isProduction(),
            'taqnyat' => config('hader.sms.token') && config('hader.sms.sender'),
            default => false,
        };
    }

    /** يرمي استثناء عند الفشل. عقد Taqnyat لم يُقرأ من وثائقهم الرسمية ويلزم اختباره بحساب فعلي. */
    public function send(string $phone, string $text): void
    {
        if (config('hader.sms.driver') === 'log') {
            Log::info('sms', ['to' => substr($phone, 0, 6).'****', 'length' => mb_strlen($text)]);

            return;
        }
        Http::withToken(config('hader.sms.token'))->timeout(15)->post('https://api.taqnyat.sa/v1/messages', [
            'recipients' => [ltrim($phone, '+')], 'body' => $text, 'sender' => config('hader.sms.sender'),
        ])->throw();
    }
}
