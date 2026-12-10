<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Recommends Redis as cart storage.
 *
 * The cart is written on every request, even when nothing changed. With the default MySQL
 * storage this gets slow for large carts (many line items, many extensions).
 *
 * Container parameters by Shopware version:
 * - 6.6.0 to < 6.6.8: shopware.cart.redis_url (false = MySQL, URL = Redis)
 * - 6.6.8 to 6.6.x: shopware.cart.storage.type, the legacy shopware.cart.redis_url still wins when set
 * - 6.7: shopware.cart.storage.type only
 */
class CartStorageChecker implements PerformanceCheckerInterface, CheckerInterface
{
    private const DEFAULT_STORAGE = 'mysql';

    private const REDIS_STORAGE = 'redis';

    public function __construct(private readonly ParameterBagInterface $params)
    {
    }

    public function collect(HealthCollection $collection): void
    {
        if ($this->params->has('shopware.cart.redis_url')) {
            $redisUrl = $this->params->get('shopware.cart.redis_url');

            if (\is_string($redisUrl) && $redisUrl !== '') {
                return;
            }
        }

        $storageType = self::DEFAULT_STORAGE;

        if ($this->params->has('shopware.cart.storage.type')) {
            $storageType = (string) $this->params->get('shopware.cart.storage.type');
        }

        if ($storageType === self::REDIS_STORAGE) {
            return;
        }

        $collection->add(
            SettingsResult::warning(
                'cart-storage',
                'Cart storage',
                $storageType,
                self::REDIS_STORAGE,
            ),
        );
    }
}
