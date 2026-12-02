<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\DependencyInjection;

use Frosh\Tools\DependencyInjection\FailureTransportCompilerPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(FailureTransportCompilerPass::class)]
class FailureTransportCompilerPassTest extends TestCase
{
    public function testCollectsTheAliasesOfFailureTransports(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('messenger.transport.async', (new Definition())->addTag('messenger.receiver', ['alias' => 'async', 'is_failure_transport' => false]));
        $container->setDefinition('messenger.transport.failed', (new Definition())->addTag('messenger.receiver', ['alias' => 'failed', 'is_failure_transport' => true]));
        $container->setDefinition('messenger.transport.low_priority', (new Definition())->addTag('messenger.receiver', ['alias' => 'low_priority']));

        (new FailureTransportCompilerPass())->process($container);

        static::assertSame(['failed'], $container->getParameter(FailureTransportCompilerPass::PARAMETER));
    }

    public function testSetsAnEmptyListWithoutFailureTransports(): void
    {
        $container = new ContainerBuilder();

        (new FailureTransportCompilerPass())->process($container);

        static::assertSame([], $container->getParameter(FailureTransportCompilerPass::PARAMETER));
    }
}
