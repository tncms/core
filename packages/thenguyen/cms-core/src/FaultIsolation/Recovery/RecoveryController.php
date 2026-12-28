<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use TheNguyen\CMS\FaultIsolation\CoreFailurePage;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use Throwable;

/**
 * RA-1…RA-7 (AR-2 §3). Core-rendered Blade with plain HTML forms; no Filament, no Livewire,
 * no normal session. Every authenticated action re-validates the recovery session (L4); every
 * POST needs the per-session CSRF token and an Origin equal to the trusted origin. Posted
 * values are never echoed. Mutations re-check the session inside the EXTENSION_STATE
 * transaction that commits them (check-at-use).
 */
final class RecoveryController
{
    public function __construct(
        private readonly RecoveryAuthenticator $auth,
        private readonly RecoverySessions $sessions,
    ) {}

    // RA-1
    public function loginForm(Request $request): Response
    {
        $pre = bin2hex(random_bytes(32));

        return response()->view('cms::recovery.login', ['pre' => $pre, 'error' => null])
            ->withCookie($this->cookie(RecoveryAuthenticator::PRE_COOKIE, $pre, $request, 15));
    }

    // RA-2
    public function login(Request $request): Response
    {
        $result = $this->auth->attempt($request);

        return match ($result['status']) {
            'ok' => redirect('/'.RecoveryContext::ROUTE_PREFIX)
                ->withCookie($this->cookie(RecoverySessions::COOKIE, $result['token'], $request, (int) (RecoveryPolicy::SESSION_ABSOLUTE_SECONDS / 60)))
                ->withCookie($this->forget(RecoveryAuthenticator::PRE_COOKIE, $request)),
            'throttled' => $this->message($request, 429, 'Too many attempts. Try again later.', ['Retry-After' => (string) $result['retry_after']]),
            'unavailable' => CoreFailurePage::response(503, $request),
            default => $this->refused($request),
        };
    }

    // RA-3
    public function home(Request $request): Response
    {
        $session = $this->sessions->validate($this->token($request));

        if ($session === null) {
            return redirect('/'.RecoveryContext::ROUTE_PREFIX.'/login');
        }

        return response()->view('cms::recovery.home', [
            'csrf' => RecoverySessions::csrfFor((string) $this->token($request)),
            'plugins' => app('cms.extension')->configuredActiveStates(),
            'installed' => array_map(static fn ($p): array => ['slug' => $p->slug, 'version' => $p->version], app('cms.extension')->plugins()),
            'theme' => ['committed' => app('cms.theme')->committedActiveSlug(), 'state' => app('cms.theme')->committedState()],
            'incomplete' => array_map(static fn (array $r): array => ['action' => $r['action'], 'target' => $r['target'] ?? null, 'occurred_at' => $r['occurred_at']], $this->incomplete()),
            'notice' => is_string($request->query('r')) ? substr(preg_replace('/[^a-z_]/', '', $request->query('r')) ?? '', 0, 32) : null,
        ]);
    }

    // RA-4
    public function deactivate(Request $request, string $slug): Response
    {
        return $this->mutation($request, function (LifecycleActor $actor) use ($slug): string {
            // {slug} must be in the committed active set (read committed).
            if (! app('cms.extension')->isPluginActiveCommitted($slug)) {
                return 'not_active';
            }

            return app('cms.plugin_lifecycle')->deactivate($slug, $actor) ? 'deactivated' : 'refused';
        });
    }

    // RA-5
    public function themeFallback(Request $request): Response
    {
        return $this->mutation($request, fn (LifecycleActor $actor): string => app('cms.theme')->fallbackToCoreDefault($actor) ? 'theme_fallback' : 'refused');
    }

    // RA-6
    public function reconcileCaches(Request $request): Response
    {
        return $this->mutation($request, static function (): string {
            (new CacheReconciler)->run();

            return 'caches';
        }, journaled: false);
    }

