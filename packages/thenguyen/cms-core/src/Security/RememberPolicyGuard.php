<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;

/**
 * Laravel's session guard with Core's remembered-authentication policy
 * ({@see RememberedAuthentication}). Every remember-cookie restore passes through
 * {@see userFromRecaller()}, whatever middleware resolves the user first, so the
 * policy cannot be bypassed by middleware order. Everything else is Laravel's.
 *
 * - A password sign-in with "Remember me" gets a grant (or no remember cookie at all
 *   when the policy does not allow it).
 * - A remember cookie restores a login only with a matching grant within its deadline;
 *   otherwise both cookies are dropped and the request stays a guest.
 * - A restored session ends at the grant's deadline even while active.
 */
class RememberPolicyGuard extends SessionGuard
{
    private bool $signingIn = false;

    /**
     * Laravel's cookie name (it derives it from the guard class): cookies set before this guard existed are still
     * recognised, then refused for lack of a grant and deleted, instead of lingering unread.
     */
    public function getRecallerName()
    {
        return 'remember_'.$this->name.'_'.sha1(SessionGuard::class);
    }

    /**
     * Laravel's session key (also derived from the guard class): a session signed in before this guard existed stays
     * signed in across the upgrade, still subject to the security revision.
     */
    public function getName()
    {
        return 'login_'.$this->name.'_'.sha1(SessionGuard::class);
    }

    public function login(AuthenticatableContract $user, $remember = false)
    {
        // A password sign-in starts a password session: no remembered-session deadline.
        $this->session->remove(RememberedAuthentication::SESSION_KEY);

        // Another sign-in's remember cookies must not outlive this one: once this session ends they would
        // silently restore that other account in this browser.
        if (! $remember && $this->request !== null
            && ($this->request->cookies->has($this->getRecallerName()) || $this->request->cookies->has(RememberedAuthentication::COOKIE))) {
            $this->forgetRememberCookies();
        }
        $this->signingIn = true;

        try {
            parent::login($user, $remember);
        } finally {
            $this->signingIn = false;
        }
    }

    public function user()
    {
        if (! $this->loggedOut && $this->user === null) {
            $this->endRestoredSessionPastDeadline();
        }

        return parent::user();
    }

    protected function queueRecallerCookie(AuthenticatableContract $user)
    {
        if ($this->signingIn) {
            $minutes = RememberedAuthentication::issue($this->getCookieJar(), $this->name, $user);

            if ($minutes <= 0) {
                $this->forgetRememberCookies();

                return;
            }

            $this->setRememberDuration($minutes);
            parent::queueRecallerCookie($user);

            return;
        }

        // Laravel re-queues the cookie outside a sign-in (logoutOtherDevices): only within the existing grant.
        $until = $this->request !== null ? RememberedAuthentication::recoverableUntil($this->request, $user, $this->name) : null;

        if ($until === null) {
            $this->forgetRememberCookies();

            return;
        }

        $this->setRememberDuration(max(1, intdiv($until - now()->getTimestamp() + 59, 60)));
        parent::queueRecallerCookie($user);
    }

    protected function userFromRecaller($recaller)
    {
        if (! $recaller->valid() || $this->recallAttempted) {
            return null;
        }

        $grant = RememberedAuthentication::grantFor($this->request, $this->name, $recaller, $this->provider);

        if ($grant === null) {
            // No grant (a cookie from before the policy), another account's or generation's grant, expired,
            // reduced or disabled: no restore. The request stays a guest; nothing is cycled or logged out.
            $this->recallAttempted = true;
            $this->forgetRememberCookies();

            return null;
        }

        $user = parent::userFromRecaller($recaller);

        if ($user !== null) {
            // Kept through updateSession()'s migrate(true); bounds this session to the grant's deadline.
            $this->session->put(RememberedAuthentication::SESSION_KEY, $grant);
        } else {
            // Laravel refused the remember cookie itself (token cycled by a logout elsewhere, password changed).
            $this->forgetRememberCookies();
        }

        return $user;
    }

    protected function clearUserDataFromStorage()
    {
        parent::clearUserDataFromStorage();
        $this->session->remove(RememberedAuthentication::SESSION_KEY);
        $this->getCookieJar()->unqueue(RememberedAuthentication::COOKIE);

        if ($this->request?->cookies->has(RememberedAuthentication::COOKIE)) {
            $this->getCookieJar()->queue($this->getCookieJar()->forget(RememberedAuthentication::COOKIE));
        }
    }

    private function endRestoredSessionPastDeadline(): void
    {
        $grant = $this->session->get(RememberedAuthentication::SESSION_KEY);
        $id = $this->session->get($this->getName());

        if (! RememberedAuthentication::isSessionGrant($grant) || $id === null) {
            return;
        }

        $user = $this->provider->retrieveById($id);

        if ($user !== null && now()->getTimestamp() < RememberedAuthentication::deadline($grant, $user)) {
            return;
        }

        // The remembered authentication ended: so does the session restored from it.
        $this->session->invalidate();
        $this->session->regenerateToken();
        $this->recallAttempted = true;
        $this->forgetRememberCookies();

        // A Livewire or other script request gets "page expired" instead of a redirect to the sign-in page, which
        // Livewire would follow and so discard the page's unsaved work; the admin page's dialog handles 419.
        if ($this->request !== null && ($this->request->headers->has('X-Livewire') || $this->request->expectsJson())) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException(419, 'Your remembered sign-in has ended.');
        }
    }

    private function forgetRememberCookies(): void
    {
        $jar = $this->getCookieJar();

        foreach ([$this->getRecallerName(), RememberedAuthentication::COOKIE] as $name) {
            $jar->unqueue($name);
            $jar->queue($jar->forget($name));
        }
    }
}
