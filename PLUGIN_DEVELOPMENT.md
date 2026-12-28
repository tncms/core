# TN CMS â€” Plugin Development Guide

> How to build a plugin for **TN CMS** using the **Extension Framework Core**
> (v0.9.8). Code-verified against the framework. For the authoritative
> architecture see [`CMS_ARCHITECTURE.md`](CMS_ARCHITECTURE.md) Â§14.1; for themes
> see [`THEME_DEVELOPMENT.md`](THEME_DEVELOPMENT.md).

- **CMS:** TN CMS Â· <https://tncms.org> Â· support@tncms.org Â· The Nguyen Media

> **Scope.** The plugin *foundation* (v0.9.8) ships discovery, manifest
> validation, an active-plugin registry, and safe booting (providers, routes,
> views, migrations). The **Plugin Manager UI** (v1.0.0-beta.1) adds an admin
> **Installed Plugins** page (`/admin/plugins`) to activate/deactivate plugins and
> view metadata + invalid-plugin warnings â€” see Â§11. The **ZIP Installer**
> (v1.0.0-beta.2) adds **Plugins â†’ Install Plugin** (`/admin/plugins/install`) for
> safe local `.zip` upload installation â€” see Â§12. There is still **no** plugin
> file editor, plugin settings UI, marketplace, or remote/CLI installer. You can
> also activate/deactivate programmatically via the `extension()` API (see Â§7).

---

## 1. Directory structure

```
plugins/{plugin-slug}/
â”œâ”€â”€ plugin.json                 # required manifest (see Â§2)
â”œâ”€â”€ src/                        # PSR-4 root â†’ namespace Plugins\{StudlySlug}\
â”‚   â””â”€â”€ {Name}ServiceProvider.php
â”œâ”€â”€ routes/
â”‚   â””â”€â”€ web.php                 # optional â€” auto-loaded (web middleware) when active
â”œâ”€â”€ resources/
â”‚   â””â”€â”€ views/                  # optional â€” registered as the "{slug}::" namespace
â”‚       â””â”€â”€ welcome.blade.php
â””â”€â”€ database/
    â””â”€â”€ migrations/             # optional â€” discovered for `php artisan migrate`
```

Plugins live in the project's `plugins/` directory (created automatically on
boot). Each plugin is a self-contained folder with a `plugin.json`.

---

## 2. `plugin.json` schema

```json
{
    "name": "Hello World",
    "slug": "hello-world",
    "version": "1.0.0",
    "author": "The Nguyen Media",
    "description": "Example TN CMS plugin.",
    "requires": {
        "tncms": "^1.0"
    },
    "providers": [
        "Plugins\\HelloWorld\\HelloWorldServiceProvider"
    ]
}
```

| Key | Required | Notes |
| --- | --- | --- |
| `name` | âœ… | Human-readable plugin name. |
| `slug` | âœ… | Folder-safe identifier; must equal the folder name (otherwise the plugin is invalid and never booted). Grammar `^[a-z0-9][a-z0-9_-]*$`; a new install is limited to 64 characters; `a-b` and `a_b` map to the same PHP namespace and cannot both be used. |
| `version` | âœ… | SemVer string. |
| `author` | âœ… | Author / vendor name. |
| `description` | optional | Shown in listings. |
| `providers` | optional | FQCNs of Laravel service providers to register when active. |
| `requires` | optional | Requirements, **enforced** on activation and at boot: `tncms`, `php`, `plugins`, `themes` — see §9. |
| `uninstall` | optional | FQCN of the plugin's own uninstall handler (`PluginUninstaller`) — see §9a. |
| `homepage`, `author_uri`, `support_email` | optional | Display only. |
| `filament.resources`, `filament.pages` | optional | Lists of Filament resource / page FQCNs added to the admin panel. |
| `database.migrations`, `database.seeders` | optional | Relative path or list; replaces the default `database/migrations` / `database/seeders`. |
| `assets.source` | optional | Relative directory of public assets; the ZIP installer copies it to `public/vendor/<slug>/`. |
| `trusted_scripts` | optional | External script declarations (at most 16) reviewed by an administrator. |
| `admin_auth.providers` | optional | FQCNs of admin authentication providers (e.g. a second factor) — see "Admin authentication providers (2FA)". |

Keys not listed here are ignored. Core does not read `permissions`, `settings`
or `widgets` from `plugin.json`.

**Validation.** A plugin is only discovered when `plugin.json` is valid JSON
**and** has non-empty `name`, `slug`, `version`, `author`. Invalid plugin
folders are skipped (never loaded) and reported by
`extension()->invalidPlugins()` â€” an invalid or broken plugin never crashes the
CMS.

---

## 3. Namespace convention (PSR-4)

A plugin's PHP classes live under `Plugins\{StudlySlug}\`, mapped to the
plugin's `src/` directory. The framework registers this PSR-4 autoloader at
runtime when the plugin is active â€” **no `composer dump-autoload` is required**
for plugin classes.

| Slug | Namespace prefix | Maps to |
| --- | --- | --- |
| `hello-world` | `Plugins\HelloWorld\` | `plugins/hello-world/src/` |
| `my-shop` | `Plugins\MyShop\` | `plugins/my-shop/src/` |

So `Plugins\HelloWorld\HelloWorldServiceProvider` â†’ `src/HelloWorldServiceProvider.php`,
and `Plugins\HelloWorld\Http\FooController` â†’ `src/Http/FooController.php`.

---

## 4. Service providers

List provider FQCNs in `plugin.json` â†’ `providers`. When the plugin is active,
each is registered via the Laravel container (`register()` then `boot()`). A
provider is where you bind services, register event listeners, publish config,
etc. â€” exactly like a normal Laravel package provider.

```php
<?php

namespace Plugins\HelloWorld;

use Illuminate\Support\ServiceProvider;

class HelloWorldServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('hello-world.greeting', fn () => 'Hello World from TN CMS Plugin');
    }

    public function boot(): void
    {
        // Routes, the {slug}:: view namespace, and migrations are wired
        // automatically by the TN CMS ExtensionManager â€” no need to repeat them.
    }
}
```

> If a provider throws, the framework **catches the error, logs it, and skips
> that plugin** â€” the rest of the CMS keeps booting.

---

## 5. Routes

If a plugin has `routes/web.php`, it is loaded automatically when the plugin is
active, wrapped in the **`web`** middleware group, and registered **before** the
frontend catch-all (`/{slug}`) so plugin paths resolve correctly.

```php
use Illuminate\Support\Facades\Route;

Route::get('/hello-world', fn () => view('hello-world::welcome'))
    ->name('plugin.hello-world.index');
