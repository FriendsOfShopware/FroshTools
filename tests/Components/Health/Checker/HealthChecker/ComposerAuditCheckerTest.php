<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Health\Checker\HealthChecker\ComposerAuditChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Frosh\Tools\Components\Security\Checker\DependencyAuditChecker;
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

    public function testTreatsAdvisoriesListedInDisabledChecksAsAccepted(): void
    {
        $advisory = [
            'packageName' => 'guzzlehttp/guzzle',
            'advisoryId' => 'PKSA-1',
            'severity' => 'critical',
        ];

        $collection = $this->collect([$advisory], 1, 2, [DependencyAuditChecker::findingId($advisory)]);

        $result = $collection->first();

        static::assertNotNull($result);
        static::assertSame(SettingsResult::GREEN, $result->state);
        static::assertSame('no open advisories (1 hidden, 2 packages)', $result->current);
    }

    public function testTreatsAdvisoriesListedInAcknowledgedChecksAsAccepted(): void
    {
        $acknowledged = [
            'packageName' => 'robrichards/xmlseclibs',
            'advisoryId' => 'PKSA-1',
            'severity' => 'high',
        ];
        $open = [
            'packageName' => 'symfony/http-kernel',
            'advisoryId' => 'PKSA-2',
            'severity' => 'low',
        ];
        $id = DependencyAuditChecker::findingId($acknowledged);

        $result = $this->collect([$acknowledged], 1, 2, [], [$id => 'Not reachable'])->first();
        static::assertNotNull($result);
        static::assertSame(SettingsResult::GREEN, $result->state);
        static::assertSame('no open advisories (1 acknowledged, 2 packages)', $result->current);

        $result = $this->collect([$acknowledged, $open], 2, 2, [], [$id => 'Not reachable'])->first();
        static::assertNotNull($result);
        static::assertSame(SettingsResult::WARNING, $result->state);
        static::assertSame('1 advisories on 1 packages', $result->current);

        $result = $this->collect([$acknowledged], 1, 2, [], [$id => ' '])->first();
        static::assertNotNull($result);
        static::assertSame(SettingsResult::ERROR, $result->state);
    }

    public function testCountsAcknowledgedAndHiddenAdvisoriesSeparately(): void
    {
        $acknowledged = [
            'packageName' => 'guzzlehttp/guzzle',
            'advisoryId' => 'PKSA-1',
            'severity' => 'high',
            'acknowledgement' => 'Accepted',
        ];
        $hidden = [
            'packageName' => 'symfony/http-kernel',
            'advisoryId' => 'PKSA-2',
            'severity' => 'critical',
        ];

        $collection = $this->collect([$acknowledged, $hidden], 2, 2, [DependencyAuditChecker::findingId($hidden)]);

        $result = $collection->first();

        static::assertNotNull($result);
        static::assertSame(SettingsResult::GREEN, $result->state);
        static::assertSame('no open advisories (1 acknowledged, 1 hidden, 2 packages)', $result->current);
    }

    /**
     * @param list<array<string, mixed>> $advisories
     * @param list<string> $disabledChecks
     * @param array<string, string> $acknowledgedChecks
     */
    private function collect(array $advisories, int $vulnerable, int $packages, array $disabledChecks = [], array $acknowledgedChecks = []): HealthCollection
    {
        $service = $this->createStub(ComposerAuditService::class);
        $service->method('audit')->willReturn([
            'packages' => $packages,
            'vulnerable' => $vulnerable,
            'advisories' => $advisories,
            'abandoned' => [],
        ]);

        $collection = new HealthCollection();
        (new ComposerAuditChecker($service, $disabledChecks, $acknowledgedChecks))->collect($collection);

        return $collection;
    }
}
