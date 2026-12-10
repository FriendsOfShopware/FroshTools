<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Recommends Redis as storage for the number range states (order, customer, invoice numbers, ...).
 *
 * With the default MySQL storage every new number locks a row in number_range_state, which becomes a
 * bottleneck when many orders are placed at the same time. Redis increments the numbers atomically in memory,
 * which removes this load from the database and speeds up order placement under high throughput.
 *
 * Every supported Shopware version can store the states in Redis, only the configuration differs:
 * - 6.6.0.0 to 6.6.2.x: increment_storage "Redis" + shopware.number_range.redis_url
 * - 6.6.3.0 to 6.6.7.x: increment_storage "redis" + shopware.number_range.config.dsn
 * - 6.6.8.0 and later: increment_storage "redis" + shopware.number_range.config.connection
 *   pointing to a connection in shopware.redis.connections
 */
class NumberRangeStorageChecker implements PerformanceCheckerInterface, CheckerInterface
{
    public function __construct(
        #[Autowire(param: 'shopware.number_range.increment_storage')]
        private readonly string $incrementStorage,
        #[Autowire(param: 'kernel.shopware_version')]
        private readonly string $shopwareVersion,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        if (\strtolower($this->incrementStorage) === 'redis') {
            return;
        }

        $collection->add(
            SettingsResult::warning(
                'number-range-storage',
                'Number range storage',
                $this->incrementStorage,
                $this->getRecommendation(),
            ),
        );
    }

    private function getRecommendation(): string
    {
        if (\version_compare($this->shopwareVersion, '6.6.3.0', '<')) {
            return 'Redis (shopware.number_range.redis_url)';
        }

        if (\version_compare($this->shopwareVersion, '6.6.8.0', '<')) {
            return 'redis (shopware.number_range.config.dsn)';
        }

        return 'redis (shopware.number_range.config.connection)';
    }
}
