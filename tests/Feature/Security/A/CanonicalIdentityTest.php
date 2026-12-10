<?php

declare(strict_types=1);

namespace Tests\Feature\Security\A;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Security\A\Concerns\SecurityIdentityFixtures;
use Tests\TestCase;
use TheNguyen\CMS\Security\Identity\CanonicalEmail;
use TheNguyen\CMS\Validation\Rules\IdentityEmail;

/**
 * Canonical e-mail identity.
 */
final class CanonicalIdentityTest extends TestCase
{
    use RefreshDatabase;
    use SecurityIdentityFixtures;

    public function test_canonicalization_contract(): void
    {
        $this->assertSame('owner@example.test', CanonicalEmail::canonical('Owner@EXAMPLE.test'));
        $this->assertTrue(CanonicalEmail::isValidIdentity('first.last+tag@xn--mller-kva.example'));
        $this->assertFalse(CanonicalEmail::isValidIdentity('müller@example.test'));
        $this->assertFalse(CanonicalEmail::isValidIdentity('owner@müller.example'));
        $this->assertFalse(CanonicalEmail::isValidIdentity(' owner@example.test'));
        $this->assertFalse(CanonicalEmail::isValidIdentity('owner@@example.test'));
        $this->assertFalse(CanonicalEmail::isValidIdentity('owner@localhost'));
        $this->assertFalse(CanonicalEmail::isValidIdentity('.owner@example.test'));
    }

    public function test_database_rejects_case_variant_insert_and_update(): void
    {
        User::factory()->create(['email' => 'Owner@Example.test']);
        $other = User::factory()->create(['email' => 'other@example.test']);

        try {
            User::factory()->create(['email' => 'owner@example.TEST']);
            $this->fail('case-variant insert accepted');
        } catch (UniqueConstraintViolationException) {
            // expected
        }

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('users')->where('id', $other->id)->update(['email' => 'OWNER@example.test']);
    }

    public function test_generated_column_tracks_the_email(): void
    {
        $user = User::factory()->create(['email' => 'Mixed@Example.test']);
        $this->assertSame('mixed@example.test', DB::table('users')->where('id', $user->id)->value('email_canonical'));

        $user->update(['email' => 'Changed@Example.test']);
        $this->assertSame('changed@example.test', DB::table('users')->where('id', $user->id)->value('email_canonical'));
    }

    public function test_identity_rule_rejects_non_ascii_and_case_variants(): void
    {
        $owner = User::factory()->create(['email' => 'Owner@Example.test']);

        $this->assertTrue(Validator::make(['e' => 'owner@example.test'], ['e' => [new IdentityEmail]])->fails());
        $this->assertFalse(Validator::make(['e' => 'owner@example.test'], ['e' => [new IdentityEmail((int) $owner->id)]])->fails());
        $this->assertTrue(Validator::make(['e' => 'müller@example.test'], ['e' => [new IdentityEmail]])->fails());
        $this->assertFalse(Validator::make(['e' => 'new@example.test'], ['e' => [new IdentityEmail]])->fails());
    }

    public function test_login_and_credential_lookup_use_the_canonical_identity(): void
    {
        $user = User::factory()->create(['email' => 'Owner@Example.test', 'password' => 'long-password-1']);

        $this->assertTrue(Auth::validate(['email' => 'owner@example.test', 'password' => 'long-password-1']));
        $this->assertSame($user->id, Auth::getProvider()->retrieveByCredentials(['email' => 'OWNER@EXAMPLE.TEST'])?->getAuthIdentifier());
        $this->assertNull(Auth::getProvider()->retrieveByCredentials(['email' => 'nobody@example.test']));
    }

    public function test_registration_rejects_a_case_variant_of_an_existing_account(): void
    {
        $this->seedRbac();
        config(['cms.auth.registration_enabled' => true]);
        User::factory()->create(['email' => 'Owner@Example.test']);

        $this->post('/register', [
            'name' => 'Twin', 'email' => 'owner@example.test',
            'password' => 'long-password-1', 'password_confirmation' => 'long-password-1',
        ]);

        $this->assertSame(1, DB::table('users')->whereRaw('LOWER(email) = ?', ['owner@example.test'])->count());
    }

    public function test_profile_email_change_rejects_a_case_variant(): void
    {
        $this->seedRbac();
        User::factory()->create(['email' => 'Owner@Example.test']);
        $user = User::factory()->create(['email' => 'me@example.test', 'password' => 'long-password-1']);
        $this->actingAs($user);

        $this->post('/account/security/email', [
            'current_password' => 'long-password-1',
            'email' => 'OWNER@example.test',
        ])->assertSessionHasErrors('email');

        $this->assertSame('me@example.test', $user->fresh()->email);
    }
}
