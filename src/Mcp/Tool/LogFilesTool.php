<?php

declare(strict_types=1);

namespace Frosh\Tools\Mcp\Tool;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Log\LogReader;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(
    name: 'frosh-tools-log-files',
    title: 'Log Files',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'List the log files of the shop (var/log) with size in bytes and last change, last changed first. Gives the file names that frosh-tools-log-search needs.',
)]
#[McpToolGroup('frosh-tools')]
#[McpToolRequires(FroshToolsPrivileges::LOGS_READ)]
class LogFilesTool extends McpToolResponse
{
    public function __construct(
        private readonly LogReader $logReader,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(): McpToolResult
    {
        if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), FroshToolsPrivileges::LOGS_READ)) {
            return $error;
        }

        return $this->successResult($this->logReader->getFiles());
    }
}
