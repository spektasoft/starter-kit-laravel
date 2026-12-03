<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\Page;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Policies\UserPolicyTest;
use Tests\TestCase;

class UserControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        UserPolicyTest::setUpPermissions();
    }

    public function test_authenticated_user_can_access_their_own_data(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $this->actingAs($user);
        $response = $this->getJson(route('api.v1.user'));
        $response->assertSuccessful();
        $response->assertJson([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ]);
    }

    public function test_authenticated_user_can_access_their_own_data_using_sanctum_token(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;
        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->getJson(route('api.v1.user'));
        $response->assertSuccessful();
        $response->assertJson([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ]);
    }

    public function test_unverified_user_cannot_access_their_own_data_using_sanctum_token(): void
    {
        config(['fortify.features' => [Features::emailVerification()]]);

        $user = User::factory()->unverified()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $this->withToken($token)->getJson(route('api.v1.user'))->assertForbidden();
        $this->postJson(route('api.v1.logout'))->assertSuccessful();
    }

    public function test_unauthenticated_user_cannot_access_their_own_data(): void
    {
        $response = $this->getJson(route('api.v1.user'));
        $response->assertUnauthorized();
    }

    public function test_unverified_session_cannot_manage_users_but_can_resend_verification(): void
    {
        config(['fortify.features' => [Features::emailVerification()]]);
        Notification::fake();

        $user = User::factory()->unverified()->create();
        $user->givePermissionTo('view_any_user');
        $this->actingAs($user);

        $this->getJson(route('users.index'))->assertForbidden();
        $this->getJson(route('api.v1.users.index'))->assertForbidden();
        $this->get(route('profile.show'))->assertOk();
        $this->postJson(route('api.v1.verification.send'))->assertSuccessful();
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_unverified_user_can_access_account_data_when_verification_is_disabled(): void
    {
        config(['fortify.features' => []]);

        $user = User::factory()->unverified()->create();
        $this->actingAs($user);

        $this->getJson(route('user'))->assertSuccessful();
        $this->getJson(route('api.v1.user'))->assertSuccessful();
        $this->getJson(route('api.v1.users.index'))->assertForbidden();
    }

    public function test_return_users(): void
    {
        $count = 5;

        for ($i = 0; $i < $count; $i++) {
            User::factory()->create();
        }

        /** @var User */
        $user = User::first();
        $user->givePermissionTo('view_any_user');
        Sanctum::actingAs($user, ['read']);

        $response = $this->getJson(route('api.v1.users.index'));
        $response->assertStatus(JsonResponse::HTTP_OK);
        $this->assertCount(User::count(), (array) $response->json('data'));
    }

    public function test_show_user(): void
    {
        /** @var User */
        $user = User::factory()->create([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);
        $user->givePermissionTo('view_user');
        Sanctum::actingAs($user, ['read']);

        $response = $this->getJson(route('api.v1.users.show', $user->id));

        $response->assertStatus(JsonResponse::HTTP_OK);

        $response->assertJsonStructure([
            'id',
            'name',
            'email',
        ]);

        $response->assertJson([
            'id' => $user->id,
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ]);
    }

    public function test_create_user_success(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('create_user');
        $token = $user->createToken('test-token', ['create'])->plainTextToken;
        $response = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->postJson(route('api.v1.users.store'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $response->assertStatus(JsonResponse::HTTP_CREATED);
        $response->assertJson(['message' => 'User created successfully!']);
        $this->assertDatabaseHas('users', [
            'email' => 'test@example.com',
        ]);
    }

    public function test_api_user_writes_ignore_user_id_input(): void
    {
        $actor = User::factory()->create();
        $actor->givePermissionTo('create_user', 'update_user');
        Sanctum::actingAs($actor, ['create', 'update']);
        $requestedId = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        $this->postJson(route('api.v1.users.store'), [
            'name' => 'Grant Candidate',
            'email' => 'grant-candidate@example.com',
            'password' => 'password',
            'id' => $requestedId,
        ])->assertCreated();

        $createdUser = User::query()->where('email', 'grant-candidate@example.com')->firstOrFail();
        $this->assertNotSame(strtolower($requestedId), $createdUser->id);

        $this->putJson(route('api.v1.users.update', ['user' => $createdUser->id]), [
            'name' => 'Updated Candidate',
            'id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
        ])->assertAccepted();

        $this->assertSame($createdUser->id, User::query()
            ->where('email', 'grant-candidate@example.com')
            ->value('id'));
    }

    public function test_create_user_validation_error(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('create_user');
        $token = $user->createToken('test-token', ['create'])->plainTextToken;
        $client = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ]);

        // Test missing name
        $response = $client->postJson(route('api.v1.users.store'), [
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJsonStructure(['errors' => ['name']]);

        // Test invalid email
        $response = $client->postJson(route('api.v1.users.store'), [
            'name' => 'Test User',
            'email' => 'invalid-email',
            'password' => 'password',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJsonStructure(['errors' => ['email']]);

        // Test missing password
        $response = $client->postJson(route('api.v1.users.store'), [
            'name' => 'Test User',
            'email' => 'invalid-email',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJsonStructure(['errors' => ['password']]);
    }

    public function test_create_user_email_already_exists(): void
    {
        User::create([
            'name' => 'Existing User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('create_user');
        $token = $user->createToken('test-token', ['create'])->plainTextToken;
        $client = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ]);

        $response = $client->postJson(route('api.v1.users.store'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJsonStructure(['errors' => ['email']]);
    }

    public function test_update_user(): void
    {
        $existingUser = User::create([
            'name' => 'Existing User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('update_user');
        Sanctum::actingAs($user, ['update']);

        $response = $this->putJson(route('api.v1.users.update', ['user' => $existingUser->id]), [
            'name' => 'Edit Existing User',
            'email' => 'testedit@example.com',
            'password' => 'newpassword',
        ]);

        $response->assertStatus(JsonResponse::HTTP_ACCEPTED);

        /** @var User */
        $freshUser = $existingUser->fresh();
        $this->assertEquals($freshUser->name, 'Edit Existing User');
        $this->assertEquals($freshUser->email, 'testedit@example.com');
        $this->assertTrue(Hash::check('newpassword', $freshUser->password));
    }

    public function test_update_user_name_only(): void
    {
        $existingUser = User::create([
            'name' => 'Existing User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('update_user');
        Sanctum::actingAs($user, ['update']);

        $response = $this->putJson(route('api.v1.users.update', ['user' => $existingUser->id]), [
            'name' => 'Edit Existing User',
        ]);

        $response->assertStatus(JsonResponse::HTTP_ACCEPTED);

        /** @var User */
        $freshUser = $existingUser->fresh();
        $this->assertEquals($freshUser->name, 'Edit Existing User');
        $this->assertEquals($freshUser->email, 'test@example.com');
        $this->assertTrue(Hash::check('password', $freshUser->password));
    }

    public function test_update_user_email_only(): void
    {
        $existingUser = User::create([
            'name' => 'Existing User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('update_user');
        Sanctum::actingAs($user, ['update']);

        $response = $this->putJson(route('api.v1.users.update', ['user' => $existingUser->id]), [
            'email' => 'testedit@example.com',
        ]);

        $response->assertStatus(JsonResponse::HTTP_ACCEPTED);

        /** @var User */
        $freshUser = $existingUser->fresh();
        $this->assertEquals($freshUser->name, 'Existing User');
        $this->assertEquals($freshUser->email, 'testedit@example.com');
        $this->assertTrue(Hash::check('password', $freshUser->password));
    }

    public function test_changing_email_invalidates_verification_even_when_verification_is_disabled(): void
    {
        config(['fortify.features' => []]);

        $user = User::factory()->create();
        $user->givePermissionTo('update_user');
        $target = User::factory()->create();
        Sanctum::actingAs($user, ['update']);

        $route = route('api.v1.users.update', ['user' => $target->id]);
        $this->putJson($route, ['email' => $target->email])->assertAccepted();
        $this->assertTrue($target->refresh()->hasVerifiedEmail());

        $this->putJson($route, ['email' => 'replacement@example.com'])->assertAccepted();
        $this->assertFalse($target->refresh()->hasVerifiedEmail());
    }

    public function test_update_user_password_only(): void
    {
        $existingUser = User::create([
            'name' => 'Existing User',
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);
        $token = $existingUser->createToken('before-change')->plainTextToken;

        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('update_user');
        Sanctum::actingAs($user, ['update']);

        $response = $this->putJson(route('api.v1.users.update', ['user' => $existingUser->id]), [
            'password' => 'newpassword',
        ]);

        $response->assertStatus(JsonResponse::HTTP_ACCEPTED);

        /** @var User */
        $freshUser = $existingUser->fresh();
        $this->assertEquals($freshUser->name, 'Existing User');
        $this->assertEquals($freshUser->email, 'test@example.com');
        $this->assertTrue(Hash::check('newpassword', $freshUser->password));

        Auth::forgetGuards();

        $this->withToken($token)->getJson(route('api.v1.user'))->assertUnauthorized();
    }

    public function test_delete_a_user(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('delete_user');
        Sanctum::actingAs($user, ['delete']);

        $targetedUser = User::factory()->create();
        $token = $targetedUser->createToken('before-deletion')->plainTextToken;
        $this->assertDatabaseHas('users', ['id' => $targetedUser->id]);

        $response = $this->deleteJson(route('api.v1.users.destroy', $targetedUser->id));

        $response->assertStatus(JsonResponse::HTTP_OK);
        $response->assertJson(['message' => 'User deleted successfully!']);
        $this->assertDatabaseMissing('users', ['id' => $targetedUser->id]);

        Auth::forgetGuards();

        $this->withToken($token)->getJson(route('api.v1.user'))->assertUnauthorized();
    }

    public function test_existing_bearer_token_loses_access_after_role_removal(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'user-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('view_any_user');
        $user->assignRole($role);
        $token = $user->createToken('before-role-removal', ['read'])->plainTextToken;

        $this->withToken($token)->getJson(route('api.v1.users.index'))->assertSuccessful();

        $user->removeRole($role);
        Auth::forgetGuards();

        $this->getJson(route('api.v1.users.index'))->assertForbidden();
        $this->getJson(route('api.v1.user'))->assertSuccessful();
    }

    public function test_first_party_sessions_with_policy_permission_can_use_all_user_operations(): void
    {
        foreach ($this->userOperations() as $operation => $details) {
            $actor = User::factory()->create();
            $actor->givePermissionTo($details['permission']);
            Auth::forgetGuards();
            $this->actingAs($actor, 'web');

            [$response] = $this->performUserOperation($operation);

            $response->assertSuccessful();
        }
    }

    public function test_first_party_sessions_without_policy_permission_cannot_use_user_operations(): void
    {
        foreach ($this->userOperations() as $operation => $details) {
            $actor = User::factory()->create();
            $this->assertFalse($actor->can($details['permission']));
            $this->assertFalse(Gate::forUser($actor)->allows('viewAny', User::class));
            Auth::forgetGuards();
            $this->actingAs($actor, 'web');

            [$response, $target, $email, $originalName] = $this->performUserOperation($operation);

            $this->assertSame(JsonResponse::HTTP_FORBIDDEN, $response->getStatusCode(), $operation.': '.$response->content());
            $this->assertDeniedOperationDidNotChangeData($operation, $target, $email, $originalName);
        }
    }

    public function test_bearer_tokens_with_ability_and_policy_permission_can_use_all_user_operations(): void
    {
        foreach ($this->userOperations() as $operation => $details) {
            $actor = User::factory()->create();
            $actor->givePermissionTo($details['permission']);
            $token = $actor->createToken('test-token', [$details['ability']])->plainTextToken;
            Auth::forgetGuards();
            $this->withHeaders(['Authorization' => 'Bearer '.$token]);

            [$response] = $this->performUserOperation($operation);

            $response->assertSuccessful();
        }
    }

    public function test_wildcard_bearer_tokens_do_not_bypass_user_policies(): void
    {
        foreach ($this->userOperations() as $operation => $details) {
            $actor = User::factory()->create();
            $this->assertFalse($actor->can($details['permission']));
            $token = $actor->createToken('test-token', ['*'])->plainTextToken;
            Auth::forgetGuards();
            $this->withHeaders(['Authorization' => 'Bearer '.$token]);

            [$response, $target, $email, $originalName] = $this->performUserOperation($operation);

            $response->assertForbidden();
            $this->assertDeniedOperationDidNotChangeData($operation, $target, $email, $originalName);
        }
    }

    public function test_bearer_tokens_need_the_operation_ability_even_with_policy_permission(): void
    {
        foreach ($this->userOperations() as $operation => $details) {
            $actor = User::factory()->create();
            $actor->givePermissionTo($details['permission']);
            $token = $actor->createToken('test-token', [])->plainTextToken;
            Auth::forgetGuards();
            $this->withHeaders(['Authorization' => 'Bearer '.$token]);

            [$response, $target, $email, $originalName] = $this->performUserOperation($operation);

            $response->assertForbidden();
            $this->assertDeniedOperationDidNotChangeData($operation, $target, $email, $originalName);
        }
    }

    public function test_deleting_a_referenced_user_is_forbidden_with_permission_and_bearer_ability(): void
    {
        $actor = User::factory()->create();
        $actor->givePermissionTo('delete_user');
        $token = $actor->createToken('test-token', ['delete'])->plainTextToken;
        $target = User::factory()->create();
        $reference = Page::factory()->create(['creator_id' => $target->id]);
        Auth::forgetGuards();

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->deleteJson(route('api.v1.users.destroy', $target->id));

        $response->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $target->id]);
        $this->assertDatabaseHas('pages', ['id' => $reference->id, 'creator_id' => $target->id]);
    }

    /**
     * @return array{
     *     list: array{ability: string, permission: string},
     *     show: array{ability: string, permission: string},
     *     create: array{ability: string, permission: string},
     *     update: array{ability: string, permission: string},
     *     delete: array{ability: string, permission: string}
     * }
     */
    private function userOperations(): array
    {
        return [
            'list' => ['ability' => 'read', 'permission' => 'view_any_user'],
            'show' => ['ability' => 'read', 'permission' => 'view_user'],
            'create' => ['ability' => 'create', 'permission' => 'create_user'],
            'update' => ['ability' => 'update', 'permission' => 'update_user'],
            'delete' => ['ability' => 'delete', 'permission' => 'delete_user'],
        ];
    }

    /**
     * @param  'list'|'show'|'create'|'update'|'delete'  $operation
     * @return array{0: TestResponse<Response>, 1: ?User, 2: ?string, 3: ?string}
     */
    private function performUserOperation(string $operation): array
    {
        $target = match ($operation) {
            'show', 'update', 'delete' => User::factory()->create(),
            default => null,
        };
        $email = null;
        $originalName = $target?->name;

        $response = match ($operation) {
            'list' => $this->getJson(route('api.v1.users.index')),
            'show' => $this->getJson(route('api.v1.users.show', $target->id)),
            'create' => $this->postJson(route('api.v1.users.store'), [
                'name' => 'Created User',
                'email' => $email = 'created-'.uniqid().'@example.com',
                'password' => 'password',
            ]),
            'update' => $this->putJson(route('api.v1.users.update', $target->id), [
                'name' => 'Updated User',
            ]),
            'delete' => $this->deleteJson(route('api.v1.users.destroy', $target->id)),
        };

        return [$response, $target, $email, $originalName];
    }

    /**
     * @param  'list'|'show'|'create'|'update'|'delete'  $operation
     */
    private function assertDeniedOperationDidNotChangeData(string $operation, ?User $target, ?string $email, ?string $originalName): void
    {
        if ($operation === 'create') {
            $this->assertDatabaseMissing('users', ['email' => $email]);
        }

        if ($operation === 'update') {
            $target = $target ?? throw new \LogicException;
            $this->assertSame($originalName, $target->fresh()?->name);
        }

        if ($operation === 'delete') {
            $this->assertDatabaseHas('users', ['id' => $target?->id]);
        }
    }

    public function test_current_user_permission_granted(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('view_any_user');
        $this->actingAs($user);
        $response = $this->postJson(route('api.v1.user.can'), [
            'action' => 'viewAny',
            'resource' => 'users',
        ]);
        $response->assertSuccessful();
    }

    public function test_current_user_permission_denied(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $user->givePermissionTo('view_any_user');
        $this->actingAs($user);
        $response = $this->postJson(route('api.v1.user.can'), [
            'action' => 'deleteAny',
            'resource' => 'users',
        ]);
        $response->assertForbidden();
    }

    public function test_user_endpoint_is_throttled(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        /** @var int */
        $limit = config('api.limit_per_minute', 5);

        foreach (range(0, $limit) as $i) {
            $response = $this->withHeaders([
                'Authorization' => 'Bearer '.$token,
            ])->getJson(route('api.v1.user'));

            if ($i < $limit) {
                $response->assertSuccessful();
            } else {
                $response->assertTooManyRequests();
            }
        }
    }
}
