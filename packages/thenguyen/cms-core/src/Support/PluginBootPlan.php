<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support;

/**
 * Which active plugins boot this request, in which order, and which are
 * skipped because their requirements are not met.
 */
final readonly class PluginBootPlan
{
    /**
     * @param  list<Plugin>  $plugins  bootable plugins, dependencies before dependents
     * @param  array<string, PluginDependencyReport>  $skipped  slug => why it does not boot
     * @param  array<string, PluginDependencyReport>  $warnings  slug => unmet platform/theme/syntax
     *                                                           requirements of a plugin that still boots
     */
    public function __construct(
        public array $plugins,
        public array $skipped = [],
        public array $warnings = [],
    ) {}
}
