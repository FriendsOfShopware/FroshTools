<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Frosh\Tools\Components\Security\Checker\DependencyAuditChecker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class ComposerAuditChecker implements HealthCheckerInterface, CheckerInterface
{
    private const ID = 'composer-audit';
    private const SNIPPET = 'Composer security advisories';

    /**
     * @param list<string> $disabledChecks
     * @param array<string, mixed> $acknowledgedChecks
     */
    public function __construct(
        private readonly ComposerAuditService $composerAuditService,
        #[Autowire(param: 'frosh_tools.checker.disabled_checks')]
        private readonly array $disabledChecks = [],
        #[Autowire(param: 'frosh_tools.checker.acknowledged_checks')]
        private readonly array $acknowledgedChecks = [],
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
        $acknowledged = 0;
        $hidden = 0;
        foreach ($result['advisories'] as $advisory) {
            if (\in_array(DependencyAuditChecker::findingId($advisory), $this->disabledChecks, true)) {
                ++$hidden;

                continue;
            }

            if ($this->isAcknowledged($advisory)) {
                ++$acknowledged;

                continue;
            }
            $openAdvisories[] = $advisory;
        }

        $advisoryCount = \count($openAdvisories);
        $total = $result['packages'];

        if ($advisoryCount === 0) {
            $collection->add(
                SettingsResult::ok(
                    self::ID,
                    self::SNIPPET,
                    $this->allClearMessage($acknowledged, $hidden, $total),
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

    /**
     * @param array<string, mixed> $advisory
     */
    private function isAcknowledged(array $advisory): bool
    {
        $reasons = [
            $this->acknowledgedChecks[DependencyAuditChecker::findingId($advisory)] ?? null,
            $advisory['acknowledgement'] ?? null,
        ];

        foreach ($reasons as $reason) {
            if (\is_string($reason) && trim($reason) !== '') {
                return true;
            }
        }

        return false;
    }

    private function allClearMessage(int $acknowledged, int $hidden, int $packages): string
    {
        $accepted = [];
        if ($acknowledged > 0) {
            $accepted[] = \sprintf('%d acknowledged', $acknowledged);
        }
        if ($hidden > 0) {
            $accepted[] = \sprintf('%d hidden', $hidden);
        }

        if ($accepted === []) {
            return \sprintf('no advisories (%d packages)', $packages);
        }

        return \sprintf('no open advisories (%s, %d packages)', implode(', ', $accepted), $packages);
    }
}
