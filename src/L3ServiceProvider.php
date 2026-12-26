<?php declare(strict_types=1);

namespace ESolution\LaravelLokiLogging;

use Illuminate\Support\ServiceProvider;

class L3ServiceProvider extends ServiceProvider
{
    public const LOG_LOCATION = 'logs/loki.log';

    public function boot()
    {
        // Deprecated key `l3` (published config/l3.php): still honoured, removed next major.
        if (is_array($old = config('l3'))) {
            config(['loki' => array_replace_recursive(config('loki', []), $old)]);
        }

        $this->publishes([
            __DIR__ . '/l3config.php' => config_path('loki.php')
        ], ['loki-config', 'laravel-loki-logging']); // `laravel-loki-logging` tag: deprecated, removed next major
        $this->commands([
            L3Persister::class
        ]);
    }

    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__ . '/l3config.php',
            'loki'
        );
    }
}
