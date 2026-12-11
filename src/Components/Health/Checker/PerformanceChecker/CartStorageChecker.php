<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Recommends Redis as cart storage.
 *
 * The cart is written on every request, even when nothing changed. With the default MySQL
 * storage this gets slow for large carts (many line items, many extensions).
 *
 * Every supported Shopware version can store carts in Redis, only the configuration differs:
 * - 6.6.0.0 to 6.6.2.x: shopware.cart.redis_url
 * - 6.6.3.0 to 6.6.7.x: shopware.cart.storage.type + shopware.cart.storage.config.dsn
 *   (the legacy shopware.cart.redis_url still wins when set)
 * - 6.6.8.0 and later: shopware.cart.storage.type + shopware.cart.storage.config.connection
 *   pointing to a connection in shopware.redis.connections
 */
class CartStorageChecker implements PerformanceCheckerInterface, CheckerInterface
{
    private const DEFAULT_STORAGE = 'mysql';

    private const REDIS_STORAGE = 'redis';

    public function __construct(
        private readonly ParameterBagInterface $params,
        #[Autowire(param: 'kernel.shopware_version')]
        private readonly string $shopwareVersion,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        if ($this->params->has('shopware.cart.redis_url')) {
            $redisUrl = $this->params->get('shopware.cart.redis_url');

            if (\is_string($redisUrl) && $redisUrl !== '') {
                return;
            }
        }

        $storageType = $this->params->has('shopware.cart.storage.type')
            ? $this->params->get('shopware.cart.storage.type')
            : null;

        if (!\is_string($storageType)) {
            $storageType = self::DEFAULT_STORAGE;
        }

        if ($storageType === self::REDIS_STORAGE) {
            return;
        }

        $collection->add(
            SettingsResult::warning(
                'cart-storage',
                'Cart storage',
                $storageType,
                $this->getRecommendation(),
            ),
        );
    }

    private function getRecommendation(): string
    {
        if (\version_compare($this->shopwareVersion, '6.6.3.0', '<')) {
            return self::REDIS_STORAGE . ' (shopware.cart.redis_url)';
        }

        if (\version_compare($this->shopwareVersion, '6.6.8.0', '<')) {
            return self::REDIS_STORAGE . ' (shopware.cart.storage.config.dsn)';
        }

        return self::REDIS_STORAGE . ' (shopware.cart.storage.config.connection)';
    }
}
