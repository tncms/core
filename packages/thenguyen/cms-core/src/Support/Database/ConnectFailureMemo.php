<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support\Database;

/**
 * Failed database connects of this application instance (a container singleton: one HTTP request,
 * one console command, one test). See {@see RemembersFailedConnects}. Holds only DSN hashes,
 * expiry times and the connect exception (whose message carries no credentials).
 */
final class ConnectFailureMemo
{
    /** @var array<string, array{until: float, error: \PDOException}> */
    private array $failed = [];

    public function remember(string $key, \PDOException $error, float $until): void
    {
        $this->failed[$key] = ['until' => $until, 'error' => $error];
    }

    public function active(string $key, float $now): ?\PDOException
    {
        $entry = $this->failed[$key] ?? null;

        return $entry !== null && $entry['until'] > $now ? $entry['error'] : null;
    }

    public function until(string $key, float $now): ?float
    {
        $entry = $this->failed[$key] ?? null;

        return $entry !== null && $entry['until'] > $now ? $entry['until'] : null;
    }

    public function forget(string $key): void
    {
        unset($this->failed[$key]);
    }
}
