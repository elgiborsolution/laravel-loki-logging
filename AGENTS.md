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
- `ESolution\LaravelLokiLogging\Testing\LokiFake` — test double for apps (see Testing in apps).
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

- `LokiFake::fake(array $overrides = []): static` — sets `l3.loki.server` to `https://loki.fake` if empty, `l3.batch_size` to 1
  (every record pushed at once), applies `$overrides` as `l3.*` config, forgets resolved log channels (so overrides apply even after the
  channel was used), clears the buffer file and push backoff, and
  stubs only `POST <server>/loki/api/v1/push` with `Http::fake` (composes with your own `Http::fake`; register a
  catch-all `'*'` stub *after* `LokiFake::fake()` or it will answer the push first). Throws `LogicException`
  outside the `testing` environment, since it deletes the buffer file.
- `->failNext(int|\Throwable $statusOrException = 503): static` — next push returns that status (429/5xx: lines
  re-buffered; other 4xx: dropped) or throws.
- `->assertLogged(string $level, ?callable $fn = null)`, `->assertNotLogged(string $level, ?callable $fn = null)` —
  `$fn(string $message, array $context, array $entry): bool`; level is case-insensitive.
- `->assertNothingPushed()` — no push attempted. `->logged(): array` — accepted lines as
  `['level', 'message', 'context', 'labels', 'line', 'time']`.

Your `logging.php` must still route the records to a channel using `L3Logger` (e.g. `LOG_CHANNEL=loki` or a stack).
The real handler, buffer file and `loki:persist` run; only Loki is faked. Lines from a failed push count as logged
only once a later push (e.g. `Artisan::call('loki:persist')`) is accepted.

```php
use ESolution\LaravelLokiLogging\Testing\LokiFake;

public function test_failed_payment_is_logged_to_loki(): void
{
    $loki = LokiFake::fake();               // stubs <l3.loki.server>/loki/api/v1/push, batch_size 1

    $this->postJson('/api/payments/123/fail')->assertOk();

    $loki->assertLogged('error', fn ($message, $context) =>
        $message === 'Payment failed' && $context['payment_id'] === 123);
    $loki->assertNotLogged('critical');
}
```

Without the fake, leave `l3.loki.server` empty in tests: the handler is then a no-op.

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
- `composer install`, `composer test` (PHPUnit + Orchestra Testbench). Tests in `tests/`.
- `composer validate --strict`, `composer audit`.
- CI (`.github/workflows/ci.yml`): PHP 8.3/Laravel 12, PHP 8.4/Laravel 13.
- CHANGELOG.md (Keep a Changelog) entry per release; SemVer; git tags without prefix (`2.1.0`).

### Planned (next major)

- Rename config file/key `l3` to `loki` (and `src/l3config.php` accordingly).
- Remove the legacy `laravel-loki-logging` publish tag.
