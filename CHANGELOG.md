# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [2.0.0] - Unreleased

### Changed
- Requires PHP ^8.2, Laravel 12/13 and Monolog 3 (handler takes `LogRecord`). Laravel 8/9 and Monolog 2 dropped.
- `loki:persist` sends one batched push per run (grouped by labels) instead of one HTTP request per line.
- Basic auth is only sent when `LOG_USERNAME` is set.
- Any level >= ERROR (not only `ERROR`) triggers the end-of-request push.

### Fixed
- Loki push has a timeout (`LOG_TIMEOUT`, default 5 s) and connect timeout (`LOG_CONNECT_TIMEOUT`, default 2 s); a slow or down Loki can no longer hang a request at shutdown.
- A failed push no longer loses the buffered lines (they are kept for the next run) and no longer throws out of the shutdown handler.
- Push failures report only the HTTP status / exception class, never URL or credentials.
- Buffer writes and the persist read+truncate are locked (`flock`), so lines written during a persist are not lost.
- `vendor:publish` now writes `config/l3.php` (the key the package reads); previously it wrote `config/l3config.php`, which was ignored.

### Added
- LICENSE (MIT, matching upstream devcake-deventer/laravel-loki-logging), tests (Testbench), CI.
