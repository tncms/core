<?php

declare(strict_types=1);

namespace Tests\Unit\PackageTrust;

use PHPUnit\Framework\TestCase;
use Tests\Support\PackageTrust\BuildsTrustPackages;
use Tests\Support\PackageTrust\VectorSigner;
use TheNguyen\CMS\PackageTrust\Kid;
use TheNguyen\CMS\PackageTrust\PackageTrustResult;
use TheNguyen\CMS\PackageTrust\PackageTrustVerifier;
use TheNguyen\CMS\PackageTrust\RootMetadata;
use TheNguyen\CMS\PackageTrust\TrustClassification as C;
use TheNguyen\CMS\PackageTrust\TrustContext;
use TheNguyen\CMS\PackageTrust\TrustException;
use TheNguyen\CMS\PackageTrust\TrustState;
use TheNguyen\CMS\PackageTrust\TrustStateStore;
use TheNguyen\CMS\PackageTrust\TrustVocabulary;

/**
 * Regression tests for the independent package trust security review.
 *
 *
 * Root sequence 4 below is built and signed in-test with the published Marketplace TEST
 * root seed (root-a): it rotates the release key (release → release-2) and
 * drops the revoked package key pkg-2 (pkg-3 replaces it).
 */
final class SecurityReviewRegressionTest extends TestCase
{
    use BuildsTrustPackages;

    private const NOW = '2026-11-19T12:00:00Z';

    protected function tearDown(): void
    {
        $this->removeTrustTmp();
    }

