<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands;

use Illuminate\Console\Command;
use TheNguyen\CMS\Services\DemoImporter;
use TheNguyen\CMS\Support\DemoPackage;
use TheNguyen\CMS\Support\ImportResult;

/**
 * Shared base for the `tncms:demo:*` commands. Holds the package resolution and
 * result rendering used by import and reset, so each concrete command stays a
 * thin entry point. `owner` is a theme slug (theme packages) or a plugin slug
 * (plugin packages); `slug` is the package slug.
 */
abstract class AbstractDemoCommand extends Command
{
    /**
     * The import/reset completed but skipped blocked settings.
     * Distinct from SUCCESS (0), FAILURE (1) and INVALID (2, usage).
     */
    public const PARTIAL = 3;

    /**
     * An operator run is attributed to this command, never to a
     * guest. A call outside the console, or from a queued job (which is not the operator),
     * keeps the authenticated user (null here). Attribution only.
     */
    protected function auditActor(): ?\TheNguyen\CMS\Security\SecurityActor
    {
        try {
            return \TheNguyen\CMS\Security\SecurityActor::system(\TheNguyen\CMS\Security\SystemContext::console($this->getName() ?? 'tncms:demo'));
        } catch (\TheNguyen\CMS\Security\SystemContextUnavailableException) {
            return null;
        }
    }

    /**
     * Resolve the {owner} {slug} arguments to a discovered package, or null
     * (with a clear error printed) when the arguments are incomplete or no
     * package matches.
     */
    protected function resolvePackage(DemoImporter $importer): ?DemoPackage
    {
        $owner = (string) $this->argument('owner');
        $slug = (string) $this->argument('slug');

        if ($owner === '' || $slug === '') {
            $this->error('Both {owner} and {slug} are required for this action.');

            return null;
        }

        $package = $importer->find($owner, $slug);

        if ($package === null) {
            $this->error("Demo package '{$owner}/{$slug}' was not found.");
        }

        return $package;
    }

    /**
     * Print an {@see ImportResult} (warnings, then errors/success) and map it to
     * a process exit code.
     */
    protected function render(ImportResult $result): int
    {
        foreach ($result->warnings as $warning) {
            $this->warn('• '.$warning);
        }

        if (! $result->success) {
            foreach ($result->errors as $error) {
                $this->error('• '.$error);
            }

            $this->error($result->message);

            return self::FAILURE;
        }

        $line = $result->message.($result->batchId !== null && $result->batchId !== '' ? " (batch {$result->batchId})" : '');

        // Blocked settings are reported as a warning, not full success.
        if ($result->isPartial()) {
            $this->warn($line);

            return self::PARTIAL;
        }

        $this->info($line);

        return self::SUCCESS;
    }
}
