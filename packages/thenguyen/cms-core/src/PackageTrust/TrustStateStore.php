<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

use TheNguyen\CMS\Upgrade\DurableFile;

/**
 * Persisted C-3 trust store (ADR-TRUST-1 D12 floors). File-based on purpose:
 * no database table, no migration.
 *
 * File: <storage>/app/private/cms-trust/trust-state.json, holding ONLY public
 * signed documents: the bootstrap it was built from, an ordered log of accepted
 * root steps / revocations / feeds and, after a bootstrap change, an archive of
 * the superseded documents. Nothing in it is secret, and nothing in it is
 * trusted as such: every load re-verifies it.
 *
 * load($pinned):
 *   1. replays the stored log from the STORED bootstrap, each document against
 *      the root current when it was accepted (archives first, recursively);
 *   2. reconciles with the bootstrap Core pins now:
 *      - same bootstrap → the replayed state;
 *      - pinned sequence ≤ stored tip → the pinned root must be byte-identical
 *        to the stored chain at that sequence, and the newer stored state (with
 *        its higher floors) is kept, so an older Core cannot roll floors back;
 *      - pinned sequence > stored tip → start from the pinned bootstrap and
 *        carry the narrow-only data (revocations, yanks, floors) forward;
 *      - otherwise (conflicting roots) → trust_store_unavailable; an emergency
 *        re-root (RB-9) needs an explicit operator reset of this file.
 *   Any corruption or failure is trust_store_unavailable (fail closed).
 * save(): refuses to lower the root / revocations / feed floors.
 */
final class TrustStateStore
{
    private const SCHEMA = 'tncms.core.trust-state/v1';

    private const MAX_ARCHIVE_DEPTH = 16;

    private readonly string $dir;

    public function __construct(?string $storageRoot = null)
    {
        $this->dir = rtrim($storageRoot ?? (\function_exists('storage_path') ? storage_path('app/private/cms-trust') : getcwd().'/storage/app/private/cms-trust'), '/\\');
    }

    public function file(): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.'trust-state.json';
    }

    public function load(array $pinnedBootstrap): TrustState
    {
        try {
            $pinned = TrustState::fromBootstrap($pinnedBootstrap);
            if (! is_file($this->file())) {
                return $pinned;
            }
            $data = json_decode((string) file_get_contents($this->file()), true, 512);
            if (! is_array($data) || ($data['schema'] ?? null) !== self::SCHEMA || ! is_array($data['documents'] ?? null)) {
                throw new TrustException('trust_store_unavailable', 'The stored trust state is corrupt.');
            }
            [$stored, $roots] = $this->replay($data['documents'], 0);
            if (Tncj1::encode($data['documents']['bootstrap']) === Tncj1::encode($pinnedBootstrap)) {
                return $stored;
            }
            $p = $pinned->rootSequence();
            if ($p <= $stored->rootSequence()) {
                if (($roots[$p] ?? null) !== Tncj1::encode($pinned->root())) {
                    throw new TrustException('trust_store_unavailable', 'The stored trust chain conflicts with the pinned bootstrap.');
                }

                return $stored;
            }

            return $pinned->withCarriedFrom($stored, $data['documents']);
        } catch (TrustException $e) {
            throw $e->reason === 'trust_store_unavailable' ? $e : new TrustException('trust_store_unavailable', 'The stored trust state no longer verifies.');
        } catch (\Throwable) {
            throw new TrustException('trust_store_unavailable', 'The stored trust state could not be read.');
        }
    }

    public function save(TrustState $state): void
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new TrustException('trust_store_unavailable', 'The trust state directory could not be created.');
        }
        $lock = @fopen($this->dir.DIRECTORY_SEPARATOR.'trust-state.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new TrustException('trust_store_unavailable', 'The trust state could not be locked.');
        }
        try {
            $documents = $state->documents();
            if (is_file($this->file())) {
                $this->assertNotLower($this->load($documents['bootstrap']), $state);
            }
            $body = json_encode([
                'schema' => self::SCHEMA,
                'root_sequence' => $state->rootSequence(),
                'revocations_sequence' => $state->revocationsSequence(),
                'feed_sequence' => $state->feedSequence(),
                'documents' => $documents,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            DurableFile::replace($this->file(), $body, 'trust state');
        } catch (TrustException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new TrustException('trust_store_unavailable', 'The trust state could not be written.');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Re-verify one stored document set from its own bootstrap.
     *
     * @return array{0: TrustState, 1: array<int, string>} state and TNCJ-1 root payload per sequence
     */
    private function replay(mixed $docs, int $depth): array
    {
        if ($depth > self::MAX_ARCHIVE_DEPTH || ! is_array($docs) || ! is_array($docs['bootstrap'] ?? null)
            || ! is_array($docs['log'] ?? null) || ! array_is_list($docs['log'])) {
            throw new TrustException('trust_store_unavailable', 'The stored trust state is corrupt.');
        }
        $state = TrustState::fromBootstrap($docs['bootstrap']);
        $roots = [];
        if (array_key_exists('archive', $docs)) {
            [$old, $roots] = $this->replay($docs['archive'], $depth + 1);
            $state = $state->withCarriedFrom($old, $docs['archive']);
        }
        $roots[$state->rootSequence()] = Tncj1::encode($state->root());
        foreach ($docs['log'] as $entry) {
            $doc = is_array($entry) ? ($entry['document'] ?? null) : null;
            $state = match (is_array($entry) ? ($entry['kind'] ?? null) : null) {
                'root' => $state->withRoot($doc),
                'revocations' => $state->withRevocations($doc),
                'feed' => is_array($doc) && is_string($doc['body'] ?? null) && is_string($doc['header'] ?? null)
                    ? $state->withFeed($doc['body'], $doc['header'])
                    : throw new TrustException('trust_store_unavailable', 'A stored feed entry is corrupt.'),
                default => throw new TrustException('trust_store_unavailable', 'Unknown stored trust entry.'),
            };
            $roots[$state->rootSequence()] = Tncj1::encode($state->root());
        }

        return [$state, $roots];
    }

    private function assertNotLower(TrustState $stored, TrustState $next): void
    {
        if ($next->rootSequence() < $stored->rootSequence() || $next->revocationsSequence() < $stored->revocationsSequence()
            || ($stored->feedSequence() !== null && ($next->feedSequence() ?? 0) < $stored->feedSequence())) {
            throw new TrustException('rollback_detected', 'Refusing to replace the trust state with older metadata.');
        }
    }
}
