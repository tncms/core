<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Filesystem lifecycle journal: truthful
 * audit of extension lifecycle operations, which are not database transactions.
 *
 *  1. begin():  a committed `started` row, written after authorization and BEFORE any
 *     change. If it cannot be written the operation must not run.
 *  2. finish(): the terminal row, `succeeded` or `failed`, written only after the
 *     operation returned. Reason codes refine it:
 *       no_change          nothing was changed (refused precondition, already in state);
 *       partial            some steps took effect (e.g. migrations ran, assets published);
 *       recovery_required  the operation left state an operator must inspect;
 *       recovered          succeeded after an earlier operation on the same target
 *                          ended partial / recovery_required / without a terminal row.
 *  A crash leaves `started` with no terminal row (`cms:security:events --incomplete`).
 *  A database rollback never undoes files; this journal never claims it does.
 *
 * Rows correlate through `after_state.operation_id`; the target slug or archive name
 * is in `after_state.target` (`target_id` is numeric only).
 */
final class LifecycleJournal
{
    /** Refused because another operation held the extension's operation lock. */
    public const BUSY = 'busy';

    public const NO_CHANGE = 'no_change';

    public const PARTIAL = 'partial';

    public const RECOVERY_REQUIRED = 'recovery_required';

    public const RECOVERED = 'recovered';

    public const AUDIT_INCOMPLETE = 'audit_incomplete';

    public const TARGET_TYPE = 'extension';

    /** Lifecycle actions journaled (plus `theme.deactivate`, which nests an activation). */
    public const ACTIONS = [
        'plugin.install', 'plugin.update', 'plugin.activate', 'plugin.deactivate', 'plugin.delete',
        'theme.install', 'theme.update', 'theme.activate', 'theme.deactivate', 'theme.delete',
    ];

    /** How many recent lifecycle rows of one family are scanned to detect a recovery. */
    private const RECOVERY_SCAN = 1000;

    /** @var array<string, true> operation ids started after an unresolved one */
    private array $recovering = [];

    /** @var array<string, string> operations begun in this process and not finished, id => "operation|target" */
    private array $open = [];

    public function __construct(private readonly SecurityAudit $audit) {}

    /**
     * Record `started`. Throws {@see AuditPersistenceException} when the row cannot be
     * written: the caller must then not perform the operation.
     *
     * @return string the operation id
     */
    public function begin(LifecycleActor $actor, string $operation, string $target): string
    {
        $id = (string) Str::uuid();
        $after = ['operation_id' => $id, 'target' => $target] + $actor->journalContext();
        $recovers = $this->unresolvedOperationOn($this->family($operation), $target);

        if ($recovers !== null) {
            $after['after_unresolved'] = $recovers;
        }

        // Durable: a caller transaction that rolls back never erases the journal of a
        // filesystem operation that it cannot undo (D review R3).
        $this->audit->recordOperation($operation, SecurityAudit::OUTCOME_STARTED, $actor->securityActor(), self::TARGET_TYPE, null, $after, null, true);

        if ($recovers !== null) {
            $this->recovering[$id] = true;
        }

        $this->open[$id] = $operation.'|'.$target;

        return $id;
    }

    /**
     * Whether this process has a committed `started` row for $operation on $target with no
     * terminal row yet, i.e. the caller runs inside that journaled lifecycle operation.
     */
    public function isOpen(string $operation, string $target): bool
    {
        return \in_array($operation.'|'.$target, $this->open, true);
    }

    /**
     * An operation refused because another operation holds the
     * extension's operation lock. Nothing changed; best effort (the refusal stands even
     * when it cannot be journaled).
     */
    public function recordBusy(LifecycleActor $actor, string $operation, string $target): void
    {
        // One terminal row, never a `started` one, and skipped by the recovery scan: a
        // refusal must not hide an interrupted operation it collided with (review R1-J2).
        try {
            $this->audit->recordOperation($operation, SecurityAudit::OUTCOME_FAILED, $actor->securityActor(), self::TARGET_TYPE, null, ['operation_id' => (string) Str::uuid(), 'target' => $target, 'stage' => self::BUSY], self::NO_CHANGE, true);
        } catch (Throwable) {
            // Audit unavailable: the operation was refused anyway.
        }
    }

