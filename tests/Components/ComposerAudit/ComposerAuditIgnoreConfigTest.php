<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\ComposerAudit;

use Frosh\Tools\Components\ComposerAudit\ComposerAuditIgnoreConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ComposerAuditIgnoreConfig::class)]
class ComposerAuditIgnoreConfigTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($dir);
        }
        $this->tempDirs = [];
    }

    /**
     * @param array<string, mixed> $audit
     * @param array<string, mixed> $advisory
     */
    #[DataProvider('advisoryReasonProvider')]
    public function testAdvisoryReason(array $audit, array $advisory, ?string $expected): void
    {
        static::assertSame($expected, $this->config($audit)->advisoryReason($advisory));
    }

    public static function advisoryReasonProvider(): iterable
    {
        $advisory = [
            'packageName' => 'guzzlehttp/guzzle',
            'advisoryId' => 'PKSA-1',
            'cve' => 'CVE-2026-1',
            'severity' => 'high',
            'sources' => [['name' => 'GitHub', 'remoteId' => 'GHSA-1']],
        ];

        yield 'advisory id with reason' => [['ignore' => ['PKSA-1' => 'Not reachable in production']], $advisory, 'Not reachable in production'];
        yield 'cve with reason' => [['ignore' => ['CVE-2026-1' => 'Only affects the CLI']], $advisory, 'Only affects the CLI'];
        yield 'remote id with reason' => [['ignore' => ['GHSA-1' => 'Tracked upstream']], $advisory, 'Tracked upstream'];
        yield 'package name with reason' => [['ignore' => ['guzzlehttp/guzzle' => 'Internal only']], $advisory, 'Internal only'];
        yield 'list form uses default reason' => [['ignore' => ['PKSA-1']], $advisory, 'Ignored in composer.json'];
        yield 'severity list form' => [['ignore-severity' => ['high']], $advisory, 'high severity is ignored in composer.json'];
        yield 'severity map form' => [['ignore-severity' => ['high' => 'Accepted for now']], $advisory, 'Accepted for now'];
        yield 'severity is case insensitive' => [['ignore-severity' => ['HIGH' => 'Accepted']], $advisory, 'Accepted'];
        yield 'moderate matches medium severity' => [['ignore-severity' => ['moderate' => 'Accepted']], ['severity' => 'medium'] + $advisory, 'Accepted'];
        yield 'unrelated ignore' => [['ignore' => ['PKSA-OTHER']], $advisory, null];
        yield 'block-only ignore is skipped' => [['ignore' => ['PKSA-1' => ['apply' => 'block', 'reason' => 'blocked only']]], $advisory, null];
        yield 'audit-only ignore applies' => [['ignore' => ['PKSA-1' => ['apply' => 'audit', 'reason' => 'audited']]], $advisory, 'audited'];
        yield 'detailed form without reason uses default' => [['ignore' => ['PKSA-1' => ['apply' => 'all']]], $advisory, 'Ignored in composer.json'];
    }

    /**
     * @param array<string, mixed> $audit
     */
    #[DataProvider('abandonedReasonProvider')]
    public function testAbandonedReason(array $audit, ?string $expected): void
    {
        static::assertSame($expected, $this->config($audit)->abandonedReason('foo/bar'));
    }

    public static function abandonedReasonProvider(): iterable
    {
        yield 'map form with reason' => [['ignore-abandoned' => ['foo/bar' => 'Replacement planned']], 'Replacement planned'];
        yield 'list form uses default reason' => [['ignore-abandoned' => ['foo/bar']], 'Ignored in composer.json'];
        yield 'other package' => [['ignore-abandoned' => ['other/package']], null];
        yield 'none configured' => [[], null];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('policyAdvisoryReasonProvider')]
    public function testPolicyAdvisoryReason(array $config, ?string $expected): void
    {
        static::assertSame($expected, $this->rootConfig($config)->advisoryReason([
            'packageName' => 'guzzlehttp/guzzle',
            'installedVersion' => '7.4.1',
            'advisoryId' => 'PKSA-1',
            'cve' => 'CVE-2026-1',
            'severity' => 'high',
            'sources' => [['name' => 'GitHub', 'remoteId' => 'GHSA-1']],
        ]));
    }

    public static function policyAdvisoryReasonProvider(): iterable
    {
        $advisories = static fn (array $config): array => ['policy' => ['advisories' => $config]];
        $package = static fn (mixed $rule): array => $advisories(['ignore' => ['guzzlehttp/guzzle' => $rule]]);

        yield 'ignore-id with reason' => [$advisories(['ignore-id' => ['PKSA-1' => 'Not reachable']]), 'Not reachable'];
        yield 'ignore-id list form' => [$advisories(['ignore-id' => ['CVE-2026-1']]), 'Ignored in composer.json'];
        yield 'ignore-id with remote id' => [$advisories(['ignore-id' => ['GHSA-1' => 'Tracked']]), 'Tracked'];
        yield 'ignore-id without audit scope' => [$advisories(['ignore-id' => ['PKSA-1' => ['on-audit' => false]]]), null];
        yield 'ignore-id without block scope' => [$advisories(['ignore-id' => ['PKSA-1' => ['on-block' => false, 'reason' => 'Audit only']]]), 'Audit only'];
        yield 'advisory id in ignore' => [$advisories(['ignore' => ['PKSA-1' => 'Not reachable']]), 'Not reachable'];
        yield 'package with reason' => [$package('Internal only'), 'Internal only'];
        yield 'package without reason' => [$package(null), 'Ignored in composer.json'];
        yield 'package list form' => [$advisories(['ignore' => ['guzzlehttp/guzzle']]), 'Ignored in composer.json'];
        yield 'package wildcard' => [$advisories(['ignore' => ['guzzlehttp/*' => 'Trusted']]), 'Trusted'];
        yield 'package name is matched completely' => [$advisories(['ignore' => ['guzzlehttp/guzz']]), null];
        yield 'package without audit scope' => [$package(['on-audit' => false]), null];
        yield 'matching constraint' => [$package(['constraint' => '^7.0', 'reason' => 'Patched']), 'Patched'];
        yield 'other constraint' => [$package(['constraint' => '^6.0', 'reason' => 'Patched']), null];
        yield 'invalid constraint' => [$package(['constraint' => 'not a version', 'reason' => 'Patched']), null];
        yield 'several rules' => [$package([['constraint' => '^6.0', 'reason' => 'six'], ['constraint' => '^7.0', 'reason' => 'seven']]), 'seven'];
        yield 'severity list form' => [$advisories(['ignore-severity' => ['high']]), 'high severity is ignored in composer.json'];
        yield 'severity without audit scope' => [$advisories(['ignore-severity' => ['high' => ['on-audit' => false]]]), null];

        $audit = ['audit' => ['ignore' => ['PKSA-1' => 'Legacy']]];
        yield 'advisories policy replaces audit' => [$audit + $advisories(['block' => true]), null];
        yield 'disabled advisories policy accepts nothing' => [$audit + ['policy' => ['advisories' => false]], null];
        yield 'disabled policy accepts nothing' => [$audit + ['policy' => false], null];
        yield 'other policy section keeps audit' => [$audit + ['policy' => ['abandoned' => ['block' => true]]], 'Legacy'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('policyAbandonedReasonProvider')]
    public function testPolicyAbandonedReason(array $config, ?string $expected): void
    {
        static::assertSame($expected, $this->rootConfig($config)->abandonedReason('foo/bar', '1.2.0'));
    }

    public static function policyAbandonedReasonProvider(): iterable
    {
        $abandoned = static fn (array $ignore): array => ['policy' => ['abandoned' => ['ignore' => $ignore]]];

        yield 'package with reason' => [$abandoned(['foo/bar' => 'Replacement planned']), 'Replacement planned'];
        yield 'wildcard' => [$abandoned(['foo/*' => 'Replacement planned']), 'Replacement planned'];
        yield 'matching constraint' => [$abandoned(['foo/bar' => ['constraint' => '^1.0']]), 'Ignored in composer.json'];
        yield 'other constraint' => [$abandoned(['foo/bar' => ['constraint' => '^2.0']]), null];
        yield 'without audit scope' => [$abandoned(['foo/bar' => ['on-audit' => false]]), null];

        $audit = ['audit' => ['ignore-abandoned' => ['foo/bar' => 'Legacy']]];
        yield 'abandoned policy replaces audit' => [$audit + $abandoned([]), null];
        yield 'other policy section keeps audit' => [$audit + ['policy' => ['advisories' => ['block' => true]]], 'Legacy'];
    }

    public function testMissingComposerJsonIgnoresNothing(): void
    {
        $config = new ComposerAuditIgnoreConfig($this->tempDir());

        static::assertNull($config->advisoryReason(['advisoryId' => 'PKSA-1']));
        static::assertNull($config->abandonedReason('foo/bar'));
    }

    public function testInvalidComposerJsonIgnoresNothing(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', '{not json');

        $config = new ComposerAuditIgnoreConfig($dir);

        static::assertNull($config->advisoryReason(['advisoryId' => 'PKSA-1']));
    }

    /**
     * @param array<string, mixed> $audit
     */
    private function config(array $audit): ComposerAuditIgnoreConfig
    {
        return $this->rootConfig(['audit' => $audit]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function rootConfig(array $config): ComposerAuditIgnoreConfig
    {
        $dir = $this->tempDir();
        file_put_contents(
            $dir . '/composer.json',
            \json_encode(['config' => $config], \JSON_THROW_ON_ERROR),
        );

        return new ComposerAuditIgnoreConfig($dir);
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/frosh-tools-audit-config-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }
}
