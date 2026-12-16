<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Services;

use TheNguyen\CMS\Support\CmsInfo;
use TheNguyen\CMS\Support\Plugin;
use TheNguyen\CMS\Support\PluginBootPlan;
use TheNguyen\CMS\Support\PluginDependencyReport;
use TheNguyen\CMS\Support\PluginIdentity;
use TheNguyen\CMS\Support\PluginRequirementProblem;
use TheNguyen\CMS\Support\Theme;
use TheNguyen\CMS\Support\Version\InvalidVersionConstraint;
use TheNguyen\CMS\Support\Version\SemanticVersion;
use TheNguyen\CMS\Support\Version\VersionConstraint;

/**
 * The single authority for plugin `requires`.
 *
 * Manifest grammar (every key optional; plugins without `requires` are unaffected):
 *
 *   "requires": {
 *       "tncms":   "<constraint>",              running Core version
 *       "php":     "<constraint>",              running PHP version (MAJOR.MINOR.RELEASE)
 *       "plugins": {"<slug>": "<constraint>"},  installed AND active, version matches
 *       "themes":  {"<slug>": "<constraint>"}   installed, version matches
 *   }
 *
 * Constraints use {@see VersionConstraint}. Everything is fail closed: a
 * malformed block, an unknown key, an invalid slug or constraint, or an
 * unparseable dependency version is an UNMET requirement, never "satisfied".
 * Dependency resolution is local only — nothing is ever fetched.
 *
 * Callers: PluginLifecycleManager (activate/deactivate/uninstall), the
 * ExtensionManager (registry guard + boot plan) and the ExtensionInstaller
 * (install-time warnings). Stateless: every answer reflects the current
 * installed manifests and active registry.
 */
final class PluginDependencyResolver
{
    private const KEYS = ['tncms', 'php', 'plugins', 'themes'];

    private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    private const MAX_DEPENDENCIES = 50;

    /** Problem codes that stop an already active plugin from booting. */
    private const BOOT_BLOCKING = ['plugin_missing', 'plugin_inactive', 'plugin_version', 'self_dependency'];

    /**
     * The extension and theme registries are resolved per call (not captured),
     * so the answer always reflects the container's current registries.
     */
    public function __construct(
        private readonly string $coreVersion = CmsInfo::VERSION,
        private readonly string $phpVersion = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION,
    ) {}

    private function extensions(): ExtensionManager
    {
        return app('cms.extension');
    }

    private function themes(): ThemeManager
    {
        return app('cms.theme');
    }

    /**
     * Activation check: may this plugin be activated now?
     */
    public function check(Plugin $plugin): PluginDependencyReport
    {
        $report = $this->evaluate($plugin->slug, $plugin->requiresMalformed, $plugin->requires, requireActive: true);

        $cycle = $this->cycleThrough($plugin->slug);
        if ($cycle !== null) {
            $report = $report->withProblem(new PluginRequirementProblem(
                'cycle',
                $plugin->slug,
                'it is part of a dependency cycle ('.implode(' → ', $cycle).')',
            ));
        }

        return $report;
    }

    /**
     * Install-time check for a manifest not installed yet: syntax, Core, PHP,
     * and whether required plugins/themes are installed. Used for warnings only
     * — an installed plugin is never activated by the installer.
     */
    public function checkManifest(string $slug, mixed $requires): PluginDependencyReport
    {
        $malformed = $requires !== null && ! is_array($requires);

        return $this->evaluate($slug, $malformed, is_array($requires) ? $requires : [], requireActive: false);
    }

    /**
     * Active plugins whose `requires.plugins` names $slug (they must not lose it).
     *
     * @return list<string>
     */
    public function activeDependentsOf(string $slug): array
    {
        return $this->dependentsAmong($this->extensions()->activePlugins(), $slug);
    }

    /**
     * Active dependents that block deactivating $slug: those that actually boot
     * this request. A dependent skipped at boot (unmet requirement, cycle) runs
     * no code, so it cannot be harmed; ignoring it keeps a cycle among already
     * active plugins resolvable by deactivation. Uninstall keeps the stricter
     * {@see activeDependentsOf()}.
     *
     * @return list<string>
     */
    public function deactivationBlockersOf(string $slug): array
    {
        $notBooted = $this->extensions()->dependencySkippedPlugins();

        return array_values(array_filter(
            $this->activeDependentsOf($slug),
            static fn (string $dependent): bool => ! isset($notBooted[$dependent]),
        ));
    }

