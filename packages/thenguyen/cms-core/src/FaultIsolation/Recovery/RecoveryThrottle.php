<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation\Recovery;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Recovery login throttling (AR-1 §4.2, R2 NF-1). There is NO hard lock anywhere:
 *
 *  (a) per source: PER_IP_ATTEMPTS per PER_IP_WINDOW_SECONDS per client IP (429 for that IP only);
 *  (b) per code: handled by the authenticator in the credential record (5 valid-selector failures
 *      disable that code only);
 *  (c) global progressive back-off, counted ONLY on failures that carried a valid selector,
 *      doubling per failure inside the window, ceiling 60 s, answered as 429 + Retry-After
 *      (the worker never sleeps).
 *
 * Counters live in the application cache (the bounded unauthenticated write named in
 * CORRECTED §7.1). Any cache failure refuses (fail closed).
 *
 * R2-2: the per-IP limit keys on Request::ip(), which is only the real client when the
 * reverse proxy / CDN is configured as trusted (TrustProxies). Behind an untrusted proxy every
 * client shares one IP and (a) becomes site-wide; the operator runbook must configure trusted
 * proxies.
 */
final class RecoveryThrottle
{
    private const IP_KEY = 'tncms:recovery:ip:';

    private const BACKOFF_KEY = 'tncms:recovery:backoff';

    /** Seconds the caller must wait, 0 when it may proceed. Throws on cache failure. */
    public function retryAfter(string $ip): int
    {
        $now = \Illuminate\Support\Carbon::now()->getTimestamp();
        $backoff = Cache::get(self::BACKOFF_KEY);

        if (is_array($backoff) && (int) ($backoff['until'] ?? 0) > $now) {
            return (int) $backoff['until'] - $now;
        }

        $ipState = Cache::get(self::IP_KEY.sha1($ip));

        if (is_array($ipState) && (int) ($ipState['count'] ?? 0) >= RecoveryPolicy::PER_IP_ATTEMPTS && (int) ($ipState['reset'] ?? 0) > $now) {
            return (int) $ipState['reset'] - $now;
        }

        return 0;
    }

    /**
     * Admit one attempt from $ip: returns the seconds to wait (nothing counted), or 0 after
     * counting the attempt. The per-IP limit check and the increment happen inside ONE lock, so
     * parallel requests can never exceed the limit (review S-4 follow-up). Throws on store failure.
     */
    public function admit(string $ip): int
    {
        $wait = 0;

        $this->atomically(self::IP_KEY.sha1($ip), function () use ($ip, &$wait): void {
            $wait = $this->retryAfter($ip);

            if ($wait === 0) {
                $this->hitIpLocked($ip);
            }
        });

        return $wait;
    }

    /** Count one attempt from $ip (every attempt, success or not). Atomic across processes (review S-4). */
    public function hitIp(string $ip): void
    {
        $this->atomically(self::IP_KEY.sha1($ip), fn () => $this->hitIpLocked($ip));
    }

    /**
     * Run a read-modify-write of a throttle counter under the cache store's atomic lock, so parallel
     * requests cannot exceed a limit. A lock that cannot be obtained fails closed (throws).
     */
    private function atomically(string $key, \Closure $run): void
    {
        Cache::lock($key.':lock', 10)->block(5, $run);
    }

    private function hitIpLocked(string $ip): void
    {
        $now = \Illuminate\Support\Carbon::now()->getTimestamp();
        $key = self::IP_KEY.sha1($ip);
        $state = Cache::get($key);

        if (! is_array($state) || (int) ($state['reset'] ?? 0) <= $now) {
            $state = ['count' => 0, 'reset' => $now + RecoveryPolicy::PER_IP_WINDOW_SECONDS];
        }

        $state['count'] = (int) $state['count'] + 1;

        if (! Cache::put($key, $state, RecoveryPolicy::PER_IP_WINDOW_SECONDS)) {
            throw new \RuntimeException('recovery throttle store unavailable');
        }
    }

    /** A failure that carried a valid selector: extend the global back-off (≤ ceiling). Atomic. */
    public function validSelectorFailure(): void
    {
        $this->atomically(self::BACKOFF_KEY, fn () => $this->validSelectorFailureLocked());
    }

    private function validSelectorFailureLocked(): void
    {
        $now = \Illuminate\Support\Carbon::now()->getTimestamp();
        $state = Cache::get(self::BACKOFF_KEY);

        if (! is_array($state) || (int) ($state['window_end'] ?? 0) <= $now) {
            $state = ['count' => 0, 'window_end' => $now + RecoveryPolicy::BACKOFF_WINDOW_SECONDS, 'until' => 0];
        }

        $state['count'] = (int) $state['count'] + 1;
        $state['until'] = $now + min(RecoveryPolicy::BACKOFF_CEILING_SECONDS, 2 ** min(16, $state['count'] - 1));

        if (! Cache::put(self::BACKOFF_KEY, $state, RecoveryPolicy::BACKOFF_WINDOW_SECONDS)) {
            throw new \RuntimeException('recovery throttle store unavailable');
        }
    }

    /** The current global delay in seconds (diagnostics/tests). */
    public function globalDelay(): int
    {
        try {
            $state = Cache::get(self::BACKOFF_KEY);

            return is_array($state) ? max(0, (int) ($state['until'] ?? 0) - \Illuminate\Support\Carbon::now()->getTimestamp()) : 0;
        } catch (Throwable) {
            return 0;
        }
    }
}
