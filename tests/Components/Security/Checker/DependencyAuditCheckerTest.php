<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Security\Checker;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Security\Checker\DependencyAuditChecker;
use Frosh\Tools\Components\Security\SecurityCollection;
use Frosh\Tools\Components\Security\SecurityFinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DependencyAuditChecker::class)]
class DependencyAuditCheckerTest extends TestCase
{
    /**
     * @param list<string>|null $sources
     */
    #[DataProvider('sourceProvider')]
    public function testIncludesSourcesInFinding(?array $sources, string $expected): void
    {
        $advisory = ['packageName' => 'guzzlehttp/guzzle', 'installedVersion' => '7.10.0'];
        if ($sources !== null) {
            $advisory['installedSources'] = $sources;
        }
        $service = $this->createStub(ComposerAuditService::class);
        $service->method('audit')->willReturn(['packages' => 1, 'vulnerable' => 1, 'advisories' => [$advisory], 'abandoned' => []]);
        $collection = new SecurityCollection();

        (new DependencyAuditChecker($service))->collect($collection);

        static::assertCount(1, $collection);
        static::assertSame('guzzlehttp/guzzle 7.10.0' . $expected, $collection->first()?->current);
        static::assertSame(DependencyAuditChecker::findingId($advisory), $collection->first()?->id);
    }

    public static function sourceProvider(): iterable
    {
        yield 'project dependency' => [['project'], ' — project root'];
        yield 'bundled dependency' => [['shopsy/shopsyklaviyo6'], ' — bundled from shopsy/shopsyklaviyo6'];
        yield 'shared version' => [['project', 'shopsy/shopsyklaviyo6'], ' — project root, bundled from shopsy/shopsyklaviyo6'];
        yield 'cached result without sources' => [null, ''];
        yield 'empty sources' => [[], ''];
    }

    public function testDowngradesAdvisoriesAcknowledgedInComposerJson(): void
    {
        $advisory = [
            'packageName' => 'guzzlehttp/guzzle',
            'installedVersion' => '7.10.0',
            'advisoryId' => 'PKSA-1',
            'severity' => 'high',
            'acknowledgement' => 'The sandbox is not used in this project',
            'acknowledgementSource' => 'composer.json',
        ];
        $service = $this->createStub(ComposerAuditService::class);
        $service->method('audit')->willReturn([
            'packages' => 1,
            'vulnerable' => 0,
            'advisories' => [$advisory],
            'abandoned' => [],
        ]);
        $collection = new SecurityCollection();

        (new DependencyAuditChecker($service))->collect($collection);

        static::assertCount(1, $collection);
        static::assertSame(SecurityFinding::SEVERITY_INFO, $collection->first()?->severity);
        static::assertSame('The sandbox is not used in this project', $collection->first()?->acknowledgement);
    }

    public function testCarriesAcknowledgementForAbandonedPackages(): void
    {
        $service = $this->createStub(ComposerAuditService::class);
        $service->method('audit')->willReturn([
            'packages' => 1,
            'vulnerable' => 0,
            'advisories' => [],
            'abandoned' => [
                [
                    'packageName' => 'foo/bar',
                    'installedVersion' => '1.2.3',
                    'replacement' => null,
                    'acknowledgement' => 'Replacement is planned',
                    'acknowledgementSource' => 'composer.json',
                ],
            ],
        ]);
        $collection = new SecurityCollection();

        (new DependencyAuditChecker($service))->collect($collection);

        $finding = null;
        foreach ($collection as $candidate) {
            if ($candidate->title === 'Abandoned package') {
                $finding = $candidate;
            }
        }

        static::assertNotNull($finding);
        static::assertSame(SecurityFinding::SEVERITY_INFO, $finding->severity);
        static::assertSame('Replacement is planned', $finding->acknowledgement);
    }

    public function testReportsAbandonedPackagesAsInformationalFindings(): void
    {
        $service = $this->createStub(ComposerAuditService::class);
        $service->method('audit')->willReturn([
            'packages' => 2,
            'vulnerable' => 0,
            'advisories' => [],
            'abandoned' => [
                ['packageName' => 'swiftmailer/swiftmailer', 'installedVersion' => 'v6.3.0', 'replacement' => 'symfony/mailer'],
                ['packageName' => 'foo/bar', 'installedVersion' => '1.2.3', 'replacement' => null],
            ],
        ]);
        $collection = new SecurityCollection();

        (new DependencyAuditChecker($service))->collect($collection);

        $abandoned = [];
        foreach ($collection as $finding) {
            if ($finding->severity === SecurityFinding::SEVERITY_INFO) {
                $abandoned[$finding->current] = $finding;
            }
        }

        static::assertCount(2, $abandoned);
        static::assertArrayHasKey('swiftmailer/swiftmailer v6.3.0', $abandoned);
        static::assertStringContainsString('symfony/mailer', $abandoned['swiftmailer/swiftmailer v6.3.0']->recommended);
        static::assertArrayHasKey('foo/bar 1.2.3', $abandoned);
    }

    public function testReportsAbandonedPackagesEvenWhenAdvisoryLookupFails(): void
    {
        $service = $this->createStub(ComposerAuditService::class);
        $service->method('audit')->willReturn([
            'packages' => 2,
            'vulnerable' => 0,
            'advisories' => [],
            'abandoned' => [
                ['packageName' => 'foo/bar', 'installedVersion' => '1.2.3', 'replacement' => null],
            ],
            'error' => 'Could not contact Packagist',
        ]);
        $collection = new SecurityCollection();

        (new DependencyAuditChecker($service))->collect($collection);

        $severities = [];
        foreach ($collection as $finding) {
            $severities[$finding->severity] = ($severities[$finding->severity] ?? 0) + 1;
        }

        static::assertSame(1, $severities[SecurityFinding::SEVERITY_UNKNOWN]);
        static::assertSame(1, $severities[SecurityFinding::SEVERITY_INFO]);
    }
}
