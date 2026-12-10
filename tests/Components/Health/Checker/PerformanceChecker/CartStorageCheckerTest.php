<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\PerformanceChecker\CartStorageChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
        static::assertSame('redis (shopware.cart.storage.config.connection)', $result->recommended);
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
        $collection = $this->collect(['shopware.cart.redis_url' => 'redis://localhost:6379/1'], '6.6.0.0');

        static::assertCount(0, $collection);
    }

    public function testLegacyRedisUrlWinsOverStorageType(): void
    {
        $collection = $this->collect([
            'shopware.cart.redis_url' => 'redis://localhost:6379/1',
            'shopware.cart.storage.type' => 'mysql',
        ], '6.6.5.0');

        static::assertCount(0, $collection);
    }

    public function testWarnsWhenLegacyRedisUrlIsDisabled(): void
    {
        $collection = $this->collect(['shopware.cart.redis_url' => false], '6.6.0.0');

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

    #[DataProvider('recommendationProvider')]
    public function testRecommendsConfigOfShopwareVersion(string $shopwareVersion, string $expected): void
    {
        $collection = $this->collect(['shopware.cart.storage.type' => 'mysql'], $shopwareVersion);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame($expected, $result->recommended);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function recommendationProvider(): iterable
    {
        yield '6.6.0.0 only knows redis_url' => ['6.6.0.0', 'redis (shopware.cart.redis_url)'];
        yield '6.6.2.4 only knows redis_url' => ['6.6.2.4', 'redis (shopware.cart.redis_url)'];
        yield '6.6.3.0 introduces storage dsn' => ['6.6.3.0', 'redis (shopware.cart.storage.config.dsn)'];
        yield '6.6.7.1 uses storage dsn' => ['6.6.7.1', 'redis (shopware.cart.storage.config.dsn)'];
        yield '6.6.8.0 introduces connections' => ['6.6.8.0', 'redis (shopware.cart.storage.config.connection)'];
        yield '6.7.0.0 uses connections' => ['6.7.0.0', 'redis (shopware.cart.storage.config.connection)'];
        yield 'dev version uses connections' => ['6.7.9999999.9999999-dev', 'redis (shopware.cart.storage.config.connection)'];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function collect(array $parameters, string $shopwareVersion = '6.7.0.0'): HealthCollection
    {
        $collection = new HealthCollection();
        (new CartStorageChecker(new ParameterBag($parameters), $shopwareVersion))->collect($collection);

        return $collection;
    }
}
