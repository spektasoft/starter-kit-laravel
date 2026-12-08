<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Contracts\Jwt;
use App\Models\MfaLoginChallenge;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\MfaLoginChallengeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Psr\Log\LoggerInterface;
use Tests\Feature\Policies\UserPolicyTest;
use Tests\TestCase;

class TwoFactorChallengeControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['api.mfa_login_challenge_key' => 'base64:'.base64_encode(str_repeat('m', 32))]);
    }

    public function test_challenge_expires_at_the_configured_boundary(): void
    {
        config(['api.mfa_login_challenge_lifetime' => 60]);
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $challenge = app(MfaLoginChallengeService::class)->resolve($loginId);

        $this->assertNotNull($challenge);
        $this->travelTo($challenge->expires_at);

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);
    }

    public function test_failed_two_factor_authentication(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertNull(MfaLoginChallenge::query()->sole()->consumed_at);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_active_challenge_can_be_retried_after_an_incorrect_factor(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $user = User::query()->sole();
        $recoveryCode = $user->recoveryCodes()[0];

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '',
            'recovery_code' => $recoveryCode,
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_OK);
    }

    public function test_failed_recovery_code_usage(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '',
            'recovery_code' => '123456',
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertNull(MfaLoginChallenge::query()->sole()->consumed_at);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_successful_recovery_code_usage(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $challenge = app(MfaLoginChallengeService::class)->resolve($loginId);
        $this->assertNotNull($challenge);
        $user = User::query()->findOrFail($challenge->user_id);

        $code = collect($user->recoveryCodes())->first();

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '',
            'recovery_code' => $code,
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_OK);
        $response->assertExactJsonStructure(['token']);
        $user->refresh();
        $this->assertFalse(in_array($code, $user->recoveryCodes(), true), 'A replaced recovery code must no longer be usable.');
    }

    public function test_recovery_code_challenge_cannot_be_replayed(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $user = User::query()->sole();
        $recoveryCode = $user->recoveryCodes()[0];

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '',
            'recovery_code' => $recoveryCode,
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_OK);

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '',
            'recovery_code' => $recoveryCode,
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_tampered_challenge_is_rejected(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $segments = explode('.', $loginId);
        $segments[2] = ($segments[2][0] === 'A' ? 'B' : 'A').substr($segments[2], 1);
        $tamperedLoginId = implode('.', $segments);

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $tamperedLoginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_challenge_with_a_wrong_purpose_is_rejected(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        MfaLoginChallenge::query()->sole()->forceFill(['purpose' => 'other'])->save();

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);
    }

    public function test_challenge_with_a_wrong_identity_is_rejected(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $otherUser = User::factory()->create();
        MfaLoginChallenge::query()->sole()->forceFill(['user_id' => $otherUser->getKey()])->save();

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);
    }

    public function test_legacy_app_key_challenge_is_rejected(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => encrypt('some_secret'),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->app->make(MfaLoginChallengeService::class)->issue($user);
        $challenge = MfaLoginChallenge::query()->sole();
        $legacyJwt = $this->app->make(Jwt::class);
        $legacyJwt->setTestTimestamp(now()->getTimestamp());
        $legacyLoginId = $legacyJwt->encode([
            'jti' => $challenge->getKey(),
            'uid' => $user->id,
            'purpose' => MfaLoginChallengeService::PURPOSE,
            'iat' => now()->getTimestamp(),
            'exp' => $challenge->expires_at->getTimestamp(),
        ]);

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $legacyLoginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);
    }

    public function test_key_rotation_rejects_old_challenge_and_accepts_new_challenge(): void
    {
        $oldLoginId = $this->getTwoFactorAuthenticationLoginId();
        $user = User::query()->sole();
        config(['api.mfa_login_challenge_key' => 'base64:'.base64_encode(str_repeat('n', 32))]);

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $oldLoginId,
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);

        $newLoginId = $this->app->make(MfaLoginChallengeService::class)->issue($user);
        $recoveryCode = $user->recoveryCodes()[0];

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $newLoginId,
            'code' => '',
            'recovery_code' => $recoveryCode,
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_OK);

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_token_creation_failure_rolls_back_challenge_and_recovery_code(): void
    {
        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')
            ->once()
            ->with('API MFA challenge completion failed.', [
                'operation' => 'complete',
                'category' => 'token_persistence',
            ]);
        Log::swap($logger);
        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $user = User::query()->sole();
        $recoveryCode = $user->recoveryCodes()[0];
        $eventName = 'eloquent.creating: '.PersonalAccessToken::class;

        Event::listen($eventName, static function (): void {
            throw new \RuntimeException('Forced token creation failure.');
        });

        try {
            $this->postJson(route('api.v1.two-factor-challenge'), [
                'login_id' => $loginId,
                'code' => '',
                'recovery_code' => $recoveryCode,
                'device_name' => 'device_name',
            ])->assertStatus(JsonResponse::HTTP_INTERNAL_SERVER_ERROR)->assertExactJson([
                'errors' => ['An unexpected error occurred.'],
            ]);
        } finally {
            Event::forget($eventName);
        }

        $user->refresh();
        $this->assertTrue(in_array($recoveryCode, $user->recoveryCodes(), true), 'A failed token write must preserve the recovery code.');
        $this->assertNull(MfaLoginChallenge::query()->sole()->consumed_at);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '',
            'recovery_code' => $recoveryCode,
            'device_name' => 'device_name',
        ])->assertStatus(JsonResponse::HTTP_OK);
    }

    public function test_successful_code_usage(): void
    {
        config(['api.login_token_lifetime' => 2]);
        UserPolicyTest::setUpPermissions();

        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $challenge = app(MfaLoginChallengeService::class)->resolve($loginId);
        $this->assertNotNull($challenge);
        $user = User::query()->findOrFail($challenge->user_id);
        $user->givePermissionTo('create_user');

        /** @var string */
        $secret = $user->two_factor_secret;
        /** @var string */
        $decryptedSecret = decrypt($secret);

        $google2fa = new Google2FA;
        $otp = $google2fa->getCurrentOtp($decryptedSecret);

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => $otp,
            'recovery_code' => '',
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_OK);
        $response->assertExactJsonStructure(['token']);
        $token = $response->json('token');
        $this->assertIsString($token);

        $this->travel(1)->minute();
        $this->withToken($token)
            ->getJson(route('api.v1.user'))
            ->assertOk();

        $this->postJson(route('api.v1.users.store'), [
            'name' => 'Created User',
            'email' => 'created@example.com',
            'password' => 'password',
        ])->assertForbidden();

        $this->travel(2)->minutes();
        $this->app['auth']->forgetGuards();
        $this->getJson(route('api.v1.user'))->assertUnauthorized();
    }

    public function test_invalid_login_id(): void
    {
        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => 'invalid_login_id',
            'code' => '123456',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNAUTHORIZED);
    }

    public function test_invalid_code_and_recovery_code(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => 'invalid_code',
            'recovery_code' => 'invalid_recovery_code',
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function test_missing_code_and_recovery_code(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '',
            'recovery_code' => '',
            'device_name' => 'device_name',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function test_device_name_is_required(): void
    {
        $loginId = $this->getTwoFactorAuthenticationLoginId();

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $loginId,
            'code' => '123456',
            'recovery_code' => '',
        ]);

        $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        $response->assertJsonValidationErrors(['device_name']);
    }

    private function getTwoFactorAuthenticationLoginId(): string
    {
        $provider = app(TwoFactorAuthenticationProvider::class);
        $user = User::factory()->create([
            'two_factor_secret' => encrypt($provider->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode(Collection::times(8, function () {
                return RecoveryCode::generate();
            }))),
        ] + (Fortify::confirmsTwoFactorAuthentication() ? ['two_factor_confirmed_at' => now()] : []));
        $response = $this->postJson(route('api.v1.login'), [
            'email' => $user->email,
            'password' => 'password',
            'device_name' => 'device_name',
        ]);

        /** @var string */
        $loginId = $response->json('login_id');

        return $loginId;
    }

    public function test_two_factor_challenge_endpoint_is_throttled(): void
    {
        /** @var int */
        $limit = config('api.limit_per_minute', 5);

        $loginId = $this->getTwoFactorAuthenticationLoginId();
        $limit--;

        foreach (range(0, $limit) as $i) {
            $response = $this->postJson(route('api.v1.two-factor-challenge'), [
                'login_id' => $loginId,
                'code' => '123456',
                'recovery_code' => '',
                'device_name' => 'device_name',
            ]);

            if ($i < $limit) {
                $response->assertStatus(JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            } else {
                $response->assertTooManyRequests();
            }
        }
    }
}
