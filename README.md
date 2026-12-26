# Laravel Loki Logging
_Logging to Loki for Laravel 12/13 (Monolog 3)_

Fork of [rdemorais/laravel-loki-logging](https://github.com/rdemorais/laravel-loki-logging), itself a fork of
[devcake-deventer/laravel-loki-logging](https://github.com/devcake-deventer/laravel-loki-logging) by Sven Mol.
Apache-2.0 licensed, see [LICENSE](LICENSE) (fork of an MIT-licensed upstream, see [NOTICE](NOTICE)).

## How it works
Log records are appended to a buffer file (`storage/logs/loki.log`). The `loki:persist` command pushes the buffer to
Loki in one request. When a request logs something at ERROR or above, the buffer is also pushed at the end of that
request (shutdown function).

## Installation
Requires PHP 8.3+, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.0 (installed as a dependency).

1. `composer require elgibor-solution/laravel-loki-logging`
2. `php artisan loki:install` publishes `config/loki.php` (tag `loki-config`; existing file kept unless `--force`)
   and prints steps 3 to 5. Publishing is optional: without it the package defaults below apply.
3. Add a channel in `config/logging.php`:
   ```php
   'loki' => [
     'driver' => 'monolog',
     'handler' => \ESolution\LaravelLokiLogging\L3Logger::class,
   ],
   ```
4. Configure `LOG_CHANNEL` (or add `loki` to your `stack`), `LOG_SERVER`, and `LOG_USERNAME` / `LOG_PASSWORD` if your
   Loki needs basic auth. Ensure `APP_NAME` is set; if it cannot be changed, use `LOG_APP`.
5. Schedule the push, e.g. in `routes/console.php`: `Schedule::command('loki:persist')->everyMinute();`
6. `Log::info('Hello Loki!');`

## Configuration
Config file `config/loki.php`, key `loki` (e.g. `config('loki.loki.server')`).

| Key | Env | Description | Default |
|---|---|---|---|
| `context` | `LOG_APP` | Static labels added to every line. String values support `{level_name}`, `{message}`, `{channel}`. | `application`: `LOG_APP` or `APP_NAME`, `type`: `{level_name}` |
| `label_keys` | | Log-context keys promoted to labels (scalar values only). All other context is appended to the line as JSON. Keep these low-cardinality. | `[]` |
| `buffer_max_lines` | `LOG_BUFFER_MAX_LINES` | Max buffered lines kept while Loki is unreachable; oldest dropped beyond this (the command reports the count). | `10000` |
| `batch_size` | `LOG_BATCH_SIZE` | Push in-request once this many records are buffered (besides the end-of-request push after an ERROR). | `100` |
| `format` | `LOG_FORMAT` | Line format. | `[{level_name}] {message}` |
| `loki.server` | `LOG_SERVER` | Loki base URL (`/loki/api/v1/push` is appended). Empty = handler disabled: nothing is buffered or sent. | `null` |
| `loki.username` | `LOG_USERNAME` | Basic auth user; empty = no auth header. | `null` |
| `loki.password` | `LOG_PASSWORD` | Basic auth password. | `null` |
| `loki.timeout` | `LOG_TIMEOUT` | Request timeout, seconds. | `3` |
| `loki.connect_timeout` | `LOG_CONNECT_TIMEOUT` | Connect timeout, seconds. | `2` |

## Routes
None. The package ships no HTTP routes, so `ELGIBOR_RESPONSE_ENVELOPE` does not apply.

## Permissions
None.

## Events
None.

## Security notes
- The end-of-request push for ERROR logs runs synchronously, bounded by the timeouts above. Keep them small.
  After a failed push, the handler stops in-request pushes for the rest of the process and backs off 60 s (cache key
  `l3:push-backoff`) for all handler pushes; lines stay buffered for `loki:persist`.
- If the push fails with a connection error, 429 or 5xx, lines stay in the buffer (capped by `buffer_max_lines`) for
  the next run. Other 4xx responses drop the batch, since a retry would fail again. The command prints only the HTTP
  status or exception class (no URL, no credentials). The handler never throws: buffer or push failures are swallowed and reported via PHP `error_log` (class name only).
- Log context is written into the log line as JSON (only `label_keys` become labels). Do not put secrets in log
  context sent to this channel.
- Put credentials in `.env`, not in `LOG_SERVER` (avoid `https://user:pass@host`).

## Testing
In your app, `LokiFake` captures what the handler pushes to Loki (no network):

```php
use ESolution\LaravelLokiLogging\Testing\LokiFake;

public function test_failed_payment_is_logged_to_loki(): void
{
    $loki = LokiFake::fake();               // stubs <loki.loki.server>/loki/api/v1/push, batch_size 1

    $this->postJson('/api/payments/123/fail')->assertOk();

    $loki->assertLogged('error', fn ($message, $context) =>
        $message === 'Payment failed' && $context['payment_id'] === 123);
    $loki->assertNotLogged('critical');
}
```

- `LokiFake::fake(array $overrides = []): static` — sets `loki.loki.server` to `https://loki.fake` if empty, `loki.batch_size` to 1
  (every record pushed at once), applies `$overrides` as `loki.*` config, forgets resolved log channels (so overrides apply even after the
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

This package: `composer test`, `composer analyse` (PHPStan level 5). CI runs PHP 8.3 and 8.4 against Laravel 12 and
13; PHPStan and the README lint run in the PHP 8.4 / Laravel 13 cell.

## Upgrading
3.0 renames the config file and key: `config/l3.php` → `config/loki.php`, `config('l3.*')` → `config('loki.*')`; a
leftover `config/l3.php` fails loudly with `LegacyConfigException`. The `laravel-loki-logging` publish tag is
removed (use `loki-config` or `php artisan loki:install`); PHP 8.3+. Class names, the `loki:persist` command, env
vars and the buffer/backoff keys are unchanged. Step-by-step: [UPGRADE.md](UPGRADE.md).
