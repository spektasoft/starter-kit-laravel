<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

class ArtisanControllerTest extends TestCase
{
    use RefreshDatabase;

    protected string $envPath;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.key' => 'artisan-controller-test-key']);

        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR
            .'artisan-controller-'.bin2hex(random_bytes(16));

        $this->assertTrue(mkdir($directory, 0700));

        $this->beforeApplicationDestroyed(
            static fn () => (new Filesystem)->deleteDirectory($directory)
        );

        $this->app->useEnvironmentPath($directory);
        $this->app->loadEnvironmentFrom('.env.controller-test');

        $this->envPath = $this->app->environmentFilePath();

        $content = 'APP_KEY='.Config::string('app.key')."\n"
            ."FIXTURE_SENTINEL=preserved\n";

        $this->assertSame(strlen($content), file_put_contents($this->envPath, $content));
    }

    public function test_should_fail_if_config_is_disabled(): void
    {
        config(['api.artisan' => false]);
        $response = $this->postJson(route('api.v1.artisan.key.generate'), [
            'api_key' => config('api.key'),
        ]);

        $response->assertMethodNotAllowed();
    }

    public function test_production_blocks_every_artisan_route_even_with_a_valid_key(): void
    {
        $this->setEnvironment('production');
        config(['api.artisan' => true]);
        Artisan::shouldReceive('call')->never();

        foreach ($this->artisanRoutes() as $route) {
            $this->postJson(route($route), [
                'api_key' => config('api.key'),
            ])->assertMethodNotAllowed();
        }
    }

    public function test_unrecognized_environment_blocks_artisan_routes(): void
    {
        $this->setEnvironment('staging');
        config(['api.artisan' => true]);
        Artisan::shouldReceive('call')->never();

        foreach ($this->artisanRoutes() as $route) {
            $this->postJson(route($route), [
                'api_key' => config('api.key'),
            ])->assertMethodNotAllowed();
        }
    }

    public function test_should_fail_if_api_key_is_invalid(): void
    {
        config(['api.artisan' => true]);
        $response = $this->postJson(route('api.v1.artisan.key.generate'), [
            'api_key' => 'wrong-api-key',
        ]);

        $response->assertUnauthorized();
    }

    public function test_key_generate_should_success(): void
    {
        $originalContent = file_get_contents($this->envPath);
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->once();
        $logger->shouldReceive('critical')->once()->with(
            'Artisan command completed via API.',
            [
                'command' => 'key:generate',
                'outcome' => 'success',
                'exit_code' => 0,
            ]
        );
        Log::swap($logger);

        config(['api.artisan' => true]);
        $response = $this->postJson(route('api.v1.artisan.key.generate'), [
            'api_key' => config('api.key'),
        ]);

        $response->assertSuccessful();

        $content = file_get_contents($this->envPath);

        $this->assertNotSame($originalContent, $content);
        $this->assertSame(
            'APP_KEY='.Config::string('app.key')."\n"
                ."FIXTURE_SENTINEL=preserved\n",
            $content
        );
        $this->assertMatchesRegularExpression(
            '/\AAPP_KEY=base64:[A-Za-z0-9+\/]+={0,2}\n'
                .'FIXTURE_SENTINEL=preserved\n\z/',
            $content
        );
    }

    public function test_migrate_should_success(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->once();
        $logger->shouldReceive('critical')->once()->with(
            'Artisan command completed via API.',
            [
                'command' => 'migrate --force',
                'outcome' => 'success',
                'exit_code' => 0,
            ]
        );
        Log::swap($logger);
        Artisan::shouldReceive('call')
            ->once()
            ->with('migrate --force')
            ->andReturn(0);
        config(['api.artisan' => true]);
        $response = $this->postJson(route('api.v1.artisan.migrate'), [
            'api_key' => config('api.key'),
        ]);

        $response->assertOk()->assertExactJson([
            'status' => 'success',
            'command' => 'migrate --force',
        ]);
    }

    public function test_storage_link_should_success(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->once();
        $logger->shouldReceive('info')->once()->with(
            'Artisan command completed via API.',
            [
                'command' => 'storage:link',
                'outcome' => 'success',
                'exit_code' => 0,
            ]
        );
        Log::swap($logger);
        Artisan::shouldReceive('call')
            ->once()
            ->with('storage:link')
            ->andReturn(0);
        config(['api.artisan' => true]);
        $response = $this->postJson(route('api.v1.artisan.storage.link'), [
            'api_key' => config('api.key'),
        ]);

        $response->assertOk()->assertExactJson([
            'status' => 'success',
            'command' => 'storage:link',
        ]);
    }

    public function test_nonzero_exit_is_a_generic_failure_without_command_output(): void
    {
        $fakeOutput = 'PRIVATE_OUTPUT_SENTINEL';
        Artisan::shouldReceive('call')
            ->once()
            ->with('optimize')
            ->andReturn(17);
        Artisan::shouldReceive('output')->never()->andReturn($fakeOutput);
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->once();
        $logger->shouldReceive('error')->once()->with(
            'Artisan command failed via API.',
            [
                'command' => 'optimize',
                'outcome' => 'failure',
                'exit_code' => 17,
            ]
        );
        Log::swap($logger);
        config(['api.artisan' => true]);

        $response = $this->postJson(route('api.v1.artisan.optimize'), [
            'api_key' => config('api.key'),
        ]);

        $response->assertInternalServerError()->assertExactJson([
            'status' => 'error',
            'command' => 'optimize',
            'message' => 'The command failed.',
        ])->assertDontSee($fakeOutput);
    }

    public function test_exception_is_a_generic_failure_without_exception_details(): void
    {
        $fakeOutput = 'PRIVATE_EXCEPTION_OUTPUT_SENTINEL';
        $exceptionText = 'PRIVATE_EXCEPTION_SENTINEL';
        Artisan::shouldReceive('call')
            ->once()
            ->with('seed:permissions')
            ->andThrow(new RuntimeException($exceptionText));
        Artisan::shouldReceive('output')->never()->andReturn($fakeOutput);
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->once();
        $logger->shouldReceive('error')->once()->with(
            'Artisan command failed via API.',
            [
                'command' => 'seed:permissions',
                'outcome' => 'failure',
            ]
        );
        Log::swap($logger);
        config(['api.artisan' => true]);

        $response = $this->postJson(route('api.v1.artisan.seed.permissions'), [
            'api_key' => config('api.key'),
        ]);

        $response->assertInternalServerError()->assertExactJson([
            'status' => 'error',
            'command' => 'seed:permissions',
            'message' => 'The command failed.',
        ])->assertDontSee($fakeOutput)->assertDontSee($exceptionText);
    }

    public function test_throttle_should_limit_requests(): void
    {
        config(['api.artisan' => true]);

        /** @var int */
        $limit = config('api.limit_per_minute', 5);

        foreach (range(0, $limit) as $i) {
            $response = $this->postJson(route('api.v1.artisan.key.generate'), [
                'api_key' => config('api.key'),
            ]);

            if ($i < $limit) {
                $response->assertSuccessful();
            } else {
                $response->assertTooManyRequests();
            }
        }
    }

    /** @return array<string> */
    private function artisanRoutes(): array
    {
        return [
            'api.v1.artisan.key.generate',
            'api.v1.artisan.migrate',
            'api.v1.artisan.optimize',
            'api.v1.artisan.seed.permissions',
            'api.v1.artisan.storage.link',
        ];
    }

    private function setEnvironment(string $environment): void
    {
        $this->app->detectEnvironment(static fn (): string => $environment);
    }
}
