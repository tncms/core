<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Security\SystemContextUnavailableException;

/**
 * The console SAPI alone is not operator authority. A queue worker
 * also runs in the console, so a job (dispatched by web or plugin code) never obtains a console
 * system context; the operator's own command line still does.
 */
final class ConsoleContextTrustBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public static ?string $seen = null;

    private function runQueued(\Closure $body): void
    {
        config(['queue.default' => 'sync']);
        dispatch($body);
    }

    public function test_a_queued_job_cannot_obtain_a_console_context(): void
    {
        self::$seen = null;
        $this->runQueued(static function (): void {
            try {
                SystemContext::console('cms:security:grant-super-admin');
                ConsoleContextTrustBoundaryTest::$seen = 'granted';
            } catch (SystemContextUnavailableException) {
                ConsoleContextTrustBoundaryTest::$seen = 'refused';
            }
        });

        $this->assertSame('refused', self::$seen);
    }

    public function test_the_operator_command_line_keeps_its_context_before_and_after_jobs(): void
    {
        $this->assertSame('console', SystemContext::console('before')->purpose());

        $this->runQueued(static function (): void {});
        try {
            $this->runQueued(static function (): void {
                throw new \RuntimeException('job failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('console', SystemContext::console('after')->purpose(), 'a finished or failed job restores the operator context');
    }
}
