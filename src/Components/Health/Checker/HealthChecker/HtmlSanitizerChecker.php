<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class HtmlSanitizerChecker implements HealthCheckerInterface, CheckerInterface
{
    public function __construct(
        #[Autowire(param: 'shopware.html_sanitizer.enabled')]
        private readonly bool $htmlSanitizerEnabled,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        if (!$this->htmlSanitizerEnabled) {
            $collection->add(SettingsResult::error(
                'html-sanitizer',
                'HTML sanitizer is disabled which allows cross-site scripting',
                'disabled',
                'enabled',
            ));

            return;
        }

        $collection->add(SettingsResult::ok(
            'html-sanitizer',
            'HTML sanitizer is enabled',
            'enabled',
            'enabled',
        ));
    }
}
