<?php

namespace ESolution\LaravelLokiLogging\Tests;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\LaravelLokiLogging\L3ServiceProvider;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\TestCase;

/** 3.0 breaks: config key `l3` renamed to `loki` (fails loudly), install command. */
class UpgradeTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [L3ServiceProvider::class];
    }

    /** @param  string  $command  artisan command in argv (LegacyConfig only warns in maintenance commands) */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new L3ServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    public function test_config_is_merged_under_the_loki_key_only(): void
    {
        $this->assertSame(10000, config('loki.buffer_max_lines'));
        $this->assertArrayHasKey('server', config('loki.loki'));
        $this->assertNull(config('l3'));

        $this->bootProviderAgain(console: false);
        $this->addToAssertionCount(1);
    }

    public function test_an_old_config_l3_php_fails_except_in_maintenance_commands(): void
    {
        config(['l3' => ['loki' => ['server' => 'https://loki.example']]]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('rename config/l3.php to config/loki.php', $e->getMessage());
        }

        foreach (['loki:persist', 'route:cache', 'config:cache', 'queue:work'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'package:discover');
        $this->bootProviderAgain(console: true, command: 'loki:install');
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('loki.php');
        File::delete($target);

        try {
            $this->artisan('loki:install')
                ->expectsOutputToContain("'handler' => ESolution\\LaravelLokiLogging\\L3Logger::class")
                ->expectsOutputToContain('loki:persist')
                ->expectsOutputToContain('LOG_SERVER')
                ->assertSuccessful();
            $this->assertFileExists($target);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('loki:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));

            $this->artisan('loki:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
        } finally {
            File::delete($target);
        }
    }

    public function test_only_this_packages_install_command_warns(): void
    {
        config(['l3' => ['loki' => ['server' => 'https://loki.example']]]);

        foreach (['passport:install', 'chatwoot:install', 'migrate'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'loki:install');
        Log::shouldHaveReceived('warning')->once();
    }
}
