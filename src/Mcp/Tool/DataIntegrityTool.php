<?php

declare(strict_types=1);

namespace Frosh\Tools\Mcp\Tool;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\Checker\DataIntegrityChecker\AffectedEntitiesProviderInterface;
use Frosh\Tools\Components\Health\DataIntegrityCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

#[McpTool(
    name: 'frosh-tools-data-integrity',
    title: 'Data Integrity',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Find broken or inconsistent shop data: products, variants, categories, rules, flows, payment and shipping methods, sales channels or customers that Shopware accepts but that break the storefront, checkout or administration. Without checkId it runs all checks and returns those with findings. With checkId it lists the IDs of the records that check found.',
)]
#[McpToolGroup('frosh-tools')]
#[McpToolRequires(FroshToolsPrivileges::READ)]
class DataIntegrityTool extends McpToolResponse
{
    private const MAX_LIMIT = 100;

    /**
     * @param iterable<CheckerInterface> $dataIntegrityCheckers
     * @param list<string> $ignoredChecks
     * @param array<string, string> $acknowledgedChecks
     */
    public function __construct(
        #[AutowireIterator('frosh_tools.data_integrity_checker')]
        private readonly iterable $dataIntegrityCheckers,
        private readonly McpContextProvider $contextProvider,
        #[Autowire(param: 'frosh_tools.checker.disabled_checks')]
        private readonly array $ignoredChecks = [],
        #[Autowire(param: 'frosh_tools.checker.acknowledged_checks')]
        private readonly array $acknowledgedChecks = [],
    ) {
    }

    public function __invoke(
        #[Schema(description: 'ID of a check from a previous call, e.g. "rule-invalid", to list its affected records. Needs read permission for the affected entity.')]
        ?string $checkId = null,
        #[Schema(description: 'Affected records per page, only used with checkId.', minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 25,
        #[Schema(description: 'Page of affected records, only used with checkId.', minimum: 1)]
        int $page = 1,
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilegeResult($context, FroshToolsPrivileges::READ)) {
            return $error;
        }

        if ($checkId !== null && $checkId !== '') {
            $limit = max(1, min(self::MAX_LIMIT, $limit));

            return $this->affectedRecords($checkId, $limit, max(1, min(intdiv(\PHP_INT_MAX, $limit), $page)), $context);
        }

        $collection = DataIntegrityCollection::fromCheckers($this->dataIntegrityCheckers, $this->ignoredChecks, $this->acknowledgedChecks);

        $findings = [];
        foreach ($collection as $result) {
            if ($result->state !== SettingsResult::GREEN) {
                $findings[] = $result->toToolData();
            }
        }

        return $this->successResult($findings, ['checksRun' => $collection->count(), 'checksWithFindings' => \count($findings)]);
    }

    private function affectedRecords(string $checkId, int $limit, int $page, Context $context): McpToolResult
    {
        foreach ($this->dataIntegrityCheckers as $checker) {
            if (!$checker instanceof AffectedEntitiesProviderInterface || $checker->getId() !== $checkId || \in_array($checkId, $this->ignoredChecks, true)) {
                continue;
            }

            $entity = $checker->getAffectedEntity();
            if ($error = $this->requirePrivilegeResult($context, $entity . ':' . AclRoleDefinition::PRIVILEGE_READ)) {
                return $error;
            }

            $affected = $checker->getAffectedEntities($limit, ($page - 1) * $limit);
            if ($affected->entity !== $entity) {
                throw new \LogicException(\sprintf('Data integrity check "%s" declares entity "%s" but returned "%s"', $checkId, $entity, $affected->entity));
            }

            return $this->successResult($affected->jsonSerialize(), ['page' => $page, 'limit' => $limit]);
        }

        return $this->errorResult(\sprintf('Data integrity check "%s" does not exist or cannot list its affected records', $checkId), McpToolError::NOT_FOUND);
    }
}
