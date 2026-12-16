<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Identity;

use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;
use TheNguyen\CMS\Security\SecurityActor;
use TheNguyen\CMS\Security\SecurityAudit;
use TheNguyen\CMS\Security\TrustedOrigin;

/**
 * Administrator e-mail verification: an account proves control of ITS OWN mailbox.
 *
 * Independent of the security identity cutover: it never approves a cutover, never writes an
 * approval file, never grants, keeps or removes a role, and is never a precondition of an upgrade.
 * It reuses Laravel's signed verification link ({@see AdminVerifyEmail}); the only state is
 * `users.email_verified_at`.
 *
 *  - delivery is synchronous (notifyNow), so "sent" means the transport accepted the message;
 *    `log`/`array` mailers and an untrusted APP_URL are reported as unavailable, never as sent;
 *  - send and confirm are throttled per account; a failed delivery still counts;
 *  - confirmation requires the signed link, the SAME authenticated account, and the e-mail the link
 *    was issued for (an e-mail change invalidates it); it is a single conditional UPDATE, so
 *    concurrent or repeated use verifies at most once;
 *  - audit rows (`cms_security_events`) carry outcomes and reason codes, never a link or token.
 */
final class AdminEmailVerification
{
    public const SEND_MAX = 3;

    public const SEND_DECAY_SECONDS = 600;

    public const CONFIRM_MAX = 6;

    public const ACTION_SEND = 'identity.email_verification.send';

    public const ACTION_CONFIRM = 'identity.email_verification.confirm';

    /** Transports that accept a message without delivering it. */
    private const NON_DELIVERING = ['log', 'array'];

    public function __construct(private readonly SecurityAudit $audit, private readonly TrustedOrigin $origin) {}

    /**
     * Configuration diagnostics only; never opens a connection and never sends.
     *
     * @return array{mailer: string, deliverable: bool, reason: ?string}
     */
    public function mailStatus(): array
    {
        $mailer = (string) config('mail.default', '');
        $reason = $this->mailerProblem($mailer, 0)
            ?? (trim((string) config('mail.from.address', '')) === '' ? 'sender_missing' : null);

        return ['mailer' => $mailer, 'deliverable' => $reason === null, 'reason' => $reason];
    }

    /**
     * Why a mailer cannot be trusted to deliver, or null. A failover/roundrobin mailer is deliverable
     * only when EVERY member is: a fallback to `log` would otherwise accept the message (and write the
     * link to the log) while the UI reported it as sent.
     */
    private function mailerProblem(string $mailer, int $depth): ?string
    {
        $config = $mailer === '' ? null : config('mail.mailers.'.$mailer);
        if (! \is_array($config) || $depth > 3) {
            return 'mailer_missing';
        }
        $transport = (string) ($config['transport'] ?? $mailer);

        if (\in_array($transport, self::NON_DELIVERING, true)) {
            return 'mailer_does_not_deliver';
        }
        if ($transport === 'smtp' && trim((string) ($config['host'] ?? '')) === '') {
            return 'smtp_not_configured';
        }
        if (\in_array($transport, ['failover', 'roundrobin'], true)) {
            $members = (array) ($config['mailers'] ?? []);
            if ($members === []) {
                return 'mailer_missing';
            }
            foreach ($members as $member) {
                if (($problem = $this->mailerProblem((string) $member, $depth + 1)) !== null) {
                    return $problem;
                }
            }
        }

        return null;
    }

    /**
     * Send the verification link to the account's own address.
     *
     * @return 'sent'|'already_verified'|'mail_unavailable'|'untrusted_origin'|'throttled'|'delivery_failed'|'unsupported'
     */
    public function send(Model&MustVerifyEmail $user): string
    {
        if ($user->hasVerifiedEmail()) {
            return 'already_verified';
        }

        // Reserved first: every outcome below writes an audit row, so the throttle bounds the audit volume too.
        if (! $this->reserve('tncms-admin-verify-send:'.$user->getKey(), self::SEND_MAX, self::SEND_DECAY_SECONDS)) {
            return 'throttled';
        }

        $mail = $this->mailStatus();
        if (! $mail['deliverable']) {
            $this->record(self::ACTION_SEND, SecurityAudit::OUTCOME_FAILED, $user, (string) $mail['reason']);

            return 'mail_unavailable';
        }

        // The notification guard would silently cancel the mail: never report that as sent.
        if ($this->origin->problem() !== null) {
            $this->record(self::ACTION_SEND, SecurityAudit::OUTCOME_FAILED, $user, 'untrusted_origin');

            return 'untrusted_origin';
        }

        try {
            $user->notifyNow(new AdminVerifyEmail);
        } catch (Throwable $e) {
            // Class only: a transport message can carry hosts or credentials, the call stack carries the link.
            Log::warning('Administrator verification e-mail could not be delivered.', ['error' => $e::class]);
            $this->record(self::ACTION_SEND, SecurityAudit::OUTCOME_FAILED, $user, 'delivery_failed');

            return 'delivery_failed';
        }

        $this->record(self::ACTION_SEND, SecurityAudit::OUTCOME_SUCCEEDED, $user, null);

        return 'sent';
    }

