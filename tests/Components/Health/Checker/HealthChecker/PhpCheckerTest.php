<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\Health\Checker\HealthChecker\PhpChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpChecker::class)]
class PhpCheckerTest extends TestCase
{
    #[DataProvider('branchProvider')]
    public function testMinimumVersionMatchesSecurityRecommendation(string $branch, string $expected): void
    {
        static::assertSame($expected, PhpChecker::getMinimumVersion($branch));
    }

    public static function branchProvider(): iterable
    {
        yield 'supported 8.4 branch keeps its patch minimum' => ['8.4', '8.4.27'];
        yield 'supported 8.5 branch keeps its patch minimum' => ['8.5', '8.5.12'];
        yield '8.3 branch is below the driver-specific PDO parser minimum' => ['8.3', PhpChecker::ABSOLUTE_MIN_PHP_VERSION];
        yield '8.2 branch is below the driver-specific PDO parser minimum' => ['8.2', PhpChecker::ABSOLUTE_MIN_PHP_VERSION];
        yield 'unknown branch falls back to the absolute minimum' => ['9.0', PhpChecker::ABSOLUTE_MIN_PHP_VERSION];
    }

    public function testReportsMatchingStateForTheRunningPhpVersion(): void
    {
        $collection = new HealthCollection();
        (new PhpChecker())->collect($collection);

        /** @var SettingsResult $result */
        $result = $collection->first();

        static::assertSame('php-version', $result->id);

        $currentPhpVersion = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION . '.' . \PHP_RELEASE_VERSION;
        $minimum = PhpChecker::getMinimumVersion(\PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION);

        static::assertSame('min ' . $minimum, $result->recommended);
        static::assertSame(
            version_compare($currentPhpVersion, $minimum, '<') ? SettingsResult::ERROR : SettingsResult::GREEN,
            $result->state,
        );
    }
}
