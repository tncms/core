<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\UserResource\Pages;
use App\Models\User;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use TheNguyen\CMS\Filament\Admin\Concerns\AuthorizesActionsThroughResourceAbilities;
use TheNguyen\CMS\Filament\Admin\Support\ResourcePageLinkActions;
use TheNguyen\CMS\Models\Role;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityService;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Support\UserLifecycle\UserDeletionContext;
use TheNguyen\CMS\Validation\Rules\IdentityEmail;
use TheNguyen\CMS\Validation\Rules\SafeEmailAddress;

/**
 * Users admin resource (v1.0.0-beta.3).
 *
 * Manages the host app's users and their CMS role assignments. Password is
 * required on create and optional on edit (left blank = unchanged); the User
 * model's "hashed" cast hashes it on save. Two safety rails are enforced through
 * {@see canDelete()}: you can never delete yourself, nor the last super admin.
 */
class UserResource extends Resource
{
    use AuthorizesActionsThroughResourceAbilities;

    protected static ?string $model = User::class;

    protected static ?string $slug = 'users';

    protected static ?string $navigationLabel = 'Users';

    protected static ?string $modelLabel = 'User';

    protected static ?string $pluralModelLabel = 'Users';

    protected static string|\UnitEnum|null $navigationGroup = 'Users';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 10;

    public static function getNavigationLabel(): string
    {
        return tn_trans('Users');
    }

    public static function getModelLabel(): string
    {
        return tn_trans('User');
    }

