<?php

declare(strict_types=1);

namespace Plugins\TwofaFixture;

/** RFC 6238 TOTP: HMAC-SHA1, 30-second steps, 6 digits, RFC 4648 base32 secrets. */
final class Totp
{
    public static function code(string $base32Secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($base32Secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** The matching step within one step of drift, or null. */
    public static function verify(string $base32Secret, string $code, int $now): ?int
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        $current = intdiv($now, 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            if (hash_equals(self::code($base32Secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    private static function base32Decode(string $s): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(strtoupper(rtrim($s, '='))) as $char) {
            $i = strpos($alphabet, $char);
            if ($i === false) {
                throw new \InvalidArgumentException('Invalid base32 secret.');
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }

        return implode('', array_map(static fn (string $byte): string => chr((int) bindec($byte)), array_filter(str_split($bits, 8), static fn (string $b): bool => strlen($b) === 8)));
    }
}
