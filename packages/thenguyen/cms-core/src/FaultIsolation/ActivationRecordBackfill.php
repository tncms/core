<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use TheNguyen\CMS\Models\Setting;
use TheNguyen\CMS\Security\SecurityInvariantViolation;
use TheNguyen\CMS\Security\SerializedTransaction;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Support\Plugin;

/**
 * Verified legacy backfill of activation records (Fault Isolation §5.3, C8 fail-closed), run ONLY by
 * the Core migration that introduces the records.
 *
 * Why a separate class (P09 G3 WP-B-R1, P09-NEW-001): the migration also runs inside the PREVIOUS
 * release's packaged updater. That PHP process loaded the previous ExtensionManager, ThemeManager and
 * ProtectedSettingGrant before the new files were promoted, and PHP never redeclares a loaded class,
 * so neither new methods on those classes nor the new grant owner list exist there. This class:
 *  - has a name that no earlier release declares, so the running process's Composer loader (classmap
 *    optimised, NOT authoritative) resolves it through the `TheNguyen\CMS\` PSR-4 root from the
 *    promoted file;
 *  - uses only public APIs whose implementation is byte-identical in 1.0.0-beta.7.1.43 and this
 *    release (ExtensionManager::findPlugin/flushRegistry; ThemeManager::find/flushRegistry/
 *    committedActiveSlug/requiredViewsResolvable; PluginDatabaseManager::verify;
 *    PluginDependencyResolver::check; the theme asset resolver; SettingsManager::readCommitted/
 *    clearCache; SerializedTransaction; the Setting model), plus ActivationRecord (new, loaded fresh);
 *  - writes the two record keys itself, inside the EXTENSION_STATE transaction, because the loaded
 *    previous ProtectedSettingGrant has no owner for them. The write is confined to these two keys,
 *    refused outside SystemContext::MIGRATION, and never touches the active set.
 * Guarded by tests/Feature/FaultIsolation/BackfillUnderLegacyManagersTest.php (legacy API surface +
 * source allowlist). Same decisions as before: a committed-active plugin is recorded only if it is
 * discovered, valid, its database verifies, its requirements are met and its providers resolve; the
 * committed theme (or `default`) only if it validates at file level. Existing records are kept, so it
 * is idempotent. Nothing is activated, deactivated, purged or executed.
 */
final class ActivationRecordBackfill
{
    public const PLUGIN_RECORDS_KEY = 'extensions.activation_records';

    public const THEME_RECORD_KEY = 'extensions.theme_activation_record';

    private const ACTIVE_PLUGINS_KEY = 'extensions.active_plugins';

    /** Columns the direct record write needs (cms_settings since the first release). */
    private const SETTINGS_COLUMNS = ['group', 'key', 'value', 'type', 'is_public', 'autoload', 'description'];

    /** False when the schema cannot hold the records: the caller then records nothing (fail-closed). */
    public function schemaReady(): bool
    {
        return Schema::hasTable('cms_settings')
            && Schema::hasTable('cms_security_locks')
            && Schema::hasColumns('cms_settings', self::SETTINGS_COLUMNS);
    }

    /** @return array<string, string> slug => 'recorded' | 'kept' | refusal reason */
    public function plugins(SystemContext $context): array
    {
        self::assertMigration($context);
        $extensions = app('cms.extension');
        $extensions->flushRegistry();

        return SerializedTransaction::run(SerializedTransaction::EXTENSION_STATE, function () use ($extensions, $context): array {
            $active = self::slugs(settings()->readCommitted(self::ACTIVE_PLUGINS_KEY, []));
            $records = self::records(settings()->readCommitted(self::PLUGIN_RECORDS_KEY, []));
            $next = $records;
            $outcome = [];

            foreach ($active as $slug) {
                if (isset($records[$slug])) {
                    $outcome[$slug] = 'kept';

                    continue;
                }

                $plugin = $extensions->findPlugin($slug);
                $reason = match (true) {
                    ! $plugin instanceof Plugin => 'missing_or_invalid',
                    ! app('cms.plugin_database')->verify($plugin) => 'database_not_verified',
                    ! app('cms.plugin_dependencies')->check($plugin)->ok() => 'requirements_unmet',
                    ! self::providersResolve($plugin) => 'provider_missing',
                    default => null,
                };

                if ($reason !== null) {
                    $outcome[$slug] = $reason;

                    continue;
                }

                $next[$slug] = ActivationRecord::make($plugin->version, $plugin->path.DIRECTORY_SEPARATOR.'plugin.json', 'backfill:'.$context->label());
                $outcome[$slug] = 'recorded';
            }

            if ($next !== $records) {
                self::write(self::PLUGIN_RECORDS_KEY, $next, 'Plugin activation records (Fault Isolation)');
            }

            return $outcome;
        });
    }

