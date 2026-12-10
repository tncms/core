<?php

declare(strict_types=1);

namespace Tests\Unit\PackageTrust;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TheNguyen\CMS\PackageTrust\AttestationVerifier;
use TheNguyen\CMS\PackageTrust\Kid;
use TheNguyen\CMS\PackageTrust\RootMetadata;
use TheNguyen\CMS\PackageTrust\Tncj1;
use TheNguyen\CMS\PackageTrust\TrustException;
use TheNguyen\CMS\PackageTrust\TrustState;

/**
 * Package trust interoperability gate: the Marketplace deterministic
 * vectors (docs/api/fixtures/trust/trust-vectors.json, sha256
 * e47101ba70c11cdc…) are consumed by Core code only — no Marketplace class is
 * loaded. Every case must yield exactly the expected result.
 *
 * Grant vectors (license-grant/v1) are out of package trust scope and are counted as
 * not applicable; Core does not verify grants.
 */
final class MarketplaceR6VectorInteropTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../Fixtures/PackageTrust/marketplace-r6/';

    /** After every vector document (latest issued_at 2026-11-18) and inside every validity window. */
    private const TRUSTED_NOW = '2026-11-18T12:00:00Z';

    private static ?array $doc = null;

    public static function vectors(): array
    {
        $out = [];
        foreach (self::doc()['cases'] as $case) {
            $out['V'.$case['id'].' '.$case['name']] = [$case];
        }

        return $out;
    }

    #[DataProvider('vectors')]
    public function test_core_reproduces_the_r6_verdict(array $case): void
    {
        if ($case['kind'] === 'grant') {
            $this->assertContains($case['id'], [9, 30], 'Only the two known grant vectors are C-4 scope.');
            $this->addToAssertionCount(1);

            return;
        }
        $this->assertSame($case['expected'], self::verdict($case), 'V'.$case['id'].' '.$case['name']);
    }

    public function test_vector_inventory_and_zero_mismatches(): void
    {
        $doc = self::doc();
        $this->assertSame('tncms.trust.test-vectors/v1', $doc['schema']);
        $this->assertSame('e47101ba70c11cdcfe9b619b6418a8b8e9c8ee5a48b8474cfc0f5d81ee75869f', hash_file('sha256', self::FIXTURES.'trust-vectors.json'));
        $applicable = 0;
        $mismatches = [];
        foreach ($doc['cases'] as $case) {
            if ($case['kind'] === 'grant') {
                continue;
            }
            $applicable++;
            $got = self::verdict($case);
            if ($got !== $case['expected']) {
                $mismatches[] = 'V'.$case['id'].': '.$got;
            }
        }
        $this->assertCount(37, $doc['cases']);
        $this->assertSame(35, $applicable);
        $this->assertSame([], $mismatches);
    }

    public function test_tncj1_matches_the_published_canonical_json_fixture(): void
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURES.'canonical-json.json'), true)['cases'];
        $this->assertNotEmpty($cases);
        foreach ($cases as $c) {
            $this->assertSame($c['canonical'], Tncj1::encode(json_decode($c['json'], true)), $c['name']);
        }
    }

    public function test_kid_rule_reproduces_every_published_test_key(): void
    {
        $keys = self::doc()['test_keys'];
        $this->assertCount(11, $keys);
        foreach ($keys as $name => $k) {
            $this->assertSame($k['kid'], Kid::ofBase64($k['public_key']), $name);
        }
    }

    /** Signed roots 2 and 3 of the vectors, walked from the vector bootstrap by Core. */
    public static function stateAt(int $sequence): TrustState
    {
        $state = TrustState::fromBootstrap(self::doc()['bootstrap']);
        foreach ([2, 3] as $s) {
            if ($s <= $sequence) {
                $state = $state->withRoot(self::doc()['roots'][(string) $s]);
            }
        }

        return $state;
    }

    public static function doc(): array
    {
        return self::$doc ??= json_decode((string) file_get_contents(self::FIXTURES.'trust-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function verdict(array $case): string
    {
        $in = $case['input'];
        $now = (int) strtotime(self::TRUSTED_NOW);
        try {
            return match ($case['kind']) {
                'bootstrap' => (TrustState::fromBootstrap($in['bootstrap']) instanceof TrustState) ? 'accepted' : 'rejected',
                'advance' => self::advance($in),
                'validate' => (static function () use ($in): string {
                    RootMetadata::validate($in['payload']);

                    return 'accepted';
                })(),
                'attestation' => self::attestation($in, $now),
                'feed' => self::stateAt($in['root'])->classifyFeed($in['body'], $in['header']),
                'revocations' => self::stateAt($in['root'])->withRevocations($in['envelope']) instanceof TrustState ? 'accepted' : 'rejected',
                'floor' => TrustState::sequenceVerdict($in['floor'], $in['floor_sha256'], $in['sequence'], $in['sha256']),
                'bundle' => self::bundle($in, $now),
            };
        } catch (TrustException $e) {
            return $e->reason;
        }
    }

    private static function advance(array $in): string
    {
        $from = $in['from'] === 'bootstrap' ? self::stateAt(1) : self::stateAt((int) $in['from']);
        $from->withRoot($in['envelope']);

        return 'accepted';
    }

    private static function attestation(array $in, int $now): string
    {
        $state = self::stateAt($in['root']);
        if (isset($in['revocations'])) {
            $state = $state->withRevocations($in['revocations']);
        }

        return (new AttestationVerifier)->classify($state, $in['signed'], ($in['context'] ?? 'test') === 'production', $now, $in['expect'] ?? null)->reason;
    }

    private static function bundle(array $in, int $now): string
    {
        [$state, $attestations] = self::stateAt(1)->withRecoveryBundle($in['bundle']);
        $verifier = new AttestationVerifier;

        return 'accepted:'.implode(',', array_map(fn (array $a): string => $verifier->classify($state, $a, false, $now)->reason, $attestations));
    }
}
