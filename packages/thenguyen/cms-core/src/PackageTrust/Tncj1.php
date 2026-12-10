<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * TNCJ-1 canonical JSON (ADR-TRUST-1 D8), the signing input of every trust
 * document. Core's copy of the accepted Marketplace implementation: the
 * algorithm is identical by contract (one canonical form, not a second one) and
 * is proven against the Marketplace trust vectors and the published canonical-JSON fixture.
 * Core carries its own copy so that verification never depends on Marketplace
 * being installed.
 *
 * encode(): objects sorted by byte order at every depth, arrays keep order,
 * no whitespace, "/" and non-ASCII unescaped, control characters as \u00XX,
 * U+2028/U+2029 escaped. Identical to the published Marketplace canonical
 * form (docs/api/fixtures/tn-local/canonical-json.json); an empty PHP array
 * is written as [] exactly like that fixture.
 *
 * decodeStrict(): the parser for trust documents received as text. It
 * rejects what TNCJ-1 v1 leaves ambiguous: duplicate keys, floats or
 * exponents, integers outside ±(2^53-1), empty objects ({} and [] would
 * canonicalise alike), object keys that are not plain identifiers (PHP
 * turns "0","1" keys into a list), invalid UTF-8 and a BOM.
 */
final class Tncj1
{
    public const MAX_INT = 9007199254740991;

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    private const KEY = '/^[A-Za-z_][A-Za-z0-9_\-]{0,63}$/';

    public static function encode(mixed $value): string
    {
        return json_encode(self::normalise($value), self::FLAGS);
    }

    /** @return array<mixed> */
    public static function decodeStrict(string $json): array
    {
        if (str_starts_with($json, "\xEF\xBB\xBF") || ! mb_check_encoding($json, 'UTF-8')) {
            throw new TrustException('malformed_document', 'The document is not BOM-free UTF-8.');
        }
        $pos = 0;
        $value = self::parseValue($json, $pos, 0);
        self::skipWs($json, $pos);
        if ($pos !== strlen($json) || ! is_array($value)) {
            throw new TrustException('malformed_document', 'The document must be one JSON object or array.');
        }

        return $value;
    }

    private static function normalise(mixed $value): mixed
    {
        if (is_float($value)) {
            throw new TrustException('malformed_document', 'Floats are not allowed in signed payloads.');
        }
        if (is_int($value) && abs($value) > self::MAX_INT) {
            throw new TrustException('malformed_document', 'Integer outside ±(2^53-1).');
        }
        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            throw new TrustException('malformed_document', 'Strings must be UTF-8.');
        }
        if (is_object($value)) {
            throw new TrustException('malformed_document', 'Objects must be PHP arrays.');
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $k => $v) {
            $value[$k] = self::normalise($v);
        }

        return $value;
    }

    private static function parseValue(string $s, int &$pos, int $depth): mixed
    {
        if ($depth > 32) {
            throw new TrustException('malformed_document', 'Nesting too deep.');
        }
        self::skipWs($s, $pos);
        $c = $s[$pos] ?? '';

        return match (true) {
            $c === '{' => self::parseObject($s, $pos, $depth),
            $c === '[' => self::parseArray($s, $pos, $depth),
            $c === '"' => self::parseString($s, $pos),
            str_starts_with(substr($s, $pos, 4), 'true') => self::literal($pos, 4, true),
            str_starts_with(substr($s, $pos, 5), 'false') => self::literal($pos, 5, false),
            str_starts_with(substr($s, $pos, 4), 'null') => self::literal($pos, 4, null),
            default => self::parseNumber($s, $pos),
        };
    }

    private static function literal(int &$pos, int $len, mixed $value): mixed
    {
        $pos += $len;

        return $value;
    }

    /** @return array<string, mixed> */
    private static function parseObject(string $s, int &$pos, int $depth): array
    {
        $pos++;
        $out = [];
        self::skipWs($s, $pos);
        if (($s[$pos] ?? '') === '}') {
            throw new TrustException('malformed_document', 'Empty objects are not allowed in signed payloads.');
        }
        while (true) {
            self::skipWs($s, $pos);
            if (($s[$pos] ?? '') !== '"') {
                throw new TrustException('malformed_document', 'Object key expected.');
            }
            $key = self::parseString($s, $pos);
            if (preg_match(self::KEY, $key) !== 1) {
                throw new TrustException('malformed_document', 'Object keys must be plain identifiers.');
            }
            if (array_key_exists($key, $out)) {
                throw new TrustException('malformed_document', 'Duplicate object key.');
            }
            self::expect($s, $pos, ':');
            $out[$key] = self::parseValue($s, $pos, $depth + 1);
            self::skipWs($s, $pos);
            $c = $s[$pos++] ?? '';
            if ($c === '}') {
                return $out;
            }
            if ($c !== ',') {
                throw new TrustException('malformed_document', 'Expected , or }.');
            }
        }
    }

    /** @return list<mixed> */
    private static function parseArray(string $s, int &$pos, int $depth): array
    {
        $pos++;
        $out = [];
        self::skipWs($s, $pos);
        if (($s[$pos] ?? '') === ']') {
            $pos++;

            return $out;
        }
        while (true) {
            $out[] = self::parseValue($s, $pos, $depth + 1);
            self::skipWs($s, $pos);
            $c = $s[$pos++] ?? '';
            if ($c === ']') {
                return $out;
            }
            if ($c !== ',') {
                throw new TrustException('malformed_document', 'Expected , or ].');
            }
        }
    }

    private static function parseString(string $s, int &$pos): string
    {
        if (preg_match('/"(?:[^"\\\\\x00-\x1f]|\\\\["\\\\\/bfnrt]|\\\\u[0-9a-fA-F]{4})*"/A', $s, $m, 0, $pos) !== 1) {
            throw new TrustException('malformed_document', 'Invalid string.');
        }
        $pos += strlen($m[0]);
        try {
            $value = json_decode($m[0], false, 2, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE);
        } catch (\JsonException) {
            // e.g. a lone UTF-16 surrogate escape: reject as a document error, never an uncaught exception
            throw new TrustException('malformed_document', 'Invalid string.');
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw new TrustException('malformed_document', 'Invalid string.');
        }

        return $value;
    }

    private static function parseNumber(string $s, int &$pos): int
    {
        if (preg_match('/-?(?:0|[1-9][0-9]*)(?![0-9.eE])/A', $s, $m, 0, $pos) !== 1) {
            throw new TrustException('malformed_document', 'Only integers are allowed (no floats, exponents or bare tokens).');
        }
        $pos += strlen($m[0]);
        if (strlen(ltrim($m[0], '-')) > 16 || abs((int) $m[0]) > self::MAX_INT) {
            throw new TrustException('malformed_document', 'Integer outside ±(2^53-1).');
        }

        return (int) $m[0];
    }

    private static function expect(string $s, int &$pos, string $char): void
    {
        self::skipWs($s, $pos);
        if (($s[$pos] ?? '') !== $char) {
            throw new TrustException('malformed_document', "Expected $char.");
        }
        $pos++;
    }

    private static function skipWs(string $s, int &$pos): void
    {
        $pos += strspn($s, " \t\r\n", $pos);
    }
}
