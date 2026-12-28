<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands;

use Illuminate\Console\Command;
use TheNguyen\CMS\Security\LifecycleActor;
use TheNguyen\CMS\Security\SystemContext;

/**
 * The RA-5 fallback switch for shell operators (AR-2 §6, §3.1): set the committed theme to the
 * hash-verified Core `default`. Runs no theme PHP, compiles no Blade, registers no `theme::`;
 * effective at the next normal boot. Refused when `default` does not match the release manifest.
 */
class ThemeFallbackCommand extends Command
{
    protected $signature = 'theme:fallback';

    protected $description = 'Switch the committed theme to the hash-verified Core default theme (no theme code runs).';

    public function handle(): int
    {
        try {
            $ok = app('cms.theme')->fallbackToCoreDefault(LifecycleActor::system(SystemContext::console($this->getName() ?? 'theme:fallback')));
        } catch (\Throwable $e) {
            $this->error('Refused: '.class_basename($e).'.');

            return self::FAILURE;
        }

        if (! $ok) {
            $this->error('Refused: the Core default theme is not a verified release tree, or validation failed.');

            return self::FAILURE;
        }

        $this->info('The committed theme is now "default"; it takes effect at the next normal boot.');

        return self::SUCCESS;
    }
}
