<?php

namespace Tests\Feature\Actions\Fortify;

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;
use Tests\TestCase;

class SuperUserGrantTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_does_not_grant_privileges_for_an_email_in_legacy_configuration(): void
    {
        if (! Features::enabled(Features::registration())) {
            $this->markTestSkipped('Registration support is not enabled.');
        }

        config([
            'auth.super_users' => ['admin@example.com'],
            'auth.super_user_ids' => [],
        ]);
        $requestedId = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        $this->post('/register', [
            'name' => 'Admin Candidate',
            'email' => 'admin@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terms' => Jetstream::hasTermsAndPrivacyPolicyFeature(),
            'id' => $requestedId,
            'is_super_user' => true,
        ])->assertRedirect();

        $user = User::where('email', 'admin@example.com')->firstOrFail();

        $this->assertNotSame(strtolower($requestedId), $user->id);
        $this->assertFalse($user->isSuperUser());
    }

    public function test_profile_email_change_cannot_set_or_remove_the_grant_and_keeps_reverification(): void
    {
        $this->app['config']->set('fortify.features', [Features::emailVerification()]);
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'email_verified_at' => now(),
        ]);
        config(['auth.super_user_ids' => [$user->id]]);

        $action = new UpdateUserProfileInformation;
        $action->update($user, [
            'name' => $user->name,
            'email' => 'new-admin@example.com',
            'id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
            'is_super_user' => '0',
        ]);

        $updatedUser = User::query()->findOrFail($user->id);

        $this->assertTrue($updatedUser->isSuperUser());
        $this->assertSame($user->id, $updatedUser->id);
        $this->assertSame('new-admin@example.com', $updatedUser->email);
        $this->assertNull($updatedUser->email_verified_at);
        Notification::assertSentTo($updatedUser, VerifyEmail::class);
    }

    public function test_profile_update_does_not_grant_privileges_from_the_request(): void
    {
        $user = User::factory()->create([
            'email' => 'ordinary@example.com',
        ]);
        config(['auth.super_user_ids' => []]);

        (new UpdateUserProfileInformation)->update($user, [
            'name' => 'Updated Name',
            'email' => 'ordinary@example.com',
            'is_super_user' => '1',
        ]);

        $updatedUser = User::query()->findOrFail($user->id);

        $this->assertFalse($updatedUser->isSuperUser());
    }

    public function test_configuration_accepts_only_normalized_ulid_ids_and_can_revoke_access(): void
    {
        $user = User::factory()->create();

        config(['auth.super_user_ids' => ['', 'not-a-ulid', 42]]);
        $this->assertFalse($user->isSuperUser());

        config(['auth.super_user_ids' => ['  '.strtoupper($user->id).'  ', 'not-a-ulid']]);
        $this->assertTrue($user->isSuperUser());

        config(['auth.super_user_ids' => []]);
        $this->assertFalse($user->isSuperUser());
    }
}
