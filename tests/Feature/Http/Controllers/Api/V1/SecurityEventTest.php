<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\MfaLoginChallengeService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

class SecurityEventTest extends TestCase
{
    use DatabaseMigrations;

    public function test_privilege_changes_log_deltas_and_skip_unchanged_assignments(): void
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'synthetic-role', 'guard_name' => 'web']);
        $permission = Permission::create(['name' => 'synthetic-permission', 'guard_name' => 'web']);
        /** @var list<array<string, mixed>> $events */
        $events = [];
        $this->captureContexts($events);

        $user->assignRole($role);
        $user->assignRole($role);
        $role->syncPermissions($permission);
        $role->syncPermissions($permission);
        $role->syncPermissions();

        $this->assertSame(['role.assign', 'role.permission.assign', 'role.permission.remove'], array_column($events, 'action'));
        $this->assertSame([$user->id, $role->id, $role->id], array_column($events, 'target_id'));
        $this->assertSame([$role->id, $permission->id, $permission->id], array_column($events, 'related_id'));
    }

    public function test_security_events_follow_the_mutated_connection(): void
    {
        config(['database.connections.audit-alternate' => config('database.connections.'.DB::getDefaultConnection())]);
        DB::connection('audit-alternate')->setPdo(DB::connection()->getPdo());
        $user = User::factory()->create()->setConnection('audit-alternate');
        /** @var list<array<string, mixed>> $events */
        $events = [];
        $this->captureContexts($events);

        DB::connection('audit-alternate')->beginTransaction();
        $user->update(['name' => 'Rolled back']);
        DB::connection('audit-alternate')->rollBack();
        $this->assertSame([], $events);

        DB::connection('audit-alternate')->beginTransaction();
        $user->update(['name' => 'Committed']);
        DB::connection('audit-alternate')->commit();
        $this->assertSame(['account.update'], array_column($events, 'action'));
    }

    public function test_token_ability_denial_records_actor_and_target_without_token(): void
    {
        $user = User::factory()->create();
        $target = User::factory()->create();
        $token = $user->createToken('synthetic-denied-token', ['read']);
        Log::shouldReceive('info')->once()->with('security.event', \Mockery::on(
            static fn (array $context): bool => $context['action'] === 'access.token.update'
                && $context['outcome'] === 'denied'
                && $context['actor_id'] === $user->id
                && $context['target_id'] === $target->id
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $token->plainTextToken)
        ));

        $this->withToken($token->plainTextToken)
            ->putJson(route('api.v1.users.update', $target), ['name' => 'Denied'])
            ->assertForbidden();
    }

    public function test_policy_denial_records_actor_and_target(): void
    {
        $user = User::factory()->create();
        $target = User::factory()->create();
        $token = $user->createToken('synthetic-policy-denied-token', ['update']);
        /** @var list<array<string, mixed>> $events */
        $events = [];
        $this->captureContexts($events);

        $this->withToken($token->plainTextToken)
            ->putJson(route('api.v1.users.update', $target), ['name' => 'Denied'])
            ->assertForbidden();

        $this->assertSame(['access.update'], array_column($events, 'action'));
        $this->assertSame(['denied'], array_column($events, 'outcome'));
        $this->assertSame([$user->id], array_column($events, 'actor_id'));
        $this->assertSame([$target->id], array_column($events, 'target_id'));
        $this->assertStringNotContainsString($token->plainTextToken, json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function test_api_mfa_failure_records_known_target_without_factor_or_challenge(): void
    {
        config(['api.mfa_login_challenge_key' => 'base64:'.base64_encode(str_repeat('m', 32))]);
        $user = User::factory()->create([
            'two_factor_secret' => encrypt('synthetic-mfa-secret'),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(['valid-code'], JSON_THROW_ON_ERROR)),
        ]);
        $challenge = app(MfaLoginChallengeService::class)->issue($user);
        Log::shouldReceive('info')->once()->with('security.event', \Mockery::on(
            static fn (array $context): bool => $context['action'] === 'mfa.challenge.complete'
                && $context['outcome'] === 'failure'
                && $context['actor_id'] === null
                && $context['target_id'] === $user->id
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $challenge)
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'synthetic-invalid-factor')
        ));

        $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $challenge,
            'device_name' => 'synthetic-device',
            'recovery_code' => 'synthetic-invalid-factor',
        ])->assertUnprocessable();
    }

    public function test_api_totp_success_records_each_event_once_without_secrets(): void
    {
        config(['api.mfa_login_challenge_key' => 'base64:'.base64_encode(str_repeat('m', 32))]);
        $totp = new Google2FA;
        $secret = $totp->generateSecretKey();
        $code = $totp->getCurrentOtp($secret);
        $user = User::factory()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]);
        $challenge = app(MfaLoginChallengeService::class)->issue($user);
        /** @var list<array<string, mixed>> $events */
        $events = [];
        $this->captureContexts($events);

        $response = $this->postJson(route('api.v1.two-factor-challenge'), [
            'login_id' => $challenge,
            'device_name' => 'synthetic-device',
            'code' => $code,
        ])->assertOk();

        $this->assertSame(['mfa.challenge.complete', 'token.create', 'authentication.api'], array_column($events, 'action'));
        $this->assertSame([$user->id, $user->id, $user->id], array_column($events, 'actor_id'));
        $this->assertSame(['success', 'success', 'success'], array_column($events, 'outcome'));
        $this->assertSame($user->id, $events[0]['target_id']);
        $timestamp = $events[0]['timestamp'];
        $this->assertIsString($timestamp);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $timestamp);
        $token = $response->json('token');
        $this->assertIsString($token);
        $serialized = json_encode($events, JSON_THROW_ON_ERROR);
        foreach ([$challenge, $secret, $code, 'synthetic-device', $token] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $serialized);
        }
    }

    public function test_logging_failure_does_not_block_api_authentication(): void
    {
        $user = User::factory()->create(['password' => Hash::make('synthetic-password-canary')]);
        Log::shouldReceive('info')->twice()->andThrow(new RuntimeException('Synthetic destination failure'));

        $this->postJson(route('api.v1.login'), [
            'email' => $user->email,
            'password' => 'synthetic-password-canary',
            'device_name' => 'synthetic-device',
        ])->assertOk()->assertExactJsonStructure(['token']);
    }

    public function test_panel_role_changes_record_actor_target_and_role(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();
        $role = Role::create(['name' => 'synthetic-role', 'guard_name' => 'web']);
        config(['admin-panel.restrict_access' => false, 'auth.super_user_ids' => [$actor->id]]);
        $this->actingAs($actor);
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        Livewire::test(EditUser::class, ['record' => $target->id])
            ->fillForm(['roles' => [$role->id]])
            ->call('save')
            ->assertHasNoFormErrors();
        Livewire::test(EditUser::class, ['record' => $target->id])
            ->fillForm(['roles' => []])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertCount(2, $events);
        $this->assertSame('role.assign', $events[0]['context']['action']);
        $this->assertSame('role.remove', $events[1]['context']['action']);
        $this->assertSame($actor->id, $events[0]['context']['actor_id']);
        $this->assertSame($target->id, $events[0]['context']['target_id']);
        $this->assertSame($role->id, $events[0]['context']['related_id']);
    }

    public function test_token_revocation_records_only_safe_identifiers(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $token = $user->createToken('synthetic-token-name');
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        $this->assertTrue($token->accessToken->delete());
        $this->assertCount(1, $events);
        $this->assertSame('token.revoke', $events[0]['context']['action']);
        $this->assertSame($user->id, $events[0]['context']['actor_id']);
        $this->assertStringNotContainsString($token->plainTextToken, json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function test_mfa_management_records_events_without_secrets(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        app(EnableTwoFactorAuthentication::class)($user);
        $secret = $user->two_factor_secret;
        app(GenerateNewRecoveryCodes::class)($user);
        $codes = $user->two_factor_recovery_codes;
        app(DisableTwoFactorAuthentication::class)($user);

        $this->assertSame(['mfa.enrollment.start', 'mfa.recovery_codes.regenerate', 'mfa.remove'], array_column(array_column($events, 'context'), 'action'));
        $this->assertIsString($secret);
        $this->assertIsString($codes);
        $serialized = json_encode($events, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($secret, $serialized);
        $this->assertStringNotContainsString($codes, $serialized);
    }

    public function test_rolled_back_password_changes_do_not_emit_success(): void
    {
        $user = User::factory()->create();
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        DB::beginTransaction();
        $user->password = Hash::make('synthetic-password-canary');
        $this->assertTrue($user->saveWithPasswordRevocation());
        DB::rollBack();

        $this->assertSame([], $events);
    }

    public function test_password_change_records_credential_revocation_without_secret(): void
    {
        $user = User::factory()->create();
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        $user->createToken('synthetic-token-name');
        $user->password = Hash::make('synthetic-password-canary');
        $this->assertTrue($user->saveWithPasswordRevocation());

        $this->assertSame(0, $user->tokens()->count());
        $this->assertCount(2, $events);
        $this->assertSame('credentials.revoke_all', $events[1]['context']['action']);
        $this->assertNull($events[1]['context']['actor_id']);
        $this->assertSame($user->id, $events[1]['context']['target_id']);
        $this->assertStringNotContainsString('synthetic-password-canary', json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function test_session_authentication_success_and_failure_are_recorded(): void
    {
        $user = User::factory()->create(['password' => Hash::make('synthetic-password-canary')]);
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-password-canary'])
            ->assertSessionHasErrors();
        $this->post(route('login'), ['email' => $user->email, 'password' => 'synthetic-password-canary'])
            ->assertRedirect();

        $this->assertCount(2, $events);
        $this->assertSame('authentication.session', $events[0]['context']['action']);
        $this->assertSame('failure', $events[0]['context']['outcome']);
        $this->assertNull($events[0]['context']['actor_id']);
        $this->assertSame('success', $events[1]['context']['outcome']);
        $this->assertSame($user->id, $events[1]['context']['actor_id']);
        $serialized = json_encode($events, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('synthetic-password-canary', $serialized);
        $this->assertStringNotContainsString('wrong-password-canary', $serialized);
    }

    public function test_api_login_events_exclude_credentials(): void
    {
        $user = User::factory()->create(['password' => Hash::make('synthetic-password-canary')]);
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        $response = $this->postJson(route('api.v1.login'), [
            'email' => $user->email,
            'password' => 'synthetic-password-canary',
            'device_name' => 'synthetic-device-canary',
        ]);

        $response->assertOk();
        $this->assertCount(2, $events);
        $this->assertSame('authentication.api', $events[1]['context']['action']);
        $this->assertSame('success', $events[1]['context']['outcome']);
        $this->assertSame($user->id, $events[1]['context']['actor_id']);
        $serialized = json_encode($events, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('synthetic-password-canary', $serialized);
        $this->assertStringNotContainsString('synthetic-device-canary', $serialized);
        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertStringNotContainsString($token, $serialized);
    }

    public function test_api_login_failure_has_unknown_actor(): void
    {
        /** @var list<array{message: string, context: array<string, mixed>}> $events */
        $events = [];
        Log::shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function (string $message, array $context) use (&$events): void {
            $events[] = ['message' => $message, 'context' => $context];
        });

        $this->postJson(route('api.v1.login'), [
            'email' => 'unknown@example.test',
            'password' => 'synthetic-password-canary',
            'device_name' => 'synthetic-device-canary',
        ])->assertStatus(422);

        $this->assertCount(1, $events);
        $this->assertSame('failure', $events[0]['context']['outcome']);
        $this->assertNull($events[0]['context']['actor_id']);
        $this->assertStringNotContainsString('synthetic-password-canary', json_encode($events, JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $events */
    private function captureContexts(array &$events): void
    {
        Log::shouldReceive('info')->with('security.event', \Mockery::type('array'))
            ->zeroOrMoreTimes()->andReturnUsing(static function (string $message, array $context) use (&$events): void {
                $events[] = $context;
            });
    }
}
