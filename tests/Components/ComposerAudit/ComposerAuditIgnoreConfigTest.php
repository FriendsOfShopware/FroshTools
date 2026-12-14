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
        $dir = $this->tempDir();
        file_put_contents(
            $dir . '/composer.json',
            \json_encode(['config' => ['audit' => $audit]], \JSON_THROW_ON_ERROR),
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
