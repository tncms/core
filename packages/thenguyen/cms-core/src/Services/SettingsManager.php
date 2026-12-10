<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Models\Setting;
use TheNguyen\CMS\Models\SettingTranslation;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\Settings\ProtectedSettingException;
use TheNguyen\CMS\Security\Settings\ProtectedSettingGrant;
use TheNguyen\CMS\Security\Settings\ProtectedSettings;
use Throwable;

class SettingsManager
{
    private const CACHE_KEY = 'cms.settings.autoload';

    private const TRANSLATIONS_CACHE_KEY = 'cms.settings.translations';

    /**
     * Memoized cms_settings availability (v1.0.0-beta.6.3). Once the table is
     * known to exist, every subsequent get()/has() on this (singleton) instance
     * reuses the cached `true` instead of issuing an information_schema query on
     * the hot frontend path. Only the affirmative result is memoized: a `false`
     * (pre-install / mid-migration) is re-checked so a freshly migrated table is
     * picked up within the same process. Reset by {@see clearCache()}.
     */
    private ?bool $settingsTableExists = null;

    /**
     * Memoized affirmative existence of the `cms_settings_translate` table, so
     * localized reads (setting_localized()) do not run a schema introspection on
     * every call. Only `true` is cached; reset by {@see clearCache()}.
     */
    private ?bool $translationsTableExists = null;

    /**
     * Request-lifetime read memo.
     *
     * The manager is a container singleton, i.e. one instance per HTTP request
     * (PHP-FPM / CLI process). Within that lifetime the autoload map, the
     * per-locale translation map and every non-autoloaded lookup — hits AND
     * misses — are resolved from the store at most once, then served from these
     * instance properties. Never static: nothing is shared between processes.
     *
     * Invalidated by every mutation through this manager (set/forget/
     * setLocalized/forgetLocalized/backfillLocalizedDefaults), by clearCache()/
     * refresh(), on leaving the outermost {@see withinReadScope()} and, in queue
     * workers, before each job ({@see flushRequestMemo()}).
     */
    private ?array $autoloadMemo = null;

    /** @var array<string, array<string, array{value: string|null, type: string}>>|null */
    private ?array $translationsMemo = null;

    /**
     * Non-autoloaded lookups: full key => [found, value]. `found` distinguishes
     * "looked up and absent" from a stored null; a key not present here has not
     * been looked up. Bounded by {@see MEMO_KEY_LIMIT}.
     *
     * @var array<string, array{0: bool, 1: mixed}>
     */
    private array $lookupMemo = [];

    /** Upper bound on memoized non-autoload keys per lifetime (keys beyond it are read through). */
    private const MEMO_KEY_LIMIT = 1024;

    /** Nesting depth of {@see withinReadScope()}. */
    private int $readScopeDepth = 0;

    /**
     * Settings whose value may differ per language. Everything else is global
     * (stored only in cms_settings). Permalink bases are deliberately NOT here:
     * localized bases affect routing/sitemap/hreflang and belong to a separate
     * phase. Keep this list in sync with the SettingsPage UI.
     *
     * @var list<string>
     */
    public const LOCALIZED_KEYS = [
        'general.site_name',
        'general.site_tagline',
        'general.site_description',
        'seo.default_meta_title',
        'seo.default_meta_description',
        'maintenance.title',
        'maintenance.message',
    ];

    /**
     * Get a setting by full key (group.key or key).
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if (! $this->tableExists()) {
            return $default;
        }

        $autoload = $this->loadAutoload();

        if (array_key_exists($key, $autoload)) {
            return $autoload[$key];
        }

        [$found, $value] = $this->lookup($key);

        return $found ? $value : $default;
    }

    /**
     * Run a bounded batch (e.g. one sitemap chunk). Reads inside are memoized (as
     * every read in the manager's lifetime is) and leaving the OUTERMOST scope drops
     * the memo, so the next read after a long batch revalidates against the store.
     * Writes made through this manager inside the scope are visible immediately.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withinReadScope(callable $callback): mixed
    {
        $this->readScopeDepth++;

        try {
            return $callback();
        } finally {
            if (--$this->readScopeDepth === 0) {
                $this->flushRequestMemo();
            }
        }
    }

    /**
     * Drop the request-lifetime read memo without touching the shared cache.
     * Called at lifecycle boundaries (queue job start, outermost read-scope exit)
     * and by clearCache().
     */
    public function flushRequestMemo(): void
    {
        $this->autoloadMemo = null;
        $this->translationsMemo = null;
        $this->lookupMemo = [];
    }

