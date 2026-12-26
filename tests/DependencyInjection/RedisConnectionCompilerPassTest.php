<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\DependencyInjection;

use Frosh\Tools\DependencyInjection\RedisConnectionCompilerPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(RedisConnectionCompilerPass::class)]
class RedisConnectionCompilerPassTest extends TestCase
{
    public function testTagsIncrementStorageAndNamedConnections(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('shopware.redis.connection.persistent', new Definition('Redis'));
        $container->setDefinition('shopware.increment.user_activity.redis_adapter', new Definition('Redis'));
        $container->setDefinition('shopware.increment.user_activity.gateway.redis', new Definition('Redis'));
        $container->setDefinition('shopware.increment.gateway.mysql', new Definition());

        (new RedisConnectionCompilerPass())->process($container);

        static::assertSame([
            'shopware.increment.user_activity.redis_adapter' => [['key' => 'shopware.increment.user_activity']],
            'shopware.redis.connection.persistent' => [['key' => 'shopware.redis.connections.persistent']],
        ], $this->getSortedTags($container));
    }

    public function testTagsNothingWithoutRedis(): void
    {
        $container = new ContainerBuilder();

        (new RedisConnectionCompilerPass())->process($container);

        static::assertSame([], $this->getSortedTags($container));
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function getSortedTags(ContainerBuilder $container): array
    {
        $tags = $container->findTaggedServiceIds(RedisConnectionCompilerPass::TAG);
        ksort($tags);

        return $tags;
    }
}