    /**
     * Record the terminal outcome. Returns false (and logs critically) when the row
     * could not be written: the caller must not then report plain success.
     *
     * @param  array<string, mixed>  $details  sanitized by SecurityAudit
     */
    public function finish(LifecycleActor $actor, string $operation, string $target, string $operationId, bool $succeeded, ?string $reason = null, array $details = []): bool
    {
        if ($succeeded && $reason === null && isset($this->recovering[$operationId])) {
            $reason = self::RECOVERED;
        }

        unset($this->recovering[$operationId], $this->open[$operationId]);

        try {
            $this->audit->recordOperation(
                $operation,
                $succeeded ? SecurityAudit::OUTCOME_SUCCEEDED : SecurityAudit::OUTCOME_FAILED,
                $actor->securityActor(),
                self::TARGET_TYPE,
                null,
                ['operation_id' => $operationId, 'target' => $target] + $actor->journalContext() + $details,
                $reason,
                true,
            );

            return true;
        } catch (Throwable $e) {
            Log::critical('TN CMS lifecycle outcome could not be audited; the operation needs operator review.', [
                'operation' => $operation,
                'operation_id' => $operationId,
                'outcome' => $succeeded ? 'succeeded' : 'failed',
                'error' => class_basename($e),
            ]);

            return false;
        }
    }

    /**
     * Started lifecycle operations that have no terminal row (crash or audit failure).
     *
     * @return list<array<string, mixed>>
     */
    public function incomplete(int $limit = 200): array
    {
        // Every lifecycle row is scanned (newest first, in chunks): an old crashed
        // operation is never hidden by a scan window (D review R5). Lifecycle rows are
        // few compared with the whole audit table.
        $rows = DB::table(SecurityAudit::TABLE)
            ->where('target_type', self::TARGET_TYPE)
            ->whereIn('action', self::ACTIONS)
            ->select(['id', 'occurred_at', 'action', 'outcome', 'actor_kind', 'actor_id', 'after_state', 'reason_code'])
            ->lazyByIdDesc(500);

        $terminal = [];
        $open = [];
        $limit = max(1, $limit);

        foreach ($rows as $row) {
            if (count($open) >= $limit) {
                break;
            }

            $state = json_decode((string) $row->after_state, true);
            $id = is_array($state) ? ($state['operation_id'] ?? null) : null;

            if (! is_string($id)) {
                continue;
            }

            if ($row->outcome !== SecurityAudit::OUTCOME_STARTED) {
                $terminal[$id] = true;

                continue;
            }

            if (! isset($terminal[$id])) {
                $open[] = [
                    'event_id' => (int) $row->id,
                    'occurred_at' => (string) $row->occurred_at,
                    'action' => (string) $row->action,
                    'operation_id' => $id,
                    'target' => is_string($state['target'] ?? null) ? $state['target'] : null,
                    'actor' => $row->actor_kind.($row->actor_id === null ? '' : ':'.$row->actor_id),
                ];
            }
        }

        return $open;
    }

    /** `plugin` or `theme`: a plugin and a theme may share a slug. */
    private function family(string $operation): string
    {
        return strstr($operation, '.', true) ?: $operation;
    }

    /** The latest $family operation on $target when it ended unresolved, else null. */
    private function unresolvedOperationOn(string $family, string $target): ?string
    {
        $latest = null;
        $terminal = null;

        // The lazy cursor queries while it is iterated, so the whole scan is guarded:
        // an unreadable audit table is left to begin(), whose insert then fails
        // closed (nothing runs).
        try {
            $rows = DB::table(SecurityAudit::TABLE)
                ->where('target_type', self::TARGET_TYPE)
                ->whereIn('action', array_values(array_filter(self::ACTIONS, static fn (string $a): bool => str_starts_with($a, $family.'.'))))
                ->select(['id', 'outcome', 'after_state', 'reason_code'])
                ->lazyByIdDesc(200);

            $scanned = 0;

            foreach ($rows as $row) {
                if (++$scanned > self::RECOVERY_SCAN) {
                    break;
                }

                $state = json_decode((string) $row->after_state, true);

                if (! is_array($state) || ($state['target'] ?? null) !== $target || ! is_string($state['operation_id'] ?? null) || ($state['stage'] ?? null) === self::BUSY) {
                    continue;
                }

                $latest ??= $state['operation_id'];

                if ($state['operation_id'] !== $latest) {
                    break;
                }

                if ($row->outcome !== SecurityAudit::OUTCOME_STARTED) {
                    $terminal = $row;
                }
            }
        } catch (Throwable) {
            return null;
        }

        if ($latest === null) {
            return null;
        }

        if ($terminal === null) {
            return $latest;
        }

        return in_array($terminal->reason_code, [self::PARTIAL, self::RECOVERY_REQUIRED, self::AUDIT_INCOMPLETE], true) ? $latest : null;
    }
}
