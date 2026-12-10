<?php

declare(strict_types=1);

namespace Tests\Unit\PackageTrust;

use PHPUnit\Framework\TestCase;
use Tests\Support\PackageTrust\BuildsTrustPackages;
use TheNguyen\CMS\PackageTrust\PackageIdentity;
use TheNguyen\CMS\PackageTrust\PackageTrustResult;
use TheNguyen\CMS\PackageTrust\PackageTrustVerifier;
use TheNguyen\CMS\PackageTrust\TrustClassification;
use TheNguyen\CMS\PackageTrust\TrustContext;
use TheNguyen\CMS\PackageTrust\TrustState;

/**
 * "Marketplace-signed artifact → Core verifies" over REAL bytes.
 * tests/Fixtures/PackageTrust/interop-r1 holds only the public
 * outputs of a throwaway TEST ceremony run with the Marketplace offline
 * tool (tools/trust/tncms-trust.php) by
 * tests/Support/PackageTrust/generate_interop_fixtures.php: bootstrap, root 2
 * (adds vendor acme), a release-signed revocations document (yank), five ZIPs
 * and their signed-attestation files. No secret exists anywhere.
 */
final class MarketplaceSignedArtifactInteropTest extends TestCase
{
    use BuildsTrustPackages;

    private const DIR = __DIR__.'/../../Fixtures/PackageTrust/interop-r1/';

    private array $manifest;

    protected function setUp(): void
    {
        $this->manifest = json_decode((string) file_get_contents(self::DIR.'MANIFEST.json'), true, 64, JSON_THROW_ON_ERROR);
    }

    protected function tearDown(): void
    {
        $this->removeTrustTmp();
    }

    public function test_fixture_files_are_exactly_the_recorded_public_outputs(): void
    {
        $this->assertCount(13, $this->manifest['files']);
        foreach ($this->manifest['files'] as $rel => $sha) {
            $this->assertSame($sha, hash_file('sha256', self::DIR.$rel), $rel);
            $this->assertStringNotContainsString('secret', (string) file_get_contents(self::DIR.$rel), $rel);
        }
    }

    public function test_every_r6_signed_package_verifies_as_trusted_test_with_its_signer_role(): void
    {
        foreach ($this->manifest['packages'] as $file => $p) {
            $r = $this->verify($file, $this->state(), TrustContext::nonProduction(), new PackageIdentity($p['type'], $p['slug'], $p['version']));
            if ($file === 'tn-yanked-1.0.0') {
                continue;
            }
            $this->assertSame(TrustClassification::TrustedTest, $r->classification, $file.': '.$r->reason);
            $this->assertSame('trusted_test', $r->reason);
            $this->assertSame($p['signer_role'], $r->signerRole, $file);
            $this->assertSame($p['sha256'], $r->sha256);
            $this->assertSame($p['size'], $r->size);
            $this->assertSame(2, $r->rootSequence);
            $this->assertFalse($r->automaticUpdateAllowed, 'TRUSTED_TEST is never eligible for automatic update.');
        }
        $this->assertSame('acme', $this->verify('acme-widget-2.0.0', $this->state(), TrustContext::nonProduction())->vendor);
    }

    public function test_r6_release_signed_package_revocation_yanks_the_exact_package(): void
    {
        $r = $this->verify('tn-yanked-1.0.0', $this->state()->withRevocations($this->json('revocations-1.json')), TrustContext::nonProduction());
        $this->assertSame(TrustClassification::Revoked, $r->classification);
        $this->assertSame('revoked_package', $r->reason);
        $this->assertFalse($r->classification->overridable());
        $this->assertSame('trusted_test', $this->verify('tn-sample-1.0.0', $this->state()->withRevocations($this->json('revocations-1.json')), TrustContext::nonProduction())->reason);
    }

    public function test_test_root_material_is_rejected_in_a_production_context(): void
    {
        $r = $this->verify('tn-sample-1.0.0', $this->state(), TrustContext::production());
        $this->assertSame(TrustClassification::Invalid, $r->classification);
        $this->assertSame('test_key_rejected', $r->reason);
        $this->assertFalse($r->classification->overridable());
    }

