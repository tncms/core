<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityRevision;
use TheNguyen\CMS\Security\SerializedTransaction;
use Throwable;

/**
 * Recovery authentication (AR-1 §4). Inputs: e-mail, password, recovery code. Uses ONLY the
 * user provider's retrieveByCredentials(['email' => string]) + validateCredentials, inside a
 * Timebox of the guard's duration, with a dummy hash for unknown users. Never Auth::attempt,
 * login, once, loginUsingId or viaRemember: no guard user, no Login event, no recaller.
 * Every check is evaluated before one combined decision; the refusal is uniform.
 */
final class RecoveryAuthenticator
{
    public const PRE_COOKIE = 'tncms_recovery_pre';

    public function __construct(
        private readonly RecoveryCredentials $credentials,
        private readonly RecoverySessions $sessions,
        private readonly RecoveryThrottle $throttle,
    ) {}

    /**
     * @return array{status: 'ok'|'refused'|'throttled'|'unavailable', token?: string, retry_after?: int}
     */
    public function attempt(Request $request): array
    {
        // Pre-checks (all fail closed).
        $instance = RecoveryContext::instanceFingerprint();
        $origin = $this->trustedRoot();
        $pre = $request->cookies->get(self::PRE_COOKIE);
        $input = $request->request->all();
        $posted = $input['_token'] ?? null;

        if ($instance === null || $origin === null || ! $this->originMatches($request, $origin)
            || ! is_string($pre) || ! is_string($posted) || strlen($pre) !== 64 || ! hash_equals($pre, $posted)) {
            return ['status' => 'refused'];
        }

        $ip = (string) $request->ip();

        try {
            $wait = $this->throttle->admit($ip);

            if ($wait > 0) {
                return ['status' => 'throttled', 'retry_after' => $wait];
            }
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }

        // all(): InputBag::get() throws (400) on non-scalar input; arrays are simply refused (NF-6).
        $email = $input['email'] ?? null;
        $password = $input['password'] ?? null;
        $code = $input['code'] ?? null;
        $email = is_string($email) ? $email : '';
        $password = is_string($password) ? $password : '';
        $code = is_string($code) ? trim($code) : '';

        try {
            $this->dummyHash(); // warm on every path, outside the decision, so both paths cost the same
            $outcome = (new Timebox)->call(fn (): array => $this->decide($email, $password, $code, $origin, $instance), (int) config('auth.timebox_duration', 200000));
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }

        if ($outcome['valid_selector_failure']) {
            try {
                $this->throttle->validSelectorFailure();
            } catch (Throwable) {
                // The refusal stands; the back-off is a delay, not a control the operator needs.
            }
        }

        if ($outcome['token'] === null) {
            app('cms.security_audit')->recordDenial('recovery.login', SecurityActor::guest(), 'recovery', null, 'refused');

            return ['status' => 'refused'];
        }

        return ['status' => 'ok', 'token' => $outcome['token']];
    }

