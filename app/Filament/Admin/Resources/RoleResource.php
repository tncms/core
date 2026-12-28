<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\RoleResource\Pages;
use BackedEnum;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use TheNguyen\CMS\Filament\Admin\Concerns\AuthorizesActionsThroughResourceAbilities;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;
use TheNguyen\CMS\Filament\Tables\BooleanIconState;
use TheNguyen\CMS\Models\Permission;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Services\PermissionManager;

/**
 * Roles admin resource (v1.0.0-beta.3).
 *
 * Permissions are presented as a checkbox list per permission group. The
 * selections are NOT model attributes — they are gathered from the form state
 * and synced to the cms_role_permissions pivot in the Create/Edit pages (see
 * {@see syncPermissions()}). System roles are protected from deletion, and the
 * super-admin role always keeps every permission regardless of the form.
 */
class RoleResource extends Resource
{
    use AuthorizesActionsThroughResourceAbilities;

    protected static ?string $model = Role::class;

    protected static ?string $slug = 'roles';

    protected static ?string $navigationLabel = 'Roles';

    protected static ?string $modelLabel = 'Role';

    protected static ?string $pluralModelLabel = 'Roles';

    protected static string|\UnitEnum|null $navigationGroup = 'Users';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?int $navigationSort = 20;

    public static function getNavigationLabel(): string
    {
        return tn_trans('Roles');
    }

    public static function getModelLabel(): string
    {
        return tn_trans('Role');
    }

    public static function getPluralModelLabel(): string
    {
        return tn_trans('Roles');
    }

