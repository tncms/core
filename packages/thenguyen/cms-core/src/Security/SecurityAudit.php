<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * The shared Core security audit writer.
 *
 * - {@see recordMutation()} must run inside the protected mutation's transaction;
 *   a failed insert throws {@see AuditPersistenceException} so the mutation rolls back.
 * - {@see recordOperation()} records a non-transactional step (CLI, filesystem) and
 *   throws when it cannot, so the caller fails closed.
 * - {@see recordDenial()} is best effort, rate-limited per key and capped per hour,
 *   and never throws: denial logging can neither grant nor block anything.
 *
 * Payloads are sanitized: secret-looking keys are dropped, e-mail addresses are
 * replaced by a keyed hash, strings and documents are size-bounded. The trail is
 * not tamper-proof against trusted PHP or database operators.
 */
final class SecurityAudit
{
    public const TABLE = 'cms_security_events';

    public const OUTCOME_SUCCEEDED = 'succeeded';

    public const OUTCOME_DENIED = 'denied';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_STARTED = 'started';

    /** Seconds during which an identical denial is recorded once. */
    public const DENIAL_WINDOW_SECONDS = 10;

    /** Maximum denial rows per clock hour. */
    public const DENIAL_HOURLY_CAP = 1000;

    private const SECRET_KEY = '/pass|token|secret|credential|api_?key|private|code|body|script|cookie|session|hash$/i';

    private const MAX_STRING = 191;

    private const MAX_JSON_BYTES = 4096;

    private ?string $requestId = null;

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function recordMutation(
        string $action,
        SecurityActor $actor,
        ?string $targetType = null,
        ?int $targetId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reasonCode = null,
        string $outcome = self::OUTCOME_SUCCEEDED,
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('A security mutation audit must be written inside the mutation transaction.');
        }

