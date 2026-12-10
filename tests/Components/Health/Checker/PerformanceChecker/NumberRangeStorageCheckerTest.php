<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\PerformanceChecker\NumberRangeStorageChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(NumberRangeStorageChecker::class)]
class NumberRangeStorageCheckerTest extends TestCase
{
    #[DataProvider('redisProvider')]
    public function testDoesNothingWhenStorageIsRedis(string $storage, string $shopwareVersion): void
    {
        static::assertCount(0, $this->collect($storage, $shopwareVersion));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function redisProvider(): iterable
    {
        yield '6.6.0.0 legacy name' => ['Redis', '6.6.0.0'];
        yield '6.6.3.0' => ['redis', '6.6.3.0'];
        yield '6.7.0.0' => ['redis', '6.7.0.0'];
    }

    #[DataProvider('recommendationProvider')]
    public function testWarningWithConfigOfShopwareVersion(string $storage, string $shopwareVersion, string $expected): void
    {
        $collection = $this->collect($storage, $shopwareVersion);

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('number-range-storage', $result->id);
        static::assertSame(SettingsResult::WARNING, $result->state);
        static::assertSame($storage, $result->current);
        static::assertSame($expected, $result->recommended);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function recommendationProvider(): iterable
    {
        yield '6.6.0.0 legacy name only knows redis_url' => ['SQL', '6.6.0.0', 'Redis (shopware.number_range.redis_url)'];
        yield '6.6.2.4 only knows redis_url' => ['SQL', '6.6.2.4', 'Redis (shopware.number_range.redis_url)'];
        yield '6.6.3.0 introduces config dsn' => ['mysql', '6.6.3.0', 'redis (shopware.number_range.config.dsn)'];
        yield '6.6.7.1 uses config dsn' => ['mysql', '6.6.7.1', 'redis (shopware.number_range.config.dsn)'];
        yield '6.6.8.0 introduces connections' => ['mysql', '6.6.8.0', 'redis (shopware.number_range.config.connection)'];
        yield '6.7.0.0 uses connections' => ['mysql', '6.7.0.0', 'redis (shopware.number_range.config.connection)'];
        yield 'dev version uses connections' => ['mysql', '6.7.9999999.9999999-dev', 'redis (shopware.number_range.config.connection)'];
    }

    private function collect(string $incrementStorage, string $shopwareVersion): HealthCollection
    {
        $collection = new HealthCollection();
        (new NumberRangeStorageChecker($incrementStorage, $shopwareVersion))->collect($collection);

        return $collection;
    }
}
