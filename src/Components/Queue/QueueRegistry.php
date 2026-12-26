<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Queue;

use Frosh\Tools\DependencyInjection\FailureTransportCompilerPass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

class QueueRegistry
{
    private const TRANSPORT_ID_PREFIX = 'messenger.transport.';

    /**
     * @var array<string, QueueAdapter>
     */
    private array $adapters = [];

    /**
     * @param ServiceLocator<ReceiverInterface> $receiverLocator
     * @param list<string> $failureTransportNames
     */
    public function __construct(
        #[Autowire(service: 'messenger.receiver_locator')]
        private readonly ServiceLocator $receiverLocator,
        private readonly MessageBusInterface $bus,
        #[Autowire(param: FailureTransportCompilerPass::PARAMETER)]
        private readonly array $failureTransportNames = [],
    ) {
    }

    /**
     * @return array<string, QueueAdapter>
     */
    public function all(): array
    {
        $adapters = [];

        foreach ($this->getNames() as $name) {
            $adapters[$name] = $this->get($name);
        }

        return $adapters;
    }

    public function get(string $name): QueueAdapter
    {
        if (!$this->has($name)) {
            throw new \OutOfBoundsException(\sprintf('Cannot find queue adapter by name %s', $name));
        }

        return $this->adapters[$name] ??= $this->createAdapter($name, $this->receiverLocator->get($name));
    }

    public function has(string $name): bool
    {
        return \in_array($name, $this->getNames(), true);
    }

    public function isFailureTransport(string $name): bool
    {
        return \in_array($name, $this->failureTransportNames, true);
    }

    /**
     * The receiver locator contains every transport twice: once by service id
     * (messenger.transport.async) and once by its alias (async). Prefer the alias.
     *
     * @return list<string>
     */
    public function getNames(): array
    {
        $names = array_keys($this->receiverLocator->getProvidedServices());

        $aliases = array_filter($names, static fn (string $name) => !str_starts_with($name, self::TRANSPORT_ID_PREFIX));

        $missing = [];
        foreach ($names as $name) {
            if (!str_starts_with($name, self::TRANSPORT_ID_PREFIX)) {
                continue;
            }

            $alias = substr($name, \strlen(self::TRANSPORT_ID_PREFIX));
            if (!\in_array($alias, $aliases, true)) {
                $missing[] = $name;
            }
        }

        $names = [...$aliases, ...$missing];
        sort($names);

        return $names;
    }

    private function createAdapter(string $name, ReceiverInterface $transport): QueueAdapter
    {
        if (DoctrineQueueAdapter::supports($transport)) {
            \assert($transport instanceof \Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport);

            return new DoctrineQueueAdapter($name, $transport, $this->bus);
        }

        if ($transport instanceof ListableReceiverInterface) {
            return new ListableQueueAdapter($name, $transport, $this->bus);
        }

        if (RedisQueueAdapter::supports($transport)) {
            return new RedisQueueAdapter($name, $transport);
        }

        if (AmqpQueueAdapter::supports($transport)) {
            return new AmqpQueueAdapter($name, $transport);
        }

        return new FallbackQueueAdapter($name, $transport);
    }
}
