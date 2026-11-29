<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Health\Checker\HealthChecker;

use Frosh\Tools\Components\Health\Checker\CheckerInterface;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use Frosh\Tools\FroshTools;

class PhpChecker implements HealthCheckerInterface, CheckerInterface
{
    /**
     * Lowest PHP branch that ships driver-specific PDO parsers, see \Frosh\Tools\Components\Security\Checker\PdoParserChecker.
     * Branches below it are reported as below the minimum so the System status tab and the
     * Security Center recommend the same version.
     */
    public const ABSOLUTE_MIN_PHP_VERSION = '8.4.27';

    /**
     * Minimum patch version per supported PHP minor version
     */
    private const MIN_PHP_VERSIONS = [
        '8.4' => '8.4.27',
        '8.5' => '8.5.12',
    ];

    public function collect(HealthCollection $collection): void
    {
        $this->checkPhp($collection);
        $this->checkMaxExecutionTime($collection);
        $this->checkMemoryLimit($collection);
        $this->checkOpCacheActive($collection);
        $this->checkPcreJitActive($collection);
    }

    /**
     * Minimum secure patch version for the given PHP branch. Branches older than the one that
     * ships driver-specific PDO parsers fall back to the absolute minimum.
     */
    public static function getMinimumVersion(string $phpBranch): string
    {
        return self::MIN_PHP_VERSIONS[$phpBranch] ?? self::ABSOLUTE_MIN_PHP_VERSION;
    }

    private function checkPhp(HealthCollection $collection): void
    {
        $minPhpVersion = self::getMinimumVersion(\PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION);
        $currentPhpVersion = \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION . '.' . \PHP_RELEASE_VERSION;

        $result = version_compare($currentPhpVersion, $minPhpVersion, '<')
            ? SettingsResult::error(...)
            : SettingsResult::ok(...);

        $collection->add($result('php-version', 'PHP Version', \PHP_VERSION, 'min ' . $minPhpVersion));
    }

    private function checkMaxExecutionTime(HealthCollection $collection): void
    {
        $minMaxExecutionTime = 30;
        $currentMaxExecutionTime = (int) \ini_get('max_execution_time');
        if ($currentMaxExecutionTime !== 0 && $currentMaxExecutionTime < $minMaxExecutionTime) {
            $collection->add(
                SettingsResult::error(
                    'php-max-execution',
                    'Max-Execution-Time',
                    (string) $currentMaxExecutionTime,
                    'min ' . $minMaxExecutionTime,
                ),
            );

            return;
        }

        $collection->add(SettingsResult::ok(
            'php-max-execution',
            'Max-Execution-Time',
            (string) $currentMaxExecutionTime,
            'min ' . $minMaxExecutionTime,
        ));
    }

    private function checkMemoryLimit(HealthCollection $collection): void
    {
        $minMemoryLimit = $this->parseQuantity('512m');
        $currentMemoryLimit = \ini_get('memory_limit');

        $currentMemoryLimit = $this->parseQuantity($currentMemoryLimit);
        if ($currentMemoryLimit < $minMemoryLimit) {
            $collection->add(
                SettingsResult::error(
                    'php-memory-limit',
                    'Memory-Limit',
                    FroshTools::formatSize($currentMemoryLimit),
                    'min ' . FroshTools::formatSize($minMemoryLimit),
                ),
            );

            return;
        }

        $collection->add(SettingsResult::ok(
            'php-memory-limit',
            'Memory-Limit',
            FroshTools::formatSize($currentMemoryLimit),
            'min ' . FroshTools::formatSize($minMemoryLimit),
        ));
    }

    private function checkOpCacheActive(HealthCollection $collection): void
    {
        $snippet = 'Zend Opcache';

        if (\extension_loaded('Zend OPcache') && \ini_get('opcache.enable')) {
            $collection->add(SettingsResult::ok('zend-opcache', $snippet, 'active', 'active'));

            return;
        }

        $collection->add(SettingsResult::warning('zend-opcache', $snippet, 'not active', 'active'));
    }

    private function checkPcreJitActive(HealthCollection $collection): void
    {
        $snippet = 'PCRE-Jit';

        if (\ini_get('pcre.jit')) {
            $collection->add(SettingsResult::ok('pcre-jit', $snippet, 'active', 'active'));

            return;
        }

        $collection->add(SettingsResult::warning('pcre-jit', $snippet, 'not active', 'active'));
    }

    private function parseQuantity(string $val): float
    {
        // TODO: remove condition and own calculation when min php version is 8.2
        if (\function_exists('ini_parse_quantity')) {
            return (float) \ini_parse_quantity($val);
        }

        $val = mb_strtolower(trim($val));
        $last = mb_substr($val, -1);

        $val = (float) $val;
        switch ($last) {
            /* @noinspection PhpMissingBreakStatementInspection */
            case 'g':
                $val *= 1024;
                /* @noinspection PhpMissingBreakStatementInspection */
                // no break
            case 'm':
                $val *= 1024;
                // no break
            case 'k':
                $val *= 1024;
        }

        return $val;
    }
}