```

> Only `routes/web.php` is loaded in v0.9.8. API route files are out of scope
> for this phase.

### Adding middleware to the `web` group

Supported contract: add **your own** middleware with the HTTP Kernel API
(`app(\Illuminate\Contracts\Http\Kernel::class)->appendMiddlewareToGroup('web', ...)` or
`prependMiddlewareToGroup`), from your service provider's `boot()`.

- Core keeps its own mandatory `web` middleware (session security, sensitive-response no-store
  headers and similar) in the group whatever extensions add, in either order. Your plugin does not
  need to re-register, re-order or otherwise protect Core middleware.
- Add only; never remove, replace or re-order the group (`setMiddlewareGroups()`,
  `$router->middlewareGroup('web', [...])`). Replacing the group is unsupported.
- Do not use `Route::pushMiddlewareToGroup()` / `$router->prependMiddlewareToGroup()` for the `web`
  group: a later Kernel group change (by Core or another extension) re-syncs the Kernel's groups onto
  the Router and drops Router-only entries, so your own middleware could disappear.
- If your middleware only concerns your own routes, prefer attaching it to those routes
  (`Route::middleware(...)`) instead of the global group.

---

## 6. Views

Put Blade files in `resources/views/`. When active, they are registered under
the plugin **slug** namespace, so:

```php
view('hello-world::welcome', ['greeting' => 'Hi']);
```

resolves `plugins/hello-world/resources/views/welcome.blade.php`.

**Theme overrides.** The `{slug}::` namespace is
theme-first. `view('hello-world::welcome')` resolves, in order:

1. `themes/{active}/views/plugins/hello-world/welcome.blade.php`, then each
   declared parent theme;
2. `plugins/hello-world/resources/views/welcome.blade.php`;
3. Laravel's "View not found" error, rendered as Core's themed 500.

Overrides are per view: a theme overrides only the files it ships. They follow
theme switches, and stop resolving the moment the plugin is deactivated. Do not
build your own `theme::…` fallback. Render through the public contract
`cms_plugin_view('hello-world', 'welcome', $data)`, which validates input and
throws `PluginViewException` (`invalid_plugin`, `invalid_view`, `inactive_plugin`,
`not_found`). Get the documented override location from
`cms_plugin_view_override_path('hello-world', 'welcome')` instead of building it
yourself. An override directory must live inside the theme (a link pointing
outside it is ignored).

**Localized route segments.** Contribute localized static segments to Core's one
Route Dictionary from your provider's `register()` (or `boot()`):

```php
app(RouteDictionarySourceRegistry::class)->register(
    new PluginRouteDictionarySource('hello-world', ['xin-chao' => ['en' => 'hello']]),
);
```

The route key is the default-locale segment. A plugin may register only its own
slug, once, at the plugin priority.

Core validates every plugin source before composing the dictionary. A source is
**refused as a whole**, and that plugin's routes are not loaded, when it has:
- an invalid segment: empty, whitespace, a separator (`/ \ % . ? #`), a control
  character, non-NFKC Unicode, uppercase, or longer than 100 characters;
- a reserved prefix: a locale code, the admin path or a Core path;
- a Core key or a Core segment.

When two plugins collide, **both** are refused, so the result never depends on
which loaded first. Core and other plugins keep working. Reasons are available in
`RouteDictionarySourceRegistry::refusals()` and the log.

**Missing locales.** The default locale may omit its
segment; the route key is used and validated. Every other active locale needs an
explicit segment, or the whole source is refused with
`missing_locale:{key}:{locale}`. To serve untranslated locales at the default
segment instead, opt in with `fallbackToDefaultSegment: true`. Those fallbacks
are materialized into the dictionary, collision-checked, and reported in
`fallbacks()`.

**Lifecycle.** Never read `app('cms.localization.dictionary')` in a provider's
`register()`. Core throws `RouteDictionaryLifecycleException` and the plugin fails
alone. Read it in `routes/web.php`, which runs after Core finalizes the dictionary.

**Runtime.** Plugin routes in `routes/web.php` answer 404 as soon as the plugin
is deactivated, even from a cached route table. Long-running workers (Octane,
FrankenPHP worker mode) are not supported. Generate routes from
`app('cms.localization.dictionary')->projectSegment(RouteKey::of('xin-chao'), $locale)`
in `routes/web.php`. Core composes the Dictionary after every active plugin's
providers have registered.

Code that boots *before* plugins and needs the composed Dictionary must not read
it at boot. Defer route generation instead:
`app('cms.localized_routes')->defer(fn () => …)`. Core runs it once, after plugin
routes and before the frontend catch-all.

---

## 7. Activation lifecycle

The active-plugin set is stored in `cms_settings` under
`extensions.active_plugins` (a JSON array of slugs). Use the `extension()`
helper / `Extension` facade:

```php
extension()->plugins();              // all valid discovered plugins
extension()->invalidPlugins();       // [{slug, reason}, ...]
extension()->findPlugin('hello-world');
extension()->isPluginActive('hello-world');
extension()->activatePlugin('hello-world');   // full lifecycle (requires, migrate, seed, verify, mark active); false = still inactive
extension()->deactivatePlugin('hello-world'); // removes from registry (refused while an active plugin requires it)
extension()->activePlugins();        // valid + active plugins
extension()->activePluginSlugs();    // raw active slugs
```

Lifecycle: **discover → activate (registry updated) → boot on the next
request** (providers, routes, views). `activatePlugin()` is the same contract as
`app('cms.plugin_lifecycle')->activate()` and `php artisan plugin:activate`: it
checks the manifest and `requires` (§9), installs the plugin database, and marks
the plugin active only if both succeeded (see §8). The lifecycle service returns
the reason when activation is refused. It is idempotent (an already-active
plugin reruns nothing) and does not hot-boot the plugin in the current request.

> **Lifecycle actor required.** `activatePlugin()`, `deactivatePlugin()` and the
> `cms.plugin_lifecycle` / `extension_installer()` methods take a
> `TheNguyen\CMS\Security\LifecycleActor` as their last argument and refuse
> without one: a signed-in Super Administrator with a recent, session-bound
> password confirmation, or a trusted Core console command. Plugin code must not
> call them; the calls shown in this guide describe what the admin and
> `php artisan plugin:*` do.

Lifecycle actions (catalogued in `hook_definitions()`):
`cms.plugin.before_activate` / `after_activate`, `cms.plugin.before_deactivate`
/ `after_deactivate`, `cms.plugin.before_uninstall` / `after_uninstall` (§9a).
A throwing listener never breaks the lifecycle.

---

## 8. Migrations & the activation lifecycle

Put migrations in `database/migrations/` (and optional seeders in
`database/seeders/`). **Activation installs your database automatically**: when a
plugin is activated (admin UI, `php artisan plugin:activate <slug>` or
`extension()->activatePlugin()`) the
lifecycle runs your pending migrations and seeders, verifies them, and only then
marks the plugin active. So your dashboard never 500s on a missing table â€” no
manual `php artisan migrate` needed.

The flow is `validate â†’ migrate â†’ seed â†’ verify â†’ mark active`. If a migration
fails, the plugin **stays inactive** (never half-installed) and the error is
surfaced in the admin UI. Activation is idempotent â€” already-applied migrations
are not rerun. **Deactivation never rolls back migrations** (your data survives a
disable/enable cycle).

Custom paths â€” declare them in `plugin.json` (each is relative to the plugin
root; a string or a list). Omit the block to use the conventional defaults:

```json
{
    "database": {
        "migrations": "database/migrations",
        "seeders": "database/seeders"
    }
}
```

If a plugin's install ever fails, it stays inactive and its pages are never
registered, so it cannot be reached to error. For the legacy edge (a plugin
activated before this system), core exposes a `PluginInstallationGuard`
(`cms.plugin_installation_guard`): use `->safe(fn () => â€¦, $fallback)` around a
DB read, or check `->isInstalled($slug)` to render an "installation incomplete"
panel instead of throwing.

---

## 9. Requirements and dependencies (`requires`)