    public function test_f1_revoked_kid_dropped_from_the_root_stays_revoked_not_unknown(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $state = $this->revokedPkg2()->withRoot($this->root4());
        $this->assertNull($state->findKey(VectorSigner::kid('pkg-2')), 'pkg-2 is no longer listed by root 4');
        $r = $this->check($zip, VectorSigner::sidecar('pkg-2', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')), $state);
        $this->assertSame(C::Revoked, $r->classification);
        $this->assertFalse($r->classification->overridable());
    }

    public function test_f2_stripping_the_sidecar_or_resigning_does_not_launder_a_yanked_package(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $f = $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0');
        $state = MarketplaceR6VectorInteropTest::stateAt(2)->withRevocations($this->revocations(2,
            [['kind' => 'package', 'type' => 'plugin', 'slug' => 'tn-sample', 'version' => '1.0.0', 'sha256' => $f['sha256'], 'revoked_at' => '2026-11-17T00:00:00Z', 'reason' => 'TEST']]));
        foreach (['no sidecar' => null, 'unknown signer' => VectorSigner::sidecar('stranger', $f), 'trusted signer' => VectorSigner::sidecar('pkg', $f)] as $name => $sidecar) {
            $r = $this->check($zip, $sidecar, $state);
            $this->assertSame('revoked_package', $r->reason, $name);
            $this->assertSame(C::Revoked, $r->classification, $name);
        }
        $other = $this->pluginZip('tn-other', '1.0.0');
        $this->assertSame('unsigned', $this->check($other, null, $state)->reason, 'only the yanked bytes are revoked');
    }

    public function test_f3_newer_pinned_bootstrap_carries_revocations_and_floors_forward(): void
    {
        $store = new TrustStateStore($this->tmpDir().'/store');
        $store->save($this->revokedPkg2());
        $loaded = $store->load($this->bootstrap3());
        $this->assertSame(3, $loaded->rootSequence());
        $this->assertTrue($loaded->isKidRevoked(VectorSigner::kid('pkg-2')), 'revocation survives the anchor change');
        $this->assertSame(2, $loaded->revocationsSequence());
        $store->save($loaded);
        $again = $store->load($this->bootstrap3());
        $this->assertTrue($again->isKidRevoked(VectorSigner::kid('pkg-2')), 'carried data is re-verified from the archive on every load');
        // an OLDER Core pinning the original bootstrap keeps the newer state: no floor rollback
        $older = $store->load(MarketplaceR6VectorInteropTest::doc()['bootstrap']);
        $this->assertSame([3, 2], [$older->rootSequence(), $older->revocationsSequence()]);
        $this->assertTrue($older->isKidRevoked(VectorSigner::kid('pkg-2')));
    }

    public function test_f6_release_key_rotation_does_not_break_replay_of_accepted_history(): void
    {
        $state = $this->revokedPkg2()->withRoot($this->root4());
        $this->assertSame('retired', $state->findKey(VectorSigner::kid('release'))['key']['status']);
        $store = new TrustStateStore($this->tmpDir().'/store');
        $store->save($state);
        $loaded = $store->load(MarketplaceR6VectorInteropTest::doc()['bootstrap']);
        $this->assertSame([4, 2], [$loaded->rootSequence(), $loaded->revocationsSequence()]);
        // but the retired release key cannot sign anything NEW after the rotation
        $this->assertSame('wrong_role', $this->reason(fn () => $loaded->withRevocations($this->revocations(3, [], '2026-11-19T00:00:00Z'))));
        $this->assertSame(3, $loaded->withRevocations($this->revocations(3, [], '2026-11-19T00:00:00Z', 'release-2'))->revocationsSequence());
    }

    public function test_f4_f5_hostile_input_returns_invalid_instead_of_throwing(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $good = VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0'));
        $surrogate = str_replace('"slug":"tn-sample"', '"slug":"\ud800"', $good);
        $r = $this->check($zip, $surrogate);
        $this->assertSame(C::Invalid, $r->classification);
        $this->assertSame('malformed_attestation', $r->reason);

        $p = MarketplaceR6VectorInteropTest::doc()['roots']['2']['signed'];
        $p['delegations'][0]['scope']['types'] = [['plugin']];
        $this->assertSame('scope_violation', $this->reason(fn () => RootMetadata::validate($p)));
        $p['delegations'][0]['scope']['types'] = ['plugin'];
        $p['delegations'][0]['scope']['channels'] = [['stable']];
        $this->assertSame('malformed_document', $this->reason(fn () => RootMetadata::validate($p)));

        $store = new TrustStateStore($this->tmpDir().'/store');
        @mkdir(dirname($store->file()), 0700, true);
        foreach (['{"schema":"tncms.core.trust-state/v1","documents":{"bootstrap":[],"log":"x"}}',
            '{"schema":"tncms.core.trust-state/v1","documents":{"bootstrap":{"a":1},"log":[{"kind":"feed","document":{"body":[],"header":1}}]}}'] as $bad) {
            file_put_contents($store->file(), $bad);
            $this->assertSame('trust_store_unavailable', $this->reason(fn () => $store->load(MarketplaceR6VectorInteropTest::doc()['bootstrap'])));
        }
    }

    public function test_f7_remote_automatic_update_requires_identity_and_installed_version_binding(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $r = (new PackageTrustVerifier(clock: fn (): int => (int) strtotime('2026-11-18T00:00:00Z')))
            ->verify($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')), MarketplaceR6VectorInteropTest::stateAt(2), TrustContext::nonProduction(true));
        $this->assertContains('remote_binding_missing', $r->warnings);
        $this->assertFalse($r->automaticUpdateAllowed);
    }

    public function test_f8_a_vendor_may_hold_only_one_delegation(): void
    {
        $p = MarketplaceR6VectorInteropTest::doc()['roots']['2']['signed'];
        $p['delegations'][1]['vendor'] = 'acme';
        $this->assertSame('malformed_document', $this->reason(fn () => RootMetadata::validate($p)));
    }

    public function test_f12_manifest_ambiguity_and_path_tricks_fail_closed(): void
    {
        $cases = [
            'case variant' => ['tn-sample/plugin.json' => '{"slug":"tn-sample","version":"1.0.0"}', 'tn-sample/PLUGIN.JSON' => '{"slug":"x","version":"9"}'],
            'dot-dot' => ['tn-sample/plugin.json' => '{"slug":"tn-sample","version":"1.0.0"}', 'tn-sample/../evil.php' => '<?php'],
            'colon' => ['tn-sample/plugin.json' => '{"slug":"tn-sample","version":"1.0.0"}', 'c:evil.php' => '<?php'],
        ];
        foreach ($cases as $name => $files) {
            $zip = $this->makeZip(md5($name).'.zip', $files);
            $this->assertSame('identity_mismatch', $this->check($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')))->reason, $name);
        }
        $nested = $this->makeZip('core-nested.zip', ['x/tncms-upgrade.json' => '{"product":"TNCMS","target_version":"1.0.0"}']);
        $this->assertSame('identity_mismatch', $this->check($nested, VectorSigner::sidecar('core', $this->fieldsFor($nested, 'core', 'tncms', '1.0.0')))->reason);
    }

    public function test_f13_f15_crypto_guard_and_strict_dates(): void
    {
        $this->assertTrue(TrustVocabulary::cryptoAvailable());
        $this->assertFalse(TrustVocabulary::isTime('2026-02-30T00:00:00Z'));
        $this->assertFalse(TrustVocabulary::isTime('2026-11-18T24:00:00Z'));
        $this->assertTrue(TrustVocabulary::isTime('2028-02-29T00:00:00Z'));
        $this->assertFalse(Kid::verify('AAAA', 'm', str_repeat("\0", 32)));
    }

    private function revokedPkg2(): TrustState
    {
        return MarketplaceR6VectorInteropTest::stateAt(3)->withRevocations($this->revocations(2,
            [['kind' => 'key', 'kid' => VectorSigner::kid('pkg-2'), 'revoked_at' => '2026-11-17T00:00:00Z', 'reason' => 'TEST']]));
    }

    /** Root 4: release → release-2 (old retired), pkg-2 removed, pkg-3 added. Signed by TEST root-a. */
    private function root4(): array
    {
        $p = MarketplaceR6VectorInteropTest::doc()['roots']['3']['signed'];
        $p['sequence'] = 4;
        $p['issued_at'] = '2026-11-18T00:00:00Z';
        $p['expires_at'] = '2027-11-18T00:00:00Z';
        $p['roles']['release']['keys'][0]['status'] = 'retired';
        $p['roles']['release']['keys'][] = $this->rotatedKey('release-2');
        $p['roles']['package']['keys'] = array_values(array_filter($p['roles']['package']['keys'], fn (array $k): bool => $k['kid'] !== VectorSigner::kid('pkg-2')));
        $p['roles']['package']['keys'][] = $this->rotatedKey('pkg-3');

        return VectorSigner::envelope($p, 'root-a');
    }

    private function rotatedKey(string $name): array
    {
        $pair = sodium_crypto_sign_seed_keypair(hash('sha256', VectorSigner::LABEL.$name, true));
        $pk = sodium_crypto_sign_publickey($pair);
        sodium_memzero($pair);

        return ['kid' => Kid::of($pk), 'alg' => 'ed25519', 'public_key' => base64_encode($pk), 'status' => 'active', 'activates_at' => '2026-11-18T00:00:00Z', 'test' => true];
    }

    /** A pinned bootstrap at vector root sequence 3 (a later Core release). */
    private function bootstrap3(): array
    {
        $r3 = MarketplaceR6VectorInteropTest::doc()['roots']['3'];

        return ['schema' => 'tncms.trust.bootstrap/v1', 'environment' => 'test', 'root' => $r3['signed']['root'], 'snapshot' => $r3];
    }

    private function revocations(int $sequence, array $entries, string $issuedAt = '2026-11-17T00:00:00Z', string $signer = 'release'): array
    {
        return VectorSigner::envelope(['schema' => 'tncms.trust.revocations/v1', 'issuer' => 'tncms', 'environment' => 'test', 'sequence' => $sequence,
            'issued_at' => $issuedAt, 'expires_at' => '2026-12-17T00:00:00Z', 'entries' => $entries], $signer);
    }

    private function check(string $zip, ?string $sidecar, ?TrustState $state = null): PackageTrustResult
    {
        $now = (int) strtotime(self::NOW);

        return (new PackageTrustVerifier(clock: static fn (): int => $now))->verify($zip, $sidecar, $state ?? MarketplaceR6VectorInteropTest::stateAt(2), TrustContext::nonProduction());
    }

    private function reason(callable $f): string
    {
        try {
            $f();
        } catch (TrustException $e) {
            return $e->reason;
        }

        return 'accepted';
    }
}
