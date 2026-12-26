<?php declare(strict_types=1);

namespace ESolution\LaravelLokiLogging;

use Illuminate\Support\Facades\Cache;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\HandlerInterface;
use Monolog\Level;
use Monolog\LogRecord;

class L3Logger implements HandlerInterface
{
    public const BACKOFF_KEY = 'l3:push-backoff';
    private const BACKOFF_SECONDS = 60;

    /** Set after a failed push: no more mid-request pushes in this process (each would block up to the timeout). */
    private static bool $inRequestPushDisabled = false;

    /** @var resource|null */
    private $file = null;
    private bool $hasError = false;
    private int $pending = 0;
    private array $context;
    private string $format;
    private array $labelKeys;

    public function __construct(string $format = '[{level_name}] {message}', array $context = [])
    {
        $this->format = config('loki.format') ?? $format;
        $this->context = config('loki.context') ?? $context;
        $this->labelKeys = (array) config('loki.label_keys', []);

        register_shutdown_function([$this, 'flush']);
    }

    /** No server configured = disabled: nothing is buffered or sent. */
    public static function enabled(): bool
    {
        return filled(config('loki.loki.server'));
    }

    public function isHandling(LogRecord $record): bool
    {
        return self::enabled();
    }

    public function handle(LogRecord $record): bool
    {
        try {
            if (! self::enabled()) {
                return false;
            }
            $ok = $this->write($record);
        } catch (\Throwable $e) {
            // a logger must never break the app (or log into itself)
            error_log('loki-logging: could not buffer log record: ' . class_basename($e));
            return false;
        }
        if ($ok && ! self::$inRequestPushDisabled && ++$this->pending >= max(1, (int) config('loki.batch_size', 100))) {
            $this->flush(true);
        }
        return $ok;
    }

    private function write(LogRecord $record): bool
    {
        $this->file ??= fopen(storage_path(L3ServiceProvider::LOG_LOCATION), 'a') ?: throw new \RuntimeException('buffer not writable');
        $this->hasError = $this->hasError || $record->level->value >= Level::Error->value;
        $vars = ['level_name' => $record->level->getName(), 'message' => $record->message, 'channel' => $record->channel];
        $tags = [];
        foreach ($this->context as $tag => $value) {
            if (is_string($value)) {
                $tags[$tag] = $this->formatString($value, $vars);
            }
        }
        // only allow-listed context keys become labels (cardinality); the rest goes into the line as JSON
        $rest = $record->context;
        foreach ($this->labelKeys as $key) {
            if (isset($rest[$key]) && is_scalar($rest[$key])) {
                $tags[$key] = (string) $rest[$key];
                unset($rest[$key]);
            }
        }
        $message = $this->formatString($this->format, $vars);
        if ($rest !== []) {
            $message .= ' ' . json_encode((new NormalizerFormatter())->normalizeValue($rest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        $line = json_encode([
            'time' => now()->getPreciseTimestamp(),
            'tags' => $tags,
            'message' => $message,
        ]) . "\n";

        // lock so loki:persist cannot read+truncate in the middle of this write
        flock($this->file, LOCK_EX);
        $ok = fwrite($this->file, $line) !== false;
        flock($this->file, LOCK_UN);

        return $ok;
    }

    public function handleBatch(array $records): void
    {
        foreach ($records as $record) {
            $this->handle($record);
        }
    }

    public function flush($force = false): void
    {
        if (! $this->hasError && ! $force) {
            return;
        }
        $this->hasError = false;
        $this->pending = 0;
        try {
            // enabled() inside the try: at shutdown the container may already be gone
            if (! self::enabled() || self::backingOff()) {
                return;
            }
            $failed = (new L3Persister())->handle() !== L3Persister::SUCCESS;
        } catch (\Throwable $e) {
            // never break the request (or recurse into logging) because Loki is down;
            // unsent lines stay in the buffer file for the next loki:persist run
            error_log('loki-logging: push failed: ' . class_basename($e));
            $failed = true;
        }
        if ($failed) {
            self::backOff();
        }
    }

    private static function backingOff(): bool
    {
        try {
            return Cache::has(self::BACKOFF_KEY);
        } catch (\Throwable) {
            return false; // broken cache: fall back to the per-process flag only
        }
    }

    private static function backOff(): void
    {
        self::$inRequestPushDisabled = true;
        try {
            Cache::put(self::BACKOFF_KEY, true, self::BACKOFF_SECONDS);
        } catch (\Throwable $e) {
            error_log('loki-logging: could not set push backoff: ' . class_basename($e));
        }
    }

    public function close(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }

    private function formatString(string $format, array $vars): string
    {
        foreach ($vars as $key => $value) {
            if (is_string($value)) {
                $format = str_replace('{' . $key . '}', $value, $format);
            }
        }
        return $format;
    }
}
