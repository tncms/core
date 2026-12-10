<?php

declare(strict_types=1);

namespace Tests\Unit\PackageTrust;

use PHPUnit\Framework\TestCase;
use Tests\Support\PackageTrust\BuildsTrustPackages;
use Tests\Support\PackageTrust\VectorSigner;
use TheNguyen\CMS\PackageTrust\PackageIdentity;
use TheNguyen\CMS\PackageTrust\PackageTrustVerifier;
use TheNguyen\CMS\PackageTrust\TrustClassification as C;
use TheNguyen\CMS\PackageTrust\TrustContext;
use TheNguyen\CMS\PackageTrust\TrustException;
use TheNguyen\CMS\PackageTrust\TrustStateStore;

/**
 * Package trust rollback floors (root / revocations / feed), cumulative revocations,
 * trusted_now = max(clock, last verified time), the expiry-vs-validity split and
 * the persisted file store.
 */
final class TrustStateFloorsAndFreshnessTest extends TestCase
{
    use BuildsTrustPackages;

    protected function tearDown(): void
    {
        $this->removeTrustTmp();
    }

    public function test_root_rollback_and_equivocation_are_refused(): void
    {
        $doc = MarketplaceR6VectorInteropTest::doc();
        $this->assertSame('rollback_detected', $this->reason(fn () => MarketplaceR6VectorInteropTest::stateAt(3)->withRoot($doc['roots']['2'])));
        $same = MarketplaceR6VectorInteropTest::stateAt(3);
        $this->assertSame($same, $same->withRoot($doc['roots']['3']), 'An identical root step is a no-op.');
    }

    public function test_revocations_are_cumulative_and_floor_checked(): void
    {
        $s = MarketplaceR6VectorInteropTest::stateAt(2);
        $pkg2 = ['kind' => 'key', 'kid' => VectorSigner::kid('pkg-2'), 'revoked_at' => '2026-11-17T00:00:00Z', 'reason' => 'TEST'];
        $s = $s->withRevocations($this->revocations(2, [$pkg2]));
        // a NEWER document that omits the entry does not resurrect pkg-2
        $s = $s->withRevocations($this->revocations(3, []));
        $this->assertTrue($s->isRevoked($s->findKey(VectorSigner::kid('pkg-2'))));
        $this->assertSame(3, $s->revocationsSequence());
        $this->assertSame('rollback_detected', $this->reason(fn () => $s->withRevocations($this->revocations(1, []))));
        $this->assertSame('rollback_detected', $this->reason(fn () => $s->withRevocations($this->revocations(3, [$pkg2]))), 'equal sequence, different bytes');
        $this->assertSame('wrong_role', $this->reason(fn () => $s->withRevocations(VectorSigner::envelope($this->revocations(4, [])['signed'], 'pkg'))));
    }

    public function test_feed_is_release_signed_and_floor_checked(): void
    {
        $s = MarketplaceR6VectorInteropTest::stateAt(2);
        $s = $s->withFeed($b5 = $this->feed(5), VectorSigner::feedHeader('release', $b5));
        $this->assertSame(5, $s->feedSequence());
        $this->assertSame('rollback_detected', $this->reason(fn () => $s->withFeed($b4 = $this->feed(4), VectorSigner::feedHeader('release', $b4))));
        $this->assertSame('rollback_detected', $this->reason(fn () => $s->withFeed($x = $this->feed(5, '2026-11-26T00:00:00Z'), VectorSigner::feedHeader('release', $x))));
        $this->assertSame('malformed_document', $this->reason(fn () => $s->withFeed($u = '{"schema":"tncms.update/v1"}', VectorSigner::feedHeader('release', $u))));
        $this->assertSame('wrong_role', $this->reason(fn () => $s->withFeed($b6 = $this->feed(6), VectorSigner::feedHeader('pkg', $b6))));
        $this->assertSame('signature_invalid', $this->reason(fn () => $s->withFeed($this->feed(6), VectorSigner::feedHeader('release', $this->feed(7)))));
    }

    public function test_expired_metadata_warns_and_blocks_automation_but_never_invalidates_a_signature(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $sidecar = VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0'));
        $s = MarketplaceR6VectorInteropTest::stateAt(2);
        $late = new PackageTrustVerifier(clock: static fn (): int => (int) strtotime('2027-12-01T00:00:00Z')); // root expired 2027-11-16
        $r = $late->verify($zip, $sidecar, $s, TrustContext::nonProduction(true));
        $this->assertSame(C::TrustedTest, $r->classification);
        $this->assertContains('trust_metadata_expired', $r->warnings);
        $this->assertContains('revocations_stale', $r->warnings);
        $this->assertContains('stale_metadata', $r->warnings, 'remote without a fresh feed');
        $this->assertFalse($r->automaticUpdateAllowed);
    }

