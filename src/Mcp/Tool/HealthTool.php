<?php

declare(strict_types=1);

namespace Frosh\Tools\Mcp\Tool;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\PerformanceCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

#[McpTool(
    name: 'frosh-tools-health',
    title: 'System Health',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: true),
    description: 'Check the system health of the shop: PHP, MySQL, queue lag, overdue scheduled tasks, debug mode, known vulnerabilities, and performance recommendations. Start here for "is something wrong with this shop?" or "why is the shop slow?". Returns only checks that need attention unless includeOk is true.',
)]
#[McpToolGroup('frosh-tools')]
#[McpToolRequires(FroshToolsPrivileges::READ)]
class HealthTool extends McpToolResponse
{
    /**
     * @param iterable<CheckerInterface> $healthCheckers
     * @param iterable<CheckerInterface> $performanceCheckers
     * @param list<string> $ignoredChecks
     * @param array<string, string> $acknowledgedChecks
     */
    public function __construct(
        #[AutowireIterator('frosh_tools.health_checker')]
        private readonly iterable $healthCheckers,
        #[AutowireIterator('frosh_tools.performance_checker')]
        private readonly iterable $performanceCheckers,
        private readonly McpContextProvider $contextProvider,
        #[Autowire(param: 'frosh_tools.checker.disabled_checks')]
        private readonly array $ignoredChecks = [],
        #[Autowire(param: 'frosh_tools.checker.acknowledged_checks')]
        private readonly array $acknowledgedChecks = [],
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Also return the checks that passed.')]
        bool $includeOk = false,
    ): McpToolResult {
        if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), FroshToolsPrivileges::READ)) {
            return $error;
        }

        return $this->successResult([
            'health' => $this->format(HealthCollection::fromCheckers($this->healthCheckers, $this->ignoredChecks, $this->acknowledgedChecks), $includeOk),
            'performance' => $this->format(PerformanceCollection::fromCheckers($this->performanceCheckers, $this->ignoredChecks, $this->acknowledgedChecks), $includeOk),
        ]);
    }

    /**
     * @return list<array<string, string>>
     */
    private function format(HealthCollection $collection, bool $includeOk): array
    {
        $checks = [];
        foreach ($collection as $result) {
            if ($includeOk || $result->state !== SettingsResult::GREEN) {
                $checks[] = $result->toToolData();
            }
        }

        return $checks;
    }
}
