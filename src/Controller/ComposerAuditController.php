<?php

declare(strict_types=1);

namespace Frosh\Tools\Controller;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use Frosh\Tools\Components\Security\Checker\DependencyAuditChecker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route(path: '/api/_action/frosh-tools', defaults: ['_routeScope' => ['api'], '_acl' => [FroshToolsPrivileges::SECURITY_READ]])]
class ComposerAuditController extends AbstractController
{
    /**
     * @param array<string, mixed> $acknowledgedChecks
     * @param list<string> $disabledChecks
     */
    public function __construct(
        private readonly ComposerAuditService $composerAuditService,
        #[Autowire(param: 'frosh_tools.checker.acknowledged_checks')]
        private readonly array $acknowledgedChecks = [],
        #[Autowire(param: 'frosh_tools.checker.disabled_checks')]
        private readonly array $disabledChecks = [],
    ) {
    }

    #[Route(path: '/composer-audit', name: 'api.frosh.tools.composer-audit', methods: ['GET'])]
    public function audit(Request $request): JsonResponse
    {
        $forceRefresh = $request->query->getBoolean('refresh');
        $result = $this->composerAuditService->audit($forceRefresh);
        $result['advisories'] = $this->withAcknowledgements($result['advisories']);
        $result['abandoned'] = $this->withAbandonedAcknowledgements($result['abandoned']);
        $result['vulnerable'] = $this->countOpenPackages($result['advisories']);

        return new JsonResponse($result);
    }

    /**
     * @param list<mixed> $advisories
     *
     * @return list<array<string, mixed>>
     */
    private function withAcknowledgements(array $advisories): array
    {
        $annotated = [];

        foreach ($advisories as $advisory) {
            if (!\is_array($advisory)) {
                continue;
            }

            $id = DependencyAuditChecker::findingId($advisory);
            $advisory['id'] = $id;
            $advisory['disabled'] = \in_array($id, $this->disabledChecks, true);

            $reason = $this->acknowledgedChecks[$id] ?? null;
            $reason = \is_string($reason) ? trim($reason) : '';
            if ($reason !== '') {
                // The plugin configuration is more specific than composer.json and wins.
                $advisory['acknowledgement'] = $reason;
                $advisory['acknowledgementSource'] = ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_CONFIG;
            } else {
                $advisory['acknowledgement'] = \is_string($advisory['acknowledgement'] ?? null) ? $advisory['acknowledgement'] : '';
                $advisory['acknowledgementSource'] = \is_string($advisory['acknowledgementSource'] ?? null) ? $advisory['acknowledgementSource'] : null;
            }

            $annotated[] = $advisory;
        }

        return $annotated;
    }

    /**
     * @param list<mixed> $abandoned
     *
     * @return list<array<string, mixed>>
     */
    private function withAbandonedAcknowledgements(array $abandoned): array
    {
        $annotated = [];

        foreach ($abandoned as $package) {
            if (!\is_array($package)) {
                continue;
            }

            $id = DependencyAuditChecker::abandonedFindingId($package);
            $package['id'] = $id;
            $package['disabled'] = \in_array($id, $this->disabledChecks, true);

            $reason = $this->acknowledgedChecks[$id] ?? null;
            $reason = \is_string($reason) ? trim($reason) : '';
            if ($reason !== '') {
                $package['acknowledgement'] = $reason;
                $package['acknowledgementSource'] = ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_CONFIG;
            } else {
                $package['acknowledgement'] = \is_string($package['acknowledgement'] ?? null) ? $package['acknowledgement'] : '';
                $package['acknowledgementSource'] = \is_string($package['acknowledgementSource'] ?? null) ? $package['acknowledgementSource'] : null;
            }

            $annotated[] = $package;
        }

        return $annotated;
    }

    /**
     * @param list<array<string, mixed>> $advisories
     */
    private function countOpenPackages(array $advisories): int
    {
        $packages = [];
        foreach ($advisories as $advisory) {
            if (($advisory['acknowledgement'] ?? '') !== '' || ($advisory['disabled'] ?? false) === true) {
                continue;
            }

            $packages[(string) ($advisory['packageName'] ?? '')] = true;
        }

        return \count($packages);
    }
}