    /**
     * Installed (active or not) plugins whose `requires.plugins` names $slug.
     *
     * @return list<string>
     */
    public function installedDependentsOf(string $slug): array
    {
        return $this->dependentsAmong($this->extensions()->plugins(), $slug);
    }

    /**
     * Which of the given active plugins may boot, in dependency order.
     *
     * Order: dependencies before dependents; otherwise the existing slug order
     * is kept (a stable topological sort that always picks the lowest-slug
     * ready plugin), so unrelated plugins are never reordered. A plugin is
     * skipped (and reported) when a required plugin is missing, inactive, of a
     * wrong version or itself skipped, or when it is part of — or depends on —
     * a cycle. Platform, theme and syntax problems (tncms, php, themes, an
     * unknown key, a constraint outside the grammar) do not stop an already
     * active plugin from booting: activation enforces them, but an existing
     * site is not silently changed by an upgrade. They are reported as warnings.
     *
     * @param  array<int, Plugin>  $active
     */
    public function bootPlan(array $active): PluginBootPlan
    {
        $bySlug = [];
        foreach ($active as $plugin) {
            $bySlug[$plugin->slug] = $plugin;
        }
        ksort($bySlug);

        /** @var array<string, PluginDependencyReport> $skipped */
        $skipped = [];
        /** @var array<string, PluginDependencyReport> $warnings */
        $warnings = [];
        /** @var array<string, list<string>> $edges */
        $edges = [];

        /** @var array<string, string> $phpNamespaces namespace key => the slug that boots with it */
        $phpNamespaces = [];

        foreach ($bySlug as $slug => $plugin) {
            // Two active plugins naming the same PHP classes: the first slug keeps them, the others never run.
            if (PluginIdentity::usesPhpNamespace($plugin)) {
                $key = PluginIdentity::phpNamespaceKey($slug);

                if (isset($phpNamespaces[$key])) {
                    $skipped[$slug] = new PluginDependencyReport($slug, [new PluginRequirementProblem(
                        'identity_conflict',
                        $phpNamespaces[$key],
                        'it uses the same PHP namespace '.PluginIdentity::phpNamespace($slug).' as the active plugin "'.$phpNamespaces[$key].'"',
                    )]);

                    continue;
                }

                $phpNamespaces[$key] = $slug;
            }

            $report = $this->evaluate($slug, $plugin->requiresMalformed, $plugin->requires, requireActive: true);

            if (! $report->ok()) {
                if ($this->blocksBoot($report)) {
                    $skipped[$slug] = $report;

                    continue;
                }

                $warnings[$slug] = $report;
            }

            $edges[$slug] = array_values(array_filter(
                $this->requiredPluginSlugs($plugin),
                static fn (string $dep): bool => $dep !== $slug,
            ));
        }

        // A plugin requiring a skipped plugin is skipped too (to a fixed point).
        do {
            $changed = false;
            foreach ($edges as $slug => $deps) {
                foreach ($deps as $dep) {
                    if (isset($skipped[$dep]) || ! isset($bySlug[$dep])) {
                        $skipped[$slug] = new PluginDependencyReport($slug, [new PluginRequirementProblem(
                            'dependency_not_booted',
                            $dep,
                            'the required plugin "'.$dep.'" is not booted this request',
                        )]);
                        unset($edges[$slug]);
                        $changed = true;
                        break;
                    }
                }
            }
        } while ($changed);

        // Stable Kahn: repeatedly take the lowest-slug plugin whose dependencies are placed.
        $ordered = [];
        $placed = [];
        $remaining = $edges;

        while ($remaining !== []) {
            $next = null;
            foreach ($remaining as $slug => $deps) {
                if (array_diff($deps, array_keys($placed)) === []) {
                    $next = $slug;
                    break; // $remaining keeps ksort order
                }
            }

            if ($next === null) {
                break; // the rest is a cycle or depends on one
            }

            $ordered[] = $bySlug[$next];
            $placed[$next] = true;
            unset($remaining[$next]);
        }

        foreach (array_keys($remaining) as $slug) {
            $skipped[$slug] = new PluginDependencyReport($slug, [new PluginRequirementProblem(
                'cycle',
                $slug,
                'it is part of, or depends on, a dependency cycle among: '.implode(', ', array_keys($remaining)),
            )]);
        }

        ksort($skipped);
        $warnings = array_diff_key($warnings, $skipped);

        return new PluginBootPlan($ordered, $skipped, $warnings);
    }

