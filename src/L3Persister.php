<?php declare(strict_types=1);

namespace ESolution\LaravelLokiLogging;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class L3Persister extends Command
{
    protected $signature = 'loki:persist';
    protected $description = 'Persist recent log messages to loki';

    public function handle(): int
    {
        $file = storage_path(L3ServiceProvider::LOG_LOCATION);
        if (! L3Logger::enabled() || ! file_exists($file)) {
            return self::SUCCESS;
        }

        $fh = fopen($file, 'c+');
        flock($fh, LOCK_EX);
        $content = stream_get_contents($fh);
        ftruncate($fh, 0);
        flock($fh, LOCK_UN);
        fclose($fh);

        $streams = [];
        foreach (explode("\n", $content) as $line) {
            $data = json_decode($line, true);
            if (! is_array($data) || ! isset($data['time'], $data['message'])) {
                continue;
            }
            $tags = (array) ($data['tags'] ?? []);
            ksort($tags);
            $key = json_encode($tags);
            $streams[$key] ??= ['stream' => (object) $tags, 'values' => []];
            $streams[$key]['values'][] = [sprintf('%.0f', $data['time'] * 1000), (string) $data['message']];
        }
        if ($streams === []) {
            return self::SUCCESS;
        }

        // one push per run (was one request per line), bounded so a slow Loki cannot hang the caller
        $request = Http::timeout((int) config('loki.loki.timeout', 3))
            ->connectTimeout((int) config('loki.loki.connect_timeout', 2));
        if (filled(config('loki.loki.username'))) {
            $request = $request->withBasicAuth((string) config('loki.loki.username'), (string) config('loki.loki.password'));
        }

        $retry = true;
        try {
            $response = $request->post(rtrim((string) config('loki.loki.server'), '/') . '/loki/api/v1/push', [
                'streams' => array_values($streams),
            ]);
            $ok = $response->successful();
            // 4xx (bad labels, too-old samples, auth) will fail again; only 429/5xx are worth retrying
            $retry = ! $response->clientError() || $response->status() === 429;
            $reason = 'HTTP ' . $response->status();
        } catch (\Throwable $e) {
            $ok = false;
            $reason = class_basename($e); // no message: it can carry the URL/userinfo
        }

        if ($ok) {
            return self::SUCCESS;
        }
        if (! $retry) {
            $this->report("Loki rejected the batch ({$reason}); dropped.");
            return self::FAILURE;
        }
        $dropped = $this->rebuffer($file, $content);
        $this->report("Loki push failed ({$reason}); lines kept for retry"
            . ($dropped ? ", {$dropped} oldest dropped (buffer cap)" : '') . '.');
        return self::FAILURE;
    }

    /** Console output when run as a command; error_log when called from the logger (no output, must not log into itself). */
    private function report(string $message): void
    {
        $this->output ? $this->output->writeln("<error>{$message}</error>") : error_log("loki-logging: {$message}");
    }

    /** Put the failed batch back in front of newer lines, capped at loki.buffer_max_lines; returns lines dropped. */
    private function rebuffer(string $file, string $failed): int
    {
        $fh = fopen($file, 'c+');
        flock($fh, LOCK_EX);
        $lines = array_values(array_filter(
            explode("\n", $failed . "\n" . stream_get_contents($fh)),
            fn ($l) => $l !== ''
        ));
        $dropped = max(0, count($lines) - max(1, (int) config('loki.buffer_max_lines', 10000)));
        $lines = array_slice($lines, $dropped);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, implode("\n", $lines) . "\n");
        flock($fh, LOCK_UN);
        fclose($fh);

        return $dropped;
    }
}