    /** @return string 'recorded' | 'kept' | 'not_validated' */
    public function theme(SystemContext $context): string
    {
        self::assertMigration($context);
        $themes = app('cms.theme');
        $themes->flushRegistry();

        return SerializedTransaction::run(SerializedTransaction::EXTENSION_STATE, function () use ($themes, $context): string {
            if (is_array(settings()->readCommitted(self::THEME_RECORD_KEY))) {
                return 'kept';
            }

            $slug = $themes->committedActiveSlug() ?? 'default';
            $theme = $themes->find($slug);

            if ($theme === null || ! $themes->requiredViewsResolvable($slug) || ! self::themeAssetsValid($slug)) {
                return 'not_validated';
            }

            self::write(self::THEME_RECORD_KEY, ['slug' => $theme->slug] + ActivationRecord::make($theme->version, $theme->path.DIRECTORY_SEPARATOR.'theme.json', 'backfill:'.$context->label()), 'Theme activation record (Fault Isolation)');

            return 'recorded';
        });
    }

    private static function assertMigration(SystemContext $context): void
    {
        if ($context->purpose() !== SystemContext::MIGRATION) {
            throw new SecurityInvariantViolation('backfill_migration_only', 'Activation records are backfilled only by the Core migration.');
        }
    }

    /** Same rule as ExtensionManager::providerFileResolves (absent from the previous release). */
    private static function providersResolve(Plugin $plugin): bool
    {
        $prefix = 'Plugins\\'.Str::studly($plugin->slug).'\\';

        foreach ($plugin->providers as $provider) {
            $provider = ltrim((string) $provider, '\\');

            if ($provider === '' || ! str_starts_with($provider, $prefix) || preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $provider) !== 1) {
                return false;
            }

            if (! is_file($plugin->srcPath().DIRECTORY_SEPARATOR.str_replace('\\', DIRECTORY_SEPARATOR, substr($provider, strlen($prefix))).'.php')) {
                return false;
            }
        }

        return true;
    }

    /** Same rule as the asset half of ThemeManager::validatesAtFileLevel (absent from the previous release). */
    private static function themeAssetsValid(string $slug): bool
    {
        try {
            return app('cms.theme_assets')->resolve($slug)->isValid();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The record write, mirroring SettingsManager::write (same row shape and serialization) and its
     * cache invalidation now and after commit/rollback. Runs inside the EXTENSION_STATE transaction.
     */
    private static function write(string $key, array $value, string $description): void
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new \RuntimeException('Activation records could not be encoded: '.json_last_error_msg());
        }

        [$group, $name] = explode('.', $key, 2);
        Setting::query()->updateOrCreate(
            ['group' => $group, 'key' => $name],
            ['value' => $json, 'type' => 'array', 'is_public' => false, 'autoload' => true, 'description' => $description],
        );

        settings()->clearCache();

        if (DB::transactionLevel() > 0) {
            DB::afterCommit(static fn () => settings()->clearCache());
            DB::afterRollBack(static fn () => settings()->clearCache());
        }
    }

    /** @return list<string> */
    private static function slugs(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn ($v): string => is_string($v) ? $v : '', $value), static fn (string $s): bool => $s !== ''));
    }

    /** @return array<string, array> */
    private static function records(mixed $value): array
    {
        return is_array($value) ? array_filter($value, static fn ($r, $k): bool => is_string($k) && is_array($r), ARRAY_FILTER_USE_BOTH) : [];
    }
}
