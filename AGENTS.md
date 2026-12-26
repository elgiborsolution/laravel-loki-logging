# elgibor-solution/laravel-loki-logging

Monolog handler that buffers Laravel log records to a file and pushes them to Grafana Loki in batches.

## Install

```bash
composer require elgibor-solution/laravel-loki-logging
php artisan vendor:publish --tag=loki-config   # optional; writes config/l3.php
```

- Provider `ESolution\LaravelLokiLogging\L3ServiceProvider` is auto-discovered.
- Publish tags: `loki-config` (standard); `laravel-loki-logging` (legacy alias, deprecated, removed next major).
- No migrations.
- Add a channel in `config/logging.php`: `'loki' => ['driver' => 'monolog', 'handler' => \ESolution\LaravelLokiLogging\L3Logger::class]`,
  then use it via `LOG_CHANNEL` or a `stack`.
- Env: `LOG_SERVER` (Loki base URL; empty = handler disabled), optional `LOG_USERNAME` / `LOG_PASSWORD` (basic auth),
  `LOG_APP` (falls back to `APP_NAME`), `LOG_FORMAT`, `LOG_BATCH_SIZE`, `LOG_BUFFER_MAX_LINES`, `LOG_TIMEOUT`, `LOG_CONNECT_TIMEOUT`.
- Schedule the push: `Schedule::command('loki:persist')->everyMinute();`

## Public API

- `ESolution\LaravelLokiLogging\L3Logger` — Monolog `HandlerInterface`. Appends one JSON line per record to
  `storage/logs/loki.log` (`L3ServiceProvider::LOG_LOCATION`). Pushes in-request when `batch_size` records are buffered,
  and at shutdown when the request logged level >= ERROR. `L3Logger::enabled(): bool` is true when `l3.loki.server` is set.
- `ESolution\LaravelLokiLogging\L3Persister` — artisan command `loki:persist`: reads and truncates the buffer, groups lines
  by label set, sends one POST to `<server>/loki/api/v1/push`. Returns success / failure exit code.
- Constant `L3Logger::BACKOFF_KEY` = `l3:push-backoff` (cache key of the 60 s push backoff).

Routes: none.

## Config

`config/l3.php` (config key `l3`, source `src/l3config.php`):

| Key | Meaning |
|---|---|
| `context` | Static labels per line; string values support `{level_name}`, `{message}`, `{channel}`. Default `application` (`LOG_APP`/`APP_NAME`), `type` (`{level_name}`). |
| `label_keys` | Log-context keys promoted to labels (scalar values only); other context is appended to the line as JSON. |
| `buffer_max_lines` | Cap on buffered lines kept after failed pushes; oldest dropped. |
| `batch_size` | Records buffered before an in-request push. |
| `format` | Line format (`[{level_name}] {message}`). |
| `loki` | `server`, `username`, `password`, `timeout` (s, default 3), `connect_timeout` (s, default 2). |

## Permissions

None. The package registers no routes.

## Events

None. No webhooks or callbacks.

## Testing in apps

No fake. Leave `l3.loki.server` empty in tests: the handler is then a no-op (nothing buffered or sent). To assert
pushes, set `l3.loki.server` and use `Http::fake(['<server>/loki/api/v1/push' => Http::response()])`, then run
`Artisan::call('loki:persist')` (pattern in `tests/LokiLoggingTest.php`).

## Invariants (do not break)

- The logger never throws and never logs into itself: failures go to PHP `error_log` with the exception class only.
- No server configured = nothing buffered, nothing sent (no default external endpoint).
- Every push has request and connect timeouts; shutdown pushes are synchronous, so keep them small.
- A failed push (connection error, 429, 5xx) re-buffers lines ahead of newer ones, capped by `buffer_max_lines`;
  other 4xx drop the batch. After a failure, in-request pushes stop for the process and a 60 s cache backoff applies
  to handler pushes (`loki:persist` ignores it); a broken cache must not throw.
- Buffer writes and persist read+truncate are serialised with `flock`.
- Error output never contains the URL or credentials.
- Only `label_keys` become labels (Loki label cardinality).

## Working on this repo

- Default branch `master`.
- PHP via `~/work/tools/xphp`: `composer install`, `composer test` (PHPUnit + Orchestra Testbench). Tests in `tests/`.
- `composer validate --strict`, `composer audit`.
- CI (`.github/workflows/ci.yml`): PHP 8.3/Laravel 12, PHP 8.4/Laravel 13.
- CHANGELOG.md (Keep a Changelog) entry per release; SemVer; git tags without prefix (`2.1.0`).

### Planned (next major)

- Rename config file/key `l3` to `loki` (and `src/l3config.php` accordingly).
- Remove the legacy `laravel-loki-logging` publish tag.
