<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Console\Commands\Security;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheNguyen\CMS\Security\LifecycleJournal;
use TheNguyen\CMS\Security\SecurityAudit;

/**
 * Read-only operator view of
 * `cms_security_events`. `--incomplete` lists lifecycle operations that started
 * and never recorded an outcome (crash or audit failure): inspect the extension
 * directory before re-running the operation.
 */
final class SecurityEventsCommand extends Command
{
    protected $signature = 'cms:security:events {--incomplete : Lifecycle operations with no recorded outcome} {--limit=50 : Rows to show}';

    protected $description = 'List recent security audit events (read-only).';

    public function handle(LifecycleJournal $journal): int
    {
        if (! Schema::hasTable(SecurityAudit::TABLE)) {
            $this->error('The security audit table is missing: run php artisan migrate first.');

            return self::FAILURE;
        }

        $limit = max(1, min(1000, (int) $this->option('limit')));

        if ($this->option('incomplete')) {
            $rows = $journal->incomplete($limit);

            if ($rows === []) {
                $this->info('No incomplete lifecycle operations.');

                return self::SUCCESS;
            }

            $this->table(['Event', 'Started at', 'Action', 'Target', 'Operation id', 'Actor'], array_map(
                static fn (array $r): array => [$r['event_id'], $r['occurred_at'], $r['action'], (string) $r['target'], $r['operation_id'], $r['actor']],
                $rows,
            ));
            $this->warn(count($rows).' operation(s) have no recorded outcome. Inspect the extension before re-running the operation.');

            return self::SUCCESS;
        }

        $rows = DB::table(SecurityAudit::TABLE)
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'occurred_at', 'actor_kind', 'actor_id', 'action', 'outcome', 'target_type', 'target_id', 'reason_code']);

        $this->table(['Id', 'At', 'Actor', 'Action', 'Outcome', 'Target', 'Reason'], $rows->map(static fn ($r): array => [
            $r->id,
            $r->occurred_at,
            $r->actor_kind.($r->actor_id === null ? '' : ':'.$r->actor_id),
            $r->action,
            $r->outcome,
            trim($r->target_type.':'.$r->target_id, ':'),
            (string) $r->reason_code,
        ])->all());

        return self::SUCCESS;
    }
}
