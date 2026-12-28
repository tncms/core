<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Contracts\Auth\Authenticatable;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\Settings\ProtectedSettingGrant;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Security\TrustedOrigin;

/**
 * Recovery credential kits (AR-1 §3). A kit is K single-use `selector.secret` codes issued
 * in the NORMAL context by an effective Super Administrator with recent authentication (or a
 * console operator), per issuer, under a per-issuer kit generation. Only verifier data is
 * stored, in the SYSTEM-class key `extensions.recovery_credentials` (NOD-6 provisional:
 * existing cms_settings, autoload=false, is_public=false), single owner: this class.
 *
 * Plaintext codes are returned once to the caller and never logged, journaled, cached or
 * written to a file. Verifier: SHA-256 over a domain tag, the site binding (TrustedOrigin),
 * the issuer id and security revision, the kit generation, the selector and the secret.
 */
final class RecoveryCredentials
{
    public const KEY = 'extensions.recovery_credentials';

    private const DOMAIN = 'tncms-recovery-v1';

    /**
     * Issue a new kit for $issuer, invalidating every older code of that issuer.
     *
     * @return list<string> the plaintext codes (shown once)
     */
    public function issue(Authenticatable $issuer, ?SystemContext $console = null): array
    {
        if (RecoveryContext::active()) {
            throw new SecurityInvariantViolation('recovery_context', 'Recovery kits are issued only in the normal context.');
        }

        $this->assertIssuer($issuer, $console);
        $site = $this->siteBinding();
        $userId = (int) $issuer->getAuthIdentifier();
        $revision = SecurityRevision::of($issuer);
        $codes = [];

        SerializedTransaction::run(SerializedTransaction::EXTENSION_STATE, function () use ($issuer, $console, $site, $userId, $revision, &$codes): void {
            $state = $this->read();
            $generation = (int) ($state['issuers'][(string) $userId]['kit_generation'] ?? 0) + 1;
            $entries = [];

            for ($i = 0; $i < RecoveryPolicy::KIT_SIZE; $i++) {
                $selector = bin2hex(random_bytes(RecoveryPolicy::SELECTOR_BYTES));
                $secret = bin2hex(random_bytes(RecoveryPolicy::SECRET_BYTES));
                $codes[] = $selector.'.'.$secret;
                $entries[] = [
                    'sel' => hash('sha256', $selector),
                    'v' => self::verifier($site, $userId, $revision, $generation, $selector, $secret),
                    'failures' => 0,
                    'consumed_at' => null,
                ];
            }

            $state['issuers'][(string) $userId] = [
                'kit_generation' => $generation,
                'issuer_revision' => $revision,
                'issued_at' => \Illuminate\Support\Carbon::now()->getTimestamp(),
                'expires_at' => \Illuminate\Support\Carbon::now()->getTimestamp() + RecoveryPolicy::KIT_LIFETIME_DAYS * 86400,
                'codes' => $entries,
            ];

            $this->write($state);
            app('cms.security_audit')->recordMutation('recovery.kit.issue', $console !== null ? SecurityActor::system($console) : SecurityActor::user($issuer), 'user', $userId, null, ['generation' => $generation, 'size' => RecoveryPolicy::KIT_SIZE, 'expires_days' => RecoveryPolicy::KIT_LIFETIME_DAYS]);
        });

        return $codes;
    }

    /** Revoke the issuer's kit (generation bump, codes removed). */
    public function revoke(Authenticatable $issuer, ?SystemContext $console = null): void
    {
        $this->assertIssuer($issuer, $console);
        $userId = (int) $issuer->getAuthIdentifier();

        SerializedTransaction::run(SerializedTransaction::EXTENSION_STATE, function () use ($issuer, $console, $userId): void {
            $state = $this->read();
            $generation = (int) ($state['issuers'][(string) $userId]['kit_generation'] ?? 0) + 1;
            $state['issuers'][(string) $userId] = ['kit_generation' => $generation, 'codes' => []];
            $this->write($state);
            app('cms.security_audit')->recordMutation('recovery.kit.revoke', $console !== null ? SecurityActor::system($console) : SecurityActor::user($issuer), 'user', $userId, null, ['generation' => $generation]);
        });
    }

    /** Whether $issuer holds an unexpired kit with at least one usable code (admin notice). */
    public function hasUsableKit(Authenticatable $issuer): bool
    {
        $kit = $this->read()['issuers'][(string) $issuer->getAuthIdentifier()] ?? null;

        // A security-revision bump (password change, NOD-2 B after a mutating recovery) voids the kit:
        // its verifiers are bound to the issuer revision (AR-1 §3), so it must not be reported usable.
        // P07-NEW-008: the same code rules as recovery login (not consumed, not disabled), and the issuer revision as
        // stored now, not as loaded earlier in this request.
        return is_array($kit) && (int) ($kit['expires_at'] ?? 0) > \Illuminate\Support\Carbon::now()->getTimestamp()
            && (int) ($kit['issuer_revision'] ?? -1) === self::currentRevision($issuer)
            && array_filter((array) ($kit['codes'] ?? []), static fn ($c): bool => is_array($c)
                && ($c['consumed_at'] ?? null) === null && ($c['disabled_at'] ?? null) === null) !== [];
    }