`requires` is **enforced**. Every key
is optional; a plugin without `requires` behaves exactly as before.

```json
{
    "requires": {
        "tncms": "^1.0",
        "php": ">=8.3",
        "plugins": { "tn-cache": "^0.5", "page-builder": "*" },
        "themes": { "default": "*" }
    }
}
```

| Key | Met when |
| --- | --- |
| `tncms` | the running TN CMS version matches the constraint |
| `php` | the running PHP version (`MAJOR.MINOR.RELEASE`) matches |
| `plugins` | each named plugin is **installed, active**, and its `version` matches |
| `themes` | each named theme is **installed** and its `version` matches |

`plugins` and `themes` are objects of `slug → constraint` (at most 50 each).
Dependency resolution is local only: Core never downloads a missing plugin.

**Constraint grammar** (the ecosystem grammar, also used by the update
authority), evaluated with Semantic Versioning 2.0.0 precedence. TN CMS
versions such as `1.0.0-beta.7.1.41` are valid SemVer:

| Form | Meaning |
| --- | --- |
| `*` or empty | any version |
| `1.4.2`, `=1.4.2` | exactly that version |
| `>=1.0.0-beta.7.1.39`, `>`, `<`, `<=`, `!=` | full-version comparison; `>=8.3` means `>=8.3.0` |
| `^1.0` | `>=1.0.0-0 <2.0.0-0` (`^0.5` = `<0.6.0-0`) — includes the pre-releases of 1.0.0, so it matches TN CMS `1.0.0-beta.7.1.41` |
| `~1.2` / `~1.2.3` | `<2.0.0-0` / `<1.3.0-0` |
| `1.*`, `1.4`, `1.4.*` | ranges over that major / minor |
| `>=2.0 <3.0` or `>=2.0,<3.0` | all terms must match |
| `^1.0 \|\| ^3.0` | any alternative may match |

Note that an explicit operator compares exactly: `>=1.0.0` does **not** match
`1.0.0-beta.7.1.41` (a pre-release precedes its release). Use `^1.0` or
`>=1.0.0-beta.7.1.23`.

**Fail closed.** A `requires` that is not an object, an unknown key, an invalid
slug, a constraint outside the grammar (e.g. `~>1.0`, `latest`), or a dependency
whose installed version is not SemVer (when a version constraint is given) is
an **unmet** requirement — never "satisfied".

**Behaviour.**

- **Activation** is refused before anything runs (no hook, no migration, no
  state change) when any requirement is unmet or the plugin is part of a
  dependency cycle. The reason names every unmet requirement (admin
  notification, `plugin:activate` output, `PluginActivationResult::$error`).
- **Deactivation** of a plugin is refused while an **active** plugin that
  boots requires it (no cascade). Deactivate the dependants first.
  `app('cms.plugin_lifecycle')->deactivationBlockers($slug)` lists them. A
  dependant that is not booted (see below) never blocks, so a dependency cycle
  among already active plugins can always be broken by deactivating one.
- **Boot order**: dependencies boot before their dependants; otherwise the
  existing slug order is kept. An active plugin whose **plugin** dependencies
  are no longer met (a required plugin removed, deactivated or of a wrong
  version) — or that is in a cycle, or requires such a plugin — is **not
  booted**, so its code never runs without the code it depends on. Its active
  state is left as is, it is reported unloadable
  (`extension()->isPluginUnloadable($slug)`,
  `extension()->dependencySkippedPlugins()`), it contributes no admin pages,
  and a warning is logged. Fix the requirement and it boots again.
- An already active plugin whose other requirements are unmet (`tncms`, `php`,
  `themes`, an unknown key or a constraint outside the grammar) **keeps
  booting** after an upgrade, with a logged warning
  (`extension()->bootPlan()->warnings`), so an upgrade never silently switches
  a working site's plugin off. It cannot be activated again until the
  requirement is met.
- **ZIP install** never activates; unmet requirements are reported as warnings.
- **Uninstall** is refused while an active plugin requires the target (§9a).

`app('cms.plugin_dependencies')` (`PluginDependencyResolver`) is the single
evaluator; its `check($plugin)` returns a `PluginDependencyReport`.

---

## 9a. Uninstalling a plugin

An **inactive** plugin is uninstalled through one lifecycle, used by the admin
**Delete** action, `php artisan plugin:uninstall {slug} [--purge-data]`,
`extension_installer()->deletePlugin($slug, $actor)` and
`app('cms.plugin_lifecycle')->uninstall($slug, $purgeData, $actor)` (both refuse
without a `LifecycleActor`, see §7):

1. **Refusals**: invalid slug, not installed, still active, outside `plugins/`,
   or an active plugin requires it.
2. `cms.plugin.before_uninstall` (`plugin`, `purge_data`): for other extensions;
   a throwing listener never blocks.
3. The plugin's own **uninstaller** runs, while its files still exist.
4. The plugin directory and its published assets are removed.
5. `cms.plugin.after_uninstall` (`plugin`, `purge_data`): the plugin's code is
   gone at this point, so only other extensions can listen.

**Keep data (default) vs purge.** By default the plugin's code is removed and
its data is **kept** (tables, settings, files). With *Also delete the plugin
data* / `--purge-data`, the plugin is asked to delete its own data. **Core
never deletes plugin-owned data itself.**

**Your uninstaller.** The plugin is inactive when it is uninstalled, so its
service providers are not registered and a listener registered by them would
never run. Declare a handler class instead:

```json
{ "uninstall": "Plugins\\HelloWorld\\Uninstaller" }
```

```php
namespace Plugins\HelloWorld;

use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Contracts\PluginUninstaller;
use TheNguyen\CMS\Support\Plugin;

final class Uninstaller implements PluginUninstaller
{
    public function uninstall(Plugin $plugin, bool $purgeData): void
    {
        cache()->forget('hello-world.stats');      // always: non-destructive cleanup

        if ($purgeData) {                          // only when the operator asked
            Schema::dropIfExists('hello_world_items');
            settings()->forget('hello-world.options');
        }
    }
}
```

The class must live under the plugin's own `Plugins\{StudlySlug}\` namespace,
in the plugin's own `src/` directory, and implement `TheNguyen\CMS\Contracts\PluginUninstaller`. It is resolved
from the container. Make it **idempotent**, because a retry may run it again.

**Failure semantics.**

| Situation | Result |
| --- | --- |
| Uninstaller throws, purge | uninstall **aborted**, files kept so you can retry (or uninstall without purging); `after_uninstall` does not fire |
| Uninstaller throws, keep data | warning; files removed |
| Purge requested, no runnable uninstaller (none declared, wrong namespace, missing class, invalid manifest) | refused; uninstall without purging instead |
| Keep data, uninstaller unusable | warning; files removed |
| Directory removal fails | failure; the plugin stays installed and inactive. `purgedData` reports whether the purge already ran; `after_uninstall` does not fire |

**Broken plugins stay removable.** A folder with an invalid `plugin.json`, a
plugin whose code no longer loads or whose requirements are unmet can always be
removed without purging (for an invalid manifest:
`php artisan plugin:uninstall {folder}`). Inactive plugins that require the
removed plugin are listed as a warning; they cannot be activated without it.

---

## 10. Best practices / what NOT to do

- **Do not modify `vendor/`** â€” it is Composer-managed.
- **Do not create Filament panels directly** â€” there is exactly one admin panel
  (`admin`); extend it via app-level resources/pages when that surface lands.
