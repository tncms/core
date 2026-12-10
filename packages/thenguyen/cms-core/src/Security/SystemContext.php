<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

/**
 * A narrowly scoped trusted-system actor.
 *
 * Not an authorization bypass. A context names ONE workflow and the explicit
 * capabilities that workflow may exercise; services check {@see allows()} for the
 * specific capability they need. Contexts are created only by the factories below,
 * each of which verifies its runtime precondition. Nothing is read from request
 * input, settings, sessions or Livewire state.
 *
 * Trust boundary: installed PHP code and infrastructure operators (shell, cron,
 * database) are outside the application boundary. They can construct a context or
 * write the database directly; this class does not and cannot sandbox them.
 */
final class SystemContext
{
    public const INSTALLER = 'installer';

    public const CONSOLE = 'console';

    public const MIGRATION = 'migration';

    /** Capability: create the first owner account and grant it the protected role. */
    public const CAP_IDENTITY_BOOTSTRAP = 'identity.bootstrap';

    /** Capability: operator recovery of privileged identities (grant/revoke/re-seed). */
    public const CAP_IDENTITY_RECOVERY = 'identity.recovery';

    /** Capability: security schema cutover performed by a Core migration. */
    public const CAP_SECURITY_SCHEMA = 'security.schema';

    /** Capability: plugin/theme executable-code lifecycle. */
    public const CAP_EXTENSION_LIFECYCLE = 'extension.lifecycle';

    private const CAPABILITIES = [
        self::INSTALLER => [self::CAP_IDENTITY_BOOTSTRAP],
        self::CONSOLE => [self::CAP_IDENTITY_BOOTSTRAP, self::CAP_IDENTITY_RECOVERY, self::CAP_EXTENSION_LIFECYCLE],
        self::MIGRATION => [self::CAP_SECURITY_SCHEMA],
    ];

    /** Container key: queued jobs being processed by this application; see {@see trackQueuedJobs()}. */
    private const QUEUED_JOB_DEPTH = 'cms.security.queued_job_depth';

    /** Container keys: commands started through the Artisan application, and scheduled tasks running in this process. */
    private const COMMAND_STACK = 'cms.security.command_stack';

    private const SCHEDULED_TASK_DEPTH = 'cms.security.scheduled_task_depth';

    private function __construct(
        private readonly string $purpose,
        private readonly string $label,
    ) {}

    /**
     * The web installer, only while the site is not installed.
     */
    public static function installer(): self
    {
        if (app('cms.installer')->isInstalled()) {
            throw new SystemContextUnavailableException('The installer context is only available before installation.');
        }

        return new self(self::INSTALLER, 'installer');
    }

    /**
     * A trusted Artisan command. Requires the console SAPI, and belongs only to the command this process
     * is running at top level: a command run inside another one (Artisan::call or $this->call), a queued
     * job and a scheduled callback do not inherit it. Artisan::call
     * pushes the stack; $this->call fires no console event, so it is refused because its name is not the
     * running command's. Outside any
     * command (an operator's PHP script, R-T2) the console SAPI precondition alone applies.
     */
    public static function console(string $command): self
    {
        if (! app()->runningInConsole()) {
            throw new SystemContextUnavailableException('The console context requires the command line.');
        }

        // A queue worker also runs in the console; a job is not the operator.
        if (app()->bound(self::QUEUED_JOB_DEPTH) && app(self::QUEUED_JOB_DEPTH) > 0) {
            throw new SystemContextUnavailableException('The console context is not available to a queued job.');
        }

        if (app()->bound(self::SCHEDULED_TASK_DEPTH) && app(self::SCHEDULED_TASK_DEPTH) > 0) {
            throw new SystemContextUnavailableException('The console context is not available to a scheduled callback.');
        }

        $stack = app()->bound(self::COMMAND_STACK) ? app(self::COMMAND_STACK) : [];
        if ($stack !== [] && (count($stack) > 1 || $stack[0] !== $command)) {
            throw new SystemContextUnavailableException('The console context belongs to the command the operator started, not to a command it runs.');
        }

        return new self(self::CONSOLE, $command);
    }

    /**
     * Record commands started through the Artisan application (the process's own command and every
     * Artisan::call()) and scheduled tasks run in this process. Register before any listener that can
     * refuse a start: CommandFinished is dispatched after a refused start too.
     */
    public static function trackCommandsAndSchedule(\Illuminate\Contracts\Foundation\Application $app): void
    {
        $app->instance(self::COMMAND_STACK, []);
        $app->instance(self::SCHEDULED_TASK_DEPTH, 0);
        $app['events']->listen(\Illuminate\Console\Events\CommandStarting::class, static function ($event) use ($app): void {
            $app->instance(self::COMMAND_STACK, [...$app[self::COMMAND_STACK], (string) $event->command]);
        });
        $app['events']->listen(\Illuminate\Console\Events\CommandFinished::class, static function ($event) use ($app): void {
            $stack = $app[self::COMMAND_STACK];
            if ($stack !== [] && end($stack) === (string) $event->command) {
                array_pop($stack);
                $app->instance(self::COMMAND_STACK, $stack);
            }
        });
        $app['events']->listen(\Illuminate\Console\Events\ScheduledTaskStarting::class, static function () use ($app): void {
            $app->instance(self::SCHEDULED_TASK_DEPTH, $app[self::SCHEDULED_TASK_DEPTH] + 1);
        });
        $app['events']->listen([\Illuminate\Console\Events\ScheduledTaskFinished::class, \Illuminate\Console\Events\ScheduledTaskFailed::class], static function () use ($app): void {
            $app->instance(self::SCHEDULED_TASK_DEPTH, max(0, $app[self::SCHEDULED_TASK_DEPTH] - 1));
        });
    }

    /**
     * Count queued jobs in progress. The worker and the sync queue fire exactly one of JobProcessed or
     * JobExceptionOccurred after each JobProcessing.
     */
    public static function trackQueuedJobs(\Illuminate\Contracts\Foundation\Application $app): void
    {
        $app->instance(self::QUEUED_JOB_DEPTH, 0);
        $app['events']->listen(\Illuminate\Queue\Events\JobProcessing::class, static function () use ($app): void {
            $app->instance(self::QUEUED_JOB_DEPTH, $app[self::QUEUED_JOB_DEPTH] + 1);
        });
        $app['events']->listen([\Illuminate\Queue\Events\JobProcessed::class, \Illuminate\Queue\Events\JobExceptionOccurred::class], static function () use ($app): void {
            $app->instance(self::QUEUED_JOB_DEPTH, max(0, $app[self::QUEUED_JOB_DEPTH] - 1));
        });
    }

    /**
     * A Core migration performing a security schema cutover. Migrations are
     * shipped Core code; the context only labels the actor for the audit trail.
     */
    public static function migration(string $migration): self
    {
        return new self(self::MIGRATION, $migration);
    }

    public function purpose(): string
    {
        return $this->purpose;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function allows(string $capability): bool
    {
        return in_array($capability, self::CAPABILITIES[$this->purpose], true);
    }

    public function assertAllows(string $capability): void
    {
        if (! $this->allows($capability)) {
            throw new SystemContextUnavailableException(
                sprintf('The %s context does not allow %s.', $this->purpose, $capability)
            );
        }
    }
}