    public function test_modified_bytes_and_cross_package_replay_fail_closed(): void
    {
        $copy = $this->tmpDir().'/tampered.zip';
        copy(self::DIR.'packages/tn-sample-1.0.0.zip', $copy);
        file_put_contents($copy, 'x', FILE_APPEND);
        $sidecar = (string) file_get_contents(self::DIR.'packages/tn-sample-1.0.0.attestation.json');
        $v = $this->verifier();
        $this->assertSame('digest_mismatch', $v->verify($copy, $sidecar, $this->state(), TrustContext::nonProduction())->reason);
        // plugin A's valid attestation presented with plugin B's bytes
        $r = $v->verify(self::DIR.'packages/acme-widget-2.0.0.zip', $sidecar, $this->state(), TrustContext::nonProduction());
        $this->assertSame(TrustClassification::Invalid, $r->classification);
        $this->assertSame('digest_mismatch', $r->reason);
    }

    public function test_expected_identity_must_equal_the_attestation(): void
    {
        $s = $this->state();
        $ctx = TrustContext::nonProduction();
        $this->assertSame('identity_mismatch', $this->verify('tn-sample-1.0.0', $s, $ctx, new PackageIdentity('plugin', 'tn-other', '1.0.0'))->reason);
        $this->assertSame('identity_mismatch', $this->verify('tn-sample-1.0.0', $s, $ctx, new PackageIdentity('plugin', 'tn-sample', '1.0.1'))->reason);
        $this->assertSame('identity_mismatch', $this->verify('tn-sample-1.0.0', $s, $ctx, new PackageIdentity('theme', 'tn-sample', '1.0.0'))->reason);
        $this->assertSame('trusted_test', $this->verify('tn-sample-1.0.0', $s, $ctx, new PackageIdentity('plugin', 'tn-sample', '1.0.0'))->reason);
    }

    public function test_trust_does_not_depend_on_where_the_bytes_came_from(): void
    {
        // Same bytes staged under a name a GitHub / CDN / offline download would produce: still trusted,
        // because the verifier has no URL input at all — only bytes + signed metadata decide.
        foreach (['github-release-asset.zip', 'cdn.example.invalid_tn-sample.zip', 'usb-offline-copy.zip'] as $name) {
            $staged = $this->tmpDir().'/'.$name;
            copy(self::DIR.'packages/tn-sample-1.0.0.zip', $staged);
            $r = $this->verifier()->verify($staged, (string) file_get_contents(self::DIR.'packages/tn-sample-1.0.0.attestation.json'), $this->state(), TrustContext::nonProduction());
            $this->assertSame('trusted_test', $r->reason, $name);
        }
        $this->assertFalse(method_exists(PackageTrustVerifier::class, 'verifyUrl'));
    }

    public function test_unsigned_and_absent_trust_store_are_distinct_from_invalid(): void
    {
        $v = $this->verifier();
        $zip = self::DIR.'packages/tn-sample-1.0.0.zip';
        $unsigned = $v->verify($zip, null, $this->state(), TrustContext::nonProduction());
        $this->assertSame(TrustClassification::Unsigned, $unsigned->classification);
        $this->assertTrue($unsigned->classification->overridable());
        $this->assertSame(hash_file('sha256', $zip), $unsigned->sha256);
        $this->assertSame('malformed_attestation', $v->verify($zip, '', $this->state(), TrustContext::nonProduction())->reason);
        $none = $v->verify($zip, (string) file_get_contents(self::DIR.'packages/tn-sample-1.0.0.attestation.json'), null, TrustContext::nonProduction());
        $this->assertSame(TrustClassification::Invalid, $none->classification);
        $this->assertSame('trust_store_unavailable', $none->reason);
    }

    private function verify(string $file, TrustState $state, TrustContext $ctx, ?PackageIdentity $expected = null): PackageTrustResult
    {
        return $this->verifier()->verify(self::DIR.'packages/'.$file.'.zip', (string) file_get_contents(self::DIR.'packages/'.$file.'.attestation.json'), $state, $ctx, $expected);
    }

    private function verifier(): PackageTrustVerifier
    {
        $now = (int) strtotime($this->manifest['issued_at']) + 86400;

        return new PackageTrustVerifier(clock: static fn (): int => $now);
    }

    private function state(): TrustState
    {
        return TrustState::fromBootstrap($this->json('bootstrap.json'))->withRoot($this->json('root-2.json'));
    }

    private function json(string $f): array
    {
        return json_decode((string) file_get_contents(self::DIR.$f), true, 512, JSON_THROW_ON_ERROR);
    }
}
