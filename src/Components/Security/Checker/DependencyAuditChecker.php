<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Security\Checker;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Security\SecurityCollection;
use Frosh\Tools\Components\Security\SecurityFinding;

class DependencyAuditChecker implements SecurityCheckerInterface
{
    public function __construct(
        private readonly ComposerAuditService $composerAuditService,
    ) {
    }

    public function collect(SecurityCollection $collection): void
    {
        try {
            $result = $this->composerAuditService->audit();
        } catch (\Throwable $e) {
            $collection->add(SecurityFinding::unknown(
                'composer-audit',
                SecurityFinding::CATEGORY_DEPENDENCIES,
                'Composer security advisories',
                \sprintf('audit failed: %s', $e->getMessage()),
                'Make sure the shop can reach packagist.org',
            ));

            return;
        }

        if (isset($result['error']) && $result['error'] !== '') {
            $collection->add(SecurityFinding::unknown(
                'composer-audit',
                SecurityFinding::CATEGORY_DEPENDENCIES,
                'Composer security advisories',
                $result['error'],
                'Make sure the shop can reach packagist.org',
            ));

            // Abandoned packages come from local metadata, so they are still known when Packagist is unreachable.
            $this->addAbandonedFindings($collection, $result['abandoned']);

            return;
        }

        $advisories = $result['advisories'];
        $this->addAbandonedFindings($collection, $result['abandoned']);

        if ($advisories === []) {
            $collection->add(SecurityFinding::ok(
                'composer-audit',
                SecurityFinding::CATEGORY_DEPENDENCIES,
                'Composer security advisories',
                \sprintf('no advisories (%d packages checked)', $result['packages']),
            ));

            return;
        }

        foreach ($advisories as $advisory) {
            $packageName = (string) ($advisory['packageName'] ?? '');
            $installedVersion = isset($advisory['installedVersion']) ? (string) $advisory['installedVersion'] : '';
            $reference = $advisory['cve'] ?? $advisory['advisoryId'] ?? null;

            $current = $installedVersion !== ''
                ? \sprintf('%s %s', $packageName, $installedVersion)
                : $packageName;

            $sources = [];
            foreach ($advisory['installedSources'] ?? [] as $source) {
                $sources[] = $source === 'project' ? 'project root' : 'bundled from ' . $source;
            }
            if ($sources !== []) {
                $current .= ' — ' . implode(', ', $sources);
            }

            $title = (string) ($advisory['title'] ?? '');
            if ($reference !== null && $reference !== '') {
                $title = \sprintf('%s (%s)', $title, $reference);
            }

            $acknowledgement = \is_string($advisory['acknowledgement'] ?? null) ? $advisory['acknowledgement'] : '';

            $finding = new SecurityFinding(
                self::findingId($advisory),
                SecurityFinding::CATEGORY_DEPENDENCIES,
                $acknowledgement !== '' ? SecurityFinding::SEVERITY_INFO : $this->mapSeverity((string) ($advisory['severity'] ?? '')),
                $title !== '' ? $title : 'Security advisory',
                $current,
                'Update the affected dependency to a patched version',
                isset($advisory['link']) ? (string) $advisory['link'] : null,
            );
            $finding->acknowledgement = $acknowledgement;
            $collection->add($finding);
        }
    }

    /**
     * @param array<string, mixed> $advisory
     */
    public static function findingId(array $advisory): string
    {
        $packageName = (string) ($advisory['packageName'] ?? '');
        $installedVersion = isset($advisory['installedVersion']) ? (string) $advisory['installedVersion'] : '';
        $reference = $advisory['cve'] ?? $advisory['advisoryId'] ?? null;
        $title = (string) ($advisory['title'] ?? '');
        if ($reference !== null && $reference !== '') {
            $title = \sprintf('%s (%s)', $title, $reference);
        }

        return 'composer-audit-' . md5($packageName . '|' . $installedVersion . '|' . (string) ($advisory['advisoryId'] ?? $title));
    }

    /**
     * @param array<string, mixed> $package
     */
    public static function abandonedFindingId(array $package): string
    {
        $packageName = (string) ($package['packageName'] ?? '');
        $installedVersion = isset($package['installedVersion']) ? (string) $package['installedVersion'] : '';

        return 'composer-audit-abandoned-' . md5($packageName . '|' . $installedVersion);
    }

    /**
     * @param list<array<string, mixed>> $abandoned
     */
    private function addAbandonedFindings(SecurityCollection $collection, array $abandoned): void
    {
        foreach ($abandoned as $package) {
            $packageName = (string) ($package['packageName'] ?? '');
            if ($packageName === '') {
                continue;
            }

            $installedVersion = isset($package['installedVersion']) ? (string) $package['installedVersion'] : '';
            $replacement = isset($package['replacement']) ? (string) $package['replacement'] : '';

            $finding = new SecurityFinding(
                self::abandonedFindingId($package),
                SecurityFinding::CATEGORY_DEPENDENCIES,
                SecurityFinding::SEVERITY_INFO,
                'Abandoned package',
                $installedVersion !== '' ? \sprintf('%s %s', $packageName, $installedVersion) : $packageName,
                $replacement !== ''
                    ? \sprintf('Replace with %s, the package no longer receives updates or security fixes', $replacement)
                    : 'The package no longer receives updates or security fixes',
            );
            $finding->acknowledgement = \is_string($package['acknowledgement'] ?? null) ? $package['acknowledgement'] : '';
            $collection->add($finding);
        }
    }

    private function mapSeverity(string $severity): string
    {
        return match (strtolower($severity)) {
            'critical' => SecurityFinding::SEVERITY_CRITICAL,
            'high' => SecurityFinding::SEVERITY_HIGH,
            'medium', 'moderate' => SecurityFinding::SEVERITY_MEDIUM,
            'low' => SecurityFinding::SEVERITY_LOW,
            default => SecurityFinding::SEVERITY_MEDIUM,
        };
    }
}
