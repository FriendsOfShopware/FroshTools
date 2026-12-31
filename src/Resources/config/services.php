<?php

declare(strict_types=1);

use Frosh\Tools\Components\Security\Activity\ActivityCleanupTask;
use Frosh\Tools\Components\Security\Activity\ActivityHandler;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->load('Frosh\Tools\\', '../../')
        ->exclude('../../{DependencyInjection,Resources,Migration,Mcp,FroshTools.php}');

    // The MCP tools need the result helpers of Shopware 6.7.17. Their base class is missing in older versions.
    if (method_exists(McpToolResponse::class, 'successResult')) {
        $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure()
            ->load('Frosh\Tools\Mcp\Tool\\', '../../Mcp/Tool/')
            ->tag('shopware.mcp.tool');
    }

    $container->services()->set(ActivityCleanupTask::class)->tag('shopware.scheduled.task');

    $container->extension('monolog', [
        'channels' => ['system_activity'],
        'handlers' => [
            'frosh_tools_system_activity' => [
                'type' => 'service',
                'id' => ActivityHandler::class,
                'channels' => ['system_activity'],
            ],
        ],
    ]);
};
