<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support\Version;

/**
 * The `requires` constraint grammar of TN CMS extension manifests, evaluated
 * with {@see SemanticVersion} precedence.
 *
 * This is the grammar the ecosystem already uses: plugin manifests declare
 * "^1.0" (the documented example) and ">=1.0.0-beta.7.1.39", and the update
 * authority validates `requires.*` with the same Composer-style subset at
 * package intake. Anything outside it is rejected (fail closed):
 *
 *   constraint := group ( "||" group )*
 *   group      := term ( (" " | ",") term )*            (all terms must match)
 *   term       := "*" | op version | "^" partial | "~" partial | partial ".*" | partial
 *   op         := ">=" | "<=" | ">" | "<" | "=" | "!="
 *   partial    := MAJOR[.MINOR[.PATCH[-PRE]]]           (optional leading "v")
 *
 * Semantics:
 * - An explicit operator compares full versions exactly, so ">=1.0.0" does NOT
 *   match "1.0.0-beta.7.1.41" (a pre-release precedes its release). A partial
 *   bound is padded with zeros: ">=8.3" == ">=8.3.0".
 * - "^", "~", "X.*" and a bare partial are ranges that include the
 *   pre-releases of their lower bound line: "^1.0" == ">=1.0.0-0 <2.0.0-0",
 *   which is why the documented "^1.0" matches Core "1.0.0-beta.7.1.41".
 *   "^0.5" == ">=0.5.0-0 <0.6.0-0"; "~1.2" < 2.0; "~1.2.3" < 1.3.
 * - A full bare version ("1.4.2") is an exact match.
 * - An empty constraint or "*" means "any version".
 */
final class VersionConstraint
{
    private const MAX_LENGTH = 120;

    /** @param  list<list<array{0: string, 1: SemanticVersion}>>  $groups */
    private function __construct(
        private readonly string $raw,
        private readonly array $groups,
    ) {}

    /** @throws InvalidVersionConstraint */
    public static function parse(string $constraint): self
    {
        $raw = trim($constraint);

        if ($raw === '' || $raw === '*') {
            return new self($raw, []);
        }

        if (strlen($raw) > self::MAX_LENGTH) {
            throw InvalidVersionConstraint::for($raw, 'too long');
        }

        $groups = [];

        foreach (preg_split('/\s*\|\|\s*/', $raw) ?: [] as $groupRaw) {
            $terms = preg_split('/[\s,]+/', trim($groupRaw), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($terms === []) {
                throw InvalidVersionConstraint::for($raw, 'empty alternative');
            }

            $group = [];
            foreach ($terms as $term) {
                array_push($group, ...self::expandTerm($term, $raw));
            }
            $groups[] = $group;
        }

        return new self($raw, $groups);
    }

    public function allows(SemanticVersion $version): bool
    {
        if ($this->groups === []) {
            return true;
        }

        foreach ($this->groups as $group) {
            $matches = true;

            foreach ($group as [$operator, $bound]) {
                if (! self::compare($version, $operator, $bound)) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    public function isAny(): bool
    {
        return $this->groups === [];
    }

    public function raw(): string
    {
        return $this->raw;
    }

    /** @return list<array{0: string, 1: SemanticVersion}> */
    private static function expandTerm(string $term, string $raw): array
    {
        if ($term === '*') {
            return [];
        }

        if (preg_match('/^(>=|<=|!=|>|<|=)(.+)$/', $term, $m) === 1) {
            return [[$m[1], self::fullVersion($m[2], $raw)]];
        }

        if ($term[0] === '^' || $term[0] === '~') {
            [$major, $minor, $patch, $parts, $pre] = self::partial(substr($term, 1), $raw);
            $lower = $pre !== null ? SemanticVersion::parse("$major.$minor.$patch-$pre") : SemanticVersion::floor($major, $minor, $patch);

            $upper = $term[0] === '^'
                ? match (true) {
                    $major > 0 => SemanticVersion::floor($major + 1, 0, 0),
                    $parts < 2 => SemanticVersion::floor(1, 0, 0),
                    $minor > 0 => SemanticVersion::floor(0, $minor + 1, 0),
                    $parts < 3 => SemanticVersion::floor(0, 1, 0),
                    default => SemanticVersion::floor(0, 0, $patch + 1),
                }
            : ($parts <= 2 ? SemanticVersion::floor($major + 1, 0, 0) : SemanticVersion::floor($major, $minor + 1, 0));

            return [['>=', $lower], ['<', $upper]];
        }

        if (str_ends_with($term, '.*')) {
            [$major, $minor, , $parts] = self::partial(substr($term, 0, -2), $raw);

            return self::range($major, $minor, $parts);
        }

        $exact = SemanticVersion::tryParse($term);
        if ($exact !== null) {
            return [['=', $exact]];
        }

        [$major, $minor, , $parts] = self::partial($term, $raw);

        return self::range($major, $minor, $parts);
    }

    /** @return list<array{0: string, 1: SemanticVersion}> */
    private static function range(int $major, int $minor, int $parts): array
    {
        return $parts === 1
            ? [['>=', SemanticVersion::floor($major, 0, 0)], ['<', SemanticVersion::floor($major + 1, 0, 0)]]
            : [['>=', SemanticVersion::floor($major, $minor, 0)], ['<', SemanticVersion::floor($major, $minor + 1, 0)]];
    }

    private static function fullVersion(string $value, string $raw): SemanticVersion
    {
        $version = SemanticVersion::tryParse($value);
        if ($version !== null) {
            return $version;
        }

        [$major, $minor, $patch, , $pre] = self::partial($value, $raw);

        return SemanticVersion::parse("$major.$minor.$patch".($pre !== null ? "-$pre" : ''));
    }

    /** @return array{0: int, 1: int, 2: int, 3: int, 4: ?string} */
    private static function partial(string $value, string $raw): array
    {
        if (preg_match('/^v?(0|[1-9]\d{0,8})(?:\.(0|[1-9]\d{0,8}))?(?:\.(0|[1-9]\d{0,8}))?(?:-([0-9A-Za-z.-]+))?$/', $value, $m) !== 1) {
            throw InvalidVersionConstraint::for($raw);
        }

        $parts = 1 + (($m[2] ?? '') !== '' ? 1 : 0) + (($m[3] ?? '') !== '' ? 1 : 0);
        $pre = ($m[4] ?? '') !== '' ? $m[4] : null;

        if ($pre !== null && $parts !== 3) {
            throw InvalidVersionConstraint::for($raw, 'a pre-release needs MAJOR.MINOR.PATCH');
        }

        return [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0), $parts, $pre];
    }

    private static function compare(SemanticVersion $version, string $operator, SemanticVersion $bound): bool
    {
        $cmp = $version->compare($bound);

        return match ($operator) {
            '>=' => $cmp >= 0,
            '<=' => $cmp <= 0,
            '>' => $cmp > 0,
            '<' => $cmp < 0,
            '=' => $cmp === 0,
            '!=' => $cmp !== 0,
        };
    }
}
