<?php

declare(strict_types=1);

namespace Frosh\Tools\Mcp\Tool;

use Frosh\Tools\Acl\FroshToolsPrivileges;
use Frosh\Tools\Components\Queue\QueueMessage;
use Frosh\Tools\Components\Queue\QueueRegistry;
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
    name: 'frosh-tools-queue-messages',
    title: 'Queue Messages',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'See why queue messages failed or what is waiting in a queue: message class, error message, retry count and original transport. The messages stay in the queue. Their content is not returned, because it can contain personal data.',
)]
#[McpToolGroup('frosh-tools')]
#[McpToolDependsOn('frosh-tools-queue-status')]
#[McpToolRequires(FroshToolsPrivileges::QUEUE_READ)]
class QueueMessagesTool extends McpToolResponse
{
    private const MAX_LIMIT = 100;

    private const MAX_ERROR_LENGTH = 1000;

    public function __construct(
        private readonly QueueRegistry $queueRegistry,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        #[Schema(description: 'Transport name as returned by frosh-tools-queue-status, e.g. "failed".')]
        string $transport,
        #[Schema(description: 'How many messages to return.', minimum: 1, maximum: self::MAX_LIMIT)]
        int $limit = 20,
    ): McpToolResult {
        if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), FroshToolsPrivileges::QUEUE_READ)) {
            return $error;
        }

        if (!$this->queueRegistry->has($transport)) {
            return $this->errorResult(
                \sprintf('Unknown transport "%s"', $transport),
                McpToolError::NOT_FOUND,
                ['transports' => $this->queueRegistry->getNames()],
            );
        }

        $adapter = $this->queueRegistry->get($transport);

        // Requeuing changes the order of the messages, which a read-only tool must not do
        if (!$adapter->isBrowsable() || $adapter->requeuesOnBrowse()) {
            return $this->errorResult(\sprintf('The messages of transport "%s" cannot be read without changing the queue', $transport));
        }

        $limit = max(1, min(self::MAX_LIMIT, $limit));

        try {
            $messages = $adapter->getMessages($limit);
        } catch (\Throwable $e) {
            return $this->errorResult(\sprintf('The messages of transport "%s" could not be read: %s', $transport, $e->getMessage()));
        }

        return $this->successResult(
            array_map($this->formatMessage(...), array_values($messages)),
            ['total' => $adapter->getMessageCount(), 'limit' => $limit],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formatMessage(QueueMessage $message): array
    {
        return [
            'id' => $message->id,
            'messageClass' => $message->messageClass,
            'errorMessage' => $message->errorMessage === null ? null : mb_substr(mb_scrub($message->errorMessage, 'UTF-8'), 0, self::MAX_ERROR_LENGTH),
            'retryCount' => $message->retryCount,
            'originalTransport' => $message->originalTransport,
            'timestamp' => $message->timestamp,
        ];
    }
}