    public function test_remote_freshness_and_downgrade_are_reported_separately_from_trust(): void
    {
        $zip = $this->pluginZip('tn-sample', '1.0.0');
        $sidecar = VectorSigner::sidecar('pkg', $this->fieldsFor($zip, 'plugin', 'tn-sample', '1.0.0'));
        $s = MarketplaceR6VectorInteropTest::stateAt(2)->withFeed($b = $this->feed(5), VectorSigner::feedHeader('release', $b))
            ->withRevocations($this->revocations(1, []));
        $v = new PackageTrustVerifier(clock: static fn (): int => (int) strtotime('2026-11-18T00:00:00Z'));
        $fresh = $v->verify($zip, $sidecar, $s, TrustContext::nonProduction(true), new PackageIdentity('plugin', 'tn-sample', '1.0.0', 'stable'), '0.9.0');
        $this->assertSame([], $fresh->warnings);
        $this->assertFalse($fresh->automaticUpdateAllowed, 'TRUSTED_TEST is never eligible for automatic update.');
        $down = $v->verify($zip, $sidecar, $s, TrustContext::nonProduction(true), null, '1.0.0');
        $this->assertSame(C::TrustedTest, $down->classification);
        $this->assertSame(['downgrade_refused', 'remote_binding_missing'], $down->warnings);
        $stale = (new PackageTrustVerifier(clock: static fn (): int => (int) strtotime('2026-11-24T00:00:00Z')))->verify($zip, $sidecar, $s, TrustContext::nonProduction(true));
        $this->assertSame(['stale_metadata', 'remote_binding_missing'], $stale->warnings, 'feed expires_at 2026-11-23');
        $manual = $v->verify($zip, $sidecar, $s, TrustContext::nonProduction());
        $this->assertSame([], $manual->warnings, 'manual context ignores the feed');
    }

    public function test_trusted_now_never_moves_backwards_with_the_clock(): void
    {
        $s = MarketplaceR6VectorInteropTest::stateAt(3);
        $this->assertSame((int) strtotime('2026-11-17T00:00:00Z'), $s->lastVerifiedAt(), 'root 3 issued_at');
        $s = $s->withFeed($b = $this->feed(5, '2026-11-23T00:00:00Z', '2026-11-20T00:00:00Z'), VectorSigner::feedHeader('release', $b));
        $this->assertSame((int) strtotime('2026-11-20T00:00:00Z'), $s->lastVerifiedAt());
        $this->assertSame($s->lastVerifiedAt(), $s->withLastVerifiedAt(0)->lastVerifiedAt());
    }

    public function test_store_persists_floors_and_reverifies_from_the_pinned_bootstrap(): void
    {
        $doc = MarketplaceR6VectorInteropTest::doc();
        $store = new TrustStateStore($this->tmpDir().'/store');
        $fresh = $store->load($doc['bootstrap']);
        $this->assertSame(1, $fresh->rootSequence());
        $s = MarketplaceR6VectorInteropTest::stateAt(3)->withRevocations($this->revocations(2, []))
            ->withFeed($b = $this->feed(5, '2026-12-02T00:00:00Z', '2026-12-01T00:00:00Z'), VectorSigner::feedHeader('release', $b));
        $store->save($s);
        $loaded = $store->load($doc['bootstrap']);
        $this->assertSame([3, 2, 5], [$loaded->rootSequence(), $loaded->revocationsSequence(), $loaded->feedSequence()]);
        $this->assertSame((int) strtotime('2026-12-01T00:00:00Z'), $loaded->lastVerifiedAt(), 'clock-rollback floor is rebuilt from verified documents');
        // never lower a persisted floor
        $this->assertSame('rollback_detected', $this->reason(fn () => $store->save(MarketplaceR6VectorInteropTest::stateAt(2))));
        $this->assertSame(3, $store->load($doc['bootstrap'])->rootSequence());
        $this->assertStringNotContainsString('secret', (string) file_get_contents($store->file()));
    }

    public function test_store_fails_closed_on_tampering_and_on_a_conflicting_pinned_bootstrap(): void
    {
        $doc = MarketplaceR6VectorInteropTest::doc();
        $store = new TrustStateStore($this->tmpDir().'/store');
        $store->save(MarketplaceR6VectorInteropTest::stateAt(3));
        $data = json_decode((string) file_get_contents($store->file()), true);
        $data['documents']['log'][0]['document']['signed']['delegations'] = [];
        file_put_contents($store->file(), json_encode($data));
        $this->assertSame('trust_store_unavailable', $this->reason(fn () => $store->load($doc['bootstrap'])));
        file_put_contents($store->file(), '{not json');
        $this->assertSame('trust_store_unavailable', $this->reason(fn () => $store->load($doc['bootstrap'])));

        $other = $this->tmpDir().'/other';
        $s2 = new TrustStateStore($other);
        $s2->save(MarketplaceR6VectorInteropTest::stateAt(3));
        $interop = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/PackageTrust/interop-r1/bootstrap.json'), true);
        $this->assertSame('trust_store_unavailable', $this->reason(fn () => $s2->load($interop)), 'a conflicting pinned bootstrap fails closed (RB-9 needs an explicit reset)');
    }

    private function reason(callable $f): string
    {
        try {
            $f();
        } catch (TrustException $e) {
            return $e->reason;
        }

        return 'accepted';
    }

    private function revocations(int $sequence, array $entries): array
    {
        return VectorSigner::envelope(['schema' => 'tncms.trust.revocations/v1', 'issuer' => 'tncms', 'environment' => 'test', 'sequence' => $sequence,
            'issued_at' => '2026-11-17T00:00:00Z', 'expires_at' => '2026-12-17T00:00:00Z', 'entries' => $entries], 'release');
    }

    private function feed(int $sequence, string $expires = '2026-11-23T00:00:00Z', string $generated = '2026-11-16T00:00:00Z'): string
    {
        return json_encode(['channels' => ['stable' => ['version' => '1.0.0-beta.7.1.41']], 'expires_at' => $expires, 'generated_at' => $generated,
            'product' => 'TNCMS Core', 'publisher' => 'tncms', 'schema' => 'tncms.update/v1', 'sequence' => $sequence], JSON_UNESCAPED_SLASHES);
    }
}
