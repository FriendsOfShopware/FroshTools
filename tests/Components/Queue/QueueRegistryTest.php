<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Queue;

use Frosh\Tools\Components\Queue\QueueRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(QueueRegistry::class)]
class QueueRegistryTest extends TestCase
{
    public function testKnowsTheFailureTransports(): void
    {
        $registry = new QueueRegistry(new ServiceLocator([]), static::createStub(MessageBusInterface::class), ['failed']);

        static::assertTrue($registry->isFailureTransport('failed'));
        static::assertFalse($registry->isFailureTransport('async'));
    }
}
