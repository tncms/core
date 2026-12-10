<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

/**
 * The account identity e-mail contract.
 *
 * Identity addresses are ASCII only. International domains are accepted in their
 * ASCII (punycode, `xn--`) form. For such an address the canonical identity is the
 * byte-wise ASCII lower-case form:
 *
 *     canonical(e) = strtolower(e)      (PHP >= 8.2: ASCII-only, locale-independent)
 *
 * which equals SQL `LOWER(email)` on SQLite, MySQL and MariaDB for ASCII input, so
 * the database-generated `users.email_canonical` column and this function always
 * agree. No trimming or other transformation is applied: an address with
 * surrounding whitespace is invalid, not normalized. Existing non-ASCII addresses
 * are never rewritten; they are reported by the upgrade preflight and block the
 * cutover until an operator changes them.
 */
final class CanonicalEmail
{
    public const MAX_LENGTH = 254;

    private const LOCAL = '/^[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~.-]{1,64}$/';

    private const LABEL = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

    public static function canonical(string $email): string
    {
        return strtolower($email);
    }

    public static function isAscii(string $email): bool
    {
        return preg_match('/^[\x20-\x7E]*$/', $email) === 1;
    }

    /**
     * Whether $email is an acceptable identity address for new or modified
     * accounts.
     */
    public static function isValidIdentity(string $email): bool
    {
        if ($email === '' || strlen($email) > self::MAX_LENGTH || ! self::isAscii($email)) {
            return false;
        }

        $parts = explode('@', $email);

        if (count($parts) !== 2) {
            return false;
        }

        [$local, $domain] = $parts;

        if (preg_match(self::LOCAL, $local) !== 1 || str_starts_with($local, '.') || str_ends_with($local, '.') || str_contains($local, '..')) {
            return false;
        }

        return preg_match('/^'.self::LABEL.'(?:\.'.self::LABEL.')+$/', $domain) === 1;
    }
}
