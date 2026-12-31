<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\WhatsApp;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsAppQueueSupportTest extends TestCase
{
    public function test_queue_messages_preserve_only_strings_in_their_original_order(): void
    {
        require_once base_path('tests/playwright/support/whatsapp-queue.php');
        $redis = Mockery::mock(Connection::class);
        Redis::shouldReceive('connection')->once()->with('default')->andReturn($redis);
        $redis->shouldReceive('lrange')->once()->with('queues:whatsapp', 0, -1)
            ->andReturn(['first-message', null, 123, '0', false, 'last-message']);

        $this->assertSame(['first-message', '0', 'last-message'], \whatsappQueueMessages());
    }

    #[DataProvider('queueStates')]
    public function test_cleanup_selects_only_the_correct_redis_removal_operation(string $state, string $method, array $arguments): void
    {
        require_once base_path('tests/playwright/support/whatsapp-queue.php');
        $redis = Mockery::mock(Connection::class);
        $redis->shouldReceive($method)->once()->with(...$arguments)->andReturn(1);
        $redis->shouldNotReceive($method === 'lrem' ? 'zrem' : 'lrem');

        \whatsappQueueRemoveMessage($redis, $state, $arguments[0], 'owned-test-message');

        $redis->shouldHaveReceived($method)->once()->with(...$arguments);
    }

    public static function queueStates(): array
    {
        return [
            ['ready', 'lrem', ['queues:whatsapp', 1, 'owned-test-message']],
            ['delayed', 'zrem', ['queues:whatsapp:delayed', 'owned-test-message']],
            ['reserved', 'zrem', ['queues:whatsapp:reserved', 'owned-test-message']],
        ];
    }
}
