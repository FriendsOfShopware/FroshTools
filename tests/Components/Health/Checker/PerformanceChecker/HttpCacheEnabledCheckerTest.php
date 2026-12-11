<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\PerformanceChecker\HttpCacheEnabledChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HttpCacheEnabledChecker::class)]
class HttpCacheEnabledCheckerTest extends TestCase
{
    public function testDoesNothingWhenHttpCacheIsEnabled(): void
    {
        $collection = new HealthCollection();
        (new HttpCacheEnabledChecker(true))->collect($collection);

        static::assertCount(0, $collection);
    }

    public function testWarnsWhenHttpCacheIsDisabled(): void
    {
        $collection = new HealthCollection();
        (new HttpCacheEnabledChecker(false))->collect($collection);

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('http-cache', $result->id);
        static::assertSame(SettingsResult::WARNING, $result->state);
        static::assertSame('disabled', $result->current);
        static::assertSame('enabled', $result->recommended);
    }
}
