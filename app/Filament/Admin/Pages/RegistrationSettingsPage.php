<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Registration\RegistrationRoleService;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\Settings\PrivilegedSettingsService;

/**
 * System Settings → Registration.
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
        return tn_trans('Registration');
    }

    public function getTitle(): string
    {
        return tn_trans('Registration Settings');
    }

    public function mount(): void
    {
        $service = app(RegistrationRoleService::class);
        $configured = $service->configuredRoleId();
        $rejected = $configured !== null && ! $service->isEligible($configured);

        $this->form->fill([
            'registration_enabled' => (bool) settings('auth.registration_enabled', config('cms.auth.registration_enabled', true)),
            'default_role_id' => $rejected ? null : $configured,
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

        Notification::make()->title(tn_trans('Registration settings saved.'))->success()->send();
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
