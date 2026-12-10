<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only privileged identity preflight.
 *
 * Depends only on the Laravel DB/Schema facades, config() and CanonicalEmail, so
 * the standalone operator tool (tools/security-preflight.php) can run the SAME
 * code against an installed `.41` site BEFORE its source is replaced, and the
 * cutover migration re-runs it immediately before changing the schema. Both
 * therefore compute the same fingerprint for the same state.
 *
 * Existing `super-admin` membership is reported, never trusted: the affected
 * releases allowed unauthorized assignment, so the infrastructure operator must
 * review the listed accounts and approve the exact set by fingerprint.
 *
 * Sets (17 §2 / 24):
 *   R  role holders of `super-admin`
 *   E  legacy configured e-mails matching an account that is NOT in R (email-only)
 *   M  legacy configured e-mails without any account
 *   U  role holders with no usable password
 *   K  canonical e-mail collisions (case variants)
 *   N  accounts whose e-mail is not an ASCII identity address
 *   Z  no recoverable role holder (R \ U is empty) on a populated site
 */
final class PrivilegedIdentityPreflight
{
    public const MIGRATION_ID = 'tncms.security.identity_cutover.v1';

    public const FINGERPRINT_PREFIX = 'TNSEC1-';

    public const CONSUMED_ACTION = 'identity.approval.consumed';