    public static function form(Schema $schema): Schema
    {
        $components = [
            Section::make(tn_trans('Role'))
                ->schema([
                    TextInput::make('name')
                        ->label(tn_trans('Name'))
                        ->required()
                        ->maxLength(255),

                    TextInput::make('slug')
                        ->label(tn_trans('Slug'))
                        ->required()
                        ->maxLength(255)
                        ->unique(ignoreRecord: true)
                        ->helperText(tn_trans('Stable identifier, e.g. "editor". Cannot be changed for system roles.'))
                        ->disabled(fn (?Role $record): bool => $record?->is_system === true)
                        ->dehydrated(fn (?Role $record): bool => $record?->is_system !== true),

                    Textarea::make('description')
                        ->label(tn_trans('Description'))
                        ->rows(2)
                        ->maxLength(255)
                        ->columnSpanFull(),

                    Toggle::make('is_system')
                        ->label(tn_trans('System role'))
                        ->disabled()
                        ->helperText(tn_trans('System roles are managed by TN CMS and cannot be deleted.')),

                    // The role definition authority re-checks
                    // the flag (never super-admin/admin, never with a non-delegable permission).
                    Toggle::make(Role::DELEGABLE_ASSIGNMENT)
                        ->label(tn_trans('Assignable by delegated user managers'))
                        ->disabled(fn (?Role $record): bool => $record !== null && in_array($record->slug, [Role::SUPER_ADMIN, Role::ADMIN], true))
                        ->dehydrated(false)
                        ->helperText(tn_trans('Users who can create or edit users (but are not Super Administrators) may assign this role only when enabled, and only if it grants nothing beyond their own permissions.')),

                    // Re-checked by the role definition
                    // authority (never super-admin/admin, only registration-safe permissions).
                    Toggle::make(Role::REGISTRATION_ELIGIBLE)
                        ->label(tn_trans('Can receive public registrations'))
                        ->disabled(fn (?Role $record): bool => $record !== null && in_array($record->slug, [Role::SUPER_ADMIN, Role::ADMIN], true))
                        ->dehydrated(false)
                        ->helperText(tn_trans('Allows this role to be chosen for new public accounts. Only roles whose permissions are all registration-safe qualify.')),
                ])
                ->columns(2),
        ];

        // One collapsible checkbox section per permission group.
        foreach (self::permissions()->grouped() as $group => $perms) {
            $options = [];

            foreach ($perms as $perm) {
                $options[$perm['slug']] = tn_trans($perm['name']);
            }

            $components[] = Section::make(tn_trans($group))
                ->description(tn_trans('Permissions in the ":group" group.', ['group' => $group]))
                ->schema([
                    CheckboxList::make(self::permissionGroupKey($group))
                        ->hiddenLabel()
                        ->options($options)
                        ->columns(2)
                        ->bulkToggleable()
                        // Not a model attribute — synced manually in the pages.
                        ->dehydrated(false),
                ])
                ->collapsible();
        }

        return $schema->components($components);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(tn_trans('Name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('slug')
                    ->label(tn_trans('Slug'))
                    ->badge()
                    ->searchable(),

                TextColumn::make('permissions_count')
                    ->label(tn_trans('Permissions'))
                    ->counts('permissions')
                    ->badge()
                    ->color('gray'),

                IconColumn::make('is_system')
                    ->label(tn_trans('System'))
                    ->boolean()
                    // A6 (WCAG 2.4.4/4.1.2): an icon-only cell of a clickable row would be an unnamed
                    // link; the row stays reachable through its named cells.
                    ->extraAttributes(fn (mixed $state): array => BooleanIconState::attributes($state))
                    ->disabledClick(),

                TextColumn::make('updated_at')
                    ->label(tn_trans('Updated'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->recordActions([
                ResourcePageLinkActions::edit(static::class),
            ])
            ->defaultSort('id');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRoles::route('/'),
            'create' => Pages\CreateRole::route('/create'),
            'edit' => Pages\EditRole::route('/{record}/edit'),
        ];
    }

    // ---------------------------------------------------------------------
    // Permission state <-> pivot helpers (used by Create/Edit pages)
    // ---------------------------------------------------------------------

    public static function permissionGroupKey(string $group): string
    {
        return 'perm_' . Str::slug($group, '_');
    }

    /**
     * Resolve the permission slugs selected across all group checkbox lists.
     *
     * @param  array<string, mixed>  $state
     * @return array<int, string>
     */
    public static function selectedSlugsFromState(array $state): array
    {
        $slugs = [];

        foreach (self::permissions()->grouped() as $group => $perms) {
            $chosen = (array) ($state[self::permissionGroupKey($group)] ?? []);

            foreach ($chosen as $slug) {
                $slugs[] = (string) $slug;
            }
        }

        return array_values(array_unique($slugs));
    }

    /**
     * Build the per-group checkbox state from a role's current permissions.
     *
     * @return array<string, array<int, string>>
     */
    public static function fillStateFromRole(Role $role): array
    {
        $current = $role->permissions()->pluck('slug')->all();
        $state = [];

        foreach (self::permissions()->grouped() as $group => $perms) {
            $groupSlugs = array_map(static fn (array $p): string => $p['slug'], $perms);
            $state[self::permissionGroupKey($group)] = array_values(array_intersect($groupSlugs, $current));
        }

        return $state;
    }

    /**
     * Sync a role's permissions from form state. The super-admin role always
     * keeps every permission, so it can never be accidentally emptied.
     *
     * No longer the admin path — the Create/Edit pages go
     * through {@see \TheNguyen\CMS\Security\Rbac\RoleDefinitionService} (Super Administrator, recent
     * authentication, audit). Kept for trusted PHP callers; it authorizes nothing.
     *
     * @param  array<string, mixed>  $state
     */
    public static function syncPermissions(Role $role, array $state): void
    {
        if ($role->isSuperAdmin()) {
            $ids = Permission::query()->pluck('id')->all();
        } else {
            $slugs = self::selectedSlugsFromState($state);
            // A selected definition that is registered but has no row yet (e.g. a
            // plugin activated on this request) is persisted first instead of
            // being silently dropped. Unregistered slugs are never created.
            app('cms.permission')->persist($slugs);
            $ids = Permission::query()->whereIn('slug', $slugs)->pluck('id')->all();
        }

        $role->permissions()->sync($ids);
    }

    // ---------------------------------------------------------------------
    // Authorization
    // ---------------------------------------------------------------------

    public static function canViewAny(): bool
    {
        // Role definitions are Super Administrator only;
        // roles.manage no longer authorizes them (it is a non-delegable capability).
        return self::actorIsSuperAdmin();
    }

    public static function canCreate(): bool
    {
        return self::actorIsSuperAdmin();
    }

    public static function canEdit(Model $record): bool
    {
        return self::actorIsSuperAdmin();
    }

    public static function canDelete(Model $record): bool
    {
        // System roles (including super-admin) are never deletable.
        return self::actorIsSuperAdmin() && $record->getAttribute('is_system') !== true;
    }

    public static function actorIsSuperAdmin(): bool
    {
        return app('cms.permission')->isSuperAdmin(auth()->user());
    }

    /**
     * Run a role-definition mutation. A refusal becomes a danger notification
     * (with a password-confirmation link when recent authentication is missing)
     * and halts the action: never a partial save or a 500.
     *
     * @template T
     *
     * @param  \Closure(): T  $mutation
     * @return T
     */
    public static function throughAuthority(\Closure $mutation, string $returnUrl): mixed
    {
        try {
            return $mutation();
        } catch (SecurityInvariantViolation $e) {
            $notification = Notification::make()
                ->title(tn_trans('Role not saved'))
                ->body($e->getMessage())
                ->danger()
                ->persistent();

            if ($e->reasonCode() === 'reauth_required') {
                $notification->actions([
                    \Filament\Actions\Action::make('confirm')
                        ->label(tn_trans('Confirm password'))
                        ->url(\App\Filament\Admin\Pages\ConfirmPasswordPage::urlReturningTo($returnUrl)),
                ]);
            }

            $notification->send();

            throw new Halt;
        }
    }

    /**
     * @param  array<string, mixed>  $state  raw form state
     */
    public static function delegableFromState(array $state): bool
    {
        return (bool) ($state[Role::DELEGABLE_ASSIGNMENT] ?? false);
    }

    /**
     * @param  array<string, mixed>  $state  raw form state
     */
    public static function registrationEligibleFromState(array $state): bool
    {
        return (bool) ($state[Role::REGISTRATION_ELIGIBLE] ?? false);
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    private static function permissions(): PermissionManager
    {
        /** @var PermissionManager $manager */
        $manager = app('cms.permission');

        return $manager;
    }
}
