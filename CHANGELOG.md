# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-2x-to-30).
- Config file and key renamed `l3` → `loki` (`config/loki.php`, `config('loki.*')`; package source moved from
  `src/l3config.php` to `config/loki.php`). A leftover `l3` config throws `LegacyConfigException` (maintenance
  commands only warn). `LokiFake::fake()` overrides now apply as `loki.*`.
- Removed the legacy publish tag alias `laravel-loki-logging` (use `loki-config`).
- Requires PHP ^8.3 and `elgibor-solution/laravel-support` ^1.0.

### Added
- `php artisan loki:install [--force]`.
- UPGRADE.md, PHPStan level 5 (`composer analyse`, baseline), README lint, Dependabot, CODEOWNERS; CI runs
  PHP 8.3/8.4 × Laravel 12/13.

## [2.3.0] - 2026-12-26

### Added
- `ESolution\LaravelLokiLogging\Testing\LokiFake` for app tests: `LokiFake::fake()` stubs the Loki push endpoint via `Http::fake` (real handler and `loki:persist` run), `failNext()`, `assertLogged(level, fn)`, `assertNotLogged()`, `assertNothingPushed()`, `logged()`. Refuses to run outside tests (it deletes the buffer file) and forgets resolved log channels so `l3.*` overrides apply.

## [2.2.1] - 2026-12-26

### Changed
- License is Apache-2.0 everywhere: `composer.json` and the LICENSE file now agree. The upstream MIT notice is kept in `LICENSE-MIT-UPSTREAM` and `NOTICE`.

## [2.2.0] - 2026-12-26

### Added
- Standard publish tag `loki-config` for the config file.
- `AGENTS.md`, `CLAUDE.md` and `llms.txt` describing the package for developers and AI agents.

### Deprecated
- The `laravel-loki-logging` publish tag. It still works and will be removed in the next major version.

## [2.1.0] - 2026-12-26

### Changed
- **Behavior change:** `loki.server` (`LOG_SERVER`) no longer defaults to the external `https://logging.app`. Unset/empty = handler disabled (nothing buffered, nothing sent, `loki:persist` is a no-op). Set `LOG_SERVER` to keep shipping logs.
- Default request timeout lowered to 3 s (`LOG_TIMEOUT`); connect timeout stays 2 s.

### Added
- `batch_size` (`LOG_BATCH_SIZE`, default 100): the handler pushes once this many records are buffered instead of only at the end of the request.

### Fixed
- After a failed push the handler stops pushing mid-request for the rest of the process and sets a 60 s cache backoff (`l3:push-backoff`) that in-request and end-of-request pushes respect, so a down Loki no longer stalls every batch. `loki:persist` ignores the backoff; a broken cache never throws.
- The handler never throws: buffer-write and push failures are swallowed and reported via `error_log` (exception class / HTTP status only). The buffer file is opened lazily, so an unwritable `storage/logs` no longer breaks logger construction.

## [2.0.0] - 2026-12-25

### Changed
- Requires PHP ^8.2, Laravel 12/13 and Monolog 3 (handler takes `LogRecord`). Laravel 8/9 and Monolog 2 dropped.
- `loki:persist` sends one batched push per run (grouped by labels) instead of one HTTP request per line.
- Basic auth is only sent when `LOG_USERNAME` is set.
- Log-context values no longer become Loki labels automatically: only keys listed in `label_keys` do; the rest is appended to the line as JSON (non-string values included, normalized).
- Any level >= ERROR (not only `ERROR`) triggers the end-of-request push.

### Fixed
- Loki push has a timeout (`LOG_TIMEOUT`, default 5 s) and connect timeout (`LOG_CONNECT_TIMEOUT`, default 2 s); a slow or down Loki can no longer hang a request at shutdown.
- A failed push (connection error, 429, 5xx) no longer loses the buffered lines; they are kept for the next run, capped by `buffer_max_lines` (`LOG_BUFFER_MAX_LINES`, default 10000; oldest dropped, count reported). Other 4xx drop the batch. The shutdown handler no longer throws.
- Push failures report only the HTTP status / exception class, never URL or credentials.
- Buffer writes and the persist read+truncate are locked (`flock`), so lines written during a persist are not lost.
- `vendor:publish` now writes `config/l3.php` (the key the package reads); previously it wrote `config/l3config.php`, which was ignored.

### Added
- LICENSE (MIT, matching upstream devcake-deventer/laravel-loki-logging), tests (Testbench), CI.
