<?php

namespace Tests\Feature;

use App\Support\CorsOriginAllowlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SecurityConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cors_origin_allowlist_accepts_empty_and_valid_origins(): void
    {
        $this->assertSame([], CorsOriginAllowlist::parse(''));
        $this->assertSame([], CorsOriginAllowlist::parse(' , , '));
        $this->assertSame([
            'https://frontend.example.com',
            'http://127.0.0.1:8081',
            'http://192.168.1.2:8081',
        ], CorsOriginAllowlist::parse(' https://frontend.example.com, http://127.0.0.1:8081, http://192.168.1.2:8081 '));
    }

    public function test_cors_origin_allowlist_trims_and_deduplicates_origins(): void
    {
        $this->assertSame(
            ['https://frontend.example.com', 'https://admin.example.com:8443'],
            CorsOriginAllowlist::parse(' https://frontend.example.com,https://admin.example.com:8443,https://frontend.example.com '),
        );
    }

    public function test_cors_origin_allowlist_normalizes_scheme_host_and_default_ports(): void
    {
        $this->assertSame([
            'https://frontend.example.com',
            'http://localhost',
        ], CorsOriginAllowlist::parse('HTTPS://FRONTEND.EXAMPLE.COM:443,https://frontend.example.com,http://LOCALHOST:80'));
    }

    #[DataProvider('malformedOriginProvider')]
    public function test_cors_origin_allowlist_rejects_malformed_origins(string $origin): void
    {
        $this->expectException(InvalidArgumentException::class);

        CorsOriginAllowlist::parse($origin);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedOriginProvider(): array
    {
        return [
            'wildcard' => ['*'],
            'null origin' => ['null'],
            'host only' => ['frontend.example.com'],
            'credentials' => ['https://user:password@frontend.example.com'],
            'path' => ['https://frontend.example.com/app'],
            'query' => ['https://frontend.example.com?next=/app'],
            'fragment' => ['https://frontend.example.com#section'],
            'unsupported scheme' => ['ftp://frontend.example.com'],
            'invalid port' => ['https://frontend.example.com:65536'],
            'wildcard host' => ['https://*.example.com'],
            'invalid numeric host' => ['https://999.999.999.999'],
        ];
    }

    public function test_cors_and_sanctum_use_independent_origin_syntax(): void
    {
        $corsConfig = $this->loadConfigurationWithEnvironment('cors', [
            'APP_ENV' => 'testing',
            'CORS_ALLOWED_ORIGINS' => 'https://frontend.example.com',
        ]);

        $this->assertSame(['https://frontend.example.com'], $corsConfig['allowed_origins']);
        $this->assertSame([], config('cors.allowed_origins_patterns'));

        $sanctumConfig = $this->loadConfigurationWithEnvironment('sanctum', [
            'APP_ENV' => 'testing',
            'CORS_ALLOWED_ORIGINS' => 'https://frontend.example.com',
            'SANCTUM_STATEFUL_DOMAINS' => null,
        ]);
        $statefulDomains = $sanctumConfig['stateful'];
        $this->assertIsArray($statefulDomains);
        $this->assertNotContains('https://frontend.example.com', $statefulDomains);
        $this->assertContains('localhost', $statefulDomains);

        $sanctumOnlyConfig = $this->loadConfigurationWithEnvironment('cors', [
            'APP_ENV' => 'testing',
            'CORS_ALLOWED_ORIGINS' => null,
            'SANCTUM_STATEFUL_DOMAINS' => 'frontend.example.com:8081',
        ]);

        $this->assertSame([], $sanctumOnlyConfig['allowed_origins']);
    }

    public function test_malformed_cors_configuration_fails_during_loading(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->loadConfigurationWithEnvironment('cors', [
            'APP_ENV' => 'production',
            'CORS_ALLOWED_ORIGINS' => 'https://*.example.com',
        ]);
    }

    public function test_production_cors_configuration_rejects_http_origins(): void
    {
        try {
            $this->loadConfigurationWithEnvironment('cors', [
                'APP_ENV' => 'production',
                'CORS_ALLOWED_ORIGINS' => 'https://frontend.example.com,http://localhost:8081',
            ]);
            $this->fail('Production CORS configuration accepted an HTTP origin.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Invalid CORS_ALLOWED_ORIGINS entry at position 2.', $exception->getMessage());
        }
    }

    public function test_cors_configuration_defaults_to_production_when_app_env_is_unset(): void
    {
        try {
            $this->loadConfigurationWithEnvironment('cors', [
                'APP_ENV' => null,
                'CORS_ALLOWED_ORIGINS' => 'http://localhost:8081',
            ]);
            $this->fail('CORS configuration accepted an HTTP origin when APP_ENV was unset.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Invalid CORS_ALLOWED_ORIGINS entry at position 1.', $exception->getMessage());
        }
    }

    public function test_local_cors_configuration_accepts_http_origins(): void
    {
        $corsConfig = $this->loadConfigurationWithEnvironment('cors', [
            'APP_ENV' => 'local',
            'CORS_ALLOWED_ORIGINS' => 'http://localhost:8081',
        ]);

        $this->assertSame(['http://localhost:8081'], $corsConfig['allowed_origins']);
    }

    public function test_invalid_cors_error_identifies_position_without_echoing_origin(): void
    {
        $credentialBearingOrigin = 'https://user:secret@example.com';

        $process = $this->runConfigurationProcessWithEnvironment('cors', [
            'APP_ENV' => 'local',
            'CORS_ALLOWED_ORIGINS' => $credentialBearingOrigin,
        ]);

        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString(
            'Invalid CORS_ALLOWED_ORIGINS entry at position 1.',
            $process->getErrorOutput(),
        );
        $this->assertStringNotContainsString('secret', $process->getErrorOutput());
        $this->assertStringNotContainsString($credentialBearingOrigin, $process->getErrorOutput());
    }

    public function test_production_configuration_forces_secure_session_and_hides_debug(): void
    {
        $sessionConfig = $this->loadConfigurationWithEnvironment('session', [
            'APP_ENV' => 'production',
            'SESSION_SECURE_COOKIE' => 'false',
            'SESSION_HTTP_ONLY' => 'false',
        ]);
        $appConfig = $this->loadConfigurationWithEnvironment('app', [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'true',
            'APP_URL' => 'https://app.example.com',
        ]);

        $this->assertTrue($sessionConfig['secure']);
        $this->assertTrue($sessionConfig['http_only']);
        $this->assertSame('lax', $sessionConfig['same_site']);
        $this->assertFalse($appConfig['debug']);
    }

    public function test_local_http_configuration_keeps_session_cookie_usable(): void
    {
        $sessionConfig = $this->loadConfigurationWithEnvironment('session', [
            'APP_ENV' => 'local',
            'SESSION_SECURE_COOKIE' => 'false',
        ]);

        $this->assertFalse($sessionConfig['secure']);
        $this->assertTrue($sessionConfig['http_only']);
    }

    public function test_production_configuration_rejects_an_http_app_url(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->loadConfigurationWithEnvironment('app', [
            'APP_ENV' => 'production',
            'APP_URL' => 'http://app.example.com',
        ]);
    }

    public function test_session_issuing_response_sets_secure_http_only_lax_cookie(): void
    {
        config([
            'session.driver' => 'array',
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
        ]);

        $response = $this->get('/sanctum/csrf-cookie');
        $cookies = $response->headers->getCookies();
        $sessionCookie = collect($cookies)->first(
            fn ($cookie) => $cookie->getName() === config('session.cookie'),
        );

        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isSecure());
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $sessionCookie->getSameSite()));
    }

    public function test_approved_origin_gets_credentialed_cors_on_actual_and_preflight_requests(): void
    {
        config(['cors.allowed_origins' => ['https://frontend.example.com']]);

        $this->withHeader('Origin', 'https://frontend.example.com')
            ->postJson('/api/v1/login', [])
            ->assertHeader('Access-Control-Allow-Origin', 'https://frontend.example.com')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $this->call('OPTIONS', '/api/v1/login', server: [
            'HTTP_ORIGIN' => 'https://frontend.example.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token',
        ])
            ->assertHeader('Access-Control-Allow-Origin', 'https://frontend.example.com')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_denied_origin_gets_no_cors_access_grant(): void
    {
        config(['cors.allowed_origins' => [
            'https://frontend.example.com',
            'https://admin.example.com',
        ]]);

        $response = $this->withHeader('Origin', 'https://attacker.example.net')
            ->postJson('/api/v1/login', []);

        $this->assertFalse(
            $response->headers->has('Access-Control-Allow-Origin'),
            'Unexpected allow-origin header: '.$response->headers->get('Access-Control-Allow-Origin'),
        );
        $this->assertFalse(
            $response->headers->has('Access-Control-Allow-Credentials'),
            'Unexpected allow-credentials header: '.$response->headers->get('Access-Control-Allow-Credentials'),
        );
    }

    public function test_cors_requires_exact_scheme_host_and_port_match(): void
    {
        config(['cors.allowed_origins' => [
            'https://frontend.example.com:8443',
            'https://admin.example.com',
        ]]);

        $response = $this->withHeader('Origin', 'https://frontend.example.com')
            ->postJson('/api/v1/login', []);

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    /**
     * @param  array<string, string|null>  $environment
     * @return array<string, mixed>
     */
    private function loadConfigurationWithEnvironment(string $name, array $environment): array
    {
        $process = $this->runConfigurationProcessWithEnvironment($name, $environment);

        if (! $process->isSuccessful()) {
            foreach (['APP_URL must use HTTPS in production.', 'Invalid CORS_ALLOWED_ORIGINS entry at position'] as $message) {
                if (str_contains($process->getErrorOutput(), $message)) {
                    if (str_contains($message, 'position')) {
                        preg_match('/Invalid CORS_ALLOWED_ORIGINS entry at position (\d+)/', $process->getErrorOutput(), $matches);

                        throw new InvalidArgumentException(sprintf(
                            'Invalid CORS_ALLOWED_ORIGINS entry at position %s.',
                            $matches[1] ?? 'unknown',
                        ));
                    }

                    throw new InvalidArgumentException($message);
                }
            }

            $this->fail($process->getErrorOutput().$process->getOutput());
        }

        $configuration = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($configuration)) {
            throw new \RuntimeException('Configuration output was not a JSON object.');
        }

        $result = [];

        foreach ($configuration as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string|null>  $environment
     */
    private function runConfigurationProcessWithEnvironment(string $name, array $environment): Process
    {
        $basePath = dirname(__DIR__, 2);
        $configurationPath = "$basePath/config/$name.php";
        $autoloadPath = "$basePath/vendor/autoload.php";
        $unsetEnvironment = '';

        foreach ($environment as $key => $value) {
            if ($value !== null) {
                continue;
            }

            $quotedKey = var_export($key, true);
            $unsetEnvironment .= sprintf(
                'putenv(%1$s); unset($_ENV[%1$s], $_SERVER[%1$s]);',
                $quotedKey,
            );
            unset($environment[$key]);
        }

        $bootstrapConfig = $name === 'sanctum'
            ? '$app->instance("config", new Illuminate\\Config\\Repository(["app" => ["url" => "http://localhost"]]));'
            : '';

        $script = sprintf(
            'require %s; %s $app = new Illuminate\\Foundation\\Application(%s); %s echo json_encode(require %s, JSON_THROW_ON_ERROR);',
            var_export($autoloadPath, true),
            $unsetEnvironment,
            var_export($basePath, true),
            $bootstrapConfig,
            var_export($configurationPath, true),
        );
        $process = new Process([PHP_BINARY, '-r', $script], $basePath, $environment);
        $process->run();

        return $process;
    }
}
