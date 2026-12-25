<?php

namespace ESolution\LaravelLokiLogging\Tests;

use ESolution\LaravelLokiLogging\L3Logger;
use ESolution\LaravelLokiLogging\L3ServiceProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase;

class LokiLoggingTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [L3ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('l3.loki.server', 'https://loki.test/');
        $app['config']->set('l3.loki.username', 'loki-user');
        $app['config']->set('l3.loki.password', 's3cret-pass');
        $app['config']->set('l3.context', ['application' => 'testapp', 'type' => '{level_name}']);
        $app['config']->set('logging.channels.loki', ['driver' => 'monolog', 'handler' => L3Logger::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        @unlink($this->buffer());
    }

    private function buffer(): string
    {
        return storage_path(L3ServiceProvider::LOG_LOCATION);
    }

    public function test_handler_buffers_record_on_monolog_3(): void
    {
        Log::channel('loki')->info('Hello', ['who' => 'Loki', 'skip' => ['x']]);

        $line = json_decode(trim(file_get_contents($this->buffer())), true);
        $this->assertSame('[INFO] Hello {"who":"Loki","skip":["x"]}', $line['message']);
        $this->assertSame(['application' => 'testapp', 'type' => 'INFO'], $line['tags']);
    }

    public function test_only_configured_context_keys_become_labels(): void
    {
        config(['l3.label_keys' => ['tenant']]);
        Log::channel('loki')->info('Hi', ['tenant' => 'acme', 'user_id' => '42']);

        $line = json_decode(trim(file_get_contents($this->buffer())), true);
        $this->assertSame(['application' => 'testapp', 'type' => 'INFO', 'tenant' => 'acme'], $line['tags']);
        $this->assertSame('[INFO] Hi {"user_id":"42"}', $line['message']);
    }

    public function test_client_error_drops_batch_instead_of_rebuffering(): void
    {
        Http::fake(['*' => Http::response('entry too far behind', 400)]);
        Log::channel('loki')->info('rejected');

        $this->assertSame(1, Artisan::call('loki:persist'));

        $this->assertSame('', file_get_contents($this->buffer()));
        $this->assertStringContainsString('dropped', Artisan::output());
    }

    public function test_rebuffer_is_capped_and_drops_oldest(): void
    {
        config(['l3.buffer_max_lines' => 2]);
        Http::fake(['*' => Http::response('', 503)]);
        foreach (['a1', 'a2', 'a3'] as $m) {
            Log::channel('loki')->info($m);
        }

        Artisan::call('loki:persist');

        $buf = file_get_contents($this->buffer());
        $this->assertStringNotContainsString('a1', $buf);
        $this->assertStringContainsString('a2', $buf);
        $this->assertStringContainsString('a3', $buf);
        $this->assertStringContainsString('1 oldest dropped', Artisan::output());
    }

    public function test_persist_sends_one_batched_push_with_timeouts_and_basic_auth(): void
    {
        $options = null;
        Http::fake(function (Request $request, array $opts) use (&$options) {
            $options = $opts;
            return Http::response('', 204);
        });

        Log::channel('loki')->info('one');
        Log::channel('loki')->warning('two');
        Log::channel('loki')->info('three');

        $this->assertSame(0, Artisan::call('loki:persist'));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $streams = $r['streams'];
            return $r->url() === 'https://loki.test/loki/api/v1/push'
                && $r->hasHeader('Authorization', 'Basic ' . base64_encode('loki-user:s3cret-pass'))
                && count($streams) === 2
                && count($streams[0]['values']) + count($streams[1]['values']) === 3;
        });
        $this->assertSame(5, $options['timeout']);
        $this->assertSame(2, $options['connect_timeout']);
        $this->assertSame('', file_get_contents($this->buffer()));
    }

    public function test_no_basic_auth_header_when_username_empty(): void
    {
        config(['l3.loki.username' => null]);
        Http::fake(['*' => Http::response('', 204)]);
        Log::channel('loki')->info('x');

        Artisan::call('loki:persist');

        Http::assertSent(fn (Request $r) => ! $r->hasHeader('Authorization'));
    }

    public function test_failed_push_keeps_lines_and_does_not_print_credentials(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);
        Log::channel('loki')->info('keep me');

        $this->assertSame(1, Artisan::call('loki:persist'));

        $this->assertStringContainsString('keep me', file_get_contents($this->buffer()));
        $out = Artisan::output();
        $this->assertStringContainsString('HTTP 500', $out);
        $this->assertStringNotContainsString('s3cret-pass', $out);
    }

    public function test_error_flush_never_throws_when_loki_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28 for https://loki-user:s3cret-pass@loki.test'));

        $handler = new L3Logger();
        Log::channel('loki')->error('db down');
        $handler->flush(true);

        $this->assertStringContainsString('db down', file_get_contents($this->buffer()));
    }

    public function test_published_config_lands_where_it_is_read(): void
    {
        $paths = ServiceProvider::pathsToPublish(L3ServiceProvider::class, 'laravel-loki-logging');

        $this->assertSame([config_path('l3.php')], array_values($paths));
    }
}