    /**
     * @return array{
     *   status: string, fresh: bool, user_count: int, blocking: list<string>,
     *   role_holders: list<array{id: int, name: string, email: string, assigned_at: ?string, usable_password: bool, verified: bool}>,
     *   email_only: list<array{id: int, email: string}>, missing_configured: int,
     *   collisions: list<array{canonical: string, ids: list<int>}>, non_ascii: list<int>,
     *   consumed_approvals: int, installation: string, fingerprint: string
     * }
     */
    public function run(): array
    {
        $userCount = Schema::hasTable('users') ? (int) DB::table('users')->count() : 0;
        $roleHolders = $this->roleHolders();
        [$emailOnly, $missing] = $this->legacyEmails($roleHolders);
        $collisions = $this->collisions();
        $nonAscii = $this->nonAscii();
        $consumed = $this->consumedApprovals();
        $installation = self::installationId();

        $recoverable = array_filter($roleHolders, static fn (array $r): bool => $r['usable_password']);
        $blocking = [];

        if ($userCount > 0) {
            if ($collisions !== []) {
                $blocking[] = 'canonical_email_collision';
            }

            if ($nonAscii !== []) {
                $blocking[] = 'non_ascii_identity_email';
            }

            if ($recoverable === []) {
                $blocking[] = 'no_recoverable_super_admin';
            }
        }

        $fingerprint = self::FINGERPRINT_PREFIX.substr(hash('sha256', (string) json_encode([
            'migration' => self::MIGRATION_ID,
            'installation' => $installation,
            'consumed' => $consumed,
            'users' => $userCount,
            'holders' => array_map(static fn (array $r): array => [$r['id'], CanonicalEmail::canonical($r['email']), $r['assigned_at'], $r['state']], $roleHolders),
            'email_only' => array_map(static fn (array $e): array => [$e['id'], CanonicalEmail::canonical($e['email'])], $emailOnly),
            'missing' => $missing,
            'collisions' => $collisions,
            'non_ascii' => $nonAscii,
        ])), 0, 40);

        return [
            'status' => $userCount === 0 ? 'fresh' : ($blocking === [] ? 'ready_for_approval' : 'blocked'),
            'fresh' => $userCount === 0,
            'user_count' => $userCount,
            'blocking' => $blocking,
            'role_holders' => array_map(static function (array $r): array {
                unset($r['state']);

                return $r;
            }, $roleHolders),
            'email_only' => $emailOnly,
            'missing_configured' => $missing,
            'collisions' => $collisions,
            'non_ascii' => $nonAscii,
            'consumed_approvals' => $consumed,
            'installation' => $installation,
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * A stable, non-secret identifier of this installation derived from its
     * application key (one-way).
     */
    public static function installationId(): string
    {
        return substr(hash_hmac('sha256', 'tncms-installation-id', (string) config('app.key')), 0, 16);
    }

    /**
     * @return list<array{id: int, name: string, email: string, assigned_at: ?string, usable_password: bool, verified: bool, state: string}>
     */
    private function roleHolders(): array
    {
        if (! Schema::hasTable('cms_roles') || ! Schema::hasTable('cms_role_user') || ! Schema::hasTable('users')) {
            return [];
        }

        $rows = DB::table('cms_role_user')
            ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
            ->join('users', 'users.id', '=', 'cms_role_user.user_id')
            ->where('cms_roles.slug', 'super-admin')
            ->orderBy('users.id')
            ->get(['users.id', 'users.name', 'users.email', 'users.password', 'users.email_verified_at', 'cms_role_user.created_at as assigned_at']);

        $out = [];

        foreach ($rows as $row) {
            $password = (string) ($row->password ?? '');
            $out[] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'email' => (string) $row->email,
                'assigned_at' => $row->assigned_at === null ? null : (string) $row->assigned_at,
                'usable_password' => $password !== '' && strlen($password) >= 20,
                'verified' => $row->email_verified_at !== null,
                // Identity state: a credential or verification change after review
                // invalidates the approval (the e-mail is fingerprinted separately).
                // `updated_at` is not identity state; a
                // login writes it (frontend_last_login_at), and the web updater
                // requires the Super Admin to log in after the operator approved.
                'state' => hash('sha256', $password.'|'.(string) $row->email_verified_at),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{id: int}>  $roleHolders
     * @return array{0: list<array{id: int, email: string}>, 1: int}
     */
    private function legacyEmails(array $roleHolders): array
    {
        $configured = array_values(array_unique(array_filter(array_map(
            static fn ($e): string => strtolower(trim((string) $e)),
            (array) config('cms.super_admin_emails', []),
        ))));

        if ($configured === [] || ! Schema::hasTable('users')) {
            return [[], 0];
        }

        $holderIds = array_map(static fn (array $r): int => $r['id'], $roleHolders);
        $emailOnly = [];
        $missing = 0;

        foreach ($configured as $email) {
            $matches = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->orderBy('id')->get(['id', 'email']);

            if ($matches->isEmpty()) {
                $missing++;

                continue;
            }

            foreach ($matches as $m) {
                if (! in_array((int) $m->id, $holderIds, true)) {
                    $emailOnly[] = ['id' => (int) $m->id, 'email' => (string) $m->email];
                }
            }
        }

        return [$emailOnly, $missing];
    }

    /**
     * @return list<array{canonical: string, ids: list<int>}>
     */
    private function collisions(): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }

        $groups = DB::table('users')
            ->selectRaw('LOWER(email) as canonical, COUNT(*) as n')
            ->groupByRaw('LOWER(email)')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('canonical')
            ->get();

        $out = [];

        foreach ($groups as $g) {
            $ids = DB::table('users')->whereRaw('LOWER(email) = ?', [(string) $g->canonical])->orderBy('id')->pluck('id')->map(static fn ($i): int => (int) $i)->all();
            $out[] = ['canonical' => (string) $g->canonical, 'ids' => $ids];
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    private function nonAscii(): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }

        $ids = [];

        DB::table('users')->select(['id', 'email'])->orderBy('id')->chunk(1000, function ($rows) use (&$ids): void {
            foreach ($rows as $row) {
                if (! CanonicalEmail::isAscii((string) $row->email)) {
                    $ids[] = (int) $row->id;
                }
            }
        });

        return $ids;
    }

    private function consumedApprovals(): int
    {
        if (! Schema::hasTable('cms_security_events')) {
            return 0;
        }

        return (int) DB::table('cms_security_events')->where('action', self::CONSUMED_ACTION)->count();
    }

    /**
     * The report with e-mail addresses masked, for files the web server can write
     * and an operator downloads.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function masked(array $report): array
    {
        $mask = static function (string $email): string {
            $at = strrpos($email, '@');

            if ($at === false) {
                return '***';
            }

            return substr($email, 0, min(2, $at)).'***'.substr($email, $at);
        };

        foreach (['role_holders', 'email_only'] as $set) {
            foreach ($report[$set] ?? [] as $i => $row) {
                $report[$set][$i]['email'] = $mask((string) $row['email']);
            }
        }

        foreach ($report['collisions'] ?? [] as $i => $row) {
            $report['collisions'][$i]['canonical'] = $mask((string) $row['canonical']);
        }

        return $report;
    }
}
