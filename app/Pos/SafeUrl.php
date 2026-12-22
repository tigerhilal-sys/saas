<?php

namespace App\Pos;

/** عناوين يكتبها المستخدم: https فقط، وإلى عناوين عامة، مع تثبيت العنوان المحلول (منع SSRF وDNS rebinding). */
final class SafeUrl
{
    /** @return array{url:string, curl:array} */
    public static function check(string $url): array
    {
        $p = parse_url(rtrim(trim($url), '/'));
        if (($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['query']) || isset($p['fragment'])) {
            throw new \InvalidArgumentException('العنوان يجب أن يكون https:// دون بيانات دخول أو معاملات.');
        }
        $host = $p['host'];
        $port = $p['port'] ?? 443;
        if (! in_array($port, [443, 8069, 8443], true)) {
            throw new \InvalidArgumentException('المنفذ غير مسموح.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! $ips) {
            throw new \InvalidArgumentException('تعذر العثور على الخادم.');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \InvalidArgumentException('لا يُسمح بعناوين الشبكات الداخلية.');
            }
        }

        return [
            'url' => rtrim($url, '/'),
            'curl' => ['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ips[0]}"]]],
        ];
    }
}
