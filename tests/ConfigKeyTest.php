<?php

namespace ESolution\LaravelLokiLogging\Tests;

use ESolution\LaravelLokiLogging\L3Logger;
use ESolution\LaravelLokiLogging\L3ServiceProvider;
use Orchestra\Testbench\TestCase;

class ConfigKeyTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [L3ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        if ($this->name() === 'test_legacy_l3_config_overrides_the_new_key') {
            // What an app with a published config/l3.php has before providers boot.
            $app['config']->set('l3', ['batch_size' => 5, 'loki' => ['server' => 'https://legacy.test']]);
        }
    }

    public function test_package_defaults_are_under_the_new_key(): void
    {
        $this->assertSame(10000, (int) config('loki.buffer_max_lines'));
        $this->assertSame(3, (int) config('loki.loki.timeout'));
        $this->assertFalse(L3Logger::enabled());
    }

    public function test_legacy_l3_config_overrides_the_new_key(): void
    {
        $this->assertSame(5, config('loki.batch_size'));
        $this->assertSame('https://legacy.test', config('loki.loki.server'));
        $this->assertSame(3, (int) config('loki.loki.timeout'));
        $this->assertTrue(L3Logger::enabled());
    }
}