    /**
     * Set a setting by full key.
     *
     * @param  array{is_public?: bool, autoload?: bool, description?: string|null}  $options
     */
    public function set(string $key, mixed $value, ?string $type = null, array $options = []): void
    {
        if (! $this->tableExists()) {
            return;
        }

        $this->assertOrdinary($key);
        $this->write($key, $value, $type, $options);
    }

    /**
     * Write a protected (class B/C) setting. Only an
     * owning Core service holds a grant, and only for its own keys; the owner has
     * authorized the operation before issuing it.
     *
     * @param  array{is_public?: bool, autoload?: bool, description?: string|null}  $options
     */
    public function writeProtected(ProtectedSettingGrant $grant, string $key, mixed $value, ?string $type = null, array $options = []): void
    {
        $this->assertGrantCovers($grant, $key);

        if (! $this->tableExists()) {
            return;
        }

        $this->write($key, $value, $type, $options);
    }

    /** Remove a protected setting through its owner's grant. */
    public function forgetProtected(ProtectedSettingGrant $grant, string $key): void
    {
        $this->assertGrantCovers($grant, $key);

        if (! $this->tableExists()) {
            return;
        }

        $this->delete($key);
    }

    /** @param  array{is_public?: bool, autoload?: bool, description?: string|null}  $options */
    private function write(string $key, mixed $value, ?string $type, array $options): void
    {
        [$group, $name] = $this->parseKey($key);
        $resolvedType = $type ?? $this->detectType($value);
        $serialized = $this->serializeValue($value, $resolvedType);

        Setting::query()->updateOrCreate(
            ['group' => $group, 'key' => $name],
            [
                'value' => $serialized,
                'type' => $resolvedType,
                'is_public' => $options['is_public'] ?? false,
                'autoload' => $options['autoload'] ?? true,
                'description' => $options['description'] ?? null,
            ],
        );

        $this->clearCacheNowAndAfterCommit();
    }

    public function has(string $key): bool
    {
        if (! $this->tableExists()) {
            return false;
        }

        $autoload = $this->loadAutoload();
        if (array_key_exists($key, $autoload)) {
            return true;
        }

        return $this->lookup($key)[0];
    }

    public function forget(string $key): void
    {
        if (! $this->tableExists()) {
            return;
        }

        $this->assertOrdinary($key);
        $this->delete($key);
    }

    private function delete(string $key): void
    {
        [$group, $name] = $this->parseKey($key);

        Setting::query()
            ->where('group', $group)
            ->where('key', $name)
            ->delete();

        $this->clearCacheNowAndAfterCommit();
    }

