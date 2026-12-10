<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support\Version;

/**
 * Immutable Semantic Versioning 2.0.0 value with spec-exact precedence
 * (semver.org §11). Never compares lexicographically.
 *
 * An optional leading "v" is accepted; build metadata is kept but ignored for
 * precedence. TN CMS Core versions such as "1.0.0-beta.7.1.41" are valid SemVer
 * (pre-release identifiers beta, 7, 1, 41 — numeric ones compare numerically).
 */
final class SemanticVersion
{
    private const PATTERN = '/^v?(0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})'
        .'(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?'
        .'(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/';

    /** @param  list<string>  $prerelease */
    private function __construct(
        public readonly int $major,
        public readonly int $minor,
        public readonly int $patch,
        public readonly array $prerelease,
        public readonly ?string $build,
    ) {}

    /** @throws InvalidVersionConstraint */
    public static function parse(string $version): self
    {
        $version = trim($version);

        if ($version === '' || strlen($version) > 64 || preg_match(self::PATTERN, $version, $m) !== 1) {
            throw InvalidVersionConstraint::for($version, 'not a semantic version');
        }

        $pre = isset($m[4]) && $m[4] !== '' ? explode('.', $m[4]) : [];

        return new self((int) $m[1], (int) $m[2], (int) $m[3], $pre, isset($m[5]) && $m[5] !== '' ? $m[5] : null);
    }

    public static function tryParse(?string $version): ?self
    {
        if ($version === null) {
            return null;
        }

        try {
            return self::parse($version);
        } catch (InvalidVersionConstraint) {
            return null;
        }
    }

    /** The lowest version of a numeric core: "X.Y.Z-0". */
    public static function floor(int $major, int $minor, int $patch): self
    {
        return new self($major, $minor, $patch, ['0'], null);
    }

    /** -1, 0 or 1 by SemVer precedence. */
    public function compare(self $other): int
    {
        foreach (['major', 'minor', 'patch'] as $part) {
            if ($this->{$part} !== $other->{$part}) {
                return $this->{$part} <=> $other->{$part};
            }
        }

        if ($this->prerelease === [] || $other->prerelease === []) {
            // A version without a pre-release has the higher precedence.
            return ($this->prerelease === [] ? 1 : 0) - ($other->prerelease === [] ? 1 : 0);
        }

        $count = max(count($this->prerelease), count($other->prerelease));

        for ($i = 0; $i < $count; $i++) {
            $a = $this->prerelease[$i] ?? null;
            $b = $other->prerelease[$i] ?? null;

            if ($a === null || $b === null) {
                return $a === null ? -1 : 1; // fewer identifiers = lower precedence
            }

            $cmp = match (true) {
                ctype_digit($a) && ctype_digit($b) => (int) $a <=> (int) $b,
                ctype_digit($a) => -1, // numeric identifiers sort before alphanumeric
                ctype_digit($b) => 1,
                default => strcmp($a, $b) <=> 0,
            };

            if ($cmp !== 0) {
                return $cmp;
            }
        }

        return 0;
    }

    public function __toString(): string
    {
        return $this->major.'.'.$this->minor.'.'.$this->patch
            .($this->prerelease !== [] ? '-'.implode('.', $this->prerelease) : '')
            .($this->build !== null ? '+'.$this->build : '');
    }
}
