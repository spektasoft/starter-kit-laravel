<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class LogoutControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_logout_successfully(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;
        $otherToken = $user->createToken('other-token')->plainTextToken;

        $this->withToken($token)->postJson(route('api.v1.logout'))->assertSuccessful();

        Auth::forgetGuards();
        $this->getJson(route('api.v1.user'))->assertUnauthorized();

        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson(route('api.v1.user'))->assertSuccessful();
    }

    public function test_logout_no_token(): void
    {
        /** @var User */
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('api.v1.logout'));

        $response->assertSuccessful();
        $response->assertJson([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function test_logout_invalidates_the_current_browser_session(): void
    {
        config(['sanctum.stateful' => ['localhost']]);

        $user = User::factory()->create();
        $guard = Auth::guard('web');
        $sessionKey = $guard->getName();
        $csrfToken = 'csrf-token-before-logout';

        $this->withSession([
            $sessionKey => $user->id,
            '_token' => $csrfToken,
            'session-data' => 'old value',
        ])->postJson(route('api.v1.logout'), [], ['Origin' => 'http://localhost'])
            ->assertSuccessful()
            ->assertSessionMissing($sessionKey)
            ->assertSessionMissing('session-data')
            ->assertSessionHas('_token', fn (string $token): bool => $token !== $csrfToken);

        Auth::forgetGuards();

        $this->getJson(route('api.v1.user'), ['Origin' => 'http://localhost'])
            ->assertUnauthorized();
    }

    public function test_logout_unauthorized(): void
    {
        $response = $this->postJson(route('api.v1.logout'));

        $response->assertStatus(401);
    }

    public function test_logout_endpoint_is_throttled(): void
    {
        /** @var User */
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        /** @var int */
        $limit = config('api.limit_per_minute', 5);

        foreach (range(0, $limit) as $i) {
            $response = $this->withHeaders([
                'Authorization' => 'Bearer '.$token,
            ])->postJson(route('api.v1.logout'));

            if ($i < $limit) {
                $response->assertSuccessful();
            } else {
                $response->assertTooManyRequests();
            }
        }
    }
}