    /**
     * Problems that make booting unsafe: the plugin's code would run without a
     * plugin it depends on (or the dependency graph is broken). The presence of
     * every required plugin is additionally enforced by the boot edges.
     */
    private function blocksBoot(PluginDependencyReport $report): bool
    {
        foreach ($report->problems as $problem) {
            if (in_array($problem->code, self::BOOT_BLOCKING, true)) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // Evaluation
    // ---------------------------------------------------------------------

    /**
     * @param  array<mixed>  $requires
     */
    private function evaluate(string $slug, bool $malformed, array $requires, bool $requireActive): PluginDependencyReport
    {
        if ($malformed) {
            return new PluginDependencyReport($slug, [new PluginRequirementProblem(
                'invalid_requires',
                'requires',
                '"requires" must be an object of requirement => constraint',
            )]);
        }

        $problems = [];

        foreach ($requires as $key => $value) {
            $key = (string) $key;

            if (! in_array($key, self::KEYS, true)) {
                $problems[] = new PluginRequirementProblem('unsupported_requirement', $key, 'the requirement "'.$key.'" is not supported by this TN CMS version');

                continue;
            }

            if ($key === 'tncms' || $key === 'php') {
                $problem = $this->checkPlatform($key, $value);
                if ($problem !== null) {
                    $problems[] = $problem;
                }

                continue;
            }

            if (! is_array($value) || ($value !== [] && array_is_list($value)) || count($value) > self::MAX_DEPENDENCIES) {
                $problems[] = new PluginRequirementProblem('invalid_requires', $key, '"requires.'.$key.'" must be an object of slug => constraint (at most '.self::MAX_DEPENDENCIES.')');

                continue;
            }

            foreach ($value as $depSlug => $constraint) {
                $problem = $key === 'plugins'
                    ? $this->checkPluginDependency($slug, (string) $depSlug, $constraint, $requireActive)
                    : $this->checkThemeDependency((string) $depSlug, $constraint);

                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }

        return new PluginDependencyReport($slug, $problems);
    }

    private function checkPlatform(string $key, mixed $value): ?PluginRequirementProblem
    {
        $constraint = $this->constraint($key, $value);
        if ($constraint instanceof PluginRequirementProblem) {
            return $constraint;
        }

        [$label, $running] = $key === 'tncms' ? ['TN CMS', $this->coreVersion] : ['PHP', $this->phpVersion];
        $version = SemanticVersion::tryParse($running);

        if ($version === null || ! $constraint->allows($version)) {
            return new PluginRequirementProblem(
                $key.'_unsatisfied',
                $key,
                'requires '.$key.' '.$constraint->raw().', but '.$label.' '.$running.' is running',
            );
        }

        return null;
    }

    private function checkPluginDependency(string $ownSlug, string $slug, mixed $value, bool $requireActive): ?PluginRequirementProblem
    {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            return new PluginRequirementProblem('invalid_requires', $slug, 'the required plugin slug "'.mb_substr($slug, 0, 64).'" is invalid');
        }

        if ($slug === $ownSlug) {
            return new PluginRequirementProblem('self_dependency', $slug, 'a plugin cannot require itself');
        }

        $constraint = $this->constraint('plugins.'.$slug, $value);
        if ($constraint instanceof PluginRequirementProblem) {
            return $constraint;
        }

        $dependency = $this->installedPlugin($slug);

        if ($dependency === null) {
            return new PluginRequirementProblem('plugin_missing', $slug, 'requires the plugin "'.$slug.'" ('.$this->display($constraint).'), which is not installed');
        }

        $problem = $this->versionProblem('plugin', $slug, $dependency->version, $constraint);
        if ($problem !== null) {
            return $problem;
        }

        if ($requireActive && ! $this->extensions()->isPluginActive($slug)) {
            return new PluginRequirementProblem('plugin_inactive', $slug, 'requires the plugin "'.$slug.'" ('.$this->display($constraint).'), which is installed but not active');
        }

        return null;
    }

    private function checkThemeDependency(string $slug, mixed $value): ?PluginRequirementProblem
    {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            return new PluginRequirementProblem('invalid_requires', $slug, 'the required theme slug "'.mb_substr($slug, 0, 64).'" is invalid');
        }

        $constraint = $this->constraint('themes.'.$slug, $value);
        if ($constraint instanceof PluginRequirementProblem) {
            return $constraint;
        }

        $theme = $this->installedTheme($slug);

        if ($theme === null) {
            return new PluginRequirementProblem('theme_missing', $slug, 'requires the theme "'.$slug.'" ('.$this->display($constraint).'), which is not installed');
        }

        return $this->versionProblem('theme', $slug, $theme->version, $constraint);
    }

    private function versionProblem(string $type, string $slug, string $installed, VersionConstraint $constraint): ?PluginRequirementProblem
    {
        if ($constraint->isAny()) {
            return null;
        }

        $version = SemanticVersion::tryParse($installed);

        if ($version === null) {
            return new PluginRequirementProblem('invalid_dependency_version', $slug, 'requires the '.$type.' "'.$slug.'" '.$constraint->raw().', but its installed version "'.mb_substr($installed, 0, 64).'" is not a semantic version');
        }

        if (! $constraint->allows($version)) {
            return new PluginRequirementProblem($type.'_version', $slug, 'requires the '.$type.' "'.$slug.'" '.$constraint->raw().', but version '.$installed.' is installed');
        }

        return null;
    }

    private function constraint(string $key, mixed $value): VersionConstraint|PluginRequirementProblem
    {
        if (! is_string($value)) {
            return new PluginRequirementProblem('invalid_constraint', $key, 'the constraint for "'.$key.'" must be a string');
        }

        try {
            return VersionConstraint::parse($value);
        } catch (InvalidVersionConstraint $e) {
            return new PluginRequirementProblem('invalid_constraint', $key, 'the constraint for "'.$key.'" is not supported: '.$e->getMessage());
        }
    }

    private function display(VersionConstraint $constraint): string
    {
        return $constraint->isAny() ? 'any version' : $constraint->raw();
    }

    // ---------------------------------------------------------------------
    // Registry lookups (per-request memoized scans; no extra disk reads)
    // ---------------------------------------------------------------------

    /**
     * The installed, valid plugin whose folder name AND manifest slug are
     * $slug, so a folder cannot impersonate another plugin's identity.
     */
    private function installedPlugin(string $slug): ?Plugin
    {
        foreach ($this->extensions()->plugins() as $plugin) {
            if ($plugin->slug === $slug && basename($plugin->path) === $slug) {
                return $plugin;
            }
        }

        return null;
    }

    private function installedTheme(string $slug): ?Theme
    {
        foreach ($this->themes()->all() as $theme) {
            if ($theme->slug === $slug) {
                return $theme;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------------
    // Graph helpers
    // ---------------------------------------------------------------------

    /**
     * Slugs named by a plugin's well-formed `requires.plugins` (no validation
     * beyond shape; invalid entries are reported by evaluate()).
     *
     * @return list<string>
     */
    private function requiredPluginSlugs(Plugin $plugin): array
    {
        $map = $plugin->requiresMalformed ? null : ($plugin->requires['plugins'] ?? null);

        if (! is_array($map) || ($map !== [] && array_is_list($map))) {
            return [];
        }

        return array_values(array_map('strval', array_keys($map)));
    }

    /**
     * @param  array<int, Plugin>  $plugins
     * @return list<string>
     */
    private function dependentsAmong(array $plugins, string $slug): array
    {
        $out = [];

        foreach ($plugins as $plugin) {
            if ($plugin->slug !== $slug && in_array($slug, $this->requiredPluginSlugs($plugin), true)) {
                $out[] = $plugin->slug;
            }
        }

        sort($out);

        return $out;
    }

    /**
     * A dependency path from $slug back to itself over installed manifests, or
     * null. Iterative depth-first search with a visited set: terminates on any
     * graph, never recurses.
     *
     * @return list<string>|null
     */
    private function cycleThrough(string $slug): ?array
    {
        $graph = [];
        foreach ($this->extensions()->plugins() as $plugin) {
            $graph[$plugin->slug] = $this->requiredPluginSlugs($plugin);
        }

        if (! isset($graph[$slug])) {
            return null;
        }

        $stack = [[$slug, [$slug]]];
        $visited = [];

        while ($stack !== []) {
            [$node, $path] = array_pop($stack);

            foreach ($graph[$node] ?? [] as $dep) {
                if ($dep === $slug && $node !== $slug) {
                    return [...$path, $slug];
                }

                if ($dep === $slug || isset($visited[$dep])) {
                    continue;
                }

                $visited[$dep] = true;
                $stack[] = [$dep, [...$path, $dep]];
            }
        }

        return null;
    }
}
