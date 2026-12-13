<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Store\SemaphoreStore;

/**
 * Recommends a remote lock store (Redis, Memcached, database, ...) instead of a local one.
 *
 * Local stores only lock within one server: with several app servers (cluster setup), locks
 * (scheduled tasks, cache clearer, rate limiter, admin worker, ...) do not work across them.
 * Scheduled tasks can then be dispatched by several servers and cache clears run in parallel,
 * which repeats expensive work. A shared store prevents this duplicate work and the server load
 * it causes.
 */
class LockStoreChecker implements PerformanceCheckerInterface, CheckerInterface
{
    /**
     * NullStore is referenced by name: it exists since symfony/lock 7.2 only.
     *
     * @var array<string, string>
     */
    private const LOCAL_STORES = [
        FlockStore::class => 'flock',
        SemaphoreStore::class => 'semaphore',
        InMemoryStore::class => 'in-memory',
        'Symfony\\Component\\Lock\\Store\\NullStore' => 'null',
    ];

    /**
     * @param iterable<PersistingStoreInterface> $stores
     */
    public function __construct(
        #[AutowireIterator('lock.store')]
        private readonly iterable $stores,
        #[Autowire(param: 'shopware.deployment.cluster_setup')]
        private readonly bool $clusterSetup,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        if (!$this->clusterSetup) {
            return;
        }

        $localStores = [];

        try {
            foreach ($this->stores as $store) {
                $name = self::LOCAL_STORES[$store::class] ?? null;

                if ($name !== null) {
                    $localStores[$name] = $name;
                }
            }
        } catch (\Throwable) {
        }

        if ($localStores === []) {
            return;
        }

        $collection->add(
            SettingsResult::warning(
                'lock-store',
                'Lock store',
                implode(', ', $localStores),
                'remote store (e.g. redis)',
            ),
        );
    }
}
