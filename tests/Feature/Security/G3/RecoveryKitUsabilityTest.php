<?php

declare(strict_types=1);

namespace Tests\Feature\Security\G3;

use Tests\Feature\FaultIsolation\Concerns\RecoveryHarness;
use Tests\TestCase;
use TheNguyen\CMS\FaultIsolation\Recovery\RecoveryCredentials;
use TheNguyen\CMS\Security\SecurityRevision;

/**
 * P09 G3 WP-A4, P07-NEW-008: the admin "valid recovery kit" check must agree with what recovery login accepts
 * (RecoveryAuthenticator: not consumed, not disabled, issuer revision current). A kit whose remaining codes were all
 * disabled after failed attempts, or voided by a revision bump earlier in the same request, is not usable.
 */
final class RecoveryKitUsabilityTest extends TestCase
{
    use RecoveryHarness;

    protected function setUp(): void
    {
        $this->startRecoveryHarness();
        parent::setUp();
        $this->migrateFresh();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->stopRecoveryHarness();
        }
    }

    public function test_a_kit_whose_codes_are_all_disabled_is_not_usable(): void
    {
        $owner = $this->superAdmin();
        $this->kitFor($owner);
        $credentials = app(RecoveryCredentials::class);
        $this->assertTrue($credentials->hasUsableKit($owner), 'control: a fresh kit is usable');

        $state = $credentials->read();
        foreach (array_keys($state['issuers'][(string) $owner->getKey()]['codes']) as $i) {
            $state['issuers'][(string) $owner->getKey()]['codes'][$i]['disabled_at'] = time();
        }
        $credentials->write($state);

        $this->assertFalse($credentials->hasUsableKit($owner), 'recovery login refuses disabled codes, so the kit is not usable');
        $this->assertNotNull($credentials->adminNotice($owner), 'the admin is told to issue a new kit');
    }

    public function test_a_revision_bump_earlier_in_the_same_request_voids_the_kit_at_once(): void
    {
        $owner = $this->superAdmin();
        $this->kitFor($owner);
        $credentials = app(RecoveryCredentials::class);
        $this->assertTrue($credentials->hasUsableKit($owner));

        SecurityRevision::bump((int) $owner->getKey()); // e.g. a password change earlier in this request; $owner is not refreshed

        $this->assertFalse($credentials->hasUsableKit($owner), 'the stale in-memory revision must not keep the kit usable');
    }
}
