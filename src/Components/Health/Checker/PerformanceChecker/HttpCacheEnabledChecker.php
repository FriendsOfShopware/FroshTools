<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class HttpCacheEnabledChecker implements PerformanceCheckerInterface, CheckerInterface
{
    public function __construct(
        #[Autowire(param: 'shopware.http.cache.enabled')]
        private readonly bool $httpCacheEnabled,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        if ($this->httpCacheEnabled) {
            return;
        }

        $collection->add(
            SettingsResult::warning(
                'http-cache',
                'HTTP cache',
                'disabled',
                'enabled',
            ),
        );
    }
}
