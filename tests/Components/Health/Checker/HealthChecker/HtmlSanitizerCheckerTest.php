<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\Health\Checker\HealthChecker\HtmlSanitizerChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HtmlSanitizerChecker::class)]
class HtmlSanitizerCheckerTest extends TestCase
{
    public function testOkWhenHtmlSanitizerIsEnabled(): void
    {
        $result = $this->collect(true);

        static::assertSame('html-sanitizer', $result->id);
        static::assertSame(SettingsResult::GREEN, $result->state);
        static::assertSame('enabled', $result->current);
        static::assertSame('enabled', $result->recommended);
    }

    public function testErrorWhenHtmlSanitizerIsDisabled(): void
    {
        $result = $this->collect(false);

        static::assertSame('html-sanitizer', $result->id);
        static::assertSame(SettingsResult::ERROR, $result->state);
        static::assertSame('disabled', $result->current);
        static::assertSame('enabled', $result->recommended);
    }

    private function collect(bool $enabled): SettingsResult
    {
        $collection = new HealthCollection();
        (new HtmlSanitizerChecker($enabled))->collect($collection);

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);

        return $result;
    }
}
