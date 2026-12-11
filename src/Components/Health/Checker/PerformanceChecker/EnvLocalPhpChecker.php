<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Recommends dumping the .env files into .env.local.php in production.
 *
 * Without .env.local.php the .env files are parsed on every request. Setups without .env or .env.dist
 * (e.g. containers using real environment variables) are not reported.
 */
class EnvLocalPhpChecker implements PerformanceCheckerInterface, CheckerInterface
{
    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
        #[Autowire(param: 'kernel.environment')]
        private readonly string $environment,
    ) {
    }

    public function collect(HealthCollection $collection): void
    {
        if ($this->environment !== 'prod') {
            return;
        }

        if (\is_file($this->projectDir . '/.env.local.php')
            || (!\is_file($this->projectDir . '/.env') && !\is_file($this->projectDir . '/.env.dist'))) {
            return;
        }

        $collection->add(
            SettingsResult::info(
                'env-local-php',
                '.env.local.php',
                'missing',
                'dumped',
            ),
        );
    }
}
