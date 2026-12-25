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
        if (! file_exists($file)) {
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
        $request = Http::timeout((int) config('l3.loki.timeout', 5))
            ->connectTimeout((int) config('l3.loki.connect_timeout', 2));
        if (filled(config('l3.loki.username'))) {
            $request = $request->withBasicAuth((string) config('l3.loki.username'), (string) config('l3.loki.password'));
        }

        try {
            $response = $request->post(rtrim((string) config('l3.loki.server'), '/') . '/loki/api/v1/push', [
                'streams' => array_values($streams),
            ]);
            $ok = $response->successful();
            $reason = 'HTTP ' . $response->status();
        } catch (\Throwable $e) {
            $ok = false;
            $reason = class_basename($e); // no message: it can carry the URL/userinfo
        }

        if (! $ok) {
            // put the batch back so nothing is lost; the next run retries (push is idempotent in Loki)
            file_put_contents($file, $content, FILE_APPEND | LOCK_EX);
            $this->output?->writeln("<error>Loki push failed ({$reason}); lines kept for retry.</error>");
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
