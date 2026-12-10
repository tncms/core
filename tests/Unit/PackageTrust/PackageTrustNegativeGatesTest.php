<?php

declare(strict_types=1);

namespace Tests\Unit\PackageTrust;

use PHPUnit\Framework\TestCase;
use Tests\Support\PackageTrust\BuildsTrustPackages;
use Tests\Support\PackageTrust\VectorSigner;
use TheNguyen\CMS\PackageTrust\Kid;
use TheNguyen\CMS\PackageTrust\PackageIdentity;
use TheNguyen\CMS\PackageTrust\PackageTrustResult;
use TheNguyen\CMS\PackageTrust\PackageTrustVerifier;
use TheNguyen\CMS\PackageTrust\RootMetadata;
use TheNguyen\CMS\PackageTrust\TrustClassification as C;
use TheNguyen\CMS\PackageTrust\TrustContext;
use TheNguyen\CMS\PackageTrust\TrustException;
use TheNguyen\CMS\PackageTrust\TrustState;
use TheNguyen\CMS\PackageTrust\TrustVocabulary;

/**
 * Package trust negative security gates over real ZIP bytes, anchored in
 * the Marketplace vector roots (signed by the vector root keys). The
 * adversarial attestations are produced by the test-only VectorSigner with the
 * published TEST seeds; every expectation is a fail-closed classification.
 */
final class PackageTrustNegativeGatesTest extends TestCase
{
    use BuildsTrustPackages;

    private const NOW = '2026-11-17T12:00:00Z';

    protected function tearDown(): void
    {
        $this->removeTrustTmp();
    }

