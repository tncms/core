<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\AdminAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use TheNguyen\CMS\FaultIsolation\ExtensionTaint;
use TheNguyen\CMS\Security\Settings\ProtectedSettingGrant;
use TheNguyen\CMS\Services\ExtensionManager;
use TheNguyen\CMS\Support\Plugin;
use Throwable;

/**
 * Core authority for plugin admin-authentication steps (P09 G3, Gate 004). See {@see AdminAuthProvider}.
 *
 * Which steps are required comes from data Core trusts, never from running plugin code: the plugin.json of each
 * configured-active plugin (pinned by its activation record) and a Core-owned enrollment list of the plugins that ever
 * declared a step. A required plugin that is not running cleanly (missing, invalid, activation required, unloadable,
 * tainted) or whose provider does not resolve, misbehaves or throws makes admin access UNAVAILABLE: fail-closed until it
 * runs again or an authorized lifecycle (admin, recovery or CLI) deactivates it, which ends the requirement.
 *
 * Completion is per session and per user, cleared on every login, recorded only after Core re-checks the user and the
 * provider, refused for a factor fingerprint already used (any session) and followed by a session id regeneration.
 */
final class AdminAuthGate
{
    public const ENROLLED_KEY = 'extensions.admin_auth_enrolled';

    public const SESSION_KEY = 'cms.admin_auth';

    public const INTENDED_KEY = 'cms.admin_auth_intended';