    private static function currentRevision(Authenticatable $issuer): int
    {
        if ($issuer instanceof \Illuminate\Database\Eloquent\Model && SecurityRevision::columnPresent()) {
            $stored = $issuer->newQuery()->whereKey($issuer->getKey())->value(SecurityRevision::COLUMN);

            if ($stored !== null) {
                return (int) $stored;
            }
        }

        return SecurityRevision::of($issuer);
    }

    /** Days before expiry from which the admin notice warns (AR-1 §3.3). */
    public const NOTICE_DAYS = 14;

    /**
     * The normal-admin notice for a Super Administrator (AR-1 §3.3): whenever they hold no valid
     * kit, and before their kit expires. Null for other users or when nothing is due. Never
     * throws (a notice must not break the panel).
     */
    public function adminNotice(?Authenticatable $user): ?string
    {
        try {
            if ($user === null || RecoveryContext::active() || ! app('cms.permission')->isSuperAdmin($user)) {
                return null;
            }

            if (! $this->hasUsableKit($user)) {
                return 'You hold no valid recovery kit. Without one, the site cannot be recovered without shell access.';
            }

            $expires = (int) ($this->read()['issuers'][(string) $user->getAuthIdentifier()]['expires_at'] ?? 0);

            return $expires - \Illuminate\Support\Carbon::now()->getTimestamp() <= self::NOTICE_DAYS * 86400
                ? 'Your recovery kit expires on '.gmdate('Y-m-d', $expires).'. Issue a new kit before then.'
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** The rendered admin notice, or '' (never throws: a notice must not break the panel). */
    public function adminNoticeHtml(?Authenticatable $user): string
    {
        $notice = $this->adminNotice($user);

        try {
            return $notice === null ? '' : view('cms::recovery.admin-notice', ['notice' => $notice])->render();
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Find the stored code whose selector matches. Returns [issuerId, index, entry, kit] or null.
     * Constant work per stored code; the selector is compared by hash.
     *
     * @param  array<string, mixed>  $state
     * @return array{0: int, 1: int, 2: array, 3: array}|null
     */
    public static function findBySelector(array $state, string $selector): ?array
    {
        $needle = hash('sha256', $selector);
        $found = null;

        foreach ((array) ($state['issuers'] ?? []) as $issuerId => $kit) {
            foreach ((array) ($kit['codes'] ?? []) as $i => $entry) {
                if (is_array($entry) && is_string($entry['sel'] ?? null) && hash_equals($entry['sel'], $needle)) {
                    $found ??= [(int) $issuerId, (int) $i, $entry, (array) $kit];
                }
            }
        }

        return $found;
    }

    public static function verifier(string $site, int $userId, int $revision, int $generation, string $selector, string $secret): string
    {
        return hash('sha256', implode("\0", [self::DOMAIN, $site, (string) $userId, (string) $revision, (string) $generation, $selector, $secret]));
    }

    /** The committed state (never the settings cache). @return array<string, mixed> */
    public function read(): array
    {
        $value = settings()->readCommitted(self::KEY, []);

        return is_array($value) ? $value : [];
    }

    /** @param  array<string, mixed>  $state */
    public function write(array $state): void
    {
        settings()->writeProtected(ProtectedSettingGrant::issue(), self::KEY, $state, 'array', [
            'is_public' => false,
            'autoload' => false,
            'description' => 'Recovery credential verifiers (Fault Isolation AR-1)',
        ]);
    }

    /** The canonical origin from the validated APP_URL. Unusable: refuse (fail closed). */
    public function siteBinding(): string
    {
        return app(TrustedOrigin::class)->root();
    }

    private function assertIssuer(Authenticatable $issuer, ?SystemContext $console): void
    {
        $permissions = app('cms.permission');
        $permissions->flushResolutionCache();

        if (! $permissions->isSuperAdmin($issuer)) {
            throw new SecurityInvariantViolation('not_super_admin', 'Only a Super Administrator holds a recovery kit.');
        }

        if ($console !== null) {
            $console->assertAllows(SystemContext::CAP_IDENTITY_RECOVERY);

            return;
        }

        if (! RecentAuthentication::isValidFor($issuer)) {
            throw new SecurityInvariantViolation('reauth_required', 'Confirm your password first.');
        }
    }
}
