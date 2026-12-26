<?php declare(strict_types=1);

namespace ESolution\LaravelLokiLogging;

use ElgiborSolution\Support\Config\LegacyConfig;
use Illuminate\Support\ServiceProvider;

class L3ServiceProvider extends ServiceProvider
{
    public const LOG_LOCATION = 'logs/loki.log';

    public function boot()
    {
        // Renamed in 3.0 (UPGRADE.md): an app config/l3.php fails loudly; maintenance commands only warn.
        LegacyConfig::assertAbsent('elgibor-solution/laravel-loki-logging', 'l3', [
            '' => 'rename config/l3.php to config/loki.php',
        ]);

        $this->publishes([
            __DIR__ . '/../config/loki.php' => config_path('loki.php'),
        ], 'loki-config');
        $this->commands([
            L3Persister::class,
            Console\InstallCommand::class,
        ]);
    }

    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/loki.php', 'loki');

        // Stale config only warns while our own install command runs (the legacy key `l3` is what assertAbsent() checks); everything else throws.
        LegacyConfig::installCommand('l3', 'loki:install');
    }
}
