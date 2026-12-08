<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Features;
use Psr\Log\LoggerInterface;
use Tests\Feature\Policies\UserPolicyTest;
use Tests\TestCase;

class LoginControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['api.mfa_login_challenge_key' => 'base64:'.base64_encode(str_repeat('m', 32))]);
    }

    public function test_valid_credentials_return_token(): void
    {
        UserPolicyTest::setUpPermissions();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);
        $user->givePermissionTo('create_user');

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertOk()->assertJsonStructure(['token']);
        $token = $response->json('token');
        $this->assertIsString($token);

        $this->travel(23)->hours();
        $this->withToken($token)
            ->getJson(route('api.v1.user'))
            ->assertOk();

        $this->getJson(route('api.v1.users.index'))->assertForbidden();
        $this->postJson(route('api.v1.users.store'), [
            'name' => 'Created User',
            'email' => 'created@example.com',
            'password' => 'password',
        ])->assertForbidden();

        $this->travel(2)->hours();
        $this->app['auth']->forgetGuards();
        $this->getJson(route('api.v1.user'))->assertUnauthorized();
    }

    public function test_invalid_credentials_return_error(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'wrongpassword',
            'device_name' => 'Test Device',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure([
            'errors',
        ]);
    }

    public function test_missing_fields_return_error(): void
    {
        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure([
            'errors',
        ]);
    }

    public function test_invalid_email_format_return_error(): void
    {
        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'invalid-email',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure([
            'errors',
        ]);
    }

    public function test_user_not_found_returns_error(): void
    {
        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'nonexistent@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure([
            'errors',
        ]);
    }

    public function test_valid_credentials_with_2fa_enabled_returns_2fa_challenge(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('some_secret'),
            'two_factor_confirmed_at' => now(),
        ]);

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'login_id',
            'two_factor',
        ]);
        $this->assertTrue($response['two_factor']);
    }

    public function test_mfa_login_fails_closed_when_challenge_signing_key_is_missing(): void
    {
        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')
            ->once()
            ->with('API MFA challenge issuance failed.', [
                'operation' => 'issue',
                'category' => 'signing_configuration',
            ]);
        Log::swap($logger);
        config(['api.mfa_login_challenge_key' => null]);
        User::factory()->create([
            'email' => 'mfa@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('some_secret'),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->postJson(route('api.v1.login'), [
            'email' => 'mfa@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ])->assertStatus(500)->assertExactJson([
            'errors' => ['An unexpected error occurred.'],
        ]);

        $this->assertDatabaseCount('mfa_login_challenges', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_password_only_login_works_without_challenge_signing_key(): void
    {
        config(['api.mfa_login_challenge_key' => null]);
        User::factory()->create([
            'email' => 'password-only@example.com',
            'password' => Hash::make('password'),
        ]);

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'password-only@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertSuccessful();
        $response->assertJsonStructure(['token']);
    }

    public function test_valid_credentials_with_2fa_enabled_but_not_confirmed_returns_token_if_confirmation_not_required(): void
    {
        config(['fortify.features' => [
            Features::twoFactorAuthentication([
                'confirm' => false,
            ]),
        ]]);

        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('some_secret'),
            'two_factor_confirmed_at' => null,
        ]);

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'login_id',
            'two_factor',
        ]);
        $this->assertTrue($response['two_factor']);
    }

    public function test_valid_credentials_with_2fa_enabled_but_not_confirmed_returns_2fa_challenge_if_confirmation_required(): void
    {
        config(['fortify.features' => [
            Features::twoFactorAuthentication([
                'confirm' => true,
            ]),
        ]]);

        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'two_factor_secret' => encrypt('some_secret'),
            'two_factor_confirmed_at' => null,
        ]);

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'token',
        ]);
    }

    public function test_username_casing_insensitivity(): void
    {
        config(['fortify.lowercase_usernames' => true]);

        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'TEST@example.com',
            'password' => 'password',
            'device_name' => 'Test Device',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'token',
        ]);
    }

    public function test_device_name_is_required(): void
    {
        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure([
            'errors',
        ]);
        /** @var array<string, array<mixed>> $response */
        $this->assertArrayHasKey('device_name', $response['errors']);
    }

    public function test_device_name_is_sanitized(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
            'device_name' => '<script>alert("XSS")</script>',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'token',
        ]);

        $this->assertStringNotContainsString('<script>', User::first()?->tokens()->first()->name ?? '');
    }

    public function test_device_name_is_trimmed(): void
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        $deviceNameWithSpaces = '   Test Device With Spaces   ';

        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
            'device_name' => $deviceNameWithSpaces,
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'token',
        ]);

        $this->assertEquals(trim($deviceNameWithSpaces), $user->tokens()->first()?->name);
    }

    public function test_device_name_is_not_empty(): void
    {
        $response = $this->postJson(route('api.v1.login'), [
            'email' => 'test@example.com',
            'password' => 'password',
            'device_name' => '',
        ]);

        $response->assertStatus(422);
        $response->assertJsonStructure([
            'errors',
        ]);
        /** @var array<string, array<mixed>> $response */
        $this->assertArrayHasKey('device_name', $response['errors']);
    }

    public function test_login_endpoint_is_throttled(): void
    {
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
        ]);

        /** @var int */
        $limit = config('api.limit_per_minute', 5);

        foreach (range(0, $limit) as $i) {
            $response = $this->postJson(route('api.v1.login'), [
                'email' => 'test@example.com',
                'password' => 'password',
                'device_name' => 'Test Device',
            ]);

            if ($i < $limit) {
                $response->assertSuccessful();
            } else {
                $response->assertTooManyRequests();
            }
        }
    }
}
