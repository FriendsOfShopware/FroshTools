<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Health\Checker\HealthChecker\ComposerAuditChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ComposerAuditChecker::class)]
class ComposerAuditCheckerTest extends TestCase
{
    public function testReportsOnlyAcknowledgedAdvisoriesAsOk(): void
    {
        $collection = $this->collect([
            [
                'packageName' => 'guzzlehttp/guzzle',
                'severity' => 'critical',
                'acknowledgement' => 'The sandbox is not used in this project',
            ],
        ], 1, 2);

        $result = $collection->first();

        static::assertNotNull($result);
        static::assertSame(SettingsResult::GREEN, $result->state);
        static::assertSame('no open advisories (1 acknowledged, 2 packages)', $result->current);
    }

    public function testIgnoresAcknowledgedAdvisoriesWhenGradingOpenOnes(): void
    {
        $collection = $this->collect([
            [
                'packageName' => 'guzzlehttp/guzzle',
                'severity' => 'high',
                'acknowledgement' => 'Accepted',
            ],
            [
                'packageName' => 'symfony/http-kernel',
                'severity' => 'low',
            ],
        ], 1, 2);

        $result = $collection->first();

        static::assertNotNull($result);
        static::assertSame(SettingsResult::WARNING, $result->state);
        static::assertSame('1 advisories on 1 packages', $result->current);
    }

    /**
     * @param list<array<string, mixed>> $advisories
     */
    private function collect(array $advisories, int $vulnerable, int $packages): HealthCollection
    {
        $service = $this->createStub(ComposerAuditService::class);
        $service->method('audit')->willReturn([
            'packages' => $packages,
            'vulnerable' => $vulnerable,
            'advisories' => $advisories,
            'abandoned' => [],
        ]);

        $collection = new HealthCollection();
        (new ComposerAuditChecker($service))->collect($collection);

        return $collection;
    }
}