    /** @return array{token: ?string, valid_selector_failure: bool} */
    private function decide(string $email, string $password, string $code, string $site, string $instance): array
    {
        $provider = app('auth')->createUserProvider((string) config('auth.guards.web.provider', 'users'));
        $user = $email === '' ? null : $provider->retrieveByCredentials(['email' => $email]);

        // Exactly ONE hash verification on every path (review S-3): the user's hash for a known
        // e-mail, a dummy hash of the same driver and cost for an unknown one. No early exit.
        if ($user instanceof Authenticatable) {
            $passwordOk = $provider->validateCredentials($user, ['password' => $password]) && $password !== '';
        } else {
            Hash::check($password, $this->dummyHash());
            $user = null;
            $passwordOk = false;
        }

        $superAdmin = $user !== null && $this->isSuperAdmin($user);
        [$selector, $secret] = preg_match('/^([0-9a-f]{16})\.([0-9a-f]{32})$/', $code, $m) === 1 ? [$m[1], $m[2]] : ['', ''];

        return SerializedTransaction::run(SerializedTransaction::EXTENSION_STATE, function () use ($user, $passwordOk, $superAdmin, $selector, $secret, $site, $instance): array {
            $state = $this->credentials->read();
            $found = $selector === '' ? null : RecoveryCredentials::findBySelector($state, $selector);
            $now = \Illuminate\Support\Carbon::now()->getTimestamp();
            $validSelector = false;
            $verified = false;
            $issuerOk = false;

            if ($found !== null) {
                [$issuerId, $index, $entry, $kit] = $found;
                $validSelector = ($entry['consumed_at'] ?? null) === null
                    && ($entry['disabled_at'] ?? null) === null
                    && (int) ($kit['expires_at'] ?? 0) > $now;
                $expected = RecoveryCredentials::verifier($site, $issuerId, (int) ($kit['issuer_revision'] ?? -1), (int) ($kit['kit_generation'] ?? -1), $selector, $secret);
                $verified = $validSelector && hash_equals((string) ($entry['v'] ?? ''), $expected);
                $issuerOk = $user !== null && (int) $user->getAuthIdentifier() === $issuerId
                    && SecurityRevision::of($user) === (int) ($kit['issuer_revision'] ?? -1);
            }

            // One combined decision; no branch above returned early.
            $ok = $user !== null && $passwordOk && $superAdmin && $verified && $issuerOk;

            if (! $ok) {
                if ($validSelector) {
                    $failures = (int) ($entry['failures'] ?? 0) + 1;
                    $state['issuers'][(string) $issuerId]['codes'][$index]['failures'] = $failures;

                    if ($failures >= RecoveryPolicy::PER_CODE_FAILURES) {
                        $state['issuers'][(string) $issuerId]['codes'][$index]['disabled_at'] = $now;
                        app('cms.security_audit')->recordMutation('recovery.code.disabled', SecurityActor::guest(), 'user', $issuerId, null, ['failures' => $failures]);
                    }

                    $this->credentials->write($state);
                }

                return ['token' => null, 'valid_selector_failure' => $validSelector];
            }

            // Commit: consume the code, replace any recovery session, audit; all or nothing.
            $state['issuers'][(string) $issuerId]['codes'][$index]['consumed_at'] = $now;
            $this->credentials->write($state);
            $token = $this->sessions->start($user, $instance);
            app('cms.security_audit')->recordMutation('recovery.login', SecurityActor::user($user), 'user', (int) $user->getAuthIdentifier(), null, ['instance' => substr($instance, 0, 12), 'generation' => $this->sessions->generation()]);

            return ['token' => $token, 'valid_selector_failure' => false];
        });
    }

    /**
     * A dummy hash produced with the configured hasher (same algorithm and cost as real hashes),
     * computed once and kept in the application cache, so the unknown-user path verifies exactly
     * one hash and never pays for hashing a new one.
     */
    private function dummyHash(): string
    {
        $key = 'tncms:recovery:dummy-hash:'.sha1((string) json_encode([config('hashing.driver'), config('hashing.bcrypt'), config('hashing.argon')]));

        return (string) \Illuminate\Support\Facades\Cache::rememberForever($key, static fn (): string => Hash::make(Str::random(40)));
    }

    public function trustedRoot(): ?string
    {
        try {
            return $this->credentials->siteBinding();
        } catch (Throwable) {
            return null;
        }
    }

    public function originMatches(Request $request, string $root): bool
    {
        $origin = $request->headers->get('Origin');
        $parts = parse_url($root);

        if (! is_string($origin) || ! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $expected = strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));

        return hash_equals($expected, strtolower(rtrim($origin, '/')));
    }

    public function isSuperAdmin(Authenticatable $user): bool
    {
        try {
            $permissions = app('cms.permission');
            $permissions->flushResolutionCache();

            return $permissions->isSuperAdmin($user);
        } catch (Throwable) {
            return false;
        }
    }
}
