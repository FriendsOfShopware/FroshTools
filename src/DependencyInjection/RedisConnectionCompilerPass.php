<?php

declare(strict_types=1);

namespace Frosh\Tools\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tags the Redis connections Shopware creates outside of the cache pools: the increment storage
 * and everything configured in shopware.redis.connections. Shopware registers both in compiler
 * passes and does not tag them, so they are matched by service id.
 */
class RedisConnectionCompilerPass implements CompilerPassInterface
{
    public const TAG = 'frosh_tools.redis_connection';

    /**
     * Service id pattern to the configuration key shown to the user
     */
    private const CONNECTIONS = [
        '/^shopware\.increment\.(.+)\.redis_adapter$/' => 'shopware.increment.%s',
        '/^shopware\.redis\.connection\.(.+)$/' => 'shopware.redis.connections.%s',
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::CONNECTIONS as $pattern => $name) {
            foreach ($container->getDefinitions() as $id => $definition) {
                if ($definition->isAbstract() || preg_match($pattern, $id, $matches) !== 1) {
                    continue;
                }

                $definition->addTag(self::TAG, ['key' => \sprintf($name, $matches[1])]);
            }
        }
    }
}
