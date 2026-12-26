<?php declare(strict_types=1);

namespace ESolution\LaravelLokiLogging\Testing;

use ESolution\LaravelLokiLogging\L3Logger;
use ESolution\LaravelLokiLogging\L3ServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * Test double for Loki: stubs `POST <loki.loki.server>/loki/api/v1/push` with Http::fake so the real handler,
 * buffer file and loki:persist code run, and records the lines Loki accepted.
 *
 * Only the push URL is stubbed; it composes with the app's own Http::fake calls.
 */
class LokiFake
{
    public const SERVER = 'https://loki.fake';

    /** @var list<array{labels: array<string,string>, line: string, time: string, accepted: bool}> */
    private array $pushed = [];

    /** @var list<int|\Throwable> */
    private array $failures = [];

    /**
     * @param  array<string,mixed>  $overrides  `loki.*` config values, e.g. ['batch_size' => 100, 'label_keys' => ['tenant']].
     *                                          Default batch_size 1: every record is pushed immediately.
     */
    public static function fake(array $overrides = []): static
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) {
            throw new \LogicException('LokiFake can only be used in tests.');
        }
        $fake = new static();
        if (blank(config('loki.loki.server'))) {
            config(['loki.loki.server' => self::SERVER]);
        }
        config(['loki.batch_size' => 1]);
        foreach ($overrides as $key => $value) {
            config(["loki.{$key}" => $value]);
        }

        // L3Logger reads config once when its channel resolves (and holds the buffer file open): re-resolve all channels
        foreach (array_keys(Log::getChannels()) as $channel) {
            Log::forgetChannel($channel);
        }

        // fresh state: no stale buffered lines or push backoff from earlier tests in this process
        @unlink(storage_path(L3ServiceProvider::LOG_LOCATION));
        (new \ReflectionProperty(L3Logger::class, 'inRequestPushDisabled'))->setValue(null, false);
        try {
            Cache::forget(L3Logger::BACKOFF_KEY);
        } catch (\Throwable) {
        }

        Http::fake([rtrim((string) config('loki.loki.server'), '/') . '/loki/api/v1/push' => fn (Request $r) => $fake->receive($r)]);

        return $fake;
    }

    /** Make the next push fail with this HTTP status (e.g. 503 = rebuffered, 400 = dropped) or throw this exception. */
    public function failNext(int|\Throwable $statusOrException = 503): static
    {
        $this->failures[] = $statusOrException;

        return $this;
    }

    /**
     * Lines Loki accepted, oldest first.
     *
     * @return list<array{level: ?string, message: string, context: array, labels: array<string,string>, line: string, time: string}>
     */
    public function logged(): array
    {
        return array_values(array_map(fn ($p) => self::parse($p), array_filter($this->pushed, fn ($p) => $p['accepted'])));
    }

    /** @param  (callable(string $message, array $context, array $entry): bool)|null  $fn */
    public function assertLogged(string $level, ?callable $fn = null): static
    {
        PHPUnit::assertNotEmpty($this->matching($level, $fn), "No [{$level}] line matching the callback was pushed to Loki.");

        return $this;
    }

    /** @param  (callable(string $message, array $context, array $entry): bool)|null  $fn */
    public function assertNotLogged(string $level, ?callable $fn = null): static
    {
        PHPUnit::assertEmpty($this->matching($level, $fn), "An unexpected [{$level}] line was pushed to Loki.");

        return $this;
    }

    /** No push was attempted at all (accepted or failed). */
    public function assertNothingPushed(): static
    {
        PHPUnit::assertSame([], $this->pushed, count($this->pushed) . ' line(s) were pushed to Loki.');

        return $this;
    }

    private function matching(string $level, ?callable $fn): array
    {
        return array_filter($this->logged(), fn ($e) => strcasecmp((string) $e['level'], $level) === 0
            && ($fn === null || $fn($e['message'], $e['context'], $e)));
    }

    private function receive(Request $request)
    {
        $failure = array_shift($this->failures);
        if ($failure instanceof \Throwable) {
            $this->record($request, false);
            throw $failure;
        }
        $this->record($request, $failure === null);

        return $failure === null ? Http::response('', 204) : Http::response('fake failure', $failure);
    }

    private function record(Request $request, bool $accepted): void
    {
        foreach ((array) ($request->data()['streams'] ?? []) as $stream) {
            foreach ($stream['values'] ?? [] as [$time, $line]) {
                $this->pushed[] = ['labels' => (array) ($stream['stream'] ?? []), 'line' => $line, 'time' => $time, 'accepted' => $accepted];
            }
        }
    }

    /** Level from a label holding a Monolog level name (default `type`) or a leading `[LEVEL]`; context from the trailing JSON. */
    private static function parse(array $p): array
    {
        $levels = ['DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];
        $level = collect($p['labels'])->first(fn ($v) => in_array($v, $levels, true));
        $message = $p['line'];
        if (preg_match('/^\[([A-Z]+)\] /', $message, $m) && in_array($m[1], $levels, true)) {
            $level ??= $m[1];
            $message = substr($message, strlen($m[0]));
        }
        $context = [];
        // the handler appends ' {json}' when non-label context exists; take the first ' {' whose suffix decodes
        for ($pos = strpos($message, ' {'); $pos !== false; $pos = strpos($message, ' {', $pos + 1)) {
            if (is_array($json = json_decode(substr($message, $pos + 1), true))) {
                [$message, $context] = [substr($message, 0, $pos), $json];
                break;
            }
        }

        return ['level' => $level, 'message' => $message, 'context' => $context, 'labels' => $p['labels'], 'line' => $p['line'], 'time' => $p['time']];
    }
}
