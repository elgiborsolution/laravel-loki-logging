<?php

namespace ESolution\LaravelLokiLogging\Tests;

use ESolution\LaravelLokiLogging\L3Logger;
use ESolution\LaravelLokiLogging\L3ServiceProvider;
use ESolution\LaravelLokiLogging\Testing\LokiFake;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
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
        $app['config']->set('loki.loki.server', 'https://loki.test/');
        $app['config']->set('loki.loki.username', 'loki-user');
        $app['config']->set('loki.loki.password', 's3cret-pass');
        $app['config']->set('loki.context', ['application' => 'testapp', 'type' => '{level_name}']);
        $app['config']->set('logging.channels.loki', ['driver' => 'monolog', 'handler' => L3Logger::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearBuffer();
        (new \ReflectionProperty(L3Logger::class, 'inRequestPushDisabled'))->setValue(null, false);
        if (! method_exists($this, 'expectErrorLog')) {
            ini_set('error_log', tempnam(sys_get_temp_dir(), 'l3err'));
        }
    }

    protected function tearDown(): void
    {
        $this->clearBuffer();
        parent::tearDown();
    }

    /** Newer PHPUnit points error_log at its own temp file per test (and needs expectErrorLog); older uses ours from setUp. */
    private function errorLog(): string
    {
        if (method_exists($this, 'expectErrorLog')) {
            $this->expectErrorLog();
        }
        return (string) @file_get_contents(ini_get('error_log'));
    }

    private function clearBuffer(): void
    {
        is_dir($this->buffer()) ? @rmdir($this->buffer()) : @unlink($this->buffer());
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
        config(['loki.label_keys' => ['tenant']]);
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
        config(['loki.buffer_max_lines' => 2]);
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
        $this->assertSame(3, $options['timeout']);
        $this->assertSame(2, $options['connect_timeout']);
        $this->assertSame('', file_get_contents($this->buffer()));
    }

    public function test_no_basic_auth_header_when_username_empty(): void
    {
        config(['loki.loki.username' => null]);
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
        $err = $this->errorLog();
        $this->assertStringContainsString('ConnectionException', $err);
        $this->assertStringNotContainsString('s3cret-pass', $err);
    }

    public function test_default_server_is_unset_so_nothing_leaves_the_app(): void
    {
        $this->assertNull((require __DIR__ . '/../config/loki.php')['loki']['server']);
    }

    public function test_handler_is_a_noop_until_a_server_is_configured(): void
    {
        config(['loki.loki.server' => null]);
        Http::fake();

        Log::channel('loki')->error('secret stuff');
        (new L3Logger())->flush(true);

        $this->assertFileDoesNotExist($this->buffer());
        $this->assertSame(0, Artisan::call('loki:persist'));
        Http::assertNothingSent();
    }

    public function test_flushes_in_batches_when_buffer_reaches_batch_size(): void
    {
        config(['loki.batch_size' => 2]);
        Http::fake(['*' => Http::response('', 204)]);

        Log::channel('loki')->info('one');
        Http::assertNothingSent();
        Log::channel('loki')->info('two');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => count($r['streams'][0]['values']) === 2);
        $this->assertSame('', file_get_contents($this->buffer()));

        Log::channel('loki')->info('three');
        Http::assertSentCount(1);
    }

    public function test_logger_never_throws_when_buffer_is_unwritable(): void
    {
        mkdir($this->buffer()); // fopen on a directory fails

        Log::channel('loki')->info('lost');

        $this->assertStringContainsString('loki', $this->errorLog());
    }

    public function test_published_config_lands_where_it_is_read(): void
    {
        $paths = ServiceProvider::pathsToPublish(L3ServiceProvider::class, 'loki-config');

        $this->assertSame([config_path('loki.php')], array_values($paths));
        // legacy tag alias removed in 3.0
        $this->assertSame([], ServiceProvider::pathsToPublish(L3ServiceProvider::class, 'laravel-loki-logging'));
    }

    public function test_failed_push_stops_further_in_request_and_shutdown_pushes(): void
    {
        config(['loki.batch_size' => 1]);
        Http::fake(['*' => Http::response('', 503)]);

        Log::channel('loki')->info('one');
        Http::assertSentCount(1);

        // further batches in this process: no HTTP
        Log::channel('loki')->info('two');
        Log::channel('loki')->error('three');
        // shutdown-style push from another instance respects the cache backoff
        $h = new L3Logger();
        Log::channel('loki')->error('four');
        $h->flush(true);
        Http::assertSentCount(1);
        $this->assertTrue(Cache::has(L3Logger::BACKOFF_KEY));

        // backoff expired, new process: pushes resume
        Cache::forget(L3Logger::BACKOFF_KEY);
        (new \ReflectionProperty(L3Logger::class, 'inRequestPushDisabled'))->setValue(null, false);
        Log::channel('loki')->info('five');
        Http::assertSentCount(2);
        $this->errorLog();
    }

    public function test_broken_cache_never_throws_from_logger(): void
    {
        config(['loki.batch_size' => 1]);
        Cache::shouldReceive('has')->andThrow(new \RuntimeException('redis down'));
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('redis down'));
        Http::fake(['*' => Http::response('', 503)]);

        Log::channel('loki')->info('one');
        Log::channel('loki')->info('two');

        Http::assertSentCount(1); // process flag still stops the second push
        $this->errorLog();
    }

    public function test_fake_captures_pushed_lines_through_the_real_handler(): void
    {
        $loki = LokiFake::fake(['label_keys' => ['tenant']]);
        $loki->assertNothingPushed();

        Log::channel('loki')->warning('Order paid', ['tenant' => 'acme', 'id' => 7]);

        $loki->assertLogged('warning', fn ($message, $context, $entry) => $message === 'Order paid'
            && $context === ['id' => 7]
            && $entry['labels'] === ['application' => 'testapp', 'tenant' => 'acme', 'type' => 'WARNING']);
        $loki->assertNotLogged('error');
        $loki->assertNotLogged('warning', fn ($message) => $message === 'other');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://loki.test/loki/api/v1/push'
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('loki-user:s3cret-pass')));
    }

    public function test_fake_failed_push_is_not_logged_until_persist_retries(): void
    {
        $loki = LokiFake::fake()->failNext(503);

        Log::channel('loki')->error('db down');

        $loki->assertNotLogged('error');
        $this->assertStringContainsString('db down', file_get_contents($this->buffer()));

        $this->assertSame(0, Artisan::call('loki:persist'));
        $loki->assertLogged('error', fn ($message) => $message === 'db down');
        $this->errorLog();
    }

    public function test_fake_client_error_and_exception_drop_or_keep_lines(): void
    {
        $loki = LokiFake::fake(['batch_size' => 100])
            ->failNext(400)
            ->failNext(new ConnectionException('down'));

        Log::channel('loki')->info('rejected');
        $this->assertSame(1, Artisan::call('loki:persist')); // 400: dropped
        Log::channel('loki')->info('kept');
        $this->assertSame(1, Artisan::call('loki:persist')); // exception: rebuffered
        $this->assertSame(0, Artisan::call('loki:persist'));

        $this->assertSame(['kept'], array_column($loki->logged(), 'message'));
    }

    public function test_fake_enables_handler_and_composes_with_app_http_fakes(): void
    {
        config(['loki.loki.server' => null]);
        $loki = LokiFake::fake();
        Http::fake(['api.example.com/*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::get('https://api.example.com/x')->json('ok'));
        Log::channel('loki')->info('hello');

        $loki->assertLogged('info', fn ($message) => $message === 'hello');
        $this->assertSame(LokiFake::SERVER, config('loki.loki.server'));
    }

    public function test_fake_refuses_to_run_outside_tests_and_keeps_the_buffer(): void
    {
        Log::channel('loki')->info('precious');
        $before = file_get_contents($this->buffer());
        $this->app['env'] = 'production';

        try {
            LokiFake::fake();
            $this->fail('LokiFake::fake() ran outside tests');
        } catch (\LogicException) {
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame($before, file_get_contents($this->buffer()));
    }

    public function test_fake_overrides_apply_to_an_already_resolved_channel(): void
    {
        Log::channel('loki')->info('before fake');

        $loki = LokiFake::fake(['label_keys' => ['tenant']]);
        Log::channel('loki')->info('after fake', ['tenant' => 'acme']);

        $loki->assertLogged('info', fn ($message, $context, $entry) => $message === 'after fake'
            && $context === [] && $entry['labels']['tenant'] === 'acme');
    }
}
