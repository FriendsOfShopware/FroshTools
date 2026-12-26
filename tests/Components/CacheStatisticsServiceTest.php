<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components;

use Frosh\Tools\Components\CacheAdapter;
use Frosh\Tools\Components\CacheRegistry;
use Frosh\Tools\Components\CacheStatisticsService;
use Frosh\Tools\Components\Queue\QueueRegistry;
use Frosh\Tools\Components\Queue\RedisQueueAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

#[CoversClass(CacheStatisticsService::class)]
class CacheStatisticsServiceTest extends TestCase
{
    public function testReportsMessengerAndIncrementStorageWithoutARedisCachePool(): void
    {
        $service = $this->createService(
            queues: ['async' => $this->createRedis('queue')],
            connections: ['shopware.increment.user_activity' => fn () => $this->createRedis('increment')],
        );

        $statistics = $service->getRedisStatistics();

        static::assertSame(
            ['messenger.transport.async', 'shopware.increment.user_activity'],
            array_column($statistics, 'name'),
        );
        static::assertSame(75.0, $statistics[0]['hitRate']);
        static::assertSame(5, $statistics[0]['totalKeys']);
    }

    public function testListsAServerOnceWithEverythingThatUsesIt(): void
    {
        $service = $this->createService(
            cache: new RedisAdapter($this->createRedis('shared')),
            queues: ['async' => $this->createRedis('shared'), 'failed' => $this->createRedis('other')],
            connections: ['shopware.increment.user_activity' => fn () => $this->createRedis('shared')],
        );

        static::assertSame([
            ['cache.object', 'messenger.transport.async', 'shopware.increment.user_activity'],
            ['messenger.transport.failed'],
        ], array_column($service->getRedisStatistics(), 'usedBy'));
    }

    public function testSkipsUnreachableConnections(): void
    {
        $service = $this->createService(connections: [
            'shopware.redis.connections.down' => static fn () => throw new \RedisException('Connection refused'),
            'shopware.redis.connections.up' => fn () => $this->createRedis('up'),
        ]);

        static::assertSame(['shopware.redis.connections.up'], array_column($service->getRedisStatistics(), 'name'));
    }

    public function testBrokenQueueTransportDoesNotHideOtherConnections(): void
    {
        $queueRegistry = static::createStub(QueueRegistry::class);
        $queueRegistry->method('all')->willThrowException(new \InvalidArgumentException('No transport supports the given DSN'));

        $service = $this->createService(
            connections: ['shopware.redis.connections.up' => fn () => $this->createRedis('up')],
            queueRegistry: $queueRegistry,
        );

        static::assertSame(['shopware.redis.connections.up'], array_column($service->getRedisStatistics(), 'name'));
    }

    /**
     * @param array<string, \Redis> $queues
     * @param array<string, \Closure(): \Redis> $connections
     */
    private function createService(
        ArrayAdapter|RedisAdapter $cache = new ArrayAdapter(),
        array $queues = [],
        array $connections = [],
        ?QueueRegistry $queueRegistry = null,
    ): CacheStatisticsService {
        $cacheRegistry = new CacheRegistry();
        $cacheRegistry->addAdapter('cache.object', new CacheAdapter($cache));

        if ($queueRegistry === null) {
            $adapters = [];
            foreach ($queues as $name => $redis) {
                $adapters[$name] = new RedisQueueAdapter($name, $this->createTransport($redis));
            }

            $queueRegistry = static::createStub(QueueRegistry::class);
            $queueRegistry->method('all')->willReturn($adapters);
        }

        return new CacheStatisticsService($cacheRegistry, $queueRegistry, new ServiceLocator($connections));
    }

    private function createRedis(string $host): \Redis
    {
        $redis = static::createStub(\Redis::class);
        $redis->method('getHost')->willReturn($host);
        $redis->method('getPort')->willReturn(6379);
        $redis->method('info')->willReturn([
            'redis_version' => '7.2.0',
            'keyspace_hits' => 3,
            'keyspace_misses' => 1,
            'db0' => 'keys=2,expires=0,avg_ttl=0',
            'db1' => 'keys=3,expires=0,avg_ttl=0',
        ]);

        return $redis;
    }

    private function createTransport(\Redis $redis): ReceiverInterface
    {
        // Same shape as the connection of symfony/redis-messenger 7.4, which connects in getRedis()
        $connection = new class($redis) {
            private ?\Redis $redis = null;

            public function __construct(private readonly \Redis $lazyRedis)
            {
            }

            private function getRedis(): \Redis
            {
                return $this->redis ??= $this->lazyRedis;
            }
        };

        return new class($connection) implements ReceiverInterface {
            public function __construct(private readonly object $connection)
            {
            }

            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }
        };
    }
}
