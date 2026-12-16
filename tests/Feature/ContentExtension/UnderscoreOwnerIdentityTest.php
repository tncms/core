<?php

declare(strict_types=1);

namespace Tests\Feature\ContentExtension;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ContentExtension\Concerns\ContentExtensionFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Content\Extension\ContentOwnershipRegistry;
use TheNguyen\CMS\Content\Extension\LegacyOwnershipReconciler;

/**
 * Extension identity: the operator ownership command and the legacy reconciler accept every
 * installer-valid slug, underscores included. The owner is the exact slug: `cx_under` and `cx-under` stay two
 * owners, and nothing moves between them by normalization.
 */
final class UnderscoreOwnerIdentityTest extends TestCase
{
    use ContentExtensionFixtures;
    use RefreshDatabase;

    private const OP = ['--actor' => \Tests\Support\ContentFixtures::OWNER_ACTOR_EMAIL, '--reason' => 'identity test'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCxLanguages();
        $this->useCxPlugins('cx_under', 'cx-other');
        // The hyphen twin is installed without PHP, so it may coexist.
        File::ensureDirectoryExists($this->cxRoot().'/cx-under');
        File::put($this->cxRoot().'/cx-under/plugin.json', (string) json_encode(['name' => 'twin', 'slug' => 'cx-under', 'version' => '1.0.0', 'author' => 'Test']));
        app('cms.extension')->flushRegistry();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cxRoot().'/cx-under');
        parent::tearDown();
    }

    private function registry(): ContentOwnershipRegistry
    {
        return app('cms.content_ownership');
    }

    public function test_an_operator_assigns_content_to_an_underscore_plugin_and_its_twin_stays_distinct(): void
    {
        $post = $this->corePost('Owned By Underscore');

        $this->artisan('cms:content-owner', ['action' => 'assign', 'content' => $post->id, 'owner' => 'cx_under', '--fallback' => 'core_render'] + self::OP)
            ->assertSuccessful();
        $this->assertSame('cx_under', $this->registry()->ownershipOf($post->id)->owner, 'the exact slug, never folded');
        $this->assertSame('cx_under', DB::table('cms_contents')->where('id', $post->id)->value('managed_by'));

        // The twin is another owner: moving to it needs the explicit current owner, like any transfer.
        $this->artisan('cms:content-owner', ['action' => 'assign', 'content' => $post->id, 'owner' => 'cx-under', '--fallback' => 'hide_404'] + self::OP)
            ->expectsOutputToContain('ownership_changed')->assertFailed();
        $this->assertSame('cx_under', $this->registry()->ownershipOf($post->id)->owner);

        $this->artisan('cms:content-owner', ['action' => 'release', 'content' => $post->id, '--from' => 'cx-under'] + self::OP)->assertFailed();
        $this->assertSame('cx_under', $this->registry()->ownershipOf($post->id)->owner, 'the twin cannot release it');
    }

    public function test_an_unknown_or_malformed_owner_is_still_refused(): void
    {
        $post = $this->corePost('Not Assigned');

        foreach (['cx_missing', 'CX_UNDER', '../cx_under', 'cx under', str_repeat('a', 65)] as $owner) {
            $this->artisan('cms:content-owner', ['action' => 'assign', 'content' => $post->id, 'owner' => $owner, '--fallback' => 'core_render'] + self::OP)
                ->assertFailed();
        }
        $this->assertNull($this->registry()->ownershipOf($post->id));
    }

    public function test_the_legacy_reconciler_maps_an_underscore_owner_and_keeps_twins_apart(): void
    {
        Schema::create(LegacyOwnershipReconciler::LEGACY_TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('content_id')->primary();
            $table->string('owner', 64)->index();
            $table->string('fallback_policy', 32);
            $table->string('availability', 32)->default('available');
            $table->unsignedInteger('retry_after')->nullable();
            $table->boolean('operator_assigned')->default(false);
            $table->timestamps();
        });
        $under = $this->corePost('Legacy Underscore');
        $twin = $this->corePost('Legacy Twin');
        $bad = $this->corePost('Legacy Bad');
        foreach ([[$under->id, 'cx_under'], [$twin->id, 'cx-under'], [$bad->id, 'cx/under']] as [$id, $owner]) {
            DB::table(LegacyOwnershipReconciler::LEGACY_TABLE)->insert([
                'content_id' => $id, 'owner' => $owner, 'fallback_policy' => 'hide_404', 'availability' => 'available',
                'retry_after' => null, 'operator_assigned' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $plan = (new LegacyOwnershipReconciler)->plan();

        $this->assertSame(3, $plan['legacy_rows']);
        $this->assertSame(2, $plan['to_adopt'], 'both exact identities are adoptable');
        $this->assertSame([[$bad->id, 'invalid_owner']], array_map(static fn (array $c): array => [$c['content_id'], $c['reason']], $plan['conflicts']));

        // Applying refuses while any conflict remains, and changes nothing (existing contract).
        $this->artisan('cms:content-ownership:reconcile', ['--apply' => true])->assertFailed();
        $this->assertNull($under->refresh()->managed_by);

        DB::table(LegacyOwnershipReconciler::LEGACY_TABLE)->where('content_id', $bad->id)->delete();
        $this->artisan('cms:content-ownership:reconcile', ['--apply' => true])->assertSuccessful();
        $this->assertSame('cx_under', $under->refresh()->managed_by);
        $this->assertSame('cx-under', $twin->refresh()->managed_by, 'each row keeps its own exact owner');
    }
}
