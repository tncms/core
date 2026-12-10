<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support;

/**
 * One unmet or invalid `requires` entry of a plugin manifest.
 *
 *
 * Codes: invalid_requires, unsupported_requirement, invalid_constraint,
 * tncms_unsatisfied, php_unsatisfied, plugin_missing, plugin_inactive,
 * plugin_version, theme_missing, theme_version, invalid_dependency_version,
 * self_dependency, cycle, dependency_not_booted.
 */
final readonly class PluginRequirementProblem
{
    public function __construct(
        public string $code,
        public string $subject,
        public string $message,
    ) {}
}
