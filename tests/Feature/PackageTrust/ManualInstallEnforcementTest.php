<?php

declare(strict_types=1);

namespace Tests\Feature\PackageTrust;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\Support\PackageTrust\BuildsTrustPackages;
use Tests\Support\PackageTrust\VectorSigner;
use Tests\TestCase;
use Tests\Unit\PackageTrust\MarketplaceR6VectorInteropTest;
use TheNguyen\CMS\PackageTrust\ManualInstallOutcome as O;
use TheNguyen\CMS\PackageTrust\ManualInstallTrustGate;
use TheNguyen\CMS\PackageTrust\PackageIdentity;
use TheNguyen\CMS\PackageTrust\PackageTrustResult;
use TheNguyen\CMS\PackageTrust\PackageTrustVerifier;
use TheNguyen\CMS\PackageTrust\TrustContext;
use TheNguyen\CMS\PackageTrust\TrustState;
use TheNguyen\CMS\PackageTrust\TrustStateStore;
use TheNguyen\CMS\Support\InstallResult;

/**
 * The package trust gate inside the real
 * ExtensionInstaller (plugin + theme), per enforcement state.
 *
 * Trust environments (TEST material only, published seeds / public outputs):
 *  - interop: tests/Fixtures/PackageTrust/interop-r1 (bootstrap + root-2 +
 *    revocations-1 and attestations produced by the Marketplace signing tool);
 *  - vectors: the Marketplace trust-vectors bootstrap with the test-only VectorSigner,
 *    for crafted negative cases.
 */
final class ManualInstallEnforcementTest extends TestCase
{
    use BuildsTrustPackages;
    use RefreshDatabase;

    private const R6 = __DIR__.'/../../Fixtures/PackageTrust/interop-r1/';

    private string $root;

