<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use TheNguyen\CMS\Security\RecentAuthentication;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;

/**
 * Confirm the current password before a high-risk
 * identity action. The proof is stored server-side, bound to the user, the
 * session id, 15 minutes and the security revision ({@see RecentAuthentication}).
 */
class ConfirmPasswordPage extends Page
{
    public const INTENDED_KEY = 'tncms_security_reauth_intended';

    protected static ?string $slug = 'security/confirm-password';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.admin.pages.confirm-password';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public function getTitle(): string
    {
        return tn_trans('Confirm your password');
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                TextInput::make('password')
                    ->label(tn_trans('Current password'))
                    ->password()
                    ->required()
                    ->autocomplete('current-password'),
            ]);
    }

    public function confirm(): void
    {
        $user = auth()->user();
        $key = 'tncms-reauth:'.$user->getAuthIdentifier();

        $password = (string) ($this->form->getState()['password'] ?? '');

        // Reserve the attempt atomically before the slow hash check, so
        // concurrent requests cannot all pass the limit check (5 checks per 60 s per user).
        try {
            $reserved = Cache::lock($key.':reserve', 10)->block(5, function () use ($key): bool {
                if (RateLimiter::tooManyAttempts($key, 5)) {
                    return false;
                }
                RateLimiter::hit($key, 60);

                return true;
            });
        } catch (LockTimeoutException) {
            $reserved = false;
        }

        if (! $reserved) {
            throw ValidationException::withMessages(['data.password' => tn_trans('Too many attempts. Try again in a minute.')]);
        }

        if (! Hash::check($password, (string) $user->getAuthPassword())) {
            app(SecurityAudit::class)->recordDenial('identity.reauth', SecurityActor::user($user), 'user', (int) $user->getAuthIdentifier(), 'wrong_password');

            throw ValidationException::withMessages(['data.password' => tn_trans('The password is incorrect.')]);
        }

        RateLimiter::clear($key);
        RecentAuthentication::confirm($user);
        $this->form->fill();

        $this->redirect(self::safeIntended(session()->pull(self::INTENDED_KEY)));
    }

    /**
     * Only a same-site admin path is accepted as the return target.
     */
    public static function safeIntended(mixed $url): string
    {
        $admin = '/'.trim((string) config('cms.admin_path', 'admin'), '/');
        $path = is_string($url) ? (string) parse_url($url, PHP_URL_PATH) : '';
        $query = is_string($url) ? parse_url($url, PHP_URL_QUERY) : null;

        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
        $sameHost = $host === null || $host === parse_url(url('/'), PHP_URL_HOST);
        $adminPath = $path === $admin || str_starts_with($path, $admin.'/');

        if (! $sameHost || ! $adminPath || str_contains($path, '..') || str_starts_with($path, '//')) {
            return url($admin);
        }

        return url($path.(is_string($query) && $query !== '' ? '?'.$query : ''));
    }

    /**
     * Remember where to return to and give the URL of this page.
     */
    public static function urlReturningTo(?string $intended): string
    {
        if ($intended !== null) {
            session()->put(self::INTENDED_KEY, $intended);
        }

        return static::getUrl();
    }
}
