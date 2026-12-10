<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TheNguyen\CMS\Support\Version\InvalidVersionConstraint;
use TheNguyen\CMS\Support\Version\SemanticVersion;
use TheNguyen\CMS\Support\Version\VersionConstraint;

/**
 * The `requires` constraint grammar.
 *
 * Parity target: the ecosystem grammar already used by plugin manifests
 * ("^1.0", ">=1.0.0-beta.7.1.39") and validated by the update authority at
 * package intake, evaluated with SemVer 2.0.0 precedence. Core's own
 * pre-release versions ("1.0.0-beta.7.1.41") are valid SemVer.
 */
final class VersionConstraintTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function vectors(): array
    {
        return [
            // Core's own versions: numeric pre-release identifiers compare numerically.
            'core floor met' => ['>=1.0.0-beta.7.1.39', '1.0.0-beta.7.1.41', true],
            'core floor numeric (41 > 9)' => ['>=1.0.0-beta.7.1.9', '1.0.0-beta.7.1.41', true],
            'core floor unmet' => ['>=1.0.0-beta.7.1.42', '1.0.0-beta.7.1.41', false],
            'documented caret includes core prerelease' => ['^1.0', '1.0.0-beta.7.1.41', true],
            'caret excludes next major' => ['^1.0', '2.0.0', false],
            'caret future major' => ['^99.0', '1.0.0-beta.7.1.41', false],
            // Explicit operators compare full versions: a prerelease precedes its release.
            'explicit >= excludes prerelease of bound' => ['>=1.0.0', '1.0.0-beta.7.1.41', false],
            'partial bound on explicit op' => ['>=8.3', '8.3.30', true],
            'php too old' => ['>=8.3', '8.2.29', false],
            'less than' => ['<2.0', '1.9.9', true],
            'not equal' => ['!=1.4.2', '1.4.2', false],
            'exact bare' => ['1.4.2', '1.4.2', true],
            'exact =' => ['=1.4.3', '1.4.2', false],
            'bare partial is a range' => ['1.4', '1.4.9', true],
            'bare partial upper' => ['1.4', '1.5.0', false],
            'tilde minor' => ['~1.2', '1.9.0', true],
            'tilde minor upper' => ['~1.2', '2.0.0', false],
            'tilde patch' => ['~1.2.3', '1.2.9', true],
            'tilde patch upper' => ['~1.2.3', '1.3.0', false],
            'caret zero minor' => ['^0.5', '0.5.7', true],
            'caret zero minor upper' => ['^0.5', '0.6.0', false],
            'caret zero minor too old' => ['^0.5', '0.4.0', false],
            'wildcard' => ['1.*', '1.99.0', true],
            'wildcard upper' => ['1.*', '2.0.0', false],
            'star' => ['*', '0.0.1', true],
            'empty means any' => ['', '0.0.1', true],
            'and (space)' => ['>=2.0 <3.0', '2.1.0', true],
            'and (comma)' => ['>=2.0,<3.0', '3.0.0', false],
            'or' => ['^1.0 || ^3.0', '3.1.0', true],
            'or none' => ['^1.0 || ^3.0', '2.1.0', false],
            'v prefix' => ['>=v1.0.0', '1.0.0', true],
            'build metadata ignored' => ['=1.0.0', '1.0.0+build.5', true],
        ];
    }

    #[DataProvider('vectors')]
    public function test_constraint_vectors(string $constraint, string $version, bool $expected): void
    {
        $this->assertSame($expected, VersionConstraint::parse($constraint)->allows(SemanticVersion::parse($version)));
    }

    /** @return array<string, array{0: string}> */
    public static function invalid(): array
    {
        return [
            'ruby pessimistic' => ['~>1.0'],
            'word' => ['latest'],
            'double op' => ['>>1'],
            'trailing junk' => ['>=1.0.0 foo'],
            'empty group' => ['^1.0 ||'],
            'leading zero' => ['>=01.0'],
            'prerelease on partial' => ['^1.0-beta'],
            'too long' => [str_repeat('1', 121)],
            'hyphen range' => ['1.0 - 2.0'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_unsupported_or_malformed_constraints_fail_closed(string $constraint): void
    {
        $this->expectException(InvalidVersionConstraint::class);
        VersionConstraint::parse($constraint);
    }

    public function test_semver_precedence(): void
    {
        $order = ['1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta', '1.0.0-beta', '1.0.0-beta.2', '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0'];

        for ($i = 1; $i < count($order); $i++) {
            $this->assertSame(-1, SemanticVersion::parse($order[$i - 1])->compare(SemanticVersion::parse($order[$i])), $order[$i]);
        }
    }

    public function test_non_semver_versions_are_not_parseable(): void
    {
        $this->assertNull(SemanticVersion::tryParse('1.0'));
        $this->assertNull(SemanticVersion::tryParse('dev-main'));
        $this->assertNotNull(SemanticVersion::tryParse('1.0.0-beta.7.1.41'));
    }
}
