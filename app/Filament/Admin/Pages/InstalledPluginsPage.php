<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Pages\Concerns\RunsLifecycleOperations;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Services\ExtensionManager;
use TheNguyen\CMS\Services\PluginLifecycleManager;
use TheNguyen\CMS\Support\Plugin;

/**
 * Plugins → Installed Plugins (v1.0.0-beta.1).
 *
 * Admin UI over the existing Extension Framework, rendered with a native Filament
 * Table (array records — plugins are not Eloquent models). It lists valid
 * discovered plugins (name, description, status) with Activate / Deactivate / View
 * details row actions, and surfaces invalid plugin folders below. It never
 * installs, edits, or deletes plugin files — it only toggles the active registry
 * stored in `cms_settings`.
 *
 * Filament-native UI is used deliberately: a custom Blade/Tailwind layout renders
 * unstyled because the panel ships a precompiled stylesheet that only includes the
 * utilities Filament itself uses, not arbitrary classes written in a page view.
 * The Table builder, badges, and modal infolist are all part of that bundle.
 *
 * Because plugin routes are registered at application boot, a route change only
 * takes effect on the next request; activation/deactivation best-effort runs
 * `optimize:clear`.
 */
class InstalledPluginsPage extends Page implements HasTable
{
    use InteractsWithTable, RunsLifecycleOperations;

    protected static ?string $slug = 'plugins';

    protected static ?string $navigationLabel = 'Installed Plugins';

    protected static string|\UnitEnum|null $navigationGroup = 'Plugins';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?int $navigationSort = 10;

    protected static ?string $title = 'Installed Plugins';

    protected string $view = 'filament.admin.pages.installed-plugins-page';

    public static function getNavigationLabel(): string
    {
        return tn_trans('Installed Plugins');
    }

    public function getTitle(): string
    {
        return tn_trans('Installed Plugins');
    }

    public static function canAccess(): bool
    {
        return cms_can('plugins.view');
    }

