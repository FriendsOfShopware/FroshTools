<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Queue;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class QueueOverview
{
    public function __construct(
        private readonly QueueRegistry $queueRegistry,
        #[Autowire(service: 'cache.object')]
        private readonly CacheItemPoolInterface $objectCache,
    ) {
    }

    /**
     * @return list<array{name: string, type: string, size: int|null, oldestMessageAgeSeconds: int|null, workerLastSeenSeconds: int|null, browsable: bool, requeuesOnBrowse: bool, removable: bool, retryable: bool, failureTransport: bool, purgeable: bool}>
     */
    public function getTransports(): array
    {
        $heartbeats = $this->getWorkerHeartbeats();
        $transports = [];

        foreach ($this->queueRegistry->all() as $adapter) {
            $name = $adapter->getName();

            $transports[] = [
                'name' => $name,
                'type' => $adapter->getType(),
                'size' => $adapter->getMessageCount(),
                'oldestMessageAgeSeconds' => $adapter->getOldestMessageAge(),
                'workerLastSeenSeconds' => isset($heartbeats[$name]) ? max(0, time() - $heartbeats[$name]) : null,
                'browsable' => $adapter->isBrowsable(),
                'requeuesOnBrowse' => $adapter->requeuesOnBrowse(),
                'removable' => $adapter->supportsRemove(),
                'retryable' => $adapter->supportsRetry(),
                'failureTransport' => $this->queueRegistry->isFailureTransport($name),
                'purgeable' => $adapter->supportsPurge(),
            ];
        }

        return $transports;
    }

    /**
     * @return array<string, int>
     */
    private function getWorkerHeartbeats(): array
    {
        try {
            $item = $this->objectCache->getItem(WorkerHeartbeatListener::CACHE_KEY);
            $heartbeats = $item->isHit() ? $item->get() : [];

            return \is_array($heartbeats) ? $heartbeats : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