    public function test_valid_first_party_signature_over_real_bytes(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $r = $this->check($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')));
        $this->assertSame(C::TrustedTest, $r->classification);
        $this->assertSame('package', $r->signerRole);
        $this->assertSame(VectorSigner::kid('pkg'), $r->signerKid);
    }

    public function test_signature_tampering_and_malformed_signatures_are_invalid(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $doc = json_decode(VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')), true);
        $raw = base64_decode($doc['signature']);
        $raw[10] = chr(ord($raw[10]) ^ 0x01);
        foreach ([base64_encode($raw), 'not*base64', base64_encode('short'), base64_encode(str_repeat("\0", 64))] as $sig) {
            $r = $this->check($zip, json_encode(['attestation' => $doc['attestation'], 'signature' => $sig], JSON_UNESCAPED_SLASHES));
            $this->assertSame(C::Invalid, $r->classification);
            $this->assertSame('signature_invalid', $r->reason);
        }
        $edited = $doc['attestation'];
        $edited['version'] = '1.0.1';
        $this->assertSame('signature_invalid', $this->check($zip, json_encode(['attestation' => $edited, 'signature' => $doc['signature']], JSON_UNESCAPED_SLASHES))->reason);
    }

    public function test_signed_digest_or_size_that_differs_from_the_bytes_is_invalid(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $f = $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0');
        $this->assertSame('digest_mismatch', $this->check($zip, VectorSigner::sidecar('pkg', ['sha256' => hash('sha256', 'other')] + $f))->reason);
        $this->assertSame('digest_mismatch', $this->check($zip, VectorSigner::sidecar('pkg', ['size' => $f['size'] + 1] + $f))->reason);
    }

    public function test_attestation_cannot_be_moved_to_another_identity(): void
    {
        $b = $this->pluginZip('tn-b', '1.0.0');
        // correct digest of plugin-b bytes, but the signed identity says plugin-a
        $this->assertSame('identity_mismatch', $this->check($b, VectorSigner::sidecar('pkg', $this->fieldsFor($b, 'plugin', 'tn-a', '1.0.0')))->reason);
        $this->assertSame('identity_mismatch', $this->check($b, VectorSigner::sidecar('pkg', $this->fieldsFor($b, 'plugin', 'tn-b', '2.0.0')))->reason);
        $this->assertSame('identity_mismatch', $this->check($b, VectorSigner::sidecar('pkg', $this->fieldsFor($b, 'theme', 'tn-b', '1.0.0')))->reason);
        $twice = $this->makeZip('twice.zip', ['a/plugin.json' => '{"slug":"tn-b","version":"1.0.0"}', 'b/plugin.json' => '{"slug":"tn-b","version":"1.0.0"}']);
        $this->assertSame('identity_mismatch', $this->check($twice, VectorSigner::sidecar('pkg', $this->fieldsFor($twice, 'plugin', 'tn-b', '1.0.0')))->reason);
        $badCore = $this->makeZip('core.zip', ['tncms-upgrade.json' => '{"product":"OTHER","target_version":"1.0.0"}']);
        $this->assertSame('identity_mismatch', $this->check($badCore, VectorSigner::sidecar('core', $this->fieldsFor($badCore, 'core', 'tncms', '1.0.0')))->reason);
        $core = $this->makeZip('core-ok.zip', ['tncms-upgrade.json' => '{"product":"TNCMS","target_version":"1.0.0"}']);
        $this->assertSame('trusted_test', $this->check($core, VectorSigner::sidecar('core', $this->fieldsFor($core, 'core', 'tncms', '1.0.0')))->reason);
    }

    public function test_unknown_signer_is_overridable_but_never_trusted(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $r = $this->check($zip, VectorSigner::sidecar('stranger', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')));
        $this->assertSame(C::UnknownSigner, $r->classification);
        $this->assertTrue($r->classification->overridable());
        // a legacy-format key id that the root does not list is unknown too (no implicit legacy trust)
        $legacy = $this->check($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0'), keyId: 'tum-20260101-legacy'));
        $this->assertSame('unknown_signer', $legacy->reason);
    }

    public function test_release_grant_and_root_keys_cannot_sign_packages(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        foreach (['release', 'grant', 'root-a'] as $key) {
            $r = $this->check($zip, VectorSigner::sidecar($key, $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')));
            $this->assertSame(C::Invalid, $r->classification, $key);
            $this->assertSame('wrong_role', $r->reason, $key);
        }
    }

    public function test_core_is_signed_only_by_core_package_and_core_package_signs_only_core(): void
    {
        $core = $this->makeZip('core.zip', ['tncms-upgrade.json' => '{"product":"TNCMS","target_version":"1.0.0"}']);
        $f = $this->fieldsFor($core, 'core', 'tncms', '1.0.0');
        foreach (['pkg', 'vendor-acme'] as $key) {
            $this->assertSame('scope_violation', $this->check($core, VectorSigner::sidecar($key, $f))->reason, $key);
        }
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $this->assertSame('scope_violation', $this->check($zip, VectorSigner::sidecar('core', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')))->reason);
    }

    public function test_vendor_delegation_scope_type_channel_and_namespace(): void
    {
        $zip = $this->pluginZip('acme-widget', '2.0.0');
        $sidecar = VectorSigner::sidecar('vendor-acme', $this->fieldsFor($zip, 'plugin', 'acme-widget', '2.0.0'));
        $ok = $this->check($zip, $sidecar);
        $this->assertSame('trusted_test', $ok->reason);
        $this->assertSame('acme', $ok->vendor);
        $this->assertSame('trusted_test', $this->check($zip, $sidecar, new PackageIdentity('plugin', 'acme-widget', '2.0.0', 'beta'))->reason);
        $this->assertSame('scope_violation', $this->check($zip, $sidecar, new PackageIdentity('plugin', 'acme-widget', '2.0.0', 'alpha'))->reason);
        $other = $this->pluginZip('beta-gadget', '1.0.0');
        $this->assertSame('scope_violation', $this->check($other, VectorSigner::sidecar('vendor-acme', $this->fieldsFor($other, 'plugin', 'beta-gadget', '1.0.0')))->reason);
        $outside = $this->pluginZip('tn-cache', '1.0.0');
        $this->assertSame('scope_violation', $this->check($outside, VectorSigner::sidecar('vendor-acme', $this->fieldsFor($outside, 'plugin', 'tn-cache', '1.0.0')))->reason);
        // first-party package key may not sign inside a delegated vendor namespace
        $this->assertSame('scope_violation', $this->check($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'acme-widget', '2.0.0')))->reason);
    }

    public function test_expired_delegation_fails_even_when_the_clock_is_rolled_back(): void
    {
        $zip = $this->pluginZip('acme-widget', '2.0.0');
        $sidecar = VectorSigner::sidecar('vendor-acme', $this->fieldsFor($zip, 'plugin', 'acme-widget', '2.0.0'));
        $after = (int) strtotime('2027-11-20T00:00:00Z'); // delegation valid_until 2027-11-15
        $this->assertSame('scope_violation', $this->check($zip, $sidecar, null, null, $after)->reason);
        // clock rolled back to 2026, but trust already verified a document issued after expiry
        $state = $this->state()->withLastVerifiedAt($after);
        $this->assertSame('scope_violation', $this->check($zip, $sidecar, null, $state)->reason);
    }

    public function test_revoked_key_and_revoked_delegation_are_never_overridable(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $state = $this->state()->withRevocations($this->revocations(2, [['kind' => 'key', 'kid' => VectorSigner::kid('pkg-2'), 'revoked_at' => '2026-11-17T00:00:00Z', 'reason' => 'TEST']]));
        $r = $this->check($zip, VectorSigner::sidecar('pkg-2', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0'), '2026-11-15T01:00:00Z'), null, $state);
        $this->assertSame(C::Revoked, $r->classification);
        $this->assertSame('revoked_signer', $r->reason);
        $this->assertFalse($r->classification->overridable());

        $acme = $this->pluginZip('acme-widget', '2.0.0');
        $state = $this->state()->withRevocations($this->revocations(2, [['kind' => 'delegation', 'vendor' => 'acme', 'revoked_at' => '2026-11-17T00:00:00Z', 'reason' => 'TEST']]));
        $this->assertSame('revoked_signer', $this->check($acme, VectorSigner::sidecar('vendor-acme', $this->fieldsFor($acme, 'plugin', 'acme-widget', '2.0.0')), null, $state)->reason);
    }

    public function test_retired_key_verifies_history_but_activation_time_is_enforced(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $root3 = $this->state(3); // pkg is RETIRED at sequence 3
        $this->assertSame('retired', $root3->findKey(VectorSigner::kid('pkg'))['key']['status']);
        $this->assertSame('trusted_test', $this->check($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')), null, $root3)->reason);
        $this->assertSame('key_not_active', $this->check($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0'), '2026-11-14T00:00:00Z'))->reason);
    }

    public function test_noncanonical_and_unexpected_sidecars_are_invalid_not_unsigned(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $good = VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0'));
        $doc = json_decode($good, true);
        $cases = [
            'duplicate key' => substr($good, 0, -1).',"signature":"AAAA"}',
            'float' => str_replace('"size":'.$doc['attestation']['size'], '"size":'.$doc['attestation']['size'].'.0', $good),
            'exponent' => str_replace('"size":'.$doc['attestation']['size'], '"size":1e3', $good),
            'bom' => "\xEF\xBB\xBF".$good,
            'extra sidecar field' => json_encode($doc + ['note' => 'x']),
            'v2 field (channel)' => json_encode(['attestation' => $doc['attestation'] + ['channel' => 'stable'], 'signature' => $doc['signature']]),
            'type/package_type mismatch' => json_encode(['attestation' => ['package_type' => 'theme'] + $doc['attestation'], 'signature' => $doc['signature']]),
            'not json' => '{"attestation":',
            'empty signature' => json_encode(['attestation' => $doc['attestation'], 'signature' => '']),
        ];
        foreach ($cases as $name => $sidecar) {
            $r = $this->check($zip, $sidecar);
            $this->assertSame(C::Invalid, $r->classification, $name);
            $this->assertSame('malformed_attestation', $r->reason, $name);
        }
    }

    public function test_unsupported_algorithm_and_wrong_document_type(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $f = $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0');
        $this->assertSame('unsupported_algorithm', $this->check($zip, VectorSigner::sidecar('pkg', $f, keyId: 'rsa:'.str_repeat('a', 64)))->reason);
        $doc = json_decode(VectorSigner::sidecar('pkg', $f), true);
        foreach (['tncms.license-grant/v1', 'tncms.tum.app-artifact-attestation/v1', 'tncms.trust.root/v1'] as $schema) {
            $r = $this->check($zip, json_encode(['attestation' => ['schema' => $schema] + $doc['attestation'], 'signature' => $doc['signature']]));
            $this->assertSame('wrong_document_type', $r->reason, $schema);
            $this->assertSame(C::Invalid, $r->classification);
        }
    }

    public function test_production_refuses_test_roots_test_flags_tum_test_ids_and_published_test_kids(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $this->assertSame('test_key_rejected', $this->check($zip, VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0')), null, null, null, TrustContext::production())->reason);

        // Synthetic PRODUCTION payloads, rejected by structure before any signature is looked at.
        // Public-key bytes only (hash outputs / published TEST keys): no private key exists for any of them.
        $base = MarketplaceR6VectorInteropTest::doc()['roots']['2']['signed'];
        $nonKey = static fn (string $label, array $extra = []): array => [
            'kid' => Kid::of(hash('sha256', $label, true)), 'alg' => 'ed25519', 'public_key' => base64_encode(hash('sha256', $label, true)),
            'status' => 'active', 'activates_at' => '2026-11-15T00:00:00Z'] + $extra;
        $prod = static function (array $rootKey) use ($base, $nonKey): array {
            $p = ['environment' => 'production'] + $base;
            $p['root'] = ['threshold' => 1, 'keys' => [$rootKey]];
            foreach (['core-package', 'package', 'release', 'grant'] as $i => $role) {
                $p['roles'][$role] = ['threshold' => 1, 'keys' => [$nonKey('C3-NOT-A-KEY/'.$i)]];
            }
            $p['delegations'] = [];

            return $p;
        };
        $published = MarketplaceR6VectorInteropTest::doc()['test_keys']['root-a'];
        $cases = [
            'tum-test-* legacy id' => $nonKey('C3-NOT-A-KEY/root', ['legacy_id' => 'tum-test-root']),
            'test flag' => $nonKey('C3-NOT-A-KEY/root', ['test' => true]),
            'published R6 test kid' => ['kid' => $published['kid'], 'alg' => 'ed25519', 'public_key' => $published['public_key'], 'status' => 'active', 'activates_at' => '2026-11-15T00:00:00Z'],
        ];
        foreach ($cases as $name => $key) {
            try {
                RootMetadata::validate($prod($key));
                $this->fail($name.' accepted in production root metadata');
            } catch (TrustException $e) {
                $this->assertSame('test_key_rejected', $e->reason, $name);
            }
        }
        $this->assertContains(VectorSigner::kid('pkg'), TrustVocabulary::KNOWN_TEST_KIDS);
    }

    private function check(string $zip, ?string $sidecar, ?PackageIdentity $expected = null, ?TrustState $state = null, ?int $now = null, ?TrustContext $ctx = null): PackageTrustResult
    {
        $now ??= (int) strtotime(self::NOW);

        return (new PackageTrustVerifier(clock: static fn (): int => $now))->verify($zip, $sidecar, $state ?? $this->state(), $ctx ?? TrustContext::nonProduction(), $expected);
    }

    private function state(int $sequence = 2): TrustState
    {
        return MarketplaceR6VectorInteropTest::stateAt($sequence);
    }

    private function revocations(int $sequence, array $entries): array
    {
        return VectorSigner::envelope(['schema' => 'tncms.trust.revocations/v1', 'issuer' => 'tncms', 'environment' => 'test', 'sequence' => $sequence,
            'issued_at' => '2026-11-17T00:00:00Z', 'expires_at' => '2026-12-17T00:00:00Z', 'entries' => $entries], 'release');
    }
}