    /**
     * Confirm a link for the AUTHENTICATED account.
     *
     * @return 'verified'|'already_verified'|'invalid'|'not_owner'|'throttled'
     */
    public function confirm(Model&MustVerifyEmail $user, string $id, string $hash, bool $signatureValid): string
    {
        if (! $this->reserve('tncms-admin-verify-confirm:'.$user->getKey(), self::CONFIRM_MAX, 60)) {
            return 'throttled';
        }

        if (! $signatureValid) {
            $this->record(self::ACTION_CONFIRM, SecurityAudit::OUTCOME_FAILED, $user, 'link_invalid_or_expired');

            return 'invalid';
        }

        if ($id !== (string) $user->getKey()) {
            $this->audit->recordDenial(self::ACTION_CONFIRM, SecurityActor::user($user), 'user', ctype_digit($id) ? (int) $id : null, 'not_own_account');

            return 'not_owner';
        }

        $email = (string) $user->getEmailForVerification();
        if (! hash_equals(sha1($email), $hash)) {
            $this->record(self::ACTION_CONFIRM, SecurityAudit::OUTCOME_FAILED, $user, 'email_changed');

            return 'invalid';
        }

        if ($user->hasVerifiedEmail()) {
            return 'already_verified';
        }

        // One conditional write: only the first concurrent confirmation of THIS address succeeds. The audit
        // row commits with it; an audit failure rolls the verification back (AuditPersistenceException).
        $updated = DB::transaction(function () use ($user, $email): int {
            $n = DB::table($user->getTable())
                ->where($user->getKeyName(), $user->getKey())
                ->whereNull('email_verified_at')
                ->where('email', $email)
                ->update(['email_verified_at' => now()]);
            if ($n === 1) {
                $this->audit->recordMutation(self::ACTION_CONFIRM, SecurityActor::user($user), 'user', (int) $user->getKey(), ['verified' => false], ['verified' => true]);
            }

            return $n;
        });
        $user->refresh();

        if ($updated !== 1) {
            return $user->hasVerifiedEmail() ? 'already_verified' : 'invalid';
        }

        event(new Verified($user));

        return 'verified';
    }

    /**
     * Every account that holds the super-admin role, with its verification state. Addresses are masked.
     *
     * @return list<array{id: int, name: string, email: string, verified: bool}>
     */
    public function privilegedAccounts(): array
    {
        try {
            $rows = DB::table('cms_role_user')
                ->join('cms_roles', 'cms_roles.id', '=', 'cms_role_user.role_id')
                ->join('users', 'users.id', '=', 'cms_role_user.user_id')
                ->where('cms_roles.slug', 'super-admin')
                ->orderBy('users.id')
                ->get(['users.id', 'users.name', 'users.email', 'users.email_verified_at']);
        } catch (Throwable $e) {
            Log::warning('Super Administrator verification status could not be read.', ['error' => $e::class]);

            return [];
        }

        return $rows->map(static fn ($r): array => [
            'id' => (int) $r->id,
            'name' => (string) $r->name,
            'email' => self::mask((string) $r->email),
            'verified' => $r->email_verified_at !== null,
        ])->values()->all();
    }

    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false ? '***' : substr($email, 0, min(2, $at)).'***'.substr($email, $at);
    }

    /** Reserve one attempt atomically (same pattern as the password re-confirmation page). */
    private function reserve(string $key, int $max, int $decay): bool
    {
        try {
            return Cache::lock($key.':reserve', 10)->block(5, static function () use ($key, $max, $decay): bool {
                if (RateLimiter::tooManyAttempts($key, $max)) {
                    return false;
                }
                RateLimiter::hit($key, $decay);

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function record(string $action, string $outcome, Model $user, ?string $reason): void
    {
        try {
            $this->audit->recordOperation($action, $outcome, SecurityActor::user($user), 'user', (int) $user->getKey(), null, $reason);
        } catch (Throwable $e) {
            // The audit failure is reported, never hidden; the verification result itself stays as computed.
            Log::error('Administrator e-mail verification audit could not be written.', ['action' => $action, 'error' => $e::class]);
        }
    }
}