    public static function getPluralModelLabel(): string
    {
        return tn_trans('Users');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(tn_trans('Account'))
                    ->schema([
                        TextInput::make('name')
                            ->label(tn_trans('Name'))
                            ->required()
                            ->maxLength(255)
                            // WCAG 1.3.5: on the signed-in user's own record the field is their name.
                            ->autocomplete(fn (?Model $record): ?string => static::isOwnRecord($record) ? 'name' : null),

                        TextInput::make('email')
                            ->label(tn_trans('Email'))
                            ->email()
                            // R-INP-1: the shared Core address-safety rule (no NUL/CR/LF/control characters).
                            ->rule(new SafeEmailAddress)
                            // ASCII identity, canonical uniqueness.
                            ->rule(fn (?Model $record) => new IdentityEmail($record?->getKey() === null ? null : (int) $record->getKey()))
                            ->required()
                            ->maxLength(255)
                            ->autocomplete(fn (?Model $record): ?string => static::isOwnRecord($record) ? 'email' : null),

                        TextInput::make('password')
                            ->label(tn_trans('Password'))
                            ->password()
                            ->revealable()
                            // The field only ever sets a new password, never asks for the current one.
                            ->autocomplete('new-password')
                            ->maxLength(255)
                            ->helperText(tn_trans('Leave blank to keep the current password when editing.'))
                            // Required only when creating; the model's "hashed"
                            // cast hashes the value. Only persisted when filled.
                            ->required(fn (string $operation): bool => $operation === 'create')
                            ->dehydrated(fn (?string $state): bool => filled($state)),

                        Select::make('roles')
                            ->label(tn_trans('Roles'))
                            // A delegated actor is offered only the roles it
                            // may assign (plus the target's current ones, which it may keep); the
                            // identity service re-checks every submitted id server-side.
                            ->relationship('roles', 'name', modifyQueryUsing: fn ($query, ?Model $record) => static::restrictRoleOptions($query, $record))
                            // The pages persist the roles together with the account through
                            // PrivilegedIdentityService (one audited transaction), never here.
                            ->saveRelationshipsUsing(static function (): void {})
                            ->dehydrated()
                            ->multiple()
                            ->preload()
                            ->helperText(tn_trans('Roles grant permissions. A user with no roles can sign in but has no admin permissions.')),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * Whether the form is the signed-in user's own account (WCAG 1.3.5): only then do the
     * name and e-mail fields collect information about the user, so only then are they marked.
     */
    protected static function isOwnRecord(?Model $record): bool
    {
        $user = auth()->user();

        return $record instanceof User && $user instanceof User && $record->is($user);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(tn_trans('Name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->label(tn_trans('Email'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('roles.name')
                    ->label(tn_trans('Roles'))
                    ->badge()
                    ->placeholder(tn_trans('No roles')),

                TextColumn::make('created_at')
                    ->label(tn_trans('Created'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
            ])
            ->recordActions([
                ResourcePageLinkActions::edit(static::class),
                self::configureDeleteAction(DeleteAction::make()),
            ])
            ->defaultSort('id');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    // ---------------------------------------------------------------------
    // Authorization (permission-guarded)
    // ---------------------------------------------------------------------

    public static function canViewAny(): bool
    {
        return cms_can('users.view');
    }

    public static function canCreate(): bool
    {
        return cms_can('users.create');
    }

    public static function canEdit(Model $record): bool
    {
        // A Super Admin account is managed by Super Admins only.
        return cms_can('users.edit') && app(PrivilegedIdentityService::class)->mayManage(auth()->user(), $record);
    }

    public static function canDelete(Model $record): bool
    {
        if (! cms_can('users.delete')) {
            return false;
        }

        // Never delete yourself.
        if (auth()->id() === $record->getKey()) {
            return false;
        }

        // A Super Admin account is deleted by Super Admins only
        // (the deletion authority re-checks this and the last-Super-Admin rule in its transaction).
        if (! app(PrivilegedIdentityService::class)->mayManage(auth()->user(), $record)) {
            return false;
        }

        // Never delete the last remaining super admin.
        return ! self::isLastSuperAdmin($record);
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * True when $record is a super admin and the only one left.
     */
    public static function isLastSuperAdmin(Model $record): bool
    {
        if (! method_exists($record, 'isSuperAdmin') || ! $record->isSuperAdmin()) {
            return false;
        }

        return app('cms.permission')->superAdminUserCount() <= 1;
    }

    public static function actorIsSuperAdmin(): bool
    {
        return app('cms.permission')->isSuperAdmin(auth()->user());
    }

    /**
     * Role options for the form (presentation only; the service enforces the rules).
     */
    public static function restrictRoleOptions(\Illuminate\Database\Eloquent\Builder $query, ?Model $record): \Illuminate\Database\Eloquent\Builder
    {
        $assignable = app(PrivilegedIdentityService::class)->assignableRoleIds(auth()->user());

        if ($assignable === null) {
            return $query;
        }

        $current = $record === null ? [] : \Illuminate\Support\Facades\DB::table('cms_role_user')->where('user_id', $record->getKey())->pluck('role_id')->map(static fn ($id): int => (int) $id)->all();

        return $query->whereIn('cms_roles.id', array_values(array_unique(array_merge($assignable, $current))));
    }

    /**
     * Run an account mutation through the identity authority. A refusal becomes
     * a danger notification (with a password-confirmation link when recent
     * authentication is missing) and halts: never a partial save or a 500.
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
                ->title(tn_trans('Not saved'))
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
     * Persist the role selection through the protected-role authority. A refused
     * change (not a Super Admin, last Super Admin) becomes a form validation error,
     * never a partial save.
     *
     * @param  array<int, int|string>  $roleIds
     */
    public static function syncRolesThroughAuthority(Model $record, array $roleIds): void
    {
        try {
            app(PrivilegedIdentityService::class)->syncRoles($record, $roleIds, auth()->user());
        } catch (SecurityInvariantViolation $e) {
            throw ValidationException::withMessages(['data.roles' => $e->getMessage()]);
        }
    }

    public static function superAdminRoleId(): ?int
    {
        $id = Role::query()->where('slug', Role::SUPER_ADMIN)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Route a user DeleteAction through the Core user-deletion authority.
     * The actual deletion runs inside
     * {@see \TheNguyen\CMS\Services\UserDeletionManager::delete()} so a
     * registered extension can veto it transactionally before the row — and its
     * FK cascade — is removed. An expected veto renders the extension's safe,
     * localized message as a danger notification and halts gracefully (no HTTP
     * 500, no false success, record kept). An unexpected handler failure is NOT
     * caught here: the manager has already rolled back, and it propagates to
     * normal Core error handling (logged, no deletion). Authorization is
     * unchanged — {@see canDelete()} still gates who may reach this action.
     */
    public static function configureDeleteAction(DeleteAction $action): DeleteAction
    {
        return $action->using(static function (Model $record): bool {
            try {
                $result = app('cms.user.deletion')->delete(
                    $record,
                    auth()->user(),
                    UserDeletionContext::SOURCE_ADMIN,
                );
            } catch (SecurityInvariantViolation $e) {
                // A refused Super Admin deletion (recent
                // authentication, last Super Admin, protected account) is a
                // notification, never a 500.
                $notification = Notification::make()
                    ->title(tn_trans('This account cannot be deleted now'))
                    ->body($e->getMessage())
                    ->danger()
                    ->persistent();

                if ($e->reasonCode() === 'reauth_required') {
                    $notification->actions([
                        \Filament\Actions\Action::make('confirm')
                            ->label(tn_trans('Confirm password'))
                            ->url(\App\Filament\Admin\Pages\ConfirmPasswordPage::urlReturningTo(static::getUrl('index'))),
                    ]);
                }

                $notification->send();

                throw new Halt;
            }

            if ($result->wasVetoed()) {
                Notification::make()
                    ->title(tn_trans('This account cannot be deleted'))
                    ->body($result->veto()?->message() ?: tn_trans('An extension prevented this account from being deleted.'))
                    ->danger()
                    ->persistent()
                    ->send();

                // Stop without success/failure: the record remains, the modal
                // closes, and no stack trace or 500 is produced.
                throw new Halt;
            }

            return $result->wasDeleted();
        });
    }
}