        $this->insertOrFail($this->row($action, $outcome, $actor, $targetType, $targetId, $before, $after, $reasonCode));
    }

    /**
     * @param  array<string, mixed>|null  $after
     */
    public function recordOperation(
        string $action,
        string $outcome,
        SecurityActor $actor,
        ?string $targetType = null,
        ?int $targetId = null,
        ?array $after = null,
        ?string $reasonCode = null,
        bool $durable = false,
    ): void {
        $this->insertOrFail($this->row($action, $outcome, $actor, $targetType, $targetId, null, $after, $reasonCode), $durable);
    }

    public function recordDenial(
        string $action,
        SecurityActor $actor,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $reasonCode = null,
    ): bool {
        try {
            $key = 'tncms:secdeny:'.sha1(implode('|', [$action, $actor->kind, (string) $actor->id, (string) $targetType, (string) $targetId, (string) $reasonCode]));

            if (! Cache::add($key, 1, self::DENIAL_WINDOW_SECONDS)) {
                return false;
            }

            $hourKey = 'tncms:secdeny:h:'.gmdate('YmdH');
            Cache::add($hourKey, 0, 3600);

            if ((int) Cache::increment($hourKey) > self::DENIAL_HOURLY_CAP) {
                return false;
            }

            self::insertDurably($this->row($action, self::OUTCOME_DENIED, $actor, $targetType, $targetId, null, null, $reasonCode));

            return true;
        } catch (Throwable $e) {
            Log::warning('TN CMS security denial could not be recorded.', ['action' => $action, 'error' => class_basename($e)]);

            return false;
        }
    }

    /**
     * A denial or a lifecycle
     * journal row is a separate fact from the caller's database work and
     * must survive the rollback of any caller transaction, including one whose
     * inner savepoint already released.
     *
     * The row is written now (it commits with the caller). A rollback callback is
     * attached to EVERY open transaction level, because Laravel runs no callbacks of
     * a savepoint that was already released when an outer level rolls back. A
     * shared marker records the level the row was last written at: a callback
     * rewrites the row only when that level was rolled back, so exactly one row
     * survives. The test-wrapper transaction of RefreshDatabase is not a callback
     * level ({@see \Illuminate\Foundation\Testing\DatabaseTransactionsManager}).
     *
     * @param  array<string, mixed>  $row
     */
    private static function insertDurably(array $row): void
    {
        DB::table(self::TABLE)->insert($row);

        $records = self::openTransactionRecords();

        if ($records === []) {
            return;
        }

        $state = (object) ['level' => DB::transactionLevel()];

        foreach ($records as $record) {
            $record->addCallbackForRollback(static function () use ($row, $state): void {
                $level = DB::transactionLevel();

                if ($state->level <= $level) {
                    return; // the row was not undone by this rollback
                }

                $state->level = $level;

                try {
                    DB::table(self::TABLE)->insert($row);
                } catch (Throwable $e) {
                    Log::warning('TN CMS security audit row could not be rewritten after a rollback.', ['action' => $row['action'] ?? null, 'error' => class_basename($e)]);
                }
            });
        }
    }

    /** @return list<\Illuminate\Database\DatabaseTransactionRecord> */
    private static function openTransactionRecords(): array
    {
        if (DB::transactionLevel() < 1 || ! app()->bound('db.transactions')) {
            return [];
        }

        $connection = DB::connection()->getName();

        return app('db.transactions')->callbackApplicableTransactions()
            ->filter(static fn ($record): bool => $record->connection === $connection)
            ->values()
            ->all();
    }

    /**
     * A keyed, non-reversible identifier for an e-mail address or other personal
     * value, stable for one installation.
     */
    public static function hashIdentifier(string $value): string
    {
        return hash_hmac('sha256', strtolower($value), self::key());
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>|null
     */
    public static function sanitize(?array $state): ?array
    {
        if ($state === null) {
            return null;
        }

        $clean = self::sanitizeLevel($state, 0);
        $json = json_encode($clean, JSON_UNESCAPED_SLASHES);

        if ($json === false || strlen($json) > self::MAX_JSON_BYTES) {
            return ['truncated' => true];
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function insertOrFail(array $row, bool $durable = false): void
    {
        try {
            $durable ? self::insertDurably($row) : DB::table(self::TABLE)->insert($row);
        } catch (Throwable $e) {
            throw new AuditPersistenceException('The security audit record could not be written; the operation was not completed.', 0, $e);
        }
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    private static function sanitizeLevel(array $state, int $depth): array
    {
        $out = [];

        foreach ($state as $key => $value) {
            $name = (string) $key;

            if (preg_match(self::SECRET_KEY, $name) === 1) {
                continue;
            }

            if (is_string($value) && (stripos($name, 'email') !== false || filter_var($value, FILTER_VALIDATE_EMAIL) !== false)) {
                $out[is_int($key) ? $key : $name.'_hash'] = self::hashIdentifier($value);

                continue;
            }

            $out[$key] = match (true) {
                is_array($value) => $depth >= 3 ? ['truncated' => true] : self::sanitizeLevel($value, $depth + 1),
                is_string($value) => Str::limit($value, self::MAX_STRING, ''),
                is_int($value), is_float($value), is_bool($value), $value === null => $value,
                default => get_debug_type($value),
            };
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array<string, mixed>
     */
    private function row(string $action, string $outcome, SecurityActor $actor, ?string $targetType, ?int $targetId, ?array $before, ?array $after, ?string $reasonCode): array
    {
        if ($actor->label !== null) {
            $after = ['system' => $actor->label] + ($after ?? []);
        }

        $before = self::sanitize($before);
        $after = self::sanitize($after);
        [$ip, $agent] = $this->requestFingerprint();

        return [
            'occurred_at' => now(),
            'actor_kind' => $actor->kind,
            'actor_id' => $actor->id,
            'actor_was_super' => $actor->wasSuper,
            'action' => Str::limit($action, 64, ''),
            'outcome' => $outcome,
            'target_type' => $targetType === null ? null : Str::limit($targetType, 32, ''),
            'target_id' => $targetId,
            'before_state' => $before === null ? null : json_encode($before, JSON_UNESCAPED_SLASHES),
            'after_state' => $after === null ? null : json_encode($after, JSON_UNESCAPED_SLASHES),
            'reason_code' => $reasonCode === null ? null : Str::limit($reasonCode, 64, ''),
            'request_id' => $this->requestId ??= (string) Str::uuid(),
            'ip_hash' => $ip,
            'user_agent_hash' => $agent,
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function requestFingerprint(): array
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return [null, null];
        }

        try {
            $request = request();
            $ip = $request->ip();
            $agent = (string) $request->userAgent();

            return [
                is_string($ip) && $ip !== '' ? hash_hmac('sha256', $ip, self::key()) : null,
                $agent !== '' ? hash_hmac('sha256', $agent, self::key()) : null,
            ];
        } catch (Throwable) {
            return [null, null];
        }
    }

    private static function key(): string
    {
        return 'tncms-security-audit|'.(string) config('app.key');
    }
}