- **Use TN CMS APIs** â€” `extension()`, `settings()`, `theme()`, `menu()`,
  `content_url()`, `seo()`, etc. â€” instead of querying the database directly.
- **Keep providers resilient** â€” throwing from a provider gets your plugin
  skipped; fail soft where you can.
- **Namespace correctly** â€” `Plugins\{StudlySlug}\` mapped to `src/`.
- **Don't hardcode admin/Livewire/Filament paths.**

---

## 11. Plugin Manager UI (v1.0.0-beta.1)

Plugins can now be managed from the admin under the **Plugins** navigation group:

- **Plugins â†’ Installed Plugins** (`/admin/plugins`) â€” lists every valid plugin
  as a card (name, description, slug, version, author, `requires.tncms`, provider
  list + count) with an **Active**/**Inactive** badge. Click **Activate** /
  **Deactivate** to toggle the active registry (these call
  `extension()->activatePlugin()` / `deactivatePlugin()`). Invalid plugin folders
  are listed separately with their reason and have no Activate button. An active
  plugin whose declared provider class is missing shows a warning.
- **Plugins â†’ Install Plugin** (`/admin/plugins/install`) â€” âœ… functional ZIP
  installer as of v1.0.0-beta.2 (see Â§12).
- **Plugins â†’ Plugin Editor** (`/admin/plugins/editor`) â€” placeholder; plugin
  file editing is **not implemented yet** (will be limited to safe file types).

> **Route/cache note.** Plugin routes register at application **boot**, so after
> activating/deactivating a plugin its routes (e.g. `/hello-world`) only change on
> the **next** request. The admin clears caches for you (best-effort
> `optimize:clear`); in some environments you may need to run
> `php artisan optimize:clear` or reload.

---

## 12. Installing a plugin from a ZIP (v1.0.0-beta.2)

**Plugins â†’ Install Plugin** (`/admin/plugins/install`) installs a plugin from a
local `.zip` upload. Package your plugin so the archive contains either a single
wrapping folder **or** the files at the root â€” both work:

```
my-plugin.zip
â””â”€â”€ my-plugin/            # (or no wrapping folder â€” files at root)
    â”œâ”€â”€ plugin.json       # REQUIRED â€” name, slug, version, author
    â”œâ”€â”€ src/
    â””â”€â”€ routes/web.php
```

The destination folder is taken from the **manifest `slug`**, not the archive
name. The installer (core `ExtensionInstaller`, helper `extension_installer()`):

1. accepts only readable `.zip` files;
2. validates **every entry before extracting** â€” path traversal (`..`),
   absolute/drive-letter paths, empty names, symlinks, and too-many/too-large
   archives are rejected;
3. extracts to a throwaway `storage/app/tncms-installer/{random}` (never directly
   into `plugins/`), then locates a **single** `plugin.json` (multiple â†’ rejected
   as ambiguous);
4. validates the manifest (`name`, `slug`, `version`, `author`; slug must be
   lowercase slug-like and not a reserved name);
5. moves the validated files to `plugins/{slug}` and **always** cleans up temp.

**Overwrite is off by default** â€” a duplicate slug fails ("already installed").
Tick *Overwrite existing files* to replace one, but an **active** plugin can never
be overwritten (deactivate it first). The plugin is installed **inactive** and
never executed during install (a declared provider with no `src/` is a non-fatal
warning); activate it from **Installed Plugins** when ready.

Programmatic equivalent:

```php
// $actor: a LifecycleActor (Super Administrator or trusted command); refused without one — see §7.
$result = extension_installer()->installPluginFromZip($absoluteZipPath, overwrite: false, actor: $actor);
// $result->success, $result->message, $result->slug, $result->errors, $result->warnings
```

**Deleting a plugin.** An **inactive** plugin can be removed from **Installed
Plugins** via the danger **Delete** action (confirmation required, with an
optional *Also delete the plugin data*). Active plugins have no Delete action —
deactivate first. Deleting runs the uninstall lifecycle (§9a). Programmatic
equivalents:

```php
// $actor: a LifecycleActor; both calls refuse without one.
$result = extension_installer()->deletePlugin($slug, $actor);                      // InstallResult, keeps data
$result = app('cms.plugin_lifecycle')->uninstall($slug, purgeData: true, actor: $actor); // PluginUninstallResult
```

The slug is validated (lowercase slug-like; no `/`, `\`, `..`), the path is
resolved internally from `plugins/`, and a `realpath` containment check ensures
only `plugins/{slug}` is removed. An **active** plugin, or one an active plugin
requires, is refused.

ðŸ”µ **Not implemented:** remote-URL install, CLI install, marketplace, file editor.

---

## 13. Registering permissions (v1.0.0-beta.3)

TN CMS has an RBAC layer (roles â†’ string permissions). A plugin can register its
own permissions at **runtime** from its service provider's `boot()`, using the
`Permission` facade (or the `cms.permission` service). Registration is in memory;
Core persists your plugin's own permissions on the first boot after activation,
so they appear in the role editor. Do not call `PermissionManager::syncDefaults()`:
it writes every registered permission, not only yours.

```php
use TheNguyen\CMS\Facades\Permission;

public function boot(): void
{
    // slug, human name, group (role-editor section), optional description
    Permission::register('hello-world.manage', 'Manage Hello World', 'Hello World');
}
```

Then guard your plugin's pages/actions with the helper:

```php
if (! cms_can('hello-world.manage')) {
    abort(403);
}
```

Notes:

- Use a **namespaced slug** (`{slug}.{action}`) so it never clashes with core
  permissions.
- Super Administrators (users holding the `super-admin` role) pass every check.
  `cms_can()` denies when no user is given, and every check denies until RBAC is
  initialised (the `cms_roles` table exists, the `super-admin` role exists and the
  identity cutover is applied). Authorization fails closed.
- ðŸ”µ **Not implemented:** automatic permission discovery from `plugin.json`. For
  now, register in code as shown above.

---

## 13a. Signing users in

Sign users in only through Laravel's guard (`Auth::login()`, `Auth::attempt()`).
It fires Laravel's `Login` event, on which Core stamps the session with the
user's security revision and clears completed admin authentication steps. A
session created any other way is unstamped: Core adopts it only while the user
has never had a security change, and otherwise ends it, so the user is signed
out once after their next security change (password, e-mail or privileged role).

---

## 13b. Admin authentication providers (2FA)

A plugin can add a step, such as a second factor, that an already-signed-in
admin user must complete before any admin access. Core decides when the step
runs. A provider cannot authenticate anyone, pick the user, change roles or
permissions, or skip Core authorization.

**Declare** the provider classes in `plugin.json` (a non-empty list of class
names under your `Plugins\<Studly>\` prefix; a malformed declaration fails
closed):

```json
"admin_auth": { "providers": ["Plugins\\MyTwoFactor\\TotpProvider"] }
```

**Implement** `TheNguyen\CMS\Security\AdminAuth\AdminAuthProvider`:

| Method | Contract |
| --- | --- |
| `key(): string` | Matches `^[a-z0-9][a-z0-9-]{0,39}$`; Core addresses the provider as `<plugin slug>:<key>`. |
| `priority(): int` | Lower runs first; ties are ordered by the full identifier. |
| `requiresChallenge(Authenticatable $user): bool` | Whether this user must complete the challenge. Throwing denies access. |
| `challengePath(): string` | Same-site path (at most 255 characters) of your challenge page, outside the admin path, `/upgrade` and `/livewire`. |

**Where Core enforces it:** the Filament panel (including Livewire updates),
Filament action downloads, `/upgrade` and Core's admin recovery-kit pages. A
full-page GET without the completed step is redirected to the challenge and
returns there afterwards; any other request gets 403. Only admin logout stays
reachable.

**Challenge routes** go in your plugin's `routes/web.php` (Core loads it inside the
`web` middleware group, before the frontend catch-all; routes registered from a
service provider's `boot()` come after it and are not reached) and use the
`cms.admin.challenge` middleware:

```php
// plugins/my-two-factor/routes/web.php
Route::middleware('cms.admin.challenge')->prefix('my-two-factor')->group(function (): void {
    Route::get('/challenge', [ChallengeController::class, 'show']);
    Route::post('/challenge', [ChallengeController::class, 'verify']);
});
```

It requires a user signed in by Core (anyone else goes to the admin login, or
gets 401 for JSON) and sets `Cache-Control: no-store, private`. Core also limits
every non-GET/HEAD request to challenge routes per user, across sessions:
5 per minute and 30 per hour, then 429.

**Complete the step** after your controller has verified the factor:

```php
use TheNguyen\CMS\Security\AdminAuth\AdminAuthGate;