    /** Seconds a used factor fingerprint stays refused (covers a TOTP drift window many times over). */
    private const REPLAY_TTL = 900;

    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9-]{0,39}$/';

    /**
     * @return array{0: 'allow'}|array{0: 'challenge', 1: string, 2: string}|array{0: 'unavailable', 1: string}
     *                                                                                                          [allow] | [challenge, path, id] | [unavailable, reason]
     */
    public function decide(Authenticatable $user, ?Session $session): array
    {
        $resolved = $this->resolve();

        if (is_string($resolved)) {
            return ['unavailable', $resolved];
        }

        $done = $this->completed($session, $user);

        foreach ($resolved as $entry) {
            $requires = $this->guarded($entry['slug'], 'admin_auth', static fn (): mixed => $entry['provider']->requiresChallenge($user));

            if (! is_bool($requires)) {
                return ['unavailable', $entry['id'].': provider failed'];
            }

            if ($requires && ! isset($done[$entry['id']])) {
                return ['challenge', $entry['path'], $entry['id']];
            }
        }

        return ['allow'];
    }

    /**
     * Record that the current admin user completed $provider's challenge. The caller (the provider's challenge
     * page) has verified the factor; $fingerprint identifies the factor value used (e.g. "totp:<step>"), so the same
     * value can never complete a challenge twice. Returns the same-site URL to continue to.
     *
     * @throws AdminAuthException
     */
    public function complete(Request $request, AdminAuthProvider $provider, string $fingerprint): string
    {
        $user = $request->user();

        if ($user === null || ! $request->hasSession()) {
            throw new AdminAuthException('not_authenticated');
        }

        $resolved = $this->resolve();

        if (is_string($resolved)) {
            throw new AdminAuthException('unavailable');
        }

        $entry = null;
        foreach ($resolved as $candidate) {
            if ($provider::class === $candidate['provider']::class) {
                $entry = $candidate;
            }
        }

        $fingerprint = trim($fingerprint);

        if ($entry === null) {
            throw new AdminAuthException('unknown_provider');
        }

        if ($fingerprint === '' || strlen($fingerprint) > 200) {
            throw new AdminAuthException('invalid_fingerprint');
        }

        $id = (string) $user->getAuthIdentifier();

        // Atomic across sessions and concurrent requests: only the first use of a factor value counts.
        if (! Cache::add('cms:admin_auth:factor:'.hash('sha256', $entry['id']."\0".$id."\0".$fingerprint), 1, self::REPLAY_TTL)) {
            throw new AdminAuthException('replayed');
        }

        $session = $request->session();
        $done = $this->completed($session, $user);
        $done[$entry['id']] = time();
        $intended = $session->pull(self::INTENDED_KEY);

        $session->migrate(true);
        $session->put(self::SESSION_KEY, ['uid' => $id, 'done' => $done]);

        return is_string($intended) && self::isSameSitePath($intended) ? $intended : url(self::adminPath());
    }

    /** Every login starts without completed steps (password, remember-me and recovery-ended logins alike). */
    public static function forget(Session $session): void
    {
        $session->forget([self::SESSION_KEY, self::INTENDED_KEY]);
    }

    /**
     * The required providers in run order, or the reason admin access is unavailable.
     *
     * @return list<array{id: string, slug: string, path: string, provider: AdminAuthProvider}>|string
     */
    public function resolve(): array|string
    {
        /** @var ExtensionManager $extensions */
        $extensions = app('cms.extension');
        $states = $extensions->configuredActiveStates();
        $enrolled = $this->enrolled();

        if ($states === [] && $enrolled === []) {
            return [];
        }

        $declared = [];
        $required = [];

        foreach ($states as $slug => $state) {
            $plugin = $extensions->findPlugin($slug);
            $classes = $plugin === null ? [] : self::declaredProviders($plugin);

            if ($classes === null || $classes !== []) {
                $declared[$slug] = $classes;
                $required[$slug] = true;
            } elseif (in_array($slug, $enrolled, true) && $state !== ExtensionManager::STATE_ACTIVE) {
                // Enrolled and not running as recorded: the declaration cannot be trusted or read. Fail closed.
                $required[$slug] = true;
            }
        }

        // Enrollment follows the configured-active set: added on declaration, dropped once a lifecycle deactivated the
        // plugin or an activated version no longer declares a step.
        $next = array_keys($declared + array_filter(array_flip($enrolled), static fn (string $slug): bool => isset($required[$slug]), ARRAY_FILTER_USE_KEY));
        sort($next);

        if ($next !== $enrolled) {
            $this->storeEnrolled($next);
        }

        $out = [];
        $failure = ExtensionTaint::failure();

        foreach (array_keys($required) as $slug) {
            $state = $states[$slug] ?? ExtensionManager::STATE_MISSING;
            $plugin = $extensions->findPlugin($slug);

            if ($state !== ExtensionManager::STATE_ACTIVE || $plugin === null || $extensions->isPluginUnloadable($slug)
                || ($failure !== null && $failure['source'] === 'plugin:'.$slug) || ($declared[$slug] ?? null) === null) {
                return $slug.': admin authentication provider unavailable ('.$state.')';
            }

            foreach ($declared[$slug] as $class) {
                $entry = $this->instantiate($extensions, $plugin, $class);

                if ($entry === null) {
                    return $slug.': admin authentication provider invalid';
                }

                foreach ($out as $existing) {
                    if ($existing['id'] === $entry['id']) {
                        return $entry['id'].': conflicting admin authentication providers';
                    }
                }

                $out[] = $entry;
            }
        }

        usort($out, static fn (array $a, array $b): int => [$a['priority'], $a['id']] <=> [$b['priority'], $b['id']]);

        return array_map(static fn (array $e): array => ['id' => $e['id'], 'slug' => $e['slug'], 'path' => $e['path'], 'provider' => $e['provider']], $out);
    }

    /** @return array{id: string, slug: string, path: string, priority: int, provider: AdminAuthProvider}|null */
    private function instantiate(ExtensionManager $extensions, Plugin $plugin, string $class): ?array
    {
        if (! $extensions->providerFileResolves($plugin, $class)) {
            return null;
        }

        $made = $this->guarded($plugin->slug, 'admin_auth', static function () use ($class): ?array {
            $provider = app()->make($class);

            if (! $provider instanceof AdminAuthProvider) {
                return null;
            }

            return [$provider, $provider->key(), $provider->priority(), $provider->challengePath()];
        });

        if (! is_array($made)) {
            return null;
        }

        [$provider, $key, $priority, $path] = $made;

        if (preg_match(self::KEY_PATTERN, $key) !== 1 || ! self::isChallengePath($path)) {
            return null;
        }

        return ['id' => $plugin->slug.':'.$key, 'slug' => $plugin->slug, 'path' => $path, 'priority' => $priority, 'provider' => $provider];
    }

    /** Run plugin code; a Throwable taints the plugin for this process and yields null (fail-closed for the caller). */
    private function guarded(string $slug, string $stage, \Closure $run): mixed
    {
        ExtensionTaint::enter('plugin:'.$slug, $stage);

        try {
            return $run();
        } catch (Throwable $e) {
            ExtensionTaint::mark('plugin:'.$slug, $stage, $e);

            return null;
        } finally {
            ExtensionTaint::leave();
        }
    }

    /**
     * Provider classes declared in the plugin's manifest; [] when it declares none, null when the declaration is
     * malformed (which fails closed).
     *
     * @return list<string>|null
     */
    private static function declaredProviders(Plugin $plugin): ?array
    {
        $raw = @file_get_contents($plugin->path.DIRECTORY_SEPARATOR.'plugin.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($data) || ! array_key_exists('admin_auth', $data)) {
            return [];
        }

        $providers = is_array($data['admin_auth']) ? ($data['admin_auth']['providers'] ?? null) : null;

        if (! is_array($providers) || $providers === [] || ! array_is_list($providers)) {
            return null;
        }

        foreach ($providers as $class) {
            if (! is_string($class) || $class === '') {
                return null;
            }
        }

        return array_values(array_unique(array_map(static fn (string $c): string => ltrim($c, '\\'), $providers)));
    }

    /** @return array<string, int> completed provider id => time, for this user in this session */
    private function completed(?Session $session, Authenticatable $user): array
    {
        $state = $session?->get(self::SESSION_KEY);

        if (! is_array($state) || ($state['uid'] ?? null) !== (string) $user->getAuthIdentifier() || ! is_array($state['done'] ?? null)) {
            return [];
        }

        return array_filter($state['done'], static fn ($v, $k): bool => is_string($k) && is_int($v), ARRAY_FILTER_USE_BOTH);
    }

    /** @return list<string> */
    private function enrolled(): array
    {
        $value = settings()->readCommitted(self::ENROLLED_KEY, []);
        $slugs = is_array($value) ? array_values(array_filter($value, static fn ($s): bool => is_string($s) && $s !== '')) : [];
        sort($slugs);

        return array_values(array_unique($slugs));
    }

    /** @param  list<string>  $slugs */
    private function storeEnrolled(array $slugs): void
    {
        try {
            settings()->writeProtected(ProtectedSettingGrant::issue(), self::ENROLLED_KEY, $slugs, 'array', [
                'is_public' => false,
                'autoload' => true,
                'description' => 'Plugins that declared an admin authentication provider',
            ]);
        } catch (Throwable $e) {
            // The decision above already uses the computed requirement; a failed write never relaxes it.
            Log::warning('Admin authentication enrollment could not be stored.', ['exception' => $e::class]);
        }
    }

    public static function adminPath(): string
    {
        try {
            return '/'.trim((string) \Filament\Facades\Filament::getPanel('admin')->getPath(), '/');
        } catch (Throwable) {
            return '/admin';
        }
    }

    /** A same-site absolute path ("/x"), not protocol-relative, without a scheme, backslash or control character. */
    public static function isSameSitePath(string $path): bool
    {
        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && preg_match('/[\\\\\x00-\x1F\x7F]/', $path) !== 1
            && ! str_contains($path, '://');
    }

    private static function isChallengePath(string $path): bool
    {
        if (! self::isSameSitePath($path) || strlen($path) > 255) {
            return false;
        }

        $bare = '/'.ltrim((string) parse_url($path, PHP_URL_PATH), '/');

        foreach ([self::adminPath(), '/upgrade', '/livewire'] as $protected) {
            if ($bare === $protected || str_starts_with($bare, rtrim($protected, '/').'/')) {
                return false;
            }
        }

        return ! Str::contains($bare, ['/../', '/./']) && ! str_ends_with($bare, '/..');
    }
}
