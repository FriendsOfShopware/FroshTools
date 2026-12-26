<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\HealthChecker;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Frosh\Tools\Components\Health\Checker\HealthChecker\TaskChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Frosh\Tools\Components\Scheduler\SymfonyScheduleCollector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\ScheduledTask\LogCleanupTask;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

#[CoversClass(TaskChecker::class)]
class TaskCheckerSymfonySchedulerTest extends TestCase
{
    #[DataProvider('provideStates')]
    public function testCollect(string $tableDate, ?string $schedulerDate, string $state, string $current): void
    {
        $queryBuilder = $this->createStub(QueryBuilder::class);
        foreach (['select', 'from', 'where', 'setParameter'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        $queryBuilder->method('fetchAllAssociative')->willReturn([[
            'scheduled_task_class' => LogCleanupTask::class,
            'next_execution_time' => (new \DateTimeImmutable($tableDate))->format('Y-m-d H:i:s'),
        ]]);

        $connection = $this->createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);

        $collector = $this->createStub(SymfonyScheduleCollector::class);
        $collector->method('getShopwareNextRunDate')
            ->willReturn($schedulerDate === null ? null : new \DateTimeImmutable($schedulerDate));

        $collection = new HealthCollection();
        (new TaskChecker(
            $connection,
            new ParameterBag(),
            $this->createStub(SystemConfigService::class),
            $collector,
        ))->collect($collection);

        $result = $collection->first();

        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame($state, $result->state);
        static::assertSame($current, $result->current);
    }

    /**
     * @return iterable<string, array{string, ?string, string, string}>
     */
    public static function provideStates(): iterable
    {
        yield 'outdated table, scheduler never consumed' => ['-500 minutes', null, SettingsResult::WARNING, '500 mins'];
        yield 'outdated table, scheduler healthy' => ['-500 minutes', '+1 minute', SettingsResult::GREEN, '0 mins'];
        yield 'outdated table, scheduler within grace time' => ['-500 minutes', '-5 minutes', SettingsResult::GREEN, '0 mins'];
        yield 'outdated table, scheduler stopped' => ['-500 minutes', '-45 minutes', SettingsResult::WARNING, '45 mins'];
        yield 'current table, scheduler no longer used' => ['+5 minutes', '-2 days', SettingsResult::GREEN, '0 mins'];
    }
}
