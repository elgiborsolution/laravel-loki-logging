<?php declare(strict_types=1);

namespace ESolution\LaravelLokiLogging;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\HandlerInterface;
use Monolog\Level;
use Monolog\LogRecord;

class L3Logger implements HandlerInterface
{
    /** @var resource */
    private $file;
    private bool $hasError = false;
    private array $context;
    private string $format;
    private array $labelKeys;

    public function __construct(string $format = '[{level_name}] {message}', array $context = [])
    {
        $this->format = config('l3.format') ?? $format;
        $this->context = config('l3.context') ?? $context;
        $this->labelKeys = (array) config('l3.label_keys', []);

        $this->file = fopen(storage_path(L3ServiceProvider::LOG_LOCATION), 'a');
        register_shutdown_function([$this, 'flush']);
    }

    public function isHandling(LogRecord $record): bool
    {
        return true;
    }

    public function handle(LogRecord $record): bool
    {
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
        try {
            (new L3Persister())->handle();
        } catch (\Throwable) {
            // never break the request (or recurse into logging) because Loki is down;
            // unsent lines stay in the buffer file for the next loki:persist run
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
