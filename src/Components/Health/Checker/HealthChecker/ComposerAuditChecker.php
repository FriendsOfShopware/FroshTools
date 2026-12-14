<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;

class ComposerAuditChecker implements HealthCheckerInterface, CheckerInterface
{
    private const ID = 'composer-audit';
    private const SNIPPET = 'Composer security advisories';

    public function __construct(
        private readonly ComposerAuditService $composerAuditService,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        try {
            $result = $this->composerAuditService->audit();
        } catch (\Throwable $e) {
            $collection->add(
                SettingsResult::warning(
                    self::ID,
                    self::SNIPPET,
                    \sprintf('audit failed: %s', $e->getMessage()),
                    'audit reachable',
                ),
            );

            return;
        }

        if (isset($result['error']) && $result['error'] !== '') {
            $collection->add(
                SettingsResult::warning(
                    self::ID,
                    self::SNIPPET,
                    $result['error'],
                    'audit reachable',
                ),
            );

            return;
        }

        $openAdvisories = [];
        foreach ($result['advisories'] as $advisory) {
            if (\is_string($advisory['acknowledgement'] ?? null) && $advisory['acknowledgement'] !== '') {
                continue;
            }
            $openAdvisories[] = $advisory;
        }

        $advisoryCount = \count($openAdvisories);
        $total = $result['packages'];

        if ($advisoryCount === 0) {
            $acknowledged = \count($result['advisories']) - $advisoryCount;

            $collection->add(
                SettingsResult::ok(
                    self::ID,
                    self::SNIPPET,
                    $acknowledged > 0
                        ? \sprintf('no open advisories (%d acknowledged, %d packages)', $acknowledged, $total)
                        : \sprintf('no advisories (%d packages)', $total),
                ),
            );

            return;
        }

        $hasCritical = false;
        $hasHigh = false;
        $vulnerablePackages = [];
        foreach ($openAdvisories as $advisory) {
            $vulnerablePackages[(string) ($advisory['packageName'] ?? '')] = true;

            $severity = strtolower((string) ($advisory['severity'] ?? ''));
            if ($severity === 'critical') {
                $hasCritical = true;
            }
            if ($severity === 'high') {
                $hasHigh = true;
            }
        }

        $current = \sprintf('%d advisories on %d packages', $advisoryCount, \count($vulnerablePackages));
        $recommended = 'review and update affected dependencies';

        if ($hasCritical || $hasHigh) {
            $collection->add(
                SettingsResult::error(self::ID, self::SNIPPET, $current, $recommended),
            );

            return;
        }

        $collection->add(
            SettingsResult::warning(self::ID, self::SNIPPET, $current, $recommended),
        );
    }
}
