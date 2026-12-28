<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Media\Concerns\InteractsWithFrontendMedia;
use Tests\TestCase;
use TheNguyen\CMS\Database\Seeders\CmsLanguageSeeder;
use TheNguyen\CMS\Models\Content;
use TheNguyen\CMS\Models\ContentTranslation;
use TheNguyen\CMS\Models\Media;
use TheNguyen\CMS\Models\Term;

/**
 * SEC-T1: the guard hooks `cms.media.uploading`, `cms.auth.registering` and `cms.content.saving` are veto points.
 * A listener that throws refuses the operation (fail closed): nothing is written and the exception reaches the
 * caller. Every other action hook keeps the fault-isolating contract: a throwing listener is logged and the
 * operation continues.
 */
final class HookVetoContractTest extends TestCase
{
    use InteractsWithFrontendMedia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFrontendMedia();
        $this->seed(CmsLanguageSeeder::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownFrontendMedia();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ guard: cms.media.uploading

    public function test_an_uploading_listener_that_throws_refuses_the_upload(): void
    {
        $staged = $this->stagedFiles();
        $later = false;
        add_action('cms.media.uploading', static function (): void {
            throw new RuntimeException('scanner: infected file');
        });
        add_action('cms.media.uploading', static function () use (&$later): void {
            $later = true;
        }, 20);

        $this->assertRefused('scanner: infected file', fn () => app('cms.media')->upload($this->realImage('evil.jpg')));

        $this->assertSame(0, Media::query()->count(), 'no media row may be written');
        $this->assertSame([], $this->storedUploadFiles(), 'no byte may reach the public web root');
        $this->assertSame($staged, $this->stagedFiles(), 'the private staged copy is removed');
        $this->assertFalse($later, 'dispatch stops at the refusing listener');
    }

    public function test_an_uploading_validation_veto_reaches_the_caller_as_a_validation_error(): void
    {
        add_action('cms.media.uploading', static function (): void {
            throw ValidationException::withMessages(['file' => 'Rejected by the scanner.']);
        });

        try {
            app('cms.media')->upload($this->realImage('evil.jpg'));
            $this->fail('the veto must propagate');
        } catch (ValidationException $e) {
            $this->assertSame(['file' => ['Rejected by the scanner.']], $e->errors());
        }

        $this->assertSame(0, Media::query()->count());
        $this->assertSame([], $this->storedUploadFiles());
    }

    public function test_an_upload_with_an_allowing_uploading_listener_proceeds(): void
    {
        $seen = 0;
        add_action('cms.media.uploading', static function () use (&$seen): void {
            $seen++;
        });

        $media = app('cms.media')->upload($this->realImage('fine.jpg'));

        $this->assertSame(1, $seen);
        $this->assertTrue($media->exists);
        $this->assertCount(1, $this->storedUploadFiles());
    }

    // ------------------------------------------------------------------ guard: cms.auth.registering

    public function test_a_registering_listener_that_throws_refuses_the_registration(): void
    {
        add_action('cms.auth.registering', static function (): void {
            throw new RuntimeException('anti-spam: bot');
        });

        $this->assertRefused('anti-spam: bot', fn () => app('cms.frontend_auth')->register([
            'name' => 'Bot', 'email' => 'bot@example.com', 'password' => 'password123',
        ]));

        $this->assertNull(User::query()->where('email', 'bot@example.com')->first(), 'no account may be written');
    }

    public function test_a_registering_validation_veto_is_a_form_error_on_the_register_route(): void
    {
        config(['cms.auth.registration_enabled' => true]);
        add_action('cms.auth.registering', static function (): void {
            throw ValidationException::withMessages(['email' => 'Registration refused.']);
        });

        $this->from('/register')->post('/register', [
            'name' => 'Bot', 'email' => 'bot@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertRedirect('/register')->assertSessionHasErrors(['email' => 'Registration refused.']);

        $this->assertNull(User::query()->where('email', 'bot@example.com')->first());
    }

    // ------------------------------------------------------------------ guard: cms.content.saving

    public function test_a_saving_listener_that_throws_refuses_content_creation(): void
    {
        $this->actingAs($this->userWithRole('super-admin'));
        $this->refuseContentSaving();

        $this->assertRefused('moderation: refused', fn () => app('cms.content')->create([
            'type' => 'post', 'status' => 'publish', 'locale' => 'en', 'title' => 'Spam', 'content' => '<p>x</p>',
        ]));

        $this->assertSame(0, Content::query()->count(), 'the content row is rolled back');
        $this->assertSame(0, ContentTranslation::query()->count());
    }

    public function test_a_saving_listener_that_throws_refuses_a_content_update(): void
    {
        $this->actingAs($this->userWithRole('super-admin'));
        $post = $this->draftPost();
        $this->refuseContentSaving();

        $this->assertRefused('moderation: refused', fn () => app('cms.content')->update($post, [
            'locale' => 'en', 'title' => 'Defaced', 'content' => '<p>defaced</p>',
        ]));

        $this->assertSame(['Original'], ContentTranslation::query()->where('content_id', $post->id)->pluck('title')->all());
    }

    public function test_a_saving_listener_that_throws_refuses_a_status_change(): void
    {
        $this->actingAs($this->userWithRole('super-admin'));
        $post = $this->draftPost();
        $this->refuseContentSaving();

        $this->assertRefused('moderation: refused', fn () => app('cms.content')->changeStatus($post, 'publish'));

        $this->assertSame('draft', Content::query()->findOrFail($post->id)->status);
    }

    // ------------------------------------------------------------------ notification hooks stay fault-isolated

    public function test_throwing_notification_listeners_never_break_the_operation(): void
    {
        $this->actingAs($this->userWithRole('super-admin'));
        foreach (['cms.media.uploaded', 'cms.auth.registered', 'cms.content.saved', 'cms.term.saving', 'cms.term.saved'] as $hook) {
            add_action($hook, static function () use ($hook): void {
                throw new RuntimeException("listener of {$hook} crashed");
            });
        }

        $media = app('cms.media')->upload($this->realImage('fine.jpg'));
        $user = app('cms.frontend_auth')->register(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'password123']);
        $post = $this->draftPost();
        app('cms.taxonomy')->ensureCoreTaxonomies();
        $term = app('cms.taxonomy')->createTerm('category', ['name' => 'News', 'slug' => 'news', 'locale' => 'en']);

        $this->assertTrue($media->exists);
        $this->assertTrue($user->exists);
        $this->assertTrue($post->exists);
        $this->assertTrue(Term::query()->whereKey($term->id)->exists());
    }

    public function test_hook_manager_strict_dispatch_propagates_while_do_action_isolates(): void
    {
        $hooks = app('cms.hooks');
        $ran = [];
        $hooks->addAction('sect1.probe', static function () use (&$ran): void {
            $ran[] = 'first';
            throw new RuntimeException('boom');
        });
        $hooks->addAction('sect1.probe', static function () use (&$ran): void {
            $ran[] = 'second';
        }, 20);

        $hooks->doAction('sect1.probe');
        $this->assertSame(['first', 'second'], $ran, 'doAction keeps running after a failure');

        $ran = [];
        $this->assertRefused('boom', fn () => $hooks->doActionStrict('sect1.probe'));
        $this->assertSame(['first'], $ran, 'strict dispatch stops at the first failure');

        $hooks->doActionStrict('sect1.none');  // no listener: nothing to refuse
    }

    // ------------------------------------------------------------------ helpers

    private function assertRefused(string $message, \Closure $operation): void
    {
        try {
            $operation();
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }

        $this->fail('the listener exception must refuse the operation (fail closed)');
    }

    private function refuseContentSaving(): void
    {
        add_action('cms.content.saving', static function (): void {
            throw new RuntimeException('moderation: refused');
        });
    }

    private function draftPost(): Content
    {
        return app('cms.content')->create([
            'type' => 'post', 'status' => 'draft', 'locale' => 'en', 'title' => 'Original', 'content' => '<p>Body</p>',
        ])->refresh();
    }

    /** @return list<string> */
    private function stagedFiles(): array
    {
        $dir = storage_path('app'.DIRECTORY_SEPARATOR.'cms-media-staging');

        return is_dir($dir) ? array_values(array_map(static fn ($f) => $f->getFilename(), File::files($dir))) : [];
    }
}
