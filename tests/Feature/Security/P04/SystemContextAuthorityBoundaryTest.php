<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;
use TheNguyen\CMS\Security\SystemContext;
use TheNguyen\CMS\Security\SystemContextUnavailableException;

/**
 * Authority boundary:
 * the console context belongs to the command the operator started. A command run inside
 * another command (Artisan::call or $this->call) and a scheduled callback do not inherit it;
 * a refusal or an exception leaves nothing behind for the next command.
 */
final class SystemContextAuthorityBoundaryTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    public static array $seen = [];

    public static function probe(string $command): string
    {
        try {
            SystemContext::console($command);

            return $command.'=granted';
        } catch (SystemContextUnavailableException) {
            return $command.'=refused';
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$seen = [];
        // Laravel routes console events only for the real Artisan application; do what `php artisan` does.
        $kernel = $this->app->make(Kernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);

        Artisan::command('p04r1:inner', function (): void {
            SystemContextAuthorityBoundaryTest::$seen[] = SystemContextAuthorityBoundaryTest::probe('p04r1:inner');
        });
        Artisan::command('p04r1:borrow', function (): void {
            SystemContextAuthorityBoundaryTest::$seen[] = SystemContextAuthorityBoundaryTest::probe('cms:security:grant-super-admin');
        });
        Artisan::command('p04r1:inner-throws', function (): void {
            throw new \RuntimeException('inner failed');
        });
        Artisan::command('p04r1:outer-artisan', function (): void {
            Artisan::call('p04r1:inner');
            SystemContextAuthorityBoundaryTest::$seen[] = SystemContextAuthorityBoundaryTest::probe('p04r1:outer-artisan');
        });
        Artisan::command('p04r1:outer-call', function (): void {
            $this->call('p04r1:inner');
        });
        Artisan::command('p04r1:outer-throws', function (): void {
            try {
                Artisan::call('p04r1:inner-throws');
            } catch (\RuntimeException) {
            }
            SystemContextAuthorityBoundaryTest::$seen[] = SystemContextAuthorityBoundaryTest::probe('p04r1:outer-throws');
        });
    }

    public function test_the_operator_command_gets_the_context(): void
    {
        $this->artisan('p04r1:inner')->assertExitCode(0);
        $this->assertSame(['p04r1:inner=granted'], self::$seen);
    }

    public function test_a_programmatic_nested_artisan_call_does_not_inherit_it(): void
    {
        $this->artisan('p04r1:outer-artisan')->assertExitCode(0);
        $this->assertSame(['p04r1:inner=refused', 'p04r1:outer-artisan=granted'], self::$seen, 'the outer command keeps it after the nested call');
    }

    public function test_a_command_called_from_another_command_does_not_inherit_it(): void
    {
        $this->artisan('p04r1:outer-call')->assertExitCode(0);
        $this->assertSame(['p04r1:inner=refused'], self::$seen);
    }

    public function test_a_label_other_than_the_running_command_is_refused(): void
    {
        $this->artisan('p04r1:borrow');
        $this->assertSame(['cms:security:grant-super-admin=refused'], self::$seen);
    }

    public function test_a_scheduled_callback_does_not_get_it(): void
    {
        $this->app->make(Schedule::class)->call(static function (): void {
            // Worst case: the callback names the running command itself.
            SystemContextAuthorityBoundaryTest::$seen[] = SystemContextAuthorityBoundaryTest::probe('schedule:run');
        })->everyMinute();

        Artisan::call('schedule:run');
        $this->assertSame(['schedule:run=refused'], self::$seen);
    }

    public function test_nothing_leaks_after_a_refusal_or_an_exception(): void
    {
        $this->artisan('p04r1:outer-throws');
        $this->artisan('p04r1:outer-call');
        $this->artisan('p04r1:inner');
        $this->assertSame(['p04r1:outer-throws=granted', 'p04r1:inner=refused', 'p04r1:inner=granted'], self::$seen);
        $this->assertSame('console', SystemContext::console('direct-operator-script')->purpose(), 'outside any command (trusted operator PHP, R-T2) the context is unchanged');
    }
}