// In your challenge controller (Plugins\MyTwoFactor\Http\ChallengeController::verify):
//   public function verify(Request $request, AdminAuthGate $gate, TotpProvider $provider)
// $provider is your own AdminAuthProvider class; never build another way to "pass" the step.
try {
    return redirect()->to($gate->complete($request, $provider, 'totp:'.$step));
} catch (\TheNguyen\CMS\Security\AdminAuth\AdminAuthException $e) {
    return response('Code refused ('.$e->reason.').', 422);
}
```

`AdminAuthGate::complete($request, $provider, $fingerprint)` returns the
same-site URL to continue to. The fingerprint (non-empty, at most 200
characters) identifies the factor value used; the same value is refused for 15
minutes in any session. On success Core regenerates the session id. Refusal
reasons (`$e->reason`): `not_authenticated`, `unavailable`, `unknown_provider`,
`invalid_fingerprint`, `replayed`.

**Lifetime.** A completed step belongs to one session and one user. Every login
(password, remember-me or recovery) starts with no completed steps.

**Fail closed.** If a plugin that declared a step is missing, invalid, needs
activation, cannot load or has failed in this request, or its provider does not
resolve, is invalid, conflicts with another identifier or throws, admin access
returns Core's 503 page. Core remembers which plugins declared a step, so
removing or breaking the plugin does not drop the requirement. It ends when an
authorized lifecycle deactivates the plugin, or when the lifecycle activates a
version of it that no longer declares a step. While the admin is unreachable,
the emergency path is `php artisan plugin:deactivate {slug}` or Core's recovery
mode.

> ⚠️ **Any plugin route that grants admin power outside the Filament panel MUST
> add the `cms.admin.auth` middleware**, for example
> `Route::middleware(['web', 'cms.permission:my-plugin.manage', 'cms.admin.auth'])`.
> Without it, such a route bypasses every admin authentication step. The
> middleware does not authenticate or authorize (a guest passes through it), so
> keep your own authentication and permission checks.

---

## 14. Translations (v1.0.0-beta.5)

Translate your plugin's **interface** strings with JSON files (separate from content
translations). Add one file per locale â€” the bare `lang/` path is preferred, with
`resources/lang/` supported for compatibility:

```
plugins/{your-plugin}/lang/en.json
plugins/{your-plugin}/lang/vi.json
```

Each is a flat map of source string â†’ translation:

```json
{
    "Hello World from TN CMS Plugin": "Xin chÃ o tá»« plugin TN CMS",
    "Hello :name": "Xin chÃ o :name"
}
```

In your routes/views, use `plugin_trans()` with your plugin slug:

```blade
<h1>{{ plugin_trans('hello-world', 'Hello World from TN CMS Plugin') }}</h1>
{{ plugin_trans('hello-world', 'Hello :name', ['name' => 'TN CMS']) }}  {{-- Hello TN CMS --}}
```

`plugin_trans($slug, $key, $replace = [], $locale = null)` resolves in this order:
your plugin `lang/{locale}` â†’ `resources/lang/{locale}` â†’ your plugin
`lang/{default}` â†’ `resources/lang/{default}` â†’ the CMS core `{locale}`/`{default}`
files â†’ the key itself. The locale defaults to `current_locale()`. Replacements use
Laravel-style `:name` / `:Name` / `:NAME`. Missing files or invalid JSON never error.

When the plugin is **active**, its `lang/` and `resources/lang/` dirs are also
registered on Laravel's translator at boot, so `__()` sees them too. An admin can run
**Languages â†’ Sync Translation Files** to generate empty `{}` files for **active**
plugins across all active languages (existing files are never overwritten). The
bundled `hello-world` plugin ships `lang/en.json` + `lang/vi.json` as a working
example.

> **Admin vs plugin strings (v1.0.0-beta.5.1).** The TN CMS **admin UI** is fully
> translated through the **core** `lang/{locale}.json` files, and Filament's own
> built-in strings follow the CMS locale automatically (no vendor edits). Your plugin
> only owns its own interface strings via `plugin_trans()`. If your plugin registers a
> Filament resource/page with hardcoded labels, wrap them in `tn_trans()` (admin locale
> = the CMS **default language**) or `plugin_trans('your-slug', â€¦)` and ship the
> matching keys in your plugin `lang/` files so the admin stays single-language.

---

## Widgets (1.0.0-beta.7)

A plugin can ship its own widgets. Register them from your plugin's service
provider `boot()` (the runtime autoloads active plugins, so no `composer dump`
is needed):

```php
public function boot(): void
{
    widget()->register(\Plugins\MyPlugin\Widgets\LatestTweetsWidget::class);

    // Optional: register a plugin-owned area for themes to render.
    widget()->registerArea('plugin-promo', 'Plugin Promo', [
        'source' => 'plugin',
        'source_slug' => 'my-plugin',
    ]);
}
```

The widget class must live under your `Plugins\<Studly>\` prefix (here
`Plugins\MyPlugin\`); Core autoloads only that prefix, so a class elsewhere is
skipped.

A widget class extends `TheNguyen\CMS\Widgets\Widget` and implements `type()`,
`name()`, `schema()`, and `render(array $settings, ?string $locale): string|View`,
plus optional `description()`, `icon()`, and `group()` (the admin picker bucket).

### Field API (1.0.0-beta.7.1)

Declare `schema()` with the fluent field objects in
`TheNguyen\CMS\Widgets\Fields` â€” `TextField`, `TextareaField`, `ToggleField`,
`SelectField`, `NumberField`, `MediaField`, `RichEditorField`, `RepeaterField`:

```php
use TheNguyen\CMS\Widgets\Fields\{NumberField, ToggleField};

public static function group(): string { return 'Marketing'; }

