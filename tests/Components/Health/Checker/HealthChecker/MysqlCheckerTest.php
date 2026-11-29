<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\HealthChecker;

use Doctrine\DBAL\Connection;
use Frosh\Tools\Components\Health\Checker\HealthChecker\MysqlChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MysqlChecker::class)]
class MysqlCheckerTest extends TestCase
{
    #[DataProvider('versionProvider')]
    public function testReportsMysqlVersionAgainstTheSecurityRecommendation(
        string $version,
        string $expectedState,
        string $expectedSnippet,
        string $expectedRecommended,
    ): void {
        $result = $this->collect($version);

        static::assertSame('mysql', $result->id);
        static::assertSame($expectedState, $result->state);
        static::assertSame($expectedSnippet, $result->getVars()['snippet']);
        static::assertSame($expectedRecommended, $result->recommended);
    }

    public static function versionProvider(): iterable
    {
        yield 'end-of-life MySQL 8.0 is reported as error' => ['8.0.46', SettingsResult::ERROR, 'MySQL Version', 'min 8.4'];
        yield 'broken MySQL 8.0.21 remains an error' => ['8.0.21', SettingsResult::ERROR, 'MySQL Version', 'min 8.4'];
        yield 'MySQL 8.4 is good' => ['8.4.13', SettingsResult::GREEN, 'MySQL Version', 'min 8.4'];
        yield 'MariaDB 10.11 stays good' => ['10.11.14-MariaDB-0+deb12u2', SettingsResult::GREEN, 'MariaDB Version', 'min 10.11'];
    }

    private function collect(string $version): SettingsResult
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($version);

        $collection = new HealthCollection();
        (new MysqlChecker($connection))->collect($collection);

        static::assertCount(1, $collection);

        /** @var SettingsResult $result */
        $result = $collection->first();

        return $result;
    }
}
