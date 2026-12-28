<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/**
 * The manual extension-install trust boundary.
 *
 *   installer-owned staged ZIP → mode → pinned trust state → package trust verifier →
 *   PackageTrustResult → ManualInstallPolicy → ManualInstallDecision
 *
 * It verifies the IMMUTABLE STAGED BYTES the installer will extract (never the
 * uploaded path, an extracted tree or a final extension directory), does no
 * network I/O, never activates anything and contains no cryptography of its own
 * — C-3 ({@see PackageTrustVerifier}) is the only verifier.
 *
 * Trust state: TEST mode pins the configured `cms.package_trust.test_bootstrap`;
 * ENFORCED pins the production bootstrap shipped by Core (none ships in R1). The
 * persisted floors live in separate per-mode stores so TEST material can never
 * seed production state. In an active mode, a missing/unreadable/corrupt
 * bootstrap or store is INVALID (trust_store_unavailable) — never UNSIGNED.
 */
class ManualInstallTrustGate
{
    /** Core-pinned production bootstrap (absent until the production root ceremony; RB-1). */
    public const PRODUCTION_BOOTSTRAP = __DIR__.'/../../resources/trust/production-bootstrap.json';

    /** @var callable(string, ?string, ?TrustState, TrustContext, ?PackageIdentity): PackageTrustResult */
    private $verify;

    public function __construct(
        private readonly ManualInstallPolicy $policy = new ManualInstallPolicy,
        private readonly PackageManifestReader $manifests = new PackageManifestReader,
        ?callable $verify = null,
        private readonly ?string $productionBootstrapPath = null,
        private readonly ?string $storageRoot = null,
        private readonly ?\Closure $actorIsSuperAdmin = null,
    ) {
        $verifier = new PackageTrustVerifier;
        $this->verify = $verify ?? static fn (string $path, ?string $sidecar, ?TrustState $state, TrustContext $context, ?PackageIdentity $expected): PackageTrustResult => $verifier->verify($path, $sidecar, $state, $context, $expected);
    }

    public function mode(): PackageTrustMode
    {
        return PackageTrustMode::configured();
    }

    /**
     * @param  'plugin'|'theme'  $type
     * @param  string  $stagedZip  installer-owned private copy whose exact bytes will be extracted
     * @param  string|null  $sidecar  attestation sidecar JSON text supplied with the upload (null = none)
     * @param  string|null  $confirmedSha256  Super Admin override confirmation for these exact bytes
     */
    public function evaluate(string $type, string $stagedZip, ?string $sidecar, ?string $confirmedSha256 = null, ?\TheNguyen\CMS\Security\LifecycleActor $actor = null): ManualInstallDecision
    {
        $mode = $this->mode();
        if (! $mode->isActive()) {
            return new ManualInstallDecision(ManualInstallOutcome::Allow, $mode, 'legacy_unenforced');
        }

        $state = $this->state($mode);
        if ($state === null) {
            $sha = is_file($stagedZip) ? hash_file('sha256', $stagedZip) : false;
            $size = is_file($stagedZip) ? filesize($stagedZip) : false;
            $result = new PackageTrustResult(TrustClassification::Invalid, 'trust_store_unavailable',
                'No verified trust store is available for the selected trust mode.', is_string($sha) ? $sha : null, is_int($size) ? $size : null);

            return $this->policy->decide($mode, $result);
        }

        $context = $mode === PackageTrustMode::Test ? TrustContext::nonProduction() : TrustContext::production();
        $declared = $this->manifests->read($stagedZip, $type);
        // The installer's type is authoritative; slug/version come from the manifest inside the bytes.
        $expected = new PackageIdentity($type, $declared?->slug ?? '', $declared?->version ?? '');
        $result = ($this->verify)($stagedZip, $sidecar, $state, $context, $expected);

        return $this->policy->decide($mode, $result, $confirmedSha256, $this->actorMayOverride($actor))
            ->withDeclared($declared);
    }

    private function state(PackageTrustMode $mode): ?TrustState
    {
        $path = $mode === PackageTrustMode::Test ? config('cms.package_trust.test_bootstrap') : ($this->productionBootstrapPath ?? self::PRODUCTION_BOOTSTRAP);
        if (! is_string($path) || $path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        try {
            $bootstrap = Tncj1::decodeStrict((string) file_get_contents($path));
            if (! is_array($bootstrap)) {
                return null;
            }
            $root = $this->storageRoot ?? (\function_exists('storage_path') ? storage_path('app/private/cms-trust') : sys_get_temp_dir().'/cms-trust');

            return (new TrustStateStore($root.DIRECTORY_SEPARATOR.$mode->value))->load($bootstrap);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Decided by the lifecycle actor running the install, never by the web session's user. A system,
     * console or recovery actor, or no actor at all, cannot override (fail closed).
     */
    private function actorMayOverride(?\TheNguyen\CMS\Security\LifecycleActor $actor): bool
    {
        if ($this->actorIsSuperAdmin !== null) {
            return (bool) ($this->actorIsSuperAdmin)();
        }
        try {
            $user = $actor?->interactiveUser();

            return $user !== null && app('cms.permission')->isSuperAdmin($user);
        } catch (\Throwable) {
            return false;
        }
    }
}