public static function schema(): array
{
    return [
        NumberField::make('limit')->label('Tweets')->default(5)->min(1)->max(20),
        ToggleField::make('show_avatars')->default(true),
        // TextField::make('heading')->localized(),  // per-locale field
    ];
}
```

Fields marked `->localized()` are stored per-locale in `cms_widget_translations`;
everything else is global in `cms_widgets.settings`. Plain beta.7 arrays
(`['key' => â€¦, 'type' => â€¦, 'localized' => true]`) still work â€” fields normalise
to the same shape. `render()` must return safe output (escape text, or sanitize
HTML via `app('cms.html')->sanitize()`). Any exception thrown while rendering is
caught and `report()`ed, so a broken plugin widget never 500s the site â€” at most
a debug-only HTML comment is emitted. An invalid or duplicate widget class is
skipped/last-wins and reported; it never breaks boot.

### Presets (1.0.0-beta.7.1)

Register reusable widget bundles an admin can stamp into an area in one click:

```php
widget()->registerPreset('my-cta-footer', [
    'name' => 'CTA Footer',
    'widgets' => [
        ['type' => 'text', 'title' => 'Get in touch'],
        ['type' => 'html'],
    ],
]);
```

Applying a preset appends its widgets (never overwrites). Widget configurations
are also portable between sites via the admin's JSON **Export / Import** â€”
`widget()->export()` / `widget()->import($data, 'append'|'replace')`, with
translations preserved â€” and a single instance can be cloned with
`widget()->duplicate($widgetId)` (v1.0.0-beta.7.1.1).

## Hooks & Shortcodes (v1.0.0-beta.7.1.11)

A WordPress-inspired, **in-process** extension system (not webhooks). Register
hooks and shortcodes from your plugin's service provider `boot()`.

### Actions & filters

```php
// React to an event (side effects only).
add_action('cms.content.saved', function ($content, $data) {
    // e.g. bust a cache, dispatch a jobâ€¦
}, priority: 10, acceptedArgs: 2);

// Transform a value and return it.
add_filter('cms.content.title', function (string $title, $content): string {
    return $title.' â€¢ '.config('app.name');
}, 10, 2);
```

Callbacks run in ascending `priority`; ties keep registration order. A callback
that throws is caught and logged â€” it never crashes the page, and a filter's
value passes through unchanged. **Guard hooks** are the exception:
`cms.media.uploading`, `cms.auth.registering` and `cms.content.saving` let a
listener refuse the operation by throwing. The exception propagates and nothing
is written, so a crashing listener there also refuses it; throw a
`ValidationException` to show the user a message. Remove with `Hook::removeAction($hook, $cb)` /
`removeFilter()`. Namespaced aliases (`tn_add_action`, â€¦) are always available,
as are WordPress-style `cms_*` aliases (`cms_add_action`, `cms_do_action`,
`cms_add_filter`, `cms_apply_filters`) since `1.0.0-beta.7.1.13`.

**Stable hook points:** `cms.content.title|excerpt|body`,
`cms.content.before_shortcode|after_shortcode`, `cms.post.rendered`,
`cms.page.rendered`, `cms.content.saving|saved`, `cms.term.saving|saved`,
`cms.media.uploaded`, `cms.theme.header|before_content|after_content|footer`,
`cms.shortcode.output`, `cms.menu.resolve`.

The **`cms.menu.resolve`** filter (`1.0.0-beta.7.1.13`) fires from
`frontend_menu($location)` **only when the location has no local menu**. Return a
render-ready tree (`array<int, array{item, title, url, children}>`) to inject one
(e.g. a remote menu), or `null` to skip â€” a local menu always wins:

```php
cms_add_filter('cms.menu.resolve', function ($resolved, string $location) {
    return $resolved ?? my_remote_menu_tree_for($location); // array or null
}, 10, 2);
```

### Hook context (v1.0.0-beta.7.1.11.1)

Core hook points pass a **`HookContext`** as the final argument. Request it by
raising `acceptedArgs` â€” existing callbacks that don't are unaffected:

```php
use TheNguyen\CMS\Support\Hooks\HookContext;

add_action('cms.content.saved', function ($content, array $data, HookContext $context) {
    $user   = $context->user();          // ?Authenticatable
    $locale = $context->editingLocale(); // string
    $panel  = $context->panel();         // ?string e.g. "admin"
}, 10, 3, [
    'source'      => 'plugin',           // optional registration metadata
    'source_slug' => 'ai-writer',
]);
```

`HookContext` is immutable (`with()` returns a clone) and every accessor
(`request()`, `user()`, `locale()`, `editingLocale()`, `frontendLocale()`,
`theme()`, `routeName()`, `panel()`) is null-safe and never throws. Build one
yourself with `hook_context([...])`.

### Documenting your own hook points

Declare hooks so other extensions (and future tooling) can discover them. A
definition is optional â€” hooks fire with or without one:

```php
define_action('myplugin.invoice.paid', [
    'description' => 'Fires after an invoice is marked paid.',
    'arguments'   => ['invoice', 'context'],
    'group'       => 'Billing',
]);

define_filter('myplugin.invoice.total', [
    'description' => 'Filters the computed invoice total.',
    'return_type' => 'float',
]);

// Discovery (counts/metadata only â€” never the callbacks):
hook_definitions();              // array<string, HookDefinition>
hooks()->actionSummary();        // per-hook count / priorities / source counts
```

### Shortcodes

```php
add_shortcode('box', function (array $attrs, ?string $content, array $context): string {
    $title = e($attrs['title'] ?? '');
    return '<div class="box"><h3>'.$title.'</h3>'.e((string) $content).'</div>';
});
```

`[box title="Hello"]Body[/box]` in post/page content expands at render time.
The callback receives parsed attributes, the inner content (for enclosing
tags), the render context, and the tag name. Output passes through the
`cms.shortcode.output` filter and the body sanitizer, so emit allow-listed HTML.

**Security:** shortcodes only call PHP-registered callbacks; unknown tags do
nothing; there is no `eval`, no PHP-from-database, and no class instantiation
from content. Built-in shortcodes: `[button]`, `[year]`, `[site_name]`.


## Global Script Manager (v1.0.0-beta.7.1.13)

Plugins register frontend head/footer scripts, verification meta, JSON-LD, and
trusted iframe embeds through the Core `Script` facade (or the `register_*`
helpers). They never touch theme Blade — the active theme already renders
whatever is registered via `render_head_assets()` / `render_footer_assets()`.

Register from your plugin service provider's `boot()`:

```php
use TheNguyen\CMS\Facades\Script;

Script::externalHead('gtm', 'https://www.googletagmanager.com/gtag/js?id=G-XXXX');
Script::head('gtag-inline', 'window.dataLayer=window.dataLayer||[];');
Script::footer('clarity', 'console.log("footer");');

Script::meta('robots', 'index,follow');
Script::verification('google', 'your-verification-token');

Script::jsonLd('organization', [
    '@context' => 'https://schema.org',
    '@type'    => 'Organization',
    'name'     => 'TN CMS',
]);

