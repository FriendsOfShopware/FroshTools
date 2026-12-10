<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\PerformanceChecker\CartStorageChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

#[CoversClass(CartStorageChecker::class)]
class CartStorageCheckerTest extends TestCase
{
    public function testWarnsWhenStorageIsMysql(): void
    {
        $collection = $this->collect(['shopware.cart.storage.type' => 'mysql']);

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('cart-storage', $result->id);
        static::assertSame(SettingsResult::WARNING, $result->state);
        static::assertSame('mysql', $result->current);
        static::assertSame('redis', $result->recommended);
    }

    public function testDoesNothingWhenStorageIsRedis(): void
    {
        $collection = $this->collect([
            'shopware.cart.storage.type' => 'redis',
            'shopware.cart.storage.config.connection' => 'persistent',
        ]);

        static::assertCount(0, $collection);
    }

    public function testDoesNothingWhenLegacyRedisUrlIsSet(): void
    {
        $collection = $this->collect(['shopware.cart.redis_url' => 'redis://localhost:6379/1']);

        static::assertCount(0, $collection);
    }

    public function testLegacyRedisUrlWinsOverStorageType(): void
    {
        $collection = $this->collect([
            'shopware.cart.redis_url' => 'redis://localhost:6379/1',
            'shopware.cart.storage.type' => 'mysql',
        ]);

        static::assertCount(0, $collection);
    }

    public function testWarnsWhenLegacyRedisUrlIsDisabled(): void
    {
        $collection = $this->collect(['shopware.cart.redis_url' => false]);

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('mysql', $result->current);
    }

    public function testWarnsWithMysqlDefaultWhenNoParameterExists(): void
    {
        $collection = $this->collect([]);

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('mysql', $result->current);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function collect(array $parameters): HealthCollection
    {
        $collection = new HealthCollection();
        (new CartStorageChecker(new ParameterBag($parameters)))->collect($collection);

        return $collection;
    }
}
