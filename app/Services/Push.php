<?php

namespace App\Services;

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class Push
{
    public static function configured(): bool
    {
        return config('hader.vapid.public') && config('hader.vapid.private');
    }

    /** لا نرسل إلا لخدمات الدفع المعروفة؛ العنوان يأتي من متصفح مجهول. */
    public static function allowedEndpoint(string $url): bool
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || isset($p['user']) || (isset($p['port']) && $p['port'] !== 443)) {
            return false;
        }
        $host = strtolower($p['host'] ?? '');
        foreach (config('hader.push_hosts') as $allowed) {
            if (str_starts_with($allowed, '.') ? str_ends_with($host, $allowed) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  iterable<object>  $subs
     * @return array{sent:int,expired:list<int>,error:?string}
     */
    public function send(iterable $subs, array $payload): array
    {
        $web = new WebPush(['VAPID' => [
            'subject' => config('hader.vapid.subject'),
            'publicKey' => config('hader.vapid.public'),
            'privateKey' => config('hader.vapid.private'),
        ]], ['TTL' => 900, 'urgency' => 'high'], new \GuzzleHttp\Client(['timeout' => 15]));

        $sent = 0;
        $expired = [];
        $error = null;
        foreach ($subs as $s) {
            $report = $web->sendOneNotification(Subscription::create([
                'endpoint' => $s->endpoint, 'publicKey' => $s->public_key, 'authToken' => $s->auth_token, 'contentEncoding' => 'aes128gcm',
            ]), json_encode($payload, JSON_UNESCAPED_UNICODE));
            if ($report->isSuccess()) {
                $sent++;
            } else {
                $error = $report->getReason();
                if ($report->isSubscriptionExpired()) {
                    $expired[] = $s->id;
                }
            }
        }

        return compact('sent', 'expired', 'error');
    }
}
