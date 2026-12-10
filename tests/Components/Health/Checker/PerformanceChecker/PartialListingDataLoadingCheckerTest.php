<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\PerformanceChecker;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Frosh\Tools\Components\Health\Checker\PerformanceChecker\PartialListingDataLoadingChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;

#[CoversClass(PartialListingDataLoadingChecker::class)]
class PartialListingDataLoadingCheckerTest extends TestCase
{
    private const SALES_CHANNEL_A = '0190a5e8c5d47a1b9f1c2d3e4f5a6b7c';

    private const SALES_CHANNEL_B = '0190a5e8c5d47a1b9f1c2d3e4f5a6b7d';

    private const KEY = 'core.listing.partialDataLoading';

    public function testInfoWhenDisabledInAllSalesChannels(): void
    {
        $collection = $this->collect([
            self::SALES_CHANNEL_A => [self::KEY => false],
            self::SALES_CHANNEL_B => [self::KEY => false],
        ]);

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('partial-listing-data', $result->id);
        static::assertSame(SettingsResult::INFO, $result->state);
        static::assertSame('disabled', $result->current);
        static::assertSame('enabled', $result->recommended);
    }

    public function testInfoWhenNotConfiguredAtAll(): void
    {
        $collection = $this->collect([]);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('disabled', $result->current);
    }

    public function testInfoNamesCountWhenDisabledInSomeSalesChannels(): void
    {
        $collection = $this->collect([
            self::SALES_CHANNEL_A => [self::KEY => true],
            self::SALES_CHANNEL_B => [self::KEY => false],
        ]);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('disabled in 1 of 2 sales channels', $result->current);
    }

    public function testDoesNothingWhenEnabledGlobally(): void
    {
        $collection = $this->collect([self::KEY => true]);

        static::assertCount(0, $collection);
    }

    public function testDoesNothingWhenEnabledInEverySalesChannel(): void
    {
        $collection = $this->collect([
            self::SALES_CHANNEL_A => [self::KEY => true],
            self::SALES_CHANNEL_B => [self::KEY => true],
        ]);

        static::assertCount(0, $collection);
    }

    public function testDoesNothingWithoutListingSalesChannels(): void
    {
        $collection = $this->collect([], salesChannelIds: []);

        static::assertCount(0, $collection);
    }

    #[DataProvider('unsupportedVersionProvider')]
    public function testSkipsShopwareVersionsWithoutTheSetting(string $shopwareVersion): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchFirstColumn');

        $collection = new HealthCollection();
        (new PartialListingDataLoadingChecker(new StaticSystemConfigService([]), $connection, $shopwareVersion))->collect($collection);

        static::assertCount(0, $collection);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedVersionProvider(): iterable
    {
        yield '6.6.10.0' => ['6.6.10.0'];
        yield '6.7.0.0' => ['6.7.0.0'];
        yield '6.7.11.2' => ['6.7.11.2'];
    }

    #[DataProvider('supportedVersionProvider')]
    public function testChecksShopwareVersionsWithTheSetting(string $shopwareVersion): void
    {
        $collection = $this->collect([], $shopwareVersion);

        static::assertCount(1, $collection);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function supportedVersionProvider(): iterable
    {
        yield '6.7.12.0 introduces the setting' => ['6.7.12.0'];
        yield '6.7.15.1' => ['6.7.15.1'];
        yield 'dev version' => ['6.7.9999999.9999999-dev'];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $salesChannelIds
     */
    private function collect(
        array $config,
        string $shopwareVersion = '6.7.12.0',
        array $salesChannelIds = [self::SALES_CHANNEL_A, self::SALES_CHANNEL_B],
    ): HealthCollection {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchFirstColumn')
            ->with(
                static::stringContains('active = 1'),
                ['typeIds' => Uuid::fromHexToBytesList([Defaults::SALES_CHANNEL_TYPE_STOREFRONT, Defaults::SALES_CHANNEL_TYPE_API])],
                ['typeIds' => ArrayParameterType::BINARY],
            )
            ->willReturn($salesChannelIds);

        $collection = new HealthCollection();
        (new PartialListingDataLoadingChecker(new StaticSystemConfigService($config), $connection, $shopwareVersion))->collect($collection);

        return $collection;
    }
}
