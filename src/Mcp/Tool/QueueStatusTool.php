<?php

declare(strict_types=1);

namespace Frosh\Tools\Mcp\Tool;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Queue\QueueOverview;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(
    name: 'frosh-tools-queue-status',
    title: 'Queue Status',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Check whether the message queue is stuck and whether workers are running. Returns every transport with its number of messages, the age of the oldest waiting message and when a worker was last seen. A null value means unknown. Messages in a transport with failureTransport true have failed; use frosh-tools-queue-messages to see why.',
)]
#[McpToolGroup('frosh-tools')]
#[McpToolRequires(FroshToolsPrivileges::QUEUE_READ)]
class QueueStatusTool extends McpToolResponse
{
    public function __construct(
        private readonly QueueOverview $queueOverview,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(): McpToolResult
    {
        if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), FroshToolsPrivileges::QUEUE_READ)) {
            return $error;
        }

        return $this->successResult(array_map(static fn (array $transport) => [
            'name' => $transport['name'],
            'type' => $transport['type'],
            'size' => $transport['size'],
            'oldestMessageAgeSeconds' => $transport['oldestMessageAgeSeconds'],
            'workerLastSeenSeconds' => $transport['workerLastSeenSeconds'],
            'failureTransport' => $transport['failureTransport'],
        ], $this->queueOverview->getTransports()));
    }
}
