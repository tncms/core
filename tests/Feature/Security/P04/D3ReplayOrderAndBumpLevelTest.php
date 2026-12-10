<?php

declare(strict_types=1);

namespace Tests\Feature\Security\P04;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\B\Concerns\DelegationFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SystemContext;

/**
 * Re-derivation of the two follow-up residuals recorded only by name.
 * Measured on the candidate, not inferred:
 *  - "theoretical bump() at level 0": every Core path that calls SecurityRevision::bump() runs it
 *    inside a transaction (level >= 1 above the test wrapper), where its UPDATE and re-read happen
 *    under the row lock;
 *  - "split-level replay order": durable audit rows rewritten after mixed savepoint rollbacks end in
 *    the order they were written.
 */
final class D3ReplayOrderAndBumpLevelTest extends TestCase
{
    use DelegationFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    /** @return list<int> transaction levels (minus the test wrapper) at each revision bump UPDATE */
    private function bumpLevels(\Closure $run): array
    {
        $base = DB::transactionLevel();
        $levels = [];
        DB::listen(static function (QueryExecuted $q) use (&$levels, $base): void {
            $sql = strtolower($q->sql);
            if (str_starts_with(ltrim($sql), 'update') && str_contains($sql, 'security_revision') && str_contains($sql, '+ 1') && str_contains($sql, 'remember_token')) {
                $levels[] = $q->connection->transactionLevel() - $base;
            }
        });
        $run();

        return $levels;
    }

    public function test_every_core_bump_path_runs_inside_a_transaction(): void
    {
        $owner = $this->userWithRole('super-admin');
        $this->reauth($owner);
        $target = $this->userWithRole('editor');
        $role = $this->customRole('p04-d3', ['media.view_own']);
        $ctx = SystemContext::console('p04-d3');

        $paths = [
            'grantSuperAdmin' => fn () => $this->identities()->grantSuperAdmin($target->fresh(), $ctx),
            'revokeSuperAdmin' => fn () => $this->identities()->revokeSuperAdmin($target->fresh(), $ctx),
            'syncRoles' => fn () => $this->identities()->syncRoles($target->fresh(), [(int) $role->getKey()], $owner),
            'role definition update (holders)' => fn () => app(\TheNguyen\CMS\Security\Rbac\RoleDefinitionService::class)->update($role->fresh(), [], ['media.view_own', 'media.upload_own'], false, $owner),
        ];

        foreach ($paths as $name => $run) {
            $levels = $this->bumpLevels($run);
            $this->assertNotSame([], $levels, "{$name}: bumped");
            $this->assertGreaterThanOrEqual(1, min($levels), "{$name}: bump() inside a transaction");
        }
    }

    public function test_durable_rows_keep_their_write_order_after_split_level_rollbacks(): void
    {
        $audit = app('cms.security_audit');
        $actor = SecurityActor::system(SystemContext::console('p04-d3'));
        $write = static fn (string $n) => $audit->recordDenial('p04.d3.'.$n, $actor, 'setting', null, 'r');

        try {
            DB::transaction(function () use ($write): void {
                $write('a');                                        // level 1
                DB::transaction(static fn () => $write('b'));       // level 2, savepoint released
                try {
                    DB::transaction(static function () use ($write): void {
                        $write('c');                                // level 2, rolled back alone
                        throw new \RuntimeException('inner');
                    });
                } catch (\RuntimeException) {
                }
                $write('d');                                        // level 1
                throw new \RuntimeException('outer');               // everything rolls back
            });
        } catch (\RuntimeException) {
        }

        $rows = DB::table('cms_security_events')->where('action', 'like', 'p04.d3.%')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['p04.d3.a', 'p04.d3.b', 'p04.d3.c', 'p04.d3.d'], $rows, 'exactly one row each, in write order');
    }
}
