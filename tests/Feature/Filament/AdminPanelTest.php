<?php

namespace Tests\Feature\Filament;

use App\Colors\Color;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Support\Colors\Color as FilamentPalette;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features as FortifyFeatures;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_account_without_explicit_admission_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
    }

    public function test_disabling_panel_access_restrictions_admits_signed_in_users_without_mfa(): void
    {
        config(['admin-panel.restrict_access' => false]);

        $this->get('/admin')->assertRedirect('/login');

        $this->actingAs(User::factory()->unverified()->create())->get('/admin')->assertOk();
        $this->get('/admin/users')->assertForbidden();
    }

    public function test_admitted_user_without_mfa_can_open_the_enrollment_flow(): void
    {
        $user = User::factory()->create();
        config(['auth.super_user_ids' => [$user->id]]);

        $this->actingAs($user)->get('/admin')
            ->assertRedirect(route('profile.show'));
        $this->get(route('profile.show'))->assertOk();

        $this->post('/user/confirm-password', ['password' => 'password'])->assertRedirect();
        $this->post(route('two-factor.enable'))->assertRedirect();
        $secret = decrypt($user->refresh()->two_factor_secret ?? '');
        $this->assertIsString($secret);
        $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($user->refresh()->two_factor_confirmed_at);
        $this->get('/admin')->assertRedirect(route('profile.show'));
    }

    public function test_enrolled_user_without_a_session_challenge_cannot_open_the_panel(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ]);
        config(['auth.super_user_ids' => [$user->id]]);

        $this->actingAs($user)->get('/admin')
            ->assertRedirect(route('profile.show'));
        $this->get('/admin/users')->assertRedirect(route('profile.show'));
    }

    public function test_panel_downloads_check_admission_and_mfa_before_looking_up_records(): void
    {
        $user = User::factory()->create([
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->actingAs($user);
        $downloads = [
            route('filament.exports.download', ['export' => 1, 'format' => 'csv']),
            route('filament.imports.failed-rows.download', ['import' => 1]),
        ];

        foreach ($downloads as $download) {
            $this->get($download)->assertForbidden();
        }

        config(['auth.super_user_ids' => [$user->id]]);

        foreach ($downloads as $download) {
            $this->get($download)->assertRedirect(route('profile.show'));
        }
    }

    public function test_unverified_user_cannot_access_admin_panel_when_email_verification_feature_is_not_enabled_in_fortify_config(): void
    {
        config(['fortify.features' => []]);

        $user = User::factory()->unverified()->create();
        config(['auth.super_user_ids' => [$user->id]]);

        $response = $this->actingAs($user)->get('/admin');

        $response->assertForbidden();
    }

    public function test_unverified_user_cannot_access_admin_panel_when_email_verification_feature_is_enabled_in_fortify_config(): void
    {
        if (! FortifyFeatures::enabled(FortifyFeatures::registration())) {
            $this->markTestSkipped('Registration support is not enabled.');
        }

        if (! FortifyFeatures::enabled(FortifyFeatures::emailVerification())) {
            $this->markTestSkipped('Email verification support is not enabled.');
        }

        $user = User::factory()->unverified()->create();
        config(['auth.super_user_ids' => [$user->id]]);

        $response = $this->actingAs($user)->get('/admin');

        $response->assertRedirect('/email/verify'); // Unverified user should be redirected to email verification page
    }

    public function test_verified_panel_user_can_access_the_dashboard_after_totp_but_resource_policies_still_apply(): void
    {
        $authenticator = new Google2FA;
        $secret = $authenticator->generateSecretKey();
        $user = User::factory()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ]); // Verified by default
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $passwordResponse = $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->useBrowserSession($passwordResponse);
        $this->assertGuest();
        $mfaResponse = $this->post(route('two-factor.login.store'), ['code' => $authenticator->getCurrentOtp($secret)])
            ->assertRedirect();
        $this->useBrowserSession($mfaResponse);

        $this->get('/admin')->assertOk();
        $this->get('/admin/users')->assertForbidden();
    }

    public function test_recovery_code_grants_panel_access_only_for_the_authenticated_session(): void
    {
        [$user, $recoveryCode] = $this->signInAsSuperUser();

        $this->assertNotContains($recoveryCode, $user->refresh()->recoveryCodes());
        $this->get('/admin/users')->assertOk();

        $this->post(route('logout'))->assertRedirect();
        $this->actingAs($user)->get('/admin/users')->assertRedirect(route('profile.show'));
    }

    public function test_open_admin_page_rechecks_verification_on_livewire_updates(): void
    {
        if (! FortifyFeatures::enabled(FortifyFeatures::emailVerification())) {
            $this->markTestSkipped('Email verification is not enabled.');
        }

        [$user] = $this->signInAsSuperUser();
        $page = $this->get('/admin')->assertOk();
        $user->update(['email' => 'replacement@example.com']);

        $this->actingAs($user);
        $this->updateDashboard($page)->assertRedirect(route('verification.notice'));
    }

    public function test_open_admin_page_rechecks_mfa_on_livewire_updates(): void
    {
        [$user] = $this->signInAsSuperUser();
        $page = $this->get('/admin')->assertOk();

        $this->post(route('logout'))->assertRedirect();
        $this->actingAs($user);

        $this->updateDashboard($page)->assertRedirect(route('profile.show'));
    }

    /**
     * @param  TestResponse<Response>  $page
     * @return TestResponse<Response>
     */
    private function updateDashboard(TestResponse $page): TestResponse
    {
        preg_match('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
        $snapshot = $matches[1] ?? null;
        $this->assertNotNull($snapshot, 'The admin page did not include a Livewire snapshot.');

        $payload = ['components' => [[
            'snapshot' => html_entity_decode($snapshot, ENT_QUOTES, 'UTF-8'),
            'updates' => [],
            'calls' => [],
        ]]];

        return $this->postJson(route('default-livewire.update'), $payload, [
            'Accept' => '*/*',
            'X-Livewire' => 'true',
        ]);
    }

    public function test_admin_branding_uses_the_configured_palettes_and_dashboard_icon(): void
    {
        $this->signInAsSuperUser();
        $this->get('/admin')->assertOk();

        $panel = Filament::getPanel('admin');
        $this->assertSame(Color::Vermilion, $panel->getColors()['primary']);
        $this->assertSame(Color::WebOrange, $panel->getColors()['secondary']);

        $colors = FilamentColor::getColors();
        foreach (['primary' => Color::Vermilion, 'secondary' => Color::WebOrange] as $name => $palette) {
            foreach ($palette as $shade => $hex) {
                $this->assertSame(FilamentPalette::convertToOklch($hex), $colors[$name][$shade]);
            }
        }

        $this->assertSame(Heroicon::OutlinedBuildingLibrary, Dashboard::getNavigationIcon());
    }

    public function test_filament_authentication_advisory_surfaces_are_disabled(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertFalse($panel->hasLogin());
        $this->assertFalse($panel->hasRegistration());
        $this->assertFalse($panel->hasProfile());
        $this->assertFalse($panel->hasMultiFactorAuthentication());

        $authRoutes = collect(
            Route::getRoutes()->getRoutes()
        )
            ->map(fn ($route) => $route->getName())
            ->filter(fn ($name) => str_starts_with($name ?? '', 'filament.admin.auth.'))
            ->values()
            ->all();

        $this->assertSame(['filament.admin.auth.logout'], $authRoutes);

        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_guest_user_is_redirected_to_login_page(): void
    {
        $response = $this->get('/admin');

        $response->assertRedirect('/login');
    }

    /** @return array{User, string} */
    private function signInAsSuperUser(): array
    {
        $recoveryCode = RecoveryCode::generate();
        $user = User::factory()->create([
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
            'two_factor_recovery_codes' => encrypt(json_encode([$recoveryCode], JSON_THROW_ON_ERROR)),
            'two_factor_confirmed_at' => now(),
        ]);
        config(['auth.super_user_ids' => [$user->id]]);

        $passwordResponse = $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->useBrowserSession($passwordResponse);
        $mfaResponse = $this->post(route('two-factor.login.store'), ['recovery_code' => $recoveryCode])
            ->assertRedirect();
        $this->useBrowserSession($mfaResponse);

        return [$user, $recoveryCode];
    }

    /** @param TestResponse<Response> $response */
    private function useBrowserSession(TestResponse $response): void
    {
        $name = config()->string('session.cookie');
        $value = $response->getCookie($name)?->getValue();
        $this->assertIsString($value);
        $this->withCookie($name, $value);
    }
}