    private bool $superAdmin = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->tmpDir().'/site';
        foreach (['plugins', 'themes/default/views/layouts', 'public-themes', 'public-vendor', 'trust'] as $d) {
            File::ensureDirectoryExists($this->root.'/'.$d);
        }
        // A default theme so a theme without its own master layout can inherit it.
        File::put($this->root.'/themes/default/theme.json', json_encode(['name' => 'Default', 'slug' => 'default', 'version' => '1.0.0', 'author' => 'TEST']));
        File::put($this->root.'/themes/default/views/layouts/master.blade.php', '<html>@yield("content")</html>');
        config([
            'cms.paths.plugins' => $this->root.'/plugins', 'cms.paths.themes' => $this->root.'/themes',
            'cms.paths.theme_assets' => $this->root.'/public-themes', 'cms.paths.plugin_assets' => $this->root.'/public-vendor',
        ]);
        app('cms.theme')->flushRegistry();
        $this->useGate();
    }

    protected function tearDown(): void
    {
        $this->removeTrustTmp();
        parent::tearDown();
    }

    // ---- TEST mode: R6-signed packages through the real seam -----------------------------------

    public function test_r6_signed_plugin_installs_in_test_mode(): void
    {
        $this->r6Env();
        $r = $this->plugin(self::R6.'packages/tn-sample-1.0.0.zip', $this->r6Sidecar('tn-sample-1.0.0'));
        $this->assertTrue($r->success, $r->message);
        $this->assertSame(['allow', 'trusted_test', 'TRUSTED_TEST'], [$r->trust->outcome->value, $r->trust->reason, $r->trust->result->classification->value]);
        $this->assertFileExists($this->root.'/plugins/tn-sample/plugin.json');
        $this->assertFalse(app('cms.extension')->isPluginActive('tn-sample'), 'install never activates');
    }

    public function test_r6_signed_theme_installs_in_test_mode(): void
    {
        $this->r6Env();
        $r = app('cms.extension_installer')->installThemeFromZip(self::R6.'packages/tn-sample-theme-1.0.0.zip', false, \Tests\Support\TrustedLifecycle::actor(), $this->r6Sidecar('tn-sample-theme-1.0.0'));
        $this->assertTrue($r->success, $r->message);
        $this->assertSame('trusted_test', $r->trust->reason);
        $this->assertFileExists($this->root.'/themes/tn-sample-theme/theme.json');
    }

    public function test_r6_yanked_package_is_revoked_and_not_installed(): void
    {
        $this->r6Env();
        $r = $this->plugin(self::R6.'packages/tn-yanked-1.0.0.zip', $this->r6Sidecar('tn-yanked-1.0.0'), $this->sha(self::R6.'packages/tn-yanked-1.0.0.zip'));
        $this->assertDenied($r, 'revoked_package', 'tn-yanked');
    }

    public function test_swapped_sidecar_is_denied(): void
    {
        $this->r6Env();
        $this->assertDenied($this->plugin(self::R6.'packages/tn-sample-1.0.0.zip', $this->r6Sidecar('tn-sample-theme-1.0.0')), 'digest_mismatch', 'tn-sample');
    }

    public function test_modified_zip_bytes_are_denied(): void
    {
        $this->r6Env();
        $zip = $this->tmpDir().'/tn-sample-1.0.0.zip';
        copy(self::R6.'packages/tn-sample-1.0.0.zip', $zip);
        file_put_contents($zip, "\0", FILE_APPEND);
        $this->assertDenied($this->plugin($zip, $this->r6Sidecar('tn-sample-1.0.0')), 'digest_mismatch', 'tn-sample');
    }

    public function test_malformed_empty_and_bad_signature_sidecars_are_invalid_never_unsigned(): void
    {
        $this->r6Env();
        $zip = self::R6.'packages/tn-sample-1.0.0.zip';
        $good = $this->r6Sidecar('tn-sample-1.0.0');
        $doc = json_decode($good, true);
        $doc['signature'] = strrev($doc['signature']);
        foreach (['malformed' => '{not json', 'empty' => '', 'bad signature' => json_encode($doc, JSON_UNESCAPED_SLASHES)] as $case => $sidecar) {
            $r = $this->plugin($zip, $sidecar);
            $this->assertSame('INVALID', $r->trust->result->classification->value, $case);
            $this->assertDenied($r, $r->trust->reason, 'tn-sample');
        }
    }

    // ---- TEST mode: crafted negatives (vectors bootstrap) ---------------------------------------

    public function test_digest_size_slug_version_and_type_mismatches_are_denied(): void
    {
        $this->vectorEnv();
        $zip = $this->pluginZip('vec-plugin', '1.0.0');
        $f = $this->fieldsFor($zip, 'plugin', 'vec-plugin', '1.0.0');
        $cases = [
            'wrong digest' => ['digest_mismatch', ['sha256' => str_repeat('0', 64)] + $f],
            'wrong size' => ['digest_mismatch', ['size' => $f['size'] + 1] + $f],
            'wrong slug' => ['identity_mismatch', ['slug' => 'other-plugin'] + $f],
            'wrong version' => ['identity_mismatch', ['version' => '9.9.9'] + $f],
            'wrong type' => ['identity_mismatch', ['type' => 'theme', 'package_type' => 'theme'] + $f],
        ];
        foreach ($cases as $case => [$reason, $fields]) {
            $this->assertDenied($this->plugin($zip, VectorSigner::sidecar('pkg', $fields)), $reason, 'vec-plugin', $case);
        }
        // the same package with the correct attestation installs
        $this->assertTrue($this->plugin($zip, VectorSigner::sidecar('pkg', $f))->success);
    }

    public function test_revoked_signer_is_denied_even_with_an_override(): void
    {
        $this->vectorEnv();
        $this->superAdmin = true;
        $zip = $this->pluginZip('rev-plugin', '1.0.0');
        $r = $this->plugin($zip, VectorSigner::sidecar('pkg-2', $this->fieldsFor($zip, 'plugin', 'rev-plugin', '1.0.0')), $this->sha($zip));
        $this->assertSame('REVOKED', $r->trust->result->classification->value);
        $this->assertDenied($r, 'revoked_signer', 'rev-plugin');
    }

    public function test_unsigned_and_unknown_signer_are_never_silently_installed(): void
    {
        $this->vectorEnv();
        $zip = $this->pluginZip('plain-plugin', '1.0.0');
        $stranger = VectorSigner::sidecar('stranger', $this->fieldsFor($zip, 'plugin', 'plain-plugin', '1.0.0'));
        foreach (['unsigned' => [null, 'UNSIGNED'], 'unknown signer' => [$stranger, 'UNKNOWN_SIGNER']] as $case => [$sidecar, $class]) {
            $this->superAdmin = false;
            $r = $this->plugin($zip, $sidecar);
            $this->assertSame($class, $r->trust->result->classification->value, $case);
            $this->assertDenied($r, 'override_requires_super_admin', 'plain-plugin', $case);
            $this->superAdmin = true;
            $r = $this->plugin($zip, $sidecar);
            $this->assertSame(O::RequireOverride, $r->trust->outcome, $case);
            $this->assertDenied($r, 'override_required', 'plain-plugin', $case);
        }
    }

    public function test_bytes_changed_between_verification_and_extraction_are_denied(): void
    {
        $this->vectorEnv();
        $zip = $this->pluginZip('toctou-plugin', '1.0.0');
        $sidecar = VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'toctou-plugin', '1.0.0'));
        $evil = $this->pluginZip('toctou-plugin', '6.6.6', 'evil.zip');
        $verifier = new PackageTrustVerifier;
        $this->useGate(function (string $path, ?string $s, ?TrustState $state, TrustContext $c, ?PackageIdentity $e) use ($verifier, $evil): PackageTrustResult {
            $result = $verifier->verify($path, $s, $state, $c, $e);
            \PHPUnit\Framework\Assert::assertFalse(is_writable($path), 'staged package is read-only while it is verified');
            chmod($path, 0600); // a privileged attacker lifts the read-only bit ...
            copy($evil, $path); // ... and swaps the staged bytes right after verification

            return $result;
        });
        $r = $this->plugin($zip, $sidecar);
        $this->assertSame('trusted_test', $r->trust->result->reason);
        $this->assertDenied($r, 'package_changed_after_verification', 'toctou-plugin');

        // replacing the ORIGINAL upload after it was staged is harmless: the staged copy is what is verified+extracted
        $this->useGate();
        $upload = $this->tmpDir().'/upload.zip';
        copy($zip, $upload);
        $r = $this->plugin($upload, $sidecar);
        $this->assertTrue($r->success, $r->message);
    }

    // ---- ENFORCED ---------------------------------------------------------------------------------

    public function test_enforced_without_a_production_bootstrap_fails_closed_for_every_package(): void
    {
        config(['cms.package_trust.mode' => 'enforced']);
        $this->superAdmin = true;
        $zip = self::R6.'packages/tn-sample-1.0.0.zip';
        foreach (['no sidecar' => null, 'r6 sidecar' => $this->r6Sidecar('tn-sample-1.0.0')] as $case => $sidecar) {
            $r = $this->plugin($zip, $sidecar, $this->sha($zip));
            $this->assertSame(['INVALID', 'trust_store_unavailable', 'deny'], [$r->trust->result->classification->value, $r->trust->reason, $r->trust->outcome->value], $case);
            $this->assertFalse($r->trust->result->classification->overridable());
            $this->assertNoResidue('tn-sample');
        }
        // corrupt pinned bootstrap → same
        file_put_contents($this->root.'/trust/corrupt.json', '{"schema":');
        $this->useGate(productionBootstrap: $this->root.'/trust/corrupt.json');
        $this->assertSame('trust_store_unavailable', $this->plugin($zip, null)->trust->reason);
    }

    public function test_test_signed_package_is_denied_under_enforced_policy_and_cannot_be_overridden(): void
    {
        $this->r6Env(); // trust store seeded from the TEST bootstrap
        config(['cms.package_trust.mode' => 'enforced']);
        $this->superAdmin = true;
        $this->useGate(productionBootstrap: self::R6.'bootstrap.json', storeMode: 'enforced');
        $zip = self::R6.'packages/tn-sample-1.0.0.zip';
        $r = $this->plugin($zip, $this->r6Sidecar('tn-sample-1.0.0'), $this->sha($zip));
        $this->assertSame('INVALID', $r->trust->result->classification->value);
        $this->assertDenied($r, 'test_key_rejected', 'tn-sample');
    }

    public function test_unknown_mode_value_fails_closed(): void
    {
        config(['cms.package_trust.mode' => 'off']);
        $this->assertSame('enforced', app('cms.extension_installer')->trustMode()->value);
        $this->assertFalse($this->plugin($this->pluginZip('x-plugin', '1.0.0'), null)->success);
    }

    // ---- LEGACY -----------------------------------------------------------------------------------

    public function test_legacy_is_the_default_and_keeps_pre_bootstrap_installs_working_without_trust_claims(): void
    {
        $this->assertSame('legacy', app('cms.extension_installer')->trustMode()->value);
        $r = $this->plugin($this->pluginZip('legacy-plugin', '1.0.0'), null);
        $this->assertTrue($r->success, $r->message);
        $this->assertSame(['allow', 'legacy_unenforced', null], [$r->trust->outcome->value, $r->trust->reason, $r->trust->result]);
        // a sidecar does not turn LEGACY into a trust decision, and nothing is labelled trusted
        $r = $this->plugin(self::R6.'packages/tn-sample-1.0.0.zip', $this->r6Sidecar('tn-sample-1.0.0'));
        $this->assertTrue($r->success);
        $this->assertNull($r->trust->result);
        $this->assertArrayNotHasKey('classification', array_filter($r->toArray()['trust']));
    }

    // ---- Override (Super Admin, per attempt) --------------------------------------------------------

    public function test_super_admin_override_is_explicit_per_bytes_and_never_persists_trust(): void
    {
        $this->vectorEnv();
        $this->superAdmin = true;
        Log::spy();
        $zip = $this->pluginZip('ovr-plugin', '1.0.0');
        $sha = $this->sha($zip);

        $this->assertSame(O::RequireOverride, $this->plugin($zip, null)->trust->outcome, 'no confirmation → not installed');
        $this->assertSame(O::RequireOverride, $this->plugin($zip, null, str_repeat('a', 64))->trust->outcome, 'confirmation for other bytes');

        $r = $this->plugin($zip, null, $sha);
        $this->assertTrue($r->success, $r->message);
        $this->assertTrue($r->trust->overridden);
        $this->assertSame('UNSIGNED', $r->trust->result->classification->value, 'override never changes the classification');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx): bool => str_contains($msg, 'package trust override')
            && $ctx['sha256'] === $sha && $ctx['slug'] === 'ovr-plugin' && $ctx['version'] === '1.0.0' && $ctx['classification'] === 'UNSIGNED'
            && $ctx['type'] === 'plugin' && array_key_exists('actor_id', $ctx) && $ctx['outcome'] === 'installed')->once();

        // nothing persisted: the same bytes need a fresh confirmation next time
        $again = app('cms.extension_installer')->installPluginFromZip($zip, true, \Tests\Support\TrustedLifecycle::actor());
        $this->assertSame(O::RequireOverride, $again->trust->outcome);
        $this->assertSame([], glob($this->root.'/trust/test/*override*') ?: []);

        // unknown signer is overridable the same way
        $zip2 = $this->pluginZip('ovr2-plugin', '1.0.0');
        $r2 = $this->plugin($zip2, VectorSigner::sidecar('stranger', $this->fieldsFor($zip2, 'plugin', 'ovr2-plugin', '1.0.0')), $this->sha($zip2));
        $this->assertTrue($r2->success);
        $this->assertSame('UNKNOWN_SIGNER', $r2->trust->result->classification->value);
    }

    public function test_hard_deny_classes_cannot_be_overridden(): void
    {
        $this->r6Env();
        $this->superAdmin = true;
        $zip = self::R6.'packages/tn-sample-1.0.0.zip';
        $this->assertDenied($this->plugin($zip, '{not json', $this->sha($zip)), 'malformed_attestation', 'tn-sample');
    }

    public function test_a_rollback_verdict_is_a_hard_deny_through_the_installer(): void
    {
        // C-3 raises ROLLBACK for older trust METADATA; a manual install presents none, and C-3 maps
        // store-level failures to trust_store_unavailable. The installer must still hard-deny the class.
        config(['cms.package_trust.mode' => 'enforced']);
        $this->superAdmin = true;
        $zip = $this->pluginZip('rb-plugin', '1.0.0');
        $this->useGate(
            fn (string $path): PackageTrustResult => new PackageTrustResult(\TheNguyen\CMS\PackageTrust\TrustClassification::Rollback, 'rollback_detected', 'older metadata', (string) hash_file('sha256', $path), (int) filesize($path)),
            productionBootstrap: self::R6.'bootstrap.json',
        );
        $r = $this->plugin($zip, null, $this->sha($zip));
        $this->assertSame('ROLLBACK', $r->trust->result->classification->value);
        $this->assertDenied($r, 'rollback_detected', 'rb-plugin');
    }

    // ---- helpers ----------------------------------------------------------------------------------

    private function plugin(string $zip, ?string $sidecar, ?string $confirmed = null): InstallResult
    {
        return app('cms.extension_installer')->installPluginFromZip($zip, false, \Tests\Support\TrustedLifecycle::actor(), $sidecar, $confirmed);
    }

    private function assertDenied(InstallResult $r, string $reason, string $slug, string $case = ''): void
    {
        $this->assertFalse($r->success, $case.': '.$r->message);
        $this->assertNotSame(O::Allow, $r->trust->outcome, $case);
        $this->assertSame($reason, $r->trust->reason, $case);
        $this->assertContains($reason, $r->errors, $case);
        $this->assertNoResidue($slug);
    }

    /** §26: nothing executable, no destination, activation, registration, assets or temp residue. */
    private function assertNoResidue(string $slug): void
    {
        $this->assertDirectoryDoesNotExist($this->root.'/plugins/'.$slug);
        $this->assertDirectoryDoesNotExist($this->root.'/themes/'.$slug);
        $this->assertDirectoryDoesNotExist($this->root.'/public-vendor/'.$slug);
        $this->assertDirectoryDoesNotExist($this->root.'/public-themes/'.$slug);
        $this->assertFalse(app('cms.extension')->isPluginActive($slug));
        $this->assertNull(app('cms.extension')->findPlugin($slug));
        $leftovers = glob(storage_path('app/tncms-installer').'/*') ?: [];
        $this->assertSame([], $leftovers, 'installer temp residue');
    }

    private function r6Env(): void
    {
        config(['cms.package_trust.mode' => 'test', 'cms.package_trust.test_bootstrap' => self::R6.'bootstrap.json']);
        $state = TrustState::fromBootstrap($this->r6Json('bootstrap.json'))->withRoot($this->r6Json('root-2.json'))->withRevocations($this->r6Json('revocations-1.json'));
        (new TrustStateStore($this->root.'/trust/test'))->save($state);
    }

    private function vectorEnv(): void
    {
        $doc = MarketplaceR6VectorInteropTest::doc();
        file_put_contents($this->root.'/trust/vector-bootstrap.json', json_encode($doc['bootstrap'], JSON_UNESCAPED_SLASHES));
        config(['cms.package_trust.mode' => 'test', 'cms.package_trust.test_bootstrap' => $this->root.'/trust/vector-bootstrap.json']);
        $revocations = VectorSigner::envelope(['schema' => 'tncms.trust.revocations/v1', 'issuer' => 'tncms', 'environment' => 'test', 'sequence' => 2,
            'issued_at' => '2026-11-17T00:00:00Z', 'expires_at' => '2026-12-17T00:00:00Z',
            'entries' => [['kind' => 'key', 'kid' => VectorSigner::kid('pkg-2'), 'revoked_at' => '2026-11-17T00:00:00Z', 'reason' => 'TEST']]], 'release');
        (new TrustStateStore($this->root.'/trust/test'))->save(MarketplaceR6VectorInteropTest::stateAt(2)->withRevocations($revocations));
    }

    private function useGate(?callable $verify = null, ?string $productionBootstrap = null, string $storeMode = 'test'): void
    {
        $storeRoot = $this->root.'/trust';
        if ($storeMode === 'enforced' && is_dir($storeRoot.'/test')) {
            File::copyDirectory($storeRoot.'/test', $storeRoot.'/enforced');
        }
        $this->app->instance('cms.package_trust_gate', new ManualInstallTrustGate(
            verify: $verify,
            productionBootstrapPath: $productionBootstrap ?? $this->root.'/trust/no-production-bootstrap.json',
            storageRoot: $storeRoot,
            actorIsSuperAdmin: fn (): bool => $this->superAdmin,
        ));
        $this->app->forgetInstance('cms.extension_installer');
    }

    private function r6Sidecar(string $package): string
    {
        return (string) file_get_contents(self::R6.'packages/'.$package.'.attestation.json');
    }

    private function r6Json(string $file): array
    {
        return json_decode((string) file_get_contents(self::R6.$file), true, 512, JSON_THROW_ON_ERROR);
    }

    private function sha(string $path): string
    {
        return (string) hash_file('sha256', $path);
    }
}
