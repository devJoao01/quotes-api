<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Quotes\Jobs\SendQuoteWhatsApp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class RedisConfigurationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->assertTrue($this->app->environment('testing'));
        $this->assertSame('redis', config('database.redis.default.host'));
    }

    public function test_connections_use_phpredis_and_separate_logical_databases(): void
    {
        $this->assertTrue(extension_loaded('redis'));
        $this->assertSame('phpredis', config('database.redis.client'));
        $databases = [];

        foreach (['default', 'cache', 'sessions'] as $connection) {
            $databases[] = (int) config("database.redis.$connection.database");
            $this->assertTrue((bool) Redis::connection($connection)->ping());
        }

        $this->assertCount(3, array_unique($databases));
        $this->assertTrue(config('queue.connections.redis.after_commit'));
        $this->assertGreaterThan(30, config('queue.connections.redis.retry_after'));
    }

    public function test_cache_can_store_and_remove_only_its_own_key(): void
    {
        $cache = Cache::store('redis');
        $key = 'test:redis:'.Str::uuid();

        try {
            $this->assertTrue($cache->put($key, 'redis-cache-test', 60));
            $this->assertSame('redis-cache-test', $cache->get($key));
        } finally {
            $cache->forget($key);
        }

        $this->assertNull($cache->get($key));
    }

    public function test_sessions_can_use_the_dedicated_redis_connection(): void
    {
        config(['session.connection' => 'sessions']);
        $handler = $this->app->make('session')->driver('redis')->getHandler();
        $id = Str::random(40);

        try {
            $this->assertTrue($handler->write($id, 'redis-session-test'));
            $this->assertSame('redis-session-test', $handler->read($id));
        } finally {
            $handler->destroy($id);
        }

        $this->assertSame('', $handler->read($id));
    }

    public function test_quote_job_is_encrypted_in_redis_without_executing_it(): void
    {
        $queue = Queue::connection('redis');
        $name = 'test-redis-'.Str::uuid();
        $job = new SendQuoteWhatsApp(
            '5541999991234', 'Redis test client', 'QUO-REDIS-TEST',
            'https://example.test/private-approval', now()->addHour()->toIso8601String(),
            'gesto_de_servios_e_oramentos', 'pt_BR', null, 'https://example.test/private-pdf',
        );
        $queued = null;

        try {
            $queue->push($job, '', $name);
            $this->assertSame(1, $queue->size($name));
            $queued = $queue->pop($name);
            $this->assertNotNull($queued);
            $payload = $queued->payload();
            $this->assertSame(SendQuoteWhatsApp::class, $payload['data']['commandName']);
            $this->assertStringNotContainsString('private-approval', $payload['data']['command']);
            $this->assertStringNotContainsString('private-pdf', $payload['data']['command']);
            $decoded = unserialize(decrypt($payload['data']['command']), [
                'allowed_classes' => [SendQuoteWhatsApp::class],
            ]);
            $this->assertInstanceOf(SendQuoteWhatsApp::class, $decoded);
            $this->assertSame($job->approvalUrl, $decoded->approvalUrl);
            $this->assertSame($job->pdfUrl, $decoded->pdfUrl);
        } finally {
            $queued?->delete();
            $queue->clear($name);
        }

        $this->assertSame(0, $queue->size($name));
        Http::assertNothingSent();
    }
}