    public function getSubheading(): ?string
    {
        return tn_trans('Manage plugins discovered from the plugins/ directory.');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('trustedScripts')
                ->label(tn_trans('Trusted Scripts'))
                ->icon('heroicon-m-shield-check')
                ->color('gray')
                ->visible(fn (): bool => \TheNguyen\CMS\Filament\Admin\Pages\TrustedScriptsPage::authorized())
                ->url(fn (): string => \TheNguyen\CMS\Filament\Admin\Pages\TrustedScriptsPage::getUrl()),

            Action::make('installPlugin')
                ->label(tn_trans('Install Plugin'))
                ->icon('heroicon-m-arrow-up-tray')
                ->visible(fn (): bool => \TheNguyen\CMS\Security\LifecycleActor::mayRun())
                ->url(InstallPluginPage::getUrl()),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search, ?array $filters): Collection {
                $statusFilter = $filters['status']['value'] ?? null;
                $needle = is_string($search) ? trim(mb_strtolower($search)) : '';

                return collect($this->getPlugins())
                    ->when(
                        in_array($statusFilter, ['active', 'inactive'], true),
                        fn (Collection $rows): Collection => $rows->where('status', $statusFilter),
                    )
                    ->when(
                        $needle !== '',
                        fn (Collection $rows): Collection => $rows->filter(fn (array $row): bool => str_contains(
                            mb_strtolower($row['name'].' '.$row['description'].' '.$row['author']),
                            $needle,
                        )),
                    )
                    ->keyBy('slug');
            })
            ->columns([
                TextColumn::make('name')
                    ->label(tn_trans('Plugin'))
                    ->weight(FontWeight::Bold)
                    ->searchable(),

                TextColumn::make('description')
                    ->label(tn_trans('Description'))
                    ->wrap()
                    ->placeholder(tn_trans('No description provided.'))
                    ->description(fn (array $record): string => tn_trans('Version :version · By :author', ['version' => $record['version'], 'author' => $record['author']]))
                    ->searchable(),

                TextColumn::make('status')
                    ->label(tn_trans('Status'))
                    ->badge()
                    ->color(fn (array $record): string => match ($record['state']) {
                        'active' => 'success',
                        'inactive' => 'gray',
                        default => 'danger',
                    })
                    ->formatStateUsing(fn (array $record): string => match ($record['state']) {
                        'active' => tn_trans('Active'),
                        'inactive' => tn_trans('Inactive'),
                        'missing' => tn_trans('Active, files missing'),
                        'invalid' => tn_trans('Active, manifest invalid'),
                        'activation_required' => tn_trans('Activation required'),
                        'provider_missing' => tn_trans('Active, provider missing'),
                        'dependency_skipped' => tn_trans('Active, requirements not met'),
                        default => tn_trans('Active, not running'),
                    }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(tn_trans('Status'))
                    ->options([
                        'active' => tn_trans('Active'),
                        'inactive' => tn_trans('Inactive'),
                    ]),
            ])
            ->recordActions([
                Action::make('activate')
                    ->label(tn_trans('Activate'))
                    ->icon('heroicon-m-bolt')
                    ->color('primary')
                    ->link()
                    ->visible(fn (array $record): bool => ($record['status'] === 'inactive' || $record['state'] === 'activation_required') && \TheNguyen\CMS\Security\LifecycleActor::mayRun())
                    ->action(fn (array $record): mixed => $this->activate($record['slug'])),

                Action::make('deactivate')
                    ->label(tn_trans('Deactivate'))
                    ->icon('heroicon-m-power')
                    ->color('danger')
                    ->link()
                    ->visible(fn (array $record): bool => $record['status'] === 'active' && \TheNguyen\CMS\Security\LifecycleActor::mayRun())
                    ->action(fn (array $record): mixed => $this->deactivate($record['slug'])),

                Action::make('details')
                    ->label(tn_trans('View details'))
                    ->icon('heroicon-m-information-circle')
                    ->color('gray')
                    ->link()
                    ->modalHeading(fn (array $record): string => tn_trans(':name — developer details', ['name' => $record['name']]))
                    ->modalIcon('heroicon-o-information-circle')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(tn_trans('Close'))
                    ->schema($this->detailsSchema()),

                // Delete is offered only for INACTIVE plugins (active plugins have
                // no Delete action). The installer re-checks active state too.
                Action::make('delete')
                    ->label(tn_trans('Delete'))
                    ->icon('heroicon-m-trash')
                    ->color('danger')
                    ->link()
                    ->visible(fn (array $record): bool => $record['status'] === 'inactive' && \TheNguyen\CMS\Security\LifecycleActor::mayRun())
                    ->requiresConfirmation()
                    ->modalHeading(tn_trans('Delete plugin?'))
                    ->modalDescription(fn (array $record): string => tn_trans('This will permanently delete the plugin files from plugins/:slug. This cannot be undone.', ['slug' => $record['slug']]))
                    ->schema([
                        Checkbox::make('purge_data')
                            ->label(tn_trans('Also delete the plugin data'))
                            ->helperText(tn_trans('Asks the plugin to remove its own tables, settings and files. Leave unchecked to keep the data.'))
                            ->default(false),
                    ])
                    ->modalSubmitActionLabel(tn_trans('Delete plugin'))
                    ->action(fn (array $record, array $data): mixed => $this->deletePlugin($record['slug'], (bool) ($data['purge_data'] ?? false))),
            ])
            ->paginated(false)
            ->emptyStateIcon('heroicon-o-puzzle-piece')
            ->emptyStateHeading(fn (): string => $this->hasActiveTableFilterOrSearch()
                ? tn_trans('No plugins match your search.')
                : tn_trans('No plugins installed.'))
            ->emptyStateDescription(fn (): ?string => $this->hasActiveTableFilterOrSearch()
                ? tn_trans('Try a different search term or filter.')
                : tn_trans('Add a plugin folder under plugins/ containing a valid plugin.json and refresh this page.'));
    }

    /**
     * Read-only developer details shown in the "View details" modal. None of
     * these technical fields appear in the table itself.
     *
     * @return array<int, TextEntry>
     */
    private function detailsSchema(): array
    {
        return [
            TextEntry::make('slug')
                ->label(tn_trans('Slug'))
                ->state(fn (array $record): string => $record['slug']),

            TextEntry::make('requiresTncms')
                ->label(tn_trans('Requires TN CMS'))
                ->state(fn (array $record): string => $record['requiresTncms'] ?? '—'),

            TextEntry::make('providersCount')
                ->label(tn_trans('Providers'))
                ->state(fn (array $record): string => (string) $record['providersCount']),

            TextEntry::make('providers')
                ->label(tn_trans('Provider classes'))
                ->state(fn (array $record): array => $record['providers'])
                ->listWithLineBreaks()
                ->bulleted()
                ->visible(fn (array $record): bool => $record['providersCount'] > 0),

            TextEntry::make('supportEmail')
                ->label(tn_trans('Support email'))
                ->state(fn (array $record): ?string => $record['supportEmail'])
                ->visible(fn (array $record): bool => filled($record['supportEmail'])),

            TextEntry::make('path')
                ->label(tn_trans('Path'))
                ->state(fn (array $record): string => str_replace(base_path().DIRECTORY_SEPARATOR, '', $record['path'])),

            TextEntry::make('providerWarning')
                ->label(tn_trans('Provider warning'))
                ->state(fn (array $record): ?string => $record['providerWarning'])
                ->color('warning')
                ->visible(fn (array $record): bool => filled($record['providerWarning'])),
        ];
    }

    private function hasActiveTableFilterOrSearch(): bool
    {
        return filled($this->getTableSearch())
            || filled($this->tableFilters['status']['value'] ?? null);
    }

    /**
     * Valid discovered plugins with metadata + active status, as table rows.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPlugins(): array
    {
        // Fault Isolation TC2: every configured-active slug is listed with its derived state,
        // including slugs whose files are missing (reconcile = Deactivate).
        $states = $this->manager()->configuredActiveStates();

        $rows = array_map(function (Plugin $plugin) use ($states): array {
            $isActive = isset($states[$plugin->slug]);

            // Provider availability by PSR-4 file resolution only: listing a plugin never
            // includes its code (an inactive plugin stays inert).
            $missing = array_values(array_filter($plugin->providers, fn (string $p): bool => ! $this->manager()->providerFileResolves($plugin, $p)));
            $warnings = $missing === [] ? [] : ['Provider class not found: '.implode(', ', $missing)];

            return [
                'name' => $plugin->name,
                'slug' => $plugin->slug,
                'version' => $plugin->version,
                'author' => $plugin->author,
                'description' => $plugin->description,
                'homepage' => $plugin->homepage,
                'authorUri' => $plugin->authorUri,
                'supportEmail' => $plugin->supportEmail,
                'path' => $plugin->path,
                'requiresTncms' => $this->requiresTncms($plugin),
                'providers' => $plugin->providers,
                'providersCount' => count($plugin->providers),
                'isActive' => $isActive,
                'status' => $isActive ? 'active' : 'inactive',
                'state' => $states[$plugin->slug] ?? 'inactive',
                'providerWarning' => $warnings[0] ?? null,
            ];
        }, $this->manager()->plugins());

        foreach ($states as $slug => $state) {
            if ($this->manager()->findPlugin($slug) === null) {
                $rows[] = [
                    'name' => $slug, 'slug' => $slug, 'version' => '-', 'author' => '-',
                    'description' => $state === 'invalid'
                        ? tn_trans('Configured active, but its plugin folder has an invalid manifest or identity (see Invalid Plugins below). It runs no code. Deactivate it to reconcile, then reinstall a corrected package.')
                        : tn_trans('Configured active, but its files are missing or invalid. It runs no code. Deactivate it to reconcile before reinstalling.'),
                    'homepage' => null, 'authorUri' => null, 'supportEmail' => null, 'path' => '',
                    'requiresTncms' => null, 'providers' => [], 'providersCount' => 0,
                    'isActive' => true, 'status' => 'active', 'state' => $state, 'providerWarning' => null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Plugin folders with a missing/invalid manifest, surfaced below the table.
     *
     * @return array<int, array{slug: string, reason: string}>
     */
    public function getInvalidPlugins(): array
    {
        return $this->manager()->invalidPlugins();
    }

    public function activate(string $slug): void
    {
        // Super Administrator only; the service re-checks.
        if (! \TheNguyen\CMS\Security\LifecycleActor::mayRun()) {
            $this->denied('activate');

            return;
        }

        try {
            // Full lifecycle: the plugin's database is installed BEFORE it is
            // marked active, so its dashboard never 500s on a missing table.
            $result = $this->runLifecycle(fn (LifecycleActor $actor) => $this->lifecycle()->activate($slug, $actor));
        } catch (\Throwable $e) {
            // TD-CORE-034: never the raw message of an unexpected failure (SQL, paths); Core's own taint
            // message carries no detail and stays as it is. The full detail goes to the application log.
            report($e);

            Notification::make()
                ->title(tn_trans('Plugin ":slug" could not be activated', ['slug' => $slug]))
                ->body($e instanceof \TheNguyen\CMS\FaultIsolation\ExtensionBootstrapFailed
                    ? $e->getMessage()
                    : class_basename($e).'. '.tn_trans('The details were written to the application log.'))
                ->danger()
                ->send();

            return;
        }

        if ($result === null) {
            return;
        }

        if ($result->success) {
            $this->afterRegistryChange();

            Notification::make()
                ->title($result->alreadyActive
                    ? tn_trans('Plugin ":slug" is already active', ['slug' => $slug])
                    : tn_trans('Plugin ":slug" activated', ['slug' => $slug]))
                ->body(tn_trans('Its database is installed. Route changes take effect on the next request. Caches were cleared.'))
                ->success()
                ->send();

            return;
        }

        // Installation failed → the plugin stays inactive and the error is
        // recorded so the operator can review it / retry from the plugin page.
        Notification::make()
            ->title(tn_trans('Plugin installation incomplete'))
            ->body(tn_trans('Plugin ":slug" was not activated: :error', [
                'slug' => $slug,
                'error' => $result->error ?? $result->message,
            ]))
            ->danger()
            ->persistent()
            ->send();
    }

    public function deactivate(string $slug): void
    {
        if (! \TheNguyen\CMS\Security\LifecycleActor::mayRun()) {
            $this->denied('deactivate');

            return;
        }

        $ok = false;
        $blockers = [];

        try {
            // Refused while an active plugin requires it.
            $blockers = $this->lifecycle()->deactivationBlockers($slug);

            // Disable only — migrations are never rolled back on deactivate.
            $ok = $blockers === []
                ? $this->runLifecycle(fn (LifecycleActor $actor) => $this->lifecycle()->deactivate($slug, $actor))
                : false;
        } catch (\Throwable) {
            $ok = false;
        }

        if ($ok === null) {
            return;
        }

        if ($ok) {
            $this->afterRegistryChange();

            Notification::make()
                ->title(tn_trans('Plugin ":slug" deactivated', ['slug' => $slug]))
                ->body(tn_trans('Route changes take effect on the next request. Caches were cleared.'))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title(tn_trans('Plugin ":slug" could not be deactivated', ['slug' => $slug]))
            ->body($blockers !== []
                ? tn_trans('It is required by the active plugin(s) :plugins. Deactivate them first.', ['plugins' => implode(', ', $blockers)])
                : tn_trans('The plugin was not active. It remains unchanged.'))
            ->danger()
            ->send();
    }

    /**
     * Uninstall an inactive plugin through the plugin uninstall lifecycle
     * — the same service as
     * `plugin:uninstall`, which re-validates the slug, the active state, the
     * resolved path and active dependants. Data is kept unless $purgeData.
     */
    public function deletePlugin(string $slug, bool $purgeData = false): void
    {
        if (! \TheNguyen\CMS\Security\LifecycleActor::mayRun()) {
            $this->denied('delete');

            return;
        }

        // The uninstall lifecycle (data kept unless $purgeData) runs as the
        // signed-in Super Administrator; a refusal is a notification, never a 500.
        $result = $this->runLifecycle(fn (LifecycleActor $actor) => $this->lifecycle()->uninstall($slug, $purgeData, $actor));

        if ($result === null) {
            return;
        }

        if ($result->success) {
            Notification::make()
                ->title(tn_trans('Plugin deleted'))
                ->body(trim($result->message.' '.implode(' ', $result->warnings)))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title(tn_trans('Plugin not deleted'))
            ->body($result->message)
            ->danger()
            ->send();
    }

    /**
     * After the active-plugin registry changes, clear caches so plugin routes
     * re-register on the next request. Best-effort and never throws — the
     * registry change has already been persisted by the ExtensionManager.
     */
    private function afterRegistryChange(): void
    {
        try {
            settings()->clearCache();
        } catch (\Throwable) {
            // best-effort
        }

        try {
            // Non-destructive: clears config/route/view/event/compiled caches so
            // the next request reflects the new active-plugin set.
            Artisan::call('optimize:clear');
        } catch (\Throwable) {
            // If clearing fails (e.g. permissions), the operator can run
            // `php artisan optimize:clear` manually.
        }
    }

    private function requiresTncms(Plugin $plugin): ?string
    {
        $value = $plugin->requires['tncms'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Notify the user that they lack permission for the requested action.
     * Defense-in-depth: the actions are already hidden when unauthorized.
     */
    private function denied(string $operation = 'lifecycle'): void
    {
        // A page-level refusal is a security denial too
        // (sanitized, rate-limited; the service re-checks and records its own).
        app('cms.security_audit')->recordDenial('plugin.'.$operation, \TheNguyen\CMS\Security\SecurityActor::from(auth()->user()), 'extension', null, 'page_not_super_admin');

        Notification::make()
            ->title(tn_trans('Permission denied'))
            ->body(tn_trans('You do not have permission to perform this action.'))
            ->danger()
            ->send();
    }

    private function manager(): ExtensionManager
    {
        /** @var ExtensionManager $manager */
        $manager = app('cms.extension');

        return $manager;
    }

    private function lifecycle(): PluginLifecycleManager
    {
        /** @var PluginLifecycleManager $lifecycle */
        $lifecycle = app('cms.plugin_lifecycle');

        return $lifecycle;
    }
}
