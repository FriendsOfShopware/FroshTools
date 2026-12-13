<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\PerformanceChecker;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class PartialListingDataLoadingChecker implements PerformanceCheckerInterface, CheckerInterface
{
    private const CONFIG_KEY = 'core.listing.partialDataLoading';

    private const MIN_SHOPWARE_VERSION = '6.7.12.0';

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly Connection $connection,
        #[Autowire(param: 'kernel.shopware_version')]
        private readonly string $shopwareVersion,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        if (\version_compare($this->shopwareVersion, self::MIN_SHOPWARE_VERSION, '<')) {
            return;
        }

        $salesChannelIds = $this->getListingSalesChannelIds();
        $disabledCount = \count(\array_filter(
            $salesChannelIds,
            fn (string $salesChannelId): bool => !$this->systemConfigService->getBool(self::CONFIG_KEY, $salesChannelId),
        ));

        if ($disabledCount === 0) {
            return;
        }

        $current = $disabledCount === \count($salesChannelIds)
            ? 'disabled'
            : \sprintf('disabled in %d of %d sales channels', $disabledCount, \count($salesChannelIds));

        $collection->add(
            SettingsResult::info(
                'partial-listing-data',
                'Reduced product data in listings',
                $current,
                'enabled',
            ),
        );
    }

    /**
     * @return list<string>
     */
    private function getListingSalesChannelIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM sales_channel WHERE active = 1 AND type_id IN (:typeIds)',
            ['typeIds' => Uuid::fromHexToBytesList([Defaults::SALES_CHANNEL_TYPE_STOREFRONT, Defaults::SALES_CHANNEL_TYPE_API])],
            ['typeIds' => ArrayParameterType::BINARY],
        );

        return $ids;
    }
}
