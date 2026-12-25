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
2. Publish the configuration (optional): `php artisan vendor:publish --tag=laravel-loki-logging` (writes `config/l3.php`)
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
| `context` | `LOG_APP` | Labels added to every line. String values support `{level_name}`, `{message}`, `{channel}`. String values of the log context are added as labels too. | `application`: `LOG_APP` or `APP_NAME`, `type`: `{level_name}` |
| `format` | `LOG_FORMAT` | Line format. | `[{level_name}] {message}` |
| `loki.server` | `LOG_SERVER` | Loki base URL (`/loki/api/v1/push` is appended). | `https://logging.app` |
| `loki.username` | `LOG_USERNAME` | Basic auth user; empty = no auth header. | `null` |
| `loki.password` | `LOG_PASSWORD` | Basic auth password. | `null` |
| `loki.timeout` | `LOG_TIMEOUT` | Request timeout, seconds. | `5` |
| `loki.connect_timeout` | `LOG_CONNECT_TIMEOUT` | Connect timeout, seconds. | `2` |

## Routes and permissions
None. The package ships no HTTP routes.

## Security notes
- The end-of-request push for ERROR logs runs synchronously, bounded by the timeouts above. Keep them small.
- If the push fails, lines stay in the buffer for the next run and the command prints only the HTTP status or
  exception class (no URL, no credentials). The handler never throws out of the request because Loki is down.
- String values in the log context become Loki labels. Do not put secrets or high-cardinality values (ids, tokens)
  in log context sent to this channel.
- Put credentials in `.env`, not in `LOG_SERVER` (avoid `https://user:pass@host`).

## Upgrading to 2.0
- Requires PHP 8.2+, Laravel 12 or 13, Monolog 3.
- If you published the old config to `config/l3config.php`, it was never read. Move it to `config/l3.php`
  (or re-publish) and review the values.
- Basic auth is no longer sent when `LOG_USERNAME` is empty.
- Optionally set `LOG_TIMEOUT` / `LOG_CONNECT_TIMEOUT`.

## Testing
`composer test`
