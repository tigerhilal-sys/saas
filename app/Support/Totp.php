<?php

namespace App\Support;

/** RFC 6238 (SHA1, 6 أرقام، 30 ثانية). */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(): string
    {
        $s = '';
        foreach (str_split(random_bytes(32)) as $b) {
            $s .= self::ALPHABET[ord($b) % 32];
        }

        return $s;
    }

    public static function code(string $secret, int $step): string
    {
        $bits = '';
        foreach (str_split($secret) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $key .= chr(bindec($byte));
            }
        }
        $h = hash_hmac('sha1', pack('J', $step), $key, true);
        $o = ord($h[19]) & 0x0F;
        $n = unpack('N', substr($h, $o, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** يعيد رقم الخطوة المطابقة، أو null. $after يمنع إعادة استخدام الرمز. */
    public static function verify(string $secret, string $code, ?int $after = null): ?int
    {
        $now = intdiv(now()->getTimestamp(), 30);
        foreach ([$now - 1, $now, $now + 1] as $step) {
            if (($after === null || $step > $after) && hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }
}
