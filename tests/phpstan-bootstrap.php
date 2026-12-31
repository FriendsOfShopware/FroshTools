<?php

declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

// PHPStan cannot ignore an unknown parent class, and Shopware versions without MCP support lack this one
if (!class_exists(McpToolResponse::class)) {
    abstract class McpToolResponse
    {
    }
}