    /**
     * Inside a transaction the cache can be refilled before the transaction
     * ends: from the old committed rows by a concurrent reader, or from the
     * uncommitted rows by a later read in this transaction. Clear it again once
     * the transaction commits or rolls back.
     */
    private function clearCacheNowAndAfterCommit(): void
    {
        $this->clearCache();

        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->clearCache());
            DB::afterRollBack(fn () => $this->clearCache());
        }
    }

    /**
     * Return all settings keyed by full key.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        if (! $this->tableExists()) {
            return [];
        }

        return Setting::query()
            ->get()
            ->mapWithKeys(fn (Setting $setting) => [
                $setting->fullKey() => $this->castValue($setting->value, $setting->type),
            ])
            ->all();
    }

    /**
     * Return all settings in a single group.
     *
     * @return array<string, mixed>
     */
    public function group(string $group): array
    {
        if (! $this->tableExists()) {
            return [];
        }

        return Setting::query()
            ->where('group', $group)
            ->get()
            ->mapWithKeys(fn (Setting $setting) => [
                $setting->key => $this->castValue($setting->value, $setting->type),
            ])
            ->all();
    }

    // ---------------------------------------------------------------------
    // Localized settings (v1.0.0-beta.6.2)
    // ---------------------------------------------------------------------

    /**
     * Whether a key is configured as localizable (per-language value).
     */
    public function isLocalized(string $key): bool
    {
        return in_array($key, self::LOCALIZED_KEYS, true);
    }

    /**
     * Resolve a setting for a locale with graceful fallback. Never throws.
     *
     * Lookup order:
     *   1. localized value in the requested locale
     *   2. localized value in the CMS default locale
     *   3. global cms_settings value
     *   4. provided default
     *
     * @param  string|null  $locale  Defaults to the current request locale.
     */
    public function getLocalized(string $key, ?string $locale = null, mixed $default = null): mixed
    {
        $locale = $this->resolveLocale($locale);

        $value = $this->rawLocalized($key, $locale);
        if ($value !== null) {
            return $value;
        }

        $defaultLocale = $this->defaultLocale();
        if ($defaultLocale !== $locale) {
            $value = $this->rawLocalized($key, $defaultLocale);
            if ($value !== null) {
                return $value;
            }
        }

        return $this->get($key, $default);
    }

    /**
     * Alias of {@see getLocalized()} (settings()->localized($key)).
     */
    public function localized(string $key, ?string $locale = null, mixed $default = null): mixed
    {
        return $this->getLocalized($key, $locale, $default);
    }

    /**
     * The raw stored value for a (key, locale) with NO fallback — null when the
     * locale has no translation row. Used by the admin editor so each language
     * shows exactly what is saved for it.
     */
    public function rawLocalizedValue(string $key, string $locale): mixed
    {
        return $this->rawLocalized($key, $this->resolveLocale($locale));
    }

    /**
     * Store a per-locale value for a setting. Never throws when the translation
     * table is absent (it simply does nothing).
     */
    public function setLocalized(string $key, string $locale, mixed $value, ?string $type = null): void
    {
        $this->assertOrdinary($key, false);

        if (! $this->translationsTableExists()) {
            return;
        }

        $locale = $this->resolveLocale($locale);
        $resolvedType = $type ?? $this->detectType($value);
        $serialized = $this->serializeValue($value, $resolvedType);

        SettingTranslation::query()->updateOrCreate(
            ['key' => $key, 'locale' => $locale],
            ['value' => $serialized, 'type' => $resolvedType],
        );

        $this->clearTranslationsCache();
    }

    /**
     * Remove a single per-locale value. Never throws.
     */
    public function forgetLocalized(string $key, string $locale): void
    {
        $this->assertOrdinary($key, false);

        if (! $this->translationsTableExists()) {
            return;
        }

        SettingTranslation::query()
            ->where('key', $key)
            ->where('locale', $this->resolveLocale($locale))
            ->delete();

        $this->clearTranslationsCache();
    }

    /**
     * Copy the global cms_settings value of every localizable key into the
     * given locale's translation row, when a global value exists and no
     * translation is present yet. Global values are never removed — they remain
     * the fallback forever. Idempotent; returns the keys that were backfilled.
     *
     * @return list<string>
     */
    public function backfillLocalizedDefaults(?string $locale = null): array
    {
        if (! $this->translationsTableExists()) {
            return [];
        }

        $locale = $this->resolveLocale($locale);
        $backfilled = [];

        foreach (self::LOCALIZED_KEYS as $key) {
            if ($this->rawLocalized($key, $locale) !== null) {
                continue;
            }

            if (! $this->has($key)) {
                continue;
            }

            [$group, $name] = $this->parseKey($key);
            $record = Setting::query()->where('group', $group)->where('key', $name)->first();

            if ($record === null) {
                continue;
            }

            SettingTranslation::query()->updateOrCreate(
                ['key' => $key, 'locale' => $locale],
                ['value' => $record->value, 'type' => $record->type],
            );

            $backfilled[] = $key;
        }

        if ($backfilled !== []) {
            $this->clearTranslationsCache();
        }

        return $backfilled;
    }

    /**
     * Count-only health snapshot for /cms-health. Never exposes keys, locales,
     * paths, or values. Never throws.
     *
     * @return array{ready: bool, keys_count: int, locales_count: int}
     */
    public function localizedHealth(): array
    {
        if (! $this->translationsTableExists()) {
            return ['ready' => false, 'keys_count' => 0, 'locales_count' => 0];
        }

        try {
            return [
                'ready' => true,
                'keys_count' => SettingTranslation::query()->distinct()->count('key'),
                'locales_count' => SettingTranslation::query()->distinct()->count('locale'),
            ];
        } catch (Throwable) {
            return ['ready' => false, 'keys_count' => 0, 'locales_count' => 0];
        }
    }

    /**
     * Refuse a generic write of a protected key,
     * including a spelling the database collation would match to a protected row
     * (case, accents, trailing spaces). Refused before any write or cache change.
     */
    private function assertOrdinary(string $key, bool $checkStoredRow = true): void
    {
        $class = ProtectedSettings::classOf($key);

        // The autoload map keys rows by Setting::fullKey(), which drops a falsy
        // group ('' or '0'): `0.theme.active` would be read back as `theme.active`.
        [$group, $name] = $this->parseKey($key);
        if ($class === ProtectedSettings::ORDINARY && $group !== null && ! $group) {
            $class = ProtectedSettings::classOf($name);
        }

        if ($class === ProtectedSettings::ORDINARY && $checkStoredRow) {
            $stored = Setting::query()->where('group', $group)->where('key', $name)->first(['group', 'key']);

            if ($stored !== null) {
                $class = ProtectedSettings::classOf($stored->fullKey());
            }
        }

        if ($class === ProtectedSettings::ORDINARY) {
            return;
        }

        app('cms.security_audit')->recordDenial(
            'settings.protected_write',
            SecurityActor::from(auth()->user()),
            'setting',
            null,
            substr($class.':'.ProtectedSettings::fold($key), 0, 64),
        );

        throw new ProtectedSettingException(
            'protected_setting',
            sprintf('This setting is %s and can only be changed through its owning workflow.', $class === ProtectedSettings::SYSTEM ? 'system-owned' : 'privileged'),
        );
    }

    private function assertGrantCovers(ProtectedSettingGrant $grant, string $key): void
    {
        if (! $grant->covers($key)) {
            throw new ProtectedSettingException('protected_setting_scope', 'The owning service is not allowed to write this setting.');
        }
    }

    public function clearCache(): void
    {
        $this->flushRequestMemo();

        Cache::forget($this->cacheKey());
        $this->clearTranslationsCache();
        $this->settingsTableExists = null;
        $this->translationsTableExists = null;
    }

    /**
     * Force-reload autoload cache and return the cached map.
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $this->clearCache();

        return $this->loadAutoload();
    }

    public function isCached(): bool
    {
        return Cache::has($this->cacheKey());
    }

    /**
     * Parse a dot key into [group, key]. If no dot, group is null.
     *
     * @return array{0: string|null, 1: string}
     */
    /**
     * The committed value read from the store, never the
     * autoload cache or the request memo. Used by read-modify-write owners inside their
     * serialization boundary.
     */
    public function readCommitted(string $key, mixed $default = null): mixed
    {
        if (! $this->tableExists()) {
            return $default;
        }

        [$group, $name] = $this->parseKey($key);
        $record = Setting::query()->where('group', $group)->where('key', $name)->first();

        // Same resolution as the autoload map — an alias row is read only when no
        // canonical row exists (the latest alias, by id).
        if ($record === null && $group !== null) {
            $record = Setting::query()
                ->where('key', $key)
                ->where(fn ($q) => $q->whereNull('group')->orWhereIn('group', ['', '0']))
                ->orderByDesc('id')
                ->first();
        }

        return $record ? $this->castValue($record->value, $record->type) : $default;
    }

    protected function parseKey(string $key): array
    {
        if (! str_contains($key, '.')) {
            return [null, $key];
        }

        [$group, $name] = explode('.', $key, 2);

        return [$group, $name];
    }

    protected function detectType(mixed $value): string
    {
        return match (true) {
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'float',
            is_array($value) => 'array',
            $value instanceof \JsonSerializable, is_object($value) => 'json',
            default => 'string',
        };
    }

    protected function serializeValue(mixed $value, string $type): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'boolean' => $value ? '1' : '0',
            'integer' => (string) (int) $value,
            'float' => (string) (float) $value,
            'array', 'json' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null,
            default => (string) $value,
        };
    }

    protected function castValue(?string $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'boolean' => $value === '1' || strtolower($value) === 'true',
            'integer' => (int) $value,
            'float' => (float) $value,
            'array', 'json' => json_decode($value, true),
            default => $value,
        };
    }

    protected function cacheKey(): string
    {
        return self::CACHE_KEY;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadAutoload(): array
    {
        return $this->autoloadMemo ??= $this->loadAutoloadFromStore();
    }

    /**
     * One non-autoloaded key: [found, value], resolved from cms_settings at most
     * once per lifetime (hit or miss) — see {@see $lookupMemo}.
     *
     * @return array{0: bool, 1: mixed}
     */
    private function lookup(string $key): array
    {
        if (isset($this->lookupMemo[$key])) {
            return $this->lookupMemo[$key];
        }

        [$group, $name] = $this->parseKey($key);

        $record = Setting::query()
            ->where('group', $group)
            ->where('key', $name)
            ->first();

        $entry = [$record !== null, $record ? $this->castValue($record->value, $record->type) : null];

        if (count($this->lookupMemo) < self::MEMO_KEY_LIMIT) {
            $this->lookupMemo[$key] = $entry;
        }

        return $entry;
    }

    /** @return array<string, mixed> */
    private function loadAutoloadFromStore(): array
    {
        return Cache::rememberForever($this->cacheKey(), function (): array {
            // Setting::fullKey() drops a falsy group, so a
            // legacy alias row (''/NULL/'0' group, dotted key) collides with the canonical
            // row. Deterministic: aliases first (by id), canonical rows last — canonical wins.
            return Setting::query()
                ->where('autoload', true)
                ->orderBy('id')
                ->get()
                ->sortBy(fn (Setting $setting): int => $setting->group ? 1 : 0)
                ->mapWithKeys(fn (Setting $setting) => [
                    $setting->fullKey() => $this->castValue($setting->value, $setting->type),
                ])
                ->all();
        });
    }

    /**
     * Whether the cms_settings table is available. Memoizes the affirmative
     * result so the hot read path (get()/has()) does not perform schema
     * introspection on every call — see {@see $settingsTableExists}.
     */
    private function tableExists(): bool
    {
        if ($this->settingsTableExists === true) {
            return true;
        }

        $exists = $this->resolveTableExists();

        if ($exists) {
            $this->settingsTableExists = true;
        }

        return $exists;
    }

    /**
     * Determine cms_settings availability without memoization. After install we
     * trust the install lock (a filesystem/env check, no DB round-trip) and skip
     * the information_schema query entirely; before install we fall back to a
     * guarded Schema::hasTable so seeding/migrations still work. Never throws.
     */
    private function resolveTableExists(): bool
    {
        try {
            $installer = app('cms.installer');

            // Trust the cheap install lock ONLY when the database config is
            // actually usable. An installed marker/env flag sitting next to an
            // incomplete or empty DB config (e.g. DB_CONNECTION=mysql with no
            // DB_DATABASE, or a missing SQLite file) must not send the hot path
            // into a query that throws — fall through to the guarded check,
            // which returns false and lets the CMS serve safe defaults.
            if ($installer->isInstalled() && $installer->hasUsableDatabaseConfig()) {
                return true;
            }
        } catch (Throwable) {
            // Installer unavailable (early boot / tests) — fall through to the
            // schema check below.
        }

        try {
            return Schema::hasTable('cms_settings');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether the settings hot path avoids per-call schema introspection. A
     * static readiness flag for /cms-health (v1.0.0-beta.6.3).
     */
    public function hotPathOptimized(): bool
    {
        return true;
    }

    /**
     * The raw, casted translation value for a (key, locale), or null when no
     * translation row exists. No fallback — callers compose the lookup order.
     */
    private function rawLocalized(string $key, string $locale): mixed
    {
        if (! $this->translationsTableExists()) {
            return null;
        }

        $map = $this->loadTranslations();
        $row = $map[$locale][$key] ?? null;

        if ($row === null) {
            return null;
        }

        return $this->castValue($row['value'], $row['type']);
    }

    /**
     * @return array<string, array<string, array{value: string|null, type: string}>>
     */
    private function loadTranslations(): array
    {
        return $this->translationsMemo ??= Cache::rememberForever($this->translationsCacheKey(), function (): array {
            $map = [];

            foreach (SettingTranslation::query()->get() as $row) {
                $map[$row->locale][$row->key] = [
                    'value' => $row->value,
                    'type' => $row->type,
                ];
            }

            return $map;
        });
    }

    private function clearTranslationsCache(): void
    {
        $this->translationsMemo = null;
        Cache::forget($this->translationsCacheKey());
    }

    private function translationsCacheKey(): string
    {
        return self::TRANSLATIONS_CACHE_KEY;
    }

    /**
     * Normalize a locale, defaulting to the current request locale. Guarded so
     * it never throws before the language layer/DB is available.
     */
    private function resolveLocale(?string $locale): string
    {
        try {
            $language = app('cms.language');

            if (is_string($locale) && trim($locale) !== '') {
                return $language->normalizeCode($locale);
            }

            return $language->currentCode();
        } catch (Throwable) {
            return is_string($locale) && trim($locale) !== '' ? trim($locale) : 'en';
        }
    }

    private function defaultLocale(): string
    {
        try {
            return app('cms.language')->defaultCode();
        } catch (Throwable) {
            return 'en';
        }
    }

    private function translationsTableExists(): bool
    {
        if ($this->translationsTableExists === true) {
            return true;
        }

        $exists = false;

        try {
            $exists = Schema::hasTable('cms_settings_translate');
        } catch (Throwable) {
            $exists = false;
        }

        if ($exists) {
            $this->translationsTableExists = true;
        }

        return $exists;
    }
}
