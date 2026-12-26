# Upgrade guide

## From 2.x to 3.0

Requires elgibor-solution/laravel-support ^1.0 (installed as a dependency), PHP ^8.3, Laravel 12 or 13.

### Config: file and key renamed

```diff
-config/l3.php
+config/loki.php
```

```diff
-config('l3.loki.server')
+config('loki.loki.server')
-config(['l3.batch_size' => 1]);
+config(['loki.batch_size' => 1]);
```

Rename your published file (`mv config/l3.php config/loki.php`) and every `config('l3.…')` read or write in your
app, tests and deploy scripts. The keys inside the file and the env vars (`LOG_SERVER`, `LOG_USERNAME`, …) are
unchanged. `LokiFake::fake($overrides)` keys are unchanged too (they are relative: now applied as `loki.*`).

A leftover `config/l3.php` (any `l3` config key) throws `LegacyConfigException` until it is renamed: on HTTP
requests, in queue workers, scheduled commands (`loki:persist`), `route:cache`/`optimize`/`config:cache` and
`migrate`. Only maintenance commands (`package:discover`, `vendor:publish`, `config:clear`, `cache:clear`,
`optimize:clear`, `route:clear`, `about`, `list`, `help`, `loki:install`) warn instead, so you can fix it.
Run `php artisan config:clear` after renaming if you cache config.

### Publish tag

The legacy tag `laravel-loki-logging` is removed:

```diff
-php artisan vendor:publish --tag=laravel-loki-logging
+php artisan vendor:publish --tag=loki-config    # or: php artisan loki:install
```

### Commands

New `php artisan loki:install [--force]`: publishes `config/loki.php` (kept unless `--force`) and prints the
`logging.php` channel, the `loki:persist` schedule and the env vars to set.

### Unchanged

Class names (`L3Logger`, `L3ServiceProvider`, `L3Persister`, `Testing\LokiFake`), the `loki:persist` command, the
buffer file `storage/logs/loki.log` and the cache key `l3:push-backoff`.

## From 2.0 to 2.1
- `LOG_SERVER` no longer defaults to `https://logging.app`. If you relied on that default, set `LOG_SERVER`
  explicitly; until it is set the handler is a no-op.
- Default `LOG_TIMEOUT` is now 3 s (was 5 s). New `LOG_BATCH_SIZE` (default 100) pushes during long requests/jobs.

## From 1.x to 2.0
- Requires PHP 8.2+, Laravel 12 or 13, Monolog 3.
- If you published the old config to `config/l3config.php`, it was never read. Move it to `config/l3.php`
  (or re-publish) and review the values.
- Basic auth is no longer sent when `LOG_USERNAME` is empty.
- Log-context values are no longer labels by default: they are appended to the line as JSON. List keys you query by
  label in `label_keys`.
- Optionally set `LOG_TIMEOUT` / `LOG_CONNECT_TIMEOUT` / `LOG_BUFFER_MAX_LINES`.

