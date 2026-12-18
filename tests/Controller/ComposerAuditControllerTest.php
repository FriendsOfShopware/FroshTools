<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Controller;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Security\Checker\DependencyAuditChecker;
use Frosh\Tools\Controller\ComposerAuditController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(ComposerAuditController::class)]
final class ComposerAuditControllerTest extends TestCase
{
    public function testAuditKeepsAnAcknowledgedAdvisoryVisibleWithItsReason(): void
    {
        $advisory = [
            'packageName' => 'guzzlehttp/guzzle',
            'installedVersion' => '7.10.0',
            'advisoryId' => 'PKSA-1',
            'title' => 'Example',
            'severity' => 'high',
            'acknowledgement' => 'Ignored in composer.json',
            'acknowledgementSource' => ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_COMPOSER,
        ];
        $audit = $this->createStub(ComposerAuditService::class);
        $audit->method('audit')->willReturn([
            'packages' => 1,
            'vulnerable' => 1,
            'advisories' => [$advisory],
            'abandoned' => [],
        ]);

        $controller = new ComposerAuditController($audit, [
            DependencyAuditChecker::findingId($advisory) => 'Reviewed the advisory',
        ]);

        $response = $controller->audit(new Request());
        $payload = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(DependencyAuditChecker::findingId($advisory), $payload['advisories'][0]['id']);
        static::assertSame('Reviewed the advisory', $payload['advisories'][0]['acknowledgement']);
        static::assertSame(ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_CONFIG, $payload['advisories'][0]['acknowledgementSource']);
        static::assertSame('high', $payload['advisories'][0]['severity']);
        static::assertSame(0, $payload['vulnerable']);
    }

    public function testAuditKeepsComposerJsonAcknowledgementsAndAnnotatesAbandonedPackages(): void
    {
        $advisory = [
            'packageName' => 'guzzlehttp/guzzle',
            'installedVersion' => '7.10.0',
            'advisoryId' => 'PKSA-1',
            'title' => 'Example',
            'severity' => 'low',
            'acknowledgement' => 'The sandbox is not used in this project',
            'acknowledgementSource' => ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_COMPOSER,
        ];
        $abandoned = [
            'packageName' => 'foo/bar',
            'installedVersion' => '1.2.3',
            'replacement' => null,
            'acknowledgement' => '',
            'acknowledgementSource' => null,
        ];
        $audit = $this->createStub(ComposerAuditService::class);
        $audit->method('audit')->willReturn([
            'packages' => 2,
            'vulnerable' => 1,
            'advisories' => [$advisory],
            'abandoned' => [$abandoned],
        ]);

        $controller = new ComposerAuditController($audit, []);

        $response = $controller->audit(new Request());
        $payload = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('The sandbox is not used in this project', $payload['advisories'][0]['acknowledgement']);
        static::assertSame(ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_COMPOSER, $payload['advisories'][0]['acknowledgementSource']);
        static::assertSame(0, $payload['vulnerable']);

        static::assertSame(DependencyAuditChecker::abandonedFindingId($abandoned), $payload['abandoned'][0]['id']);
        static::assertSame('', $payload['abandoned'][0]['acknowledgement']);
        static::assertNull($payload['abandoned'][0]['acknowledgementSource']);
    }

    public function testMarksEntriesListedInDisabledChecksAndExcludesThemFromVulnerable(): void
    {
        $disabledAdvisory = [
            'packageName' => 'guzzlehttp/guzzle',
            'installedVersion' => '7.10.0',
            'advisoryId' => 'PKSA-1',
            'title' => 'Hidden advisory',
            'severity' => 'critical',
        ];
        $openAdvisory = [
            'packageName' => 'symfony/http-kernel',
            'installedVersion' => '6.4.0',
            'advisoryId' => 'PKSA-2',
            'title' => 'Open advisory',
            'severity' => 'high',
        ];
        $disabledAbandoned = [
            'packageName' => 'foo/bar',
            'installedVersion' => '1.2.3',
            'replacement' => null,
        ];
        $audit = $this->createStub(ComposerAuditService::class);
        $audit->method('audit')->willReturn([
            'packages' => 3,
            'vulnerable' => 2,
            'advisories' => [$disabledAdvisory, $openAdvisory],
            'abandoned' => [$disabledAbandoned],
        ]);

        $controller = new ComposerAuditController($audit, [], [
            DependencyAuditChecker::findingId($disabledAdvisory),
            DependencyAuditChecker::abandonedFindingId($disabledAbandoned),
        ]);

        $response = $controller->audit(new Request());
        $payload = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertTrue($payload['advisories'][0]['disabled']);
        static::assertFalse($payload['advisories'][1]['disabled']);
        static::assertTrue($payload['abandoned'][0]['disabled']);
        static::assertSame(1, $payload['vulnerable']);
    }
}