Script::embed('yt-promo', '<iframe src="https://www.youtube.com/embed/abc" title="Promo" allowfullscreen></iframe>', 'footer');
```

Every method returns `bool` — `true` when accepted, `false` when rejected by the
security policy. Registrations are keyed by `{type}:{key}`; re-registering the
same key **replaces** the earlier asset. Pass a `priority` (default `10`, lower
renders first) as the last argument to order within a group.

### Security policy (enforced by Core — plugins cannot weaken it)

- **Inline scripts** are rejected if they contain `eval(`, `new Function`,
  `document.write`, `javascript:`, `vbscript:`, `data:text/html`, `blob:`,
  `file:`, or inline event handlers (`onload=`, `onclick=`, `onerror=`).
- **External scripts** must be same-origin relative (`/js/app.js`) or on the
  trusted host allowlist (Google/GTM/GA, `connect.facebook.net`, Clarity,
  Cloudflare Insights, jsDelivr, cdnjs, unpkg). Protocol-relative `//host` URLs
  are rejected.
- **Verification** accepts only the value; `provider` must be one of `google`,
  `bing`, `yandex`, `facebook`, `pinterest`, `baidu` (others are ignored).
- **JSON-LD** must be valid JSON (array or string); it is re-encoded HTML-safely.
- **Embeds** are iframe-only, host-allowlisted (Google/Maps/GTM, Facebook,
  YouTube, Vimeo, giscus), and stripped to safe attributes (`src`, `width`,
  `height`, `title`, `loading`, `allow`, `allowfullscreen`, `referrerpolicy`,
  `class`). `<script>/<object>/<embed>`, event handlers, `style`, `srcdoc`, and
  `javascript:`/`data:`/`blob:`/`file:` sources are rejected.

### Hooks

Adjust rendered output with the existing `HookManager`:

- Actions: `cms.scripts.rendering_head`, `cms.scripts.rendering_footer`.
- Filters: `cms.scripts.head_html`, `cms.scripts.footer_html` (receive/return the
  final HTML string for the location).

Rendering never throws on the frontend; rejected registrations are reported via
`Script::rejected()` and surfaced only as counts on `/cms-health`.

## Asset Registry (v1.0.0-beta.7.1.13.1)

Use the **Asset Registry** (`cms.assets`, facade `Asset`) to load **CSS/JS files
by handle** with dependency resolution — the modern equivalent of WordPress
`wp_enqueue_*`. Use the Script Manager (above) for meta/JSON-LD/embeds; use the
Asset Registry for stylesheets and script files. No bundling or minification.

### Register, enqueue, render

Registering *defines* an asset; only *enqueued* assets (and their dependencies)
render. Register once, enqueue where the asset is actually needed:

```php
use TheNguyen\CMS\Facades\Asset;

Asset::registerStyle(
    handle: 'ecommerce.product',
    src: asset('vendor/ecommerce/css/product.css'),
    deps: ['tncms.frontend'],
    version: '1.0.0',
    scope: 'frontend',            // frontend | admin | both
);
Asset::enqueueStyle('ecommerce.product');

Asset::registerScript(
    handle: 'ecommerce.checkout',
    src: asset('vendor/ecommerce/js/checkout.js'),
    deps: ['tncms.frontend'],
    version: '1.0.0',
    position: 'footer',          // head | footer
    attributes: ['defer' => true],
);
Asset::enqueueScript('ecommerce.checkout');

// Inline config attached after a handle (renders adjacent to it)
Asset::inlineScript('ecommerce.checkout.config', 'window.TNCMS_CHECKOUT = {};', after: 'ecommerce.checkout');
```

Modules render as `<script type="module">` via `Asset::registerModule()` /
`enqueueModule()`. `Asset::style()` / `Asset::script()` register **and** enqueue
in one call. Helper functions mirror every method: `register_style()`,
`register_script()`, `register_module()`, `enqueue_style()`, `enqueue_script()`,
`enqueue_module()`, `inline_style()`, `inline_script()`, plus `tn_register_*` /
`tn_enqueue_*` aliases.

### Dependency graph

`deps` lists handles that must render first. Enqueueing an asset automatically
pulls in its dependencies. A **missing** dependency is reported via
`Asset::lastRenderWarnings()` and the dependent still renders; a **circular**
dependency is broken safely (no infinite loop) and reported. Register the same
handle twice and the last registration wins (keeping its sequence). Depend on the
built-in `tncms.frontend` / `tncms.admin` anchors without a missing-dep warning.

### Scopes, positions, rendering

- **Scope:** `frontend` (default), `admin`, or `both`. Admin assets render only
  in the admin (via the Filament head/body hooks); frontend assets only on the
  site.
- **Position:** `head` or `footer` (styles default head, scripts/modules default
  footer). The theme's `render_frontend_styles()` emits the head bucket and
  `render_frontend_scripts()` the footer bucket, so a head-positioned script
  renders in the head.
- **Inline assets** stand alone in a bucket or attach `before` / `after` a target
  handle.

### Security

- **`src`:** relative and same-origin absolute URLs are allowed; external URLs
  must be **HTTPS** on the trusted allowlist (`cdn.jsdelivr.net`,
  `cdnjs.cloudflare.com`, `unpkg.com`, `fonts.googleapis.com`,
  `fonts.gstatic.com`, `esm.sh`). `javascript:`, `vbscript:`, `data:`, `blob:`,
  `file:` and protocol-relative `//` are rejected.
- **Attributes** are allow-listed per type (scripts: `defer`, `async`, `type`,
  `crossorigin`, `integrity`, `referrerpolicy`, `nomodule`, `id`, `nonce`;
  styles: `media`, `crossorigin`, `integrity`, `referrerpolicy`, `id`), escaped,
  and any `on*` handler rejects the registration.
- **Inline JS** rejects `</script`, `eval(`, `new Function(`, `document.write`,
  `javascript:`, `vbscript:`, `data:text/html`, `blob:`, `file:`, and
  event-handler patterns; **inline CSS** rejects `<script`, `javascript:`,
  `expression(`, `behavior:`, and remote `@import`. Trusted-plugin API, not a
  full sanitizer.

Every call returns `true`/`false`; rejected registrations are reported via
`Asset::rejected()`, never render, and rendering never throws. `/cms-health` adds
`asset_registry_ready`, `registered_asset_count`, `enqueued_frontend_asset_count`,
and `enqueued_admin_asset_count` (counts only).

## Script & Asset Diagnostics (v1.0.0-beta.7.1.13.3)

Diagnostics are **passive**: they never change validation or rendering.

### Source metadata

Every registration method on `Script` and `Asset` accepts an **optional trailing
`array $source = []`** with two keys — omit it and the source defaults to
`custom`:

```php
Script::head('gtag', $inline, 10, [
    'source_type' => 'plugin',        // core | settings | theme | plugin | custom
    'source_name' => 'plugin:ecommerce',
]);

Asset::registerScript(
    handle: 'ecommerce.checkout',
    src: asset('vendor/ecommerce/js/checkout.js'),
    source: ['source_type' => 'plugin', 'source_name' => 'plugin:ecommerce'],
);
```

Unknown `source_type` values fall back to `custom` and raise a warning; an empty
`source_name` defaults to the type. Names are reduced to short, safe labels.

### Diagnostic snapshots

`Script::diagnostics()` and `Asset::diagnostics()` return **metadata only**:
`registered`, `rendered`, `rejected`, `sources` (counts by type), `plugins`,
`themes`, `warnings`, and duplicates — plus a `settings` breakdown (scripts) or a
`dependencies` breakdown (assets). They never expose script code, JSON-LD,
verification values, embed HTML, or URLs. `Script::warnings()` /
`Asset::warnings()` return short warning strings (duplicate handle/key, missing
dependency, unknown source, rejected reasons).

### Settings loading hook

Inject settings-managed scripts before the stored `scripts.*` settings register:

```php
add_action('cms.scripts.settings.loading', function (\TheNguyen\CMS\Services\ScriptManager $scripts): void {
    $scripts->head('my-plugin-inline', $inline, 10, [
        'source_type' => 'plugin',
        'source_name' => 'plugin:my-plugin',
    ]);
});
```

### Health

`/cms-health` adds counts only: `script_source_count`, `asset_source_count`,
`script_warning_count`, `asset_warning_count`, `plugin_script_sources`,
`theme_script_sources`.

## Sitemap providers

`/sitemap.xml` is a sitemap index. Each provider contributes child sitemaps at
`/sitemaps/{provider}-{type}-{locale}-{n}.xml`, cut into chunks of
`cms.sitemap.chunk_size` URLs (default 5,000). Register one provider per plugin
from your service provider:

```php
public function boot(): void
{
    $this->app->make('cms.sitemap_providers')->register(new BookSitemapProvider);
}
```

Extend `TheNguyen\CMS\Sitemap\KeysetSitemapProvider`: declare `types()`,
return a query of the **public, indexable** rows of a type in a locale from
`query()` (or `null`), and map each batch to `SitemapEntry` objects in
`entriesFor()`. Keys are the primary key, ascending.

- Build every URL with your own named routes (`route('my-plugin.show', ...)`),
  absolute and canonical. Core refuses an entry that is off-site, in the wrong
  locale, or not served by a route of **your** plugin: a refused first entry
  omits that set.
- Pass `alternates` (`locale => URL`) only for translations that exist.
- `lastmod` must be a real modification time; future values are dropped.
- Call `app('cms.sitemap')->invalidate()` after writes that add or remove
  public records. It only refreshes your own chunk boundaries; children are
  always rendered live.
- Deactivated or removed plugins disappear from the index immediately.
- Owners of Core content can implement `ContentSitemapPolicy` on their
  `ContentSeoProvider` to keep noindex content out of the sitemap. Core calls
  it once per chunk.

## Taxonomy content constraint

`app('cms.taxonomy.content_constraint')` (class
`TheNguyen\CMS\Taxonomy\Query\ContentTaxonomyConstraint`) narrows a
`Builder<Content>` that **you** built by category or tag terms. It only adds
an `AND` to your query. Your type, status, publication, locale, visibility,
ordering, selected columns and pagination stay as you set them.

```php
$seam = app('cms.taxonomy.content_constraint');

$query = Content::query()->where('type', 'post')->published()
    ->orderByDesc('published_at')->orderByDesc('id');

// Content with ANY (default) or ALL of the selected live category terms.
$seam->constrain($query, 'category', $request->input('terms', []), ContentTaxonomyConstraint::MATCH_ALL);

// Strict related content: shares a live term with $post, never $post itself.
$related = Content::query()->where('type', 'post')->published()->latest('published_at')->limit(6);
$seam->relatedTo($related, $post, ContentTaxonomyConstraint::MODE_SAME_CATEGORY); // same_tags | automatic
```

- `constrain($query, 'category'|'tag', $ids, 'any'|'all')`. Ids may be
  positive ints or canonical decimal strings, and duplicates are ignored.
  **An empty selection, or any member that is malformed, missing,
  soft-deleted or of the other taxonomy, makes the query match nothing.** No
  member is ever dropped silently. More than `MAX_TERM_IDS` (50) distinct ids
  throws.
- `relatedTo($query, Content|int $current, 'same_category'|'same_tags'|'automatic')`
  returns `true` when a relationship constraint was applied, even if no row
  matches. It returns `false` and constrains the query to nothing when the
  current content is missing, unsaved or trashed, or has no live term of that
  kind. There is no "latest posts" fallback, so ignoring the return value is
  safe. `automatic` means "shares any live category or tag".
- An unsupported taxonomy, match or mode, or a query that is not a plain
  `Content` query on `cms_contents` (no table alias), throws
  `InvalidContentTaxonomyConstraint`. Its `$reason` is one of the `REASON_*`
  constants.
- Ids are always bound parameters. `constrain()` issues no query.
  `relatedTo()` issues one existence read. Neither adds per-row queries.
- The term relationship is locale-free, so filter locale yourself.
- An ungrouped `orWhere` on your query is grouped before the constraint is
  added, so it is never broadened.
- The legacy `RelatedContentSelector` (default post related list, Page
  Builder related source) keeps its own behaviour, including its automatic
  "latest excluding self" fallback. It is not part of this contract.

## Public files: the `uploads` disk

Core registers a Laravel filesystem disk named `uploads`. Its root is the public
uploads tree the media library already uses (`CmsPath::uploads()`, default
`public/uploads`) and its URLs are `<APP_URL>/uploads/...`. The web server serves
these files directly, so **no `php artisan storage:link` is needed**.

```php
use Illuminate\Support\Facades\Storage;

// Public file: always under your own plugin slug.
Storage::disk('uploads')->put('my-plugin/badges/gold.png', $bytes);
$url = Storage::disk('uploads')->url('my-plugin/badges/gold.png');
// https://example.com/uploads/my-plugin/badges/gold.png

// Private file: use a private disk instead (default `local` = storage/app/private).
Storage::disk('local')->put('my-plugin/exports/report.csv', $csv);
```

Rules:

- **Everything on `uploads` is web-accessible.** Never store secrets, private
  documents, license data, session data or package-trust material there.
- **Namespace by plugin slug** (`<plugin-slug>/...`). The root is shared with the
  media library (`YYYY/MM/...`); never write at the root, never touch other folders.
- **The disk is not an upload validator.** It stores whatever name and bytes you
  give it. A plugin that accepts user uploads MUST check, before writing: an
  allow-list of extensions, the real MIME type of the content (`finfo`, e.g.
  Laravel's `mimetypes:` rule), the size, and MUST generate the stored filename
  itself (e.g. `Str::random(16).'.png'` or `Str::slug($name).'.png'` with a fixed
  extension; never the client name). Never write script files (`.php`, `.phtml`,
  `.phar`, `.cgi`, `.shtml`, …) or names with several extensions. Core media
  (`MediaManager`) does all of this; reuse it (`app('cms.media')->upload()`) when
  the file is media.
- Core ships an execution guard for the uploads directory (Apache/LiteSpeed) and
  documents the Nginx rule, but that protects the server, not your users: it does
  not stop HTML, SVG or other active content from being served. It is a second
  line of defence, never the reason to skip validation.
- Never write, rename or delete `.htaccess` (or any dotfile) in the uploads root:
  the guard belongs to Core.
- `url()` does not percent-encode (Laravel local-disk behaviour); prefer ASCII
  slugged names.
- `../` paths are refused by the filesystem layer (`PathTraversalDetected`).
- Files and directories get Laravel's public permissions (`0644` / `0755`); the
  web server user must be able to write `public/uploads`. Core never chmods it.
- A host that defines its own `filesystems.disks.uploads` keeps it; Core only adds
  the disk when it is absent. It survives `config:cache`.

Migrating from `Storage::disk('public')` (used only to get a public URL): write new
files to `uploads` under your slug and store the new path/URL. Core does not move
existing files; copy them in your plugin's own upgrade step if you need to, and
keep reading old paths from `public` until they are migrated. The Laravel `public`
disk and `storage:link` are unchanged.

---

_TN CMS Â· <https://tncms.org> Â· support@tncms.org Â· The Nguyen Media._