    // RA-7
    public function end(Request $request): Response
    {
        [$session, $deny] = $this->authorizePost($request);

        if ($deny !== null) {
            return $deny;
        }

        try {
            $this->sessions->terminate('explicit', $this->user((int) $session['user_id']));
            $text = 'Recovery ended. Remove the trigger file, then sign in normally.';
        } catch (Throwable) {
            $text = 'Termination was NOT confirmed. Remove the trigger file; the session also expires on its own.';
        }

        return $this->message($request, 200, $text)->withCookie($this->forget(RecoverySessions::COOKIE, $request));
    }

    /**
     * Run one allowlisted mutation with the recovery actor, whose check-at-use re-validates the
     * session inside the transaction that commits the state change.
     */
    private function mutation(Request $request, \Closure $run, bool $journaled = true): Response
    {
        [$session, $deny] = $this->authorizePost($request);

        if ($deny !== null) {
            return $deny;
        }

        $token = (string) $this->token($request);
        $user = $this->user((int) $session['user_id']);

        if ($user === null) {
            return $this->refused($request);
        }

        $actor = LifecycleActor::recovery($user, (string) $session['instance_fingerprint'], (int) $session['recovery_generation'], fn () => $this->sessions->assertValidForMutation($token));

        try {
            if (! $journaled) {
                \TheNguyen\CMS\Security\SerializedTransaction::run(\TheNguyen\CMS\Security\SerializedTransaction::EXTENSION_STATE, fn () => $actor->atUse());
            }
            $outcome = $run($actor);
        } catch (SecurityInvariantViolation) {
            $outcome = 'refused';
        } catch (Throwable) {
            return CoreFailurePage::response(503, $request);
        }

        return redirect('/'.RecoveryContext::ROUTE_PREFIX.'?r='.$outcome);
    }

    /** @return array{0: ?array, 1: ?Response} */
    private function authorizePost(Request $request): array
    {
        try {
            $token = $this->token($request);
            $session = $this->sessions->validate($token);
        } catch (Throwable) {
            return [null, CoreFailurePage::response(503, $request)];
        }

        $root = $this->auth->trustedRoot();

        if ($session === null || $root === null || ! $this->auth->originMatches($request, $root)
            || ! $this->sessions->csrfValid($session, (string) $token, ($request->request->all()['_token'] ?? null))) {
            return [null, $this->refused($request)];
        }

        return [$session, null];
    }

    private function token(Request $request): ?string
    {
        $value = $request->cookies->get(RecoverySessions::COOKIE);

        return is_string($value) ? $value : null;
    }

    private function user(int $id): ?Authenticatable
    {
        $model = config('auth.providers.users.model');
        $user = is_string($model) ? $model::query()->find($id) : null;

        return $user instanceof Authenticatable ? $user : null;
    }

    /** @return list<array<string, mixed>> */
    private function incomplete(): array
    {
        try {
            return app(\TheNguyen\CMS\Security\LifecycleJournal::class)->incomplete(50);
        } catch (Throwable) {
            return [];
        }
    }

    private function refused(Request $request): Response
    {
        return $this->message($request, 403, 'The request was refused.');
    }

    /** @param  array<string, string>  $headers */
    private function message(Request $request, int $status, string $text, array $headers = []): Response
    {
        return response()->view('cms::recovery.message', ['text' => $text], $status, $headers);
    }

    private function cookie(string $name, string $value, Request $request, int $minutes): Cookie
    {
        return Cookie::create($name, $value, \Illuminate\Support\Carbon::now()->getTimestamp() + $minutes * 60, '/'.RecoveryContext::ROUTE_PREFIX, null, $request->isSecure(), true, true, Cookie::SAMESITE_STRICT);
    }

    private function forget(string $name, Request $request): Cookie
    {
        return Cookie::create($name, '', 1, '/'.RecoveryContext::ROUTE_PREFIX, null, $request->isSecure(), true, true, Cookie::SAMESITE_STRICT);
    }
}
