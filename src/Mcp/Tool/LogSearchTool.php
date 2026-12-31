<?php

declare(strict_types=1);

namespace Frosh\Tools\Mcp\Tool;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Log\LogReader;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(
    name: 'frosh-tools-log-search',
    title: 'Log Search',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Read errors, exceptions and other entries from a log file of the shop, newest first. Filter by minimum level, time range and text. Stack traces belong to their entry, and long messages are truncated.',
)]
#[McpToolGroup('frosh-tools')]
#[McpToolDependsOn('frosh-tools-log-files')]
#[McpToolRequires(FroshToolsPrivileges::LOGS_READ)]
class LogSearchTool extends McpToolResponse
{
    private const MAX_LIMIT = 100;

    public function __construct(
        private readonly LogReader $logReader,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'File name exactly as returned by frosh-tools-log-files.')]
        string $file,
        #[Schema(description: 'Only entries of this level or a more severe one.', enum: LogReader::LEVELS)]
        ?string $minLevel = null,
        #[Schema(description: 'Only entries at or after this time. ISO 8601 or relative, e.g. "2026-01-31T08:00:00+00:00" or "-2 hours".')]
        ?string $since = null,
        #[Schema(description: 'Only entries at or before this time, same format as since.')]
        ?string $until = null,
        #[Schema(description: 'Only entries containing this text, case-insensitive. Not a regular expression.')]
        ?string $query = null,
        #[Schema(description: 'How many entries to return.', minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 20,
        #[Schema(description: 'How many matching entries to skip, to continue when hasMore is true.', minimum: 0)]
        int $offset = 0,
    ): McpToolResult {
        if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), FroshToolsPrivileges::LOGS_READ)) {
            return $error;
        }

        $filePath = $this->logReader->getFilePath($file);
        if ($filePath === null) {
            return $this->errorResult(\sprintf('Log file "%s" does not exist', $file), McpToolError::NOT_FOUND);
        }

        $minLevel = $minLevel === null || $minLevel === '' ? null : strtoupper($minLevel);
        if ($minLevel !== null && !\in_array($minLevel, LogReader::LEVELS, true)) {
            return $this->errorResult(\sprintf('Unknown level "%s", use one of: %s', $minLevel, implode(', ', LogReader::LEVELS)), McpToolError::INVALID_ARGUMENTS);
        }

        try {
            $sinceDate = $since === null || $since === '' ? null : new \DateTimeImmutable($since);
            $untilDate = $until === null || $until === '' ? null : new \DateTimeImmutable($until);
        } catch (\Exception $e) {
            return $this->errorResult('Invalid since or until: ' . $e->getMessage(), McpToolError::INVALID_ARGUMENTS);
        }

        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $result = $this->logReader->search($filePath, $minLevel, $sinceDate, $untilDate, $query, $limit, $offset);

        return $this->successResult($result['entries'], [
            'limit' => $limit,
            'offset' => $offset,
            'hasMore' => $result['hasMore'],
            // The file is too large to be read completely, older entries were not searched
            'scanLimitReached' => $result['scanLimitReached'],
        ]);
    }
}
