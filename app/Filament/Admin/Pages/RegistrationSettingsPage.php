<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use BackedEnum;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Registration\RegistrationRoleService;
use TheNguyen\CMS\Security\RememberedAuthentication;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\Settings\PrivilegedSettingsService;

/**
 * System Settings → Sign-in & registration.
 *
 * Also the admin "Remember me" policy (`auth.admin_remember_enabled`,
 * `auth.admin_remember_lifetime_minutes`), saved through RememberedAuthentication::saveAdminPolicy
 * (the same privileged writer), and the effective idle limit, shown read-only: it is the
 * deployment's SESSION_LIFETIME.
 *
 * A thin Super-Administrator-only surface over the privileged settings writer
 * (`auth.registration_enabled`) and the registration role service
 * (`auth.default_role_id`). Every decision is re-made by those services
 * (Super Administrator, recent authentication, eligibility, serialization,
 * audit); the role list offered here is only a convenience, never authority.
 */
class RegistrationSettingsPage extends Page
{
    protected static ?string $slug = 'registration-settings';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-plus';

    protected static string|\UnitEnum|null $navigationGroup = 'CMS';

    protected string $view = 'filament.admin.pages.registration-settings';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return app('cms.permission')->isSuperAdmin(auth()->user());
    }

    public static function getNavigationLabel(): string
    {
        return tn_trans('Sign-in & registration');
    }

    public function getTitle(): string
    {
        return tn_trans('Sign-in & registration settings');
    }

    public function mount(): void
    {
        $service = app(RegistrationRoleService::class);
        $configured = $service->configuredRoleId();
        $rejected = $configured !== null && ! $service->isEligible($configured);

        $this->form->fill([
            'registration_enabled' => (bool) settings('auth.registration_enabled', config('cms.auth.registration_enabled', true)),
            'default_role_id' => $rejected ? null : $configured,
            'remember_enabled' => RememberedAuthentication::adminEnabled(),
            'remember_days' => (string) $this->currentRememberDays(),
        ]);

        // Upgrade inspection: a stored role that is not eligible is never
        // granted; say so instead of silently showing it as configured.
        if ($rejected) {
            Notification::make()
                ->title(tn_trans('The configured registration role is not eligible'))
                ->body(tn_trans('New accounts do not receive it. They receive the Subscriber role when it is eligible; otherwise registration is refused. Choose an eligible role and save.'))
                ->warning()
                ->persistent()
                ->send();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make(tn_trans('Public registration'))
                    ->schema([
                        Toggle::make('registration_enabled')
                            ->label(tn_trans('Allow visitors to create an account')),
                        Select::make('default_role_id')
                            ->label(tn_trans('Role for new accounts'))
                            ->options(fn (): array => $this->eligibleRoles())
                            ->placeholder(tn_trans('Subscriber (default)'))
                            ->native(false)
                            ->helperText(tn_trans('Only roles marked as registration-eligible whose permissions are all registration-safe are listed.')),
                    ]),
                Section::make(tn_trans('Administrator sign-in'))
                    ->schema([
                        Toggle::make('remember_enabled')
                            ->label(tn_trans('Offer "Remember me" at the admin sign-in'))
                            ->helperText(tn_trans('Turning this off ends every remembered sign-in at its next use. Sessions that are open now continue until they end.')),
                        Select::make('remember_days')
                            ->label(tn_trans('Remember signed-in administrators for'))
                            ->options(fn (): array => collect(RememberedAuthentication::CHOICES_DAYS)
                                ->mapWithKeys(fn (int $days): array => [(string) $days => $days === 1 ? tn_trans('1 day') : tn_trans(':days days', ['days' => $days])])
                                ->all())
                            ->required()
                            ->in(array_map('strval', RememberedAuthentication::CHOICES_DAYS))
                            ->native(false)
                            ->helperText(tn_trans('A fixed period from the sign-in; using the site does not extend it. A shorter period also applies to existing remembered sign-ins; a longer one applies only to new sign-ins.')),
                        Placeholder::make('idle_timeout')
                            ->label(tn_trans('Sign-out after inactivity'))
                            ->content(fn (): string => tn_trans(':minutes minutes without activity (SESSION_LIFETIME in the server configuration).', ['minutes' => max(1, (int) config('session.lifetime'))])),
                    ]),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $actor = auth()->user();
        $roleId = is_numeric($state['default_role_id'] ?? null) ? (int) $state['default_role_id'] : null;

        try {
            // One atomic change for both values.
            app(RegistrationRoleService::class)->configureRegistration($actor, $roleId, (bool) ($state['registration_enabled'] ?? false));
        } catch (SecurityInvariantViolation $e) {
            $notification = Notification::make()->title(tn_trans('Registration settings not saved'))->body($e->getMessage())->danger()->persistent();

            if ($e->reasonCode() === 'reauth_required') {
                $notification->actions([
                    \Filament\Actions\Action::make('confirm')
                        ->label(tn_trans('Confirm password'))
                        ->url(ConfirmPasswordPage::urlReturningTo(static::getUrl())),
                ]);
            }

            $notification->send();

            return;
        }

        $enabled = (bool) ($state['remember_enabled'] ?? false);
        $days = (int) ($state['remember_days'] ?? 0);

        if ($enabled !== RememberedAuthentication::adminEnabled() || $days !== $this->currentRememberDays()) {
            try {
                RememberedAuthentication::saveAdminPolicy($actor, $enabled, $days);
            } catch (SecurityInvariantViolation|\InvalidArgumentException $e) {
                $notification = Notification::make()->title(tn_trans('Sign-in settings not saved'))->body($e->getMessage())->danger()->persistent();

                if ($e instanceof SecurityInvariantViolation && $e->reasonCode() === 'reauth_required') {
                    $notification->actions([
                        \Filament\Actions\Action::make('confirm')
                            ->label(tn_trans('Confirm password'))
                            ->url(ConfirmPasswordPage::urlReturningTo(static::getUrl())),
                    ]);
                }

                $notification->send();

                return;
            }
        }

        Notification::make()->title(tn_trans('Registration settings saved.'))->success()->send();
    }

    /** The configured duration in days; a stored value that is not one of the choices is shown as the default. */
    private function currentRememberDays(): int
    {
        $days = intdiv(RememberedAuthentication::adminMinutes(), 1440);

        return in_array($days, RememberedAuthentication::CHOICES_DAYS, true) ? $days : intdiv(RememberedAuthentication::DEFAULT_MINUTES, 1440);
    }

    /** @return array<int, string> */
    private function eligibleRoles(): array
    {
        $service = app(RegistrationRoleService::class);

        return Role::query()->orderBy('name')->get(['id', 'name'])
            ->filter(fn (Role $role): bool => $service->isEligible((int) $role->getKey()))
            ->mapWithKeys(fn (Role $role): array => [(int) $role->getKey() => (string) $role->name])
            ->all();
    }
}
