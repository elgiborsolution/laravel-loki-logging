# Laravel Loki Logging
_Logging to Loki for Laravel 12/13 (Monolog 3)_

Fork of [rdemorais/laravel-loki-logging](https://github.com/rdemorais/laravel-loki-logging), itself a fork of
[devcake-deventer/laravel-loki-logging](https://github.com/devcake-deventer/laravel-loki-logging) by Sven Mol.
MIT licensed, see [LICENSE](LICENSE).

## How it works
Log records are appended to a buffer file (`storage/logs/loki.log`). The `loki:persist` command pushes the buffer to
Loki in one request. When a request logs something at ERROR or above, the buffer is also pushed at the end of that
request (shutdown function).

## Install
1. `composer require elgibor-solution/laravel-loki-logging`
2. Publish the configuration (optional): `php artisan vendor:publish --tag=loki-config` (writes `config/loki.php`, config key `loki`;
   an existing `config/l3.php` from older versions keeps working, see Upgrading).
   The old tag `laravel-loki-logging` still works but is deprecated and will be removed in the next major version.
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

## Routes and permissions
None. The package ships no HTTP routes.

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

## Upgrading to 2.3 (config key rename, non-breaking)
- The config key is now `loki` (file `config/loki.php`), matching the `loki-config` publish tag. The old key `l3`
  is deprecated and removed in the next major.
- A published `config/l3.php` still works: at boot its values are merged on top of `loki`. To migrate, rename the
  file to `config/loki.php` (contents unchanged).
- The package reads only `loki.*`. Code that changes the config at runtime, after boot (e.g.
  `config(['l3.loki.server' => null])` in tests), must use the new key: `config(['loki.loki.server' => null])`.
- If your app already has an unrelated `config/loki.php` (another Loki package), its values now mix with this
  package's defaults; keep this package's settings in `config/l3.php` until you resolve the clash.

## Upgrading to 2.1
- `LOG_SERVER` no longer defaults to `https://logging.app`. If you relied on that default, set `LOG_SERVER`
  explicitly; until it is set the handler is a no-op.
- Default `LOG_TIMEOUT` is now 3 s (was 5 s). New `LOG_BATCH_SIZE` (default 100) pushes during long requests/jobs.

## Upgrading to 2.0
- Requires PHP 8.2+, Laravel 12 or 13, Monolog 3.
- If you published the old config to `config/l3config.php`, it was never read. Move it to `config/l3.php`
  (or re-publish) and review the values.
- Basic auth is no longer sent when `LOG_USERNAME` is empty.
- Log-context values are no longer labels by default: they are appended to the line as JSON. List keys you query by
  label in `label_keys`.
- Optionally set `LOG_TIMEOUT` / `LOG_CONNECT_TIMEOUT` / `LOG_BUFFER_MAX_LINES`.

## Testing
`composer test`
