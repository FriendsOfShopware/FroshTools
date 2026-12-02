<?php

declare(strict_types=1);

namespace Frosh\Tools\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Collects the names of the messenger failure transports, which FrameworkBundle marks on the
 * messenger.receiver tag of every transport.
 */
class FailureTransportCompilerPass implements CompilerPassInterface
{
    public const PARAMETER = 'frosh_tools.queue.failure_transports';

    public function process(ContainerBuilder $container): void
    {
        $names = [];
        foreach ($container->findTaggedServiceIds('messenger.receiver') as $tags) {
            foreach ($tags as $tag) {
                if (isset($tag['alias']) && ($tag['is_failure_transport'] ?? false)) {
                    $names[] = $tag['alias'];
                }
            }
        }

        $container->setParameter(self::PARAMETER, array_values(array_unique($names)));
    }
}
