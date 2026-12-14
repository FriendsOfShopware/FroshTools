<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\ComposerAudit;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Frosh\Tools\Components\ComposerAudit\ComposerAuditIgnoreConfig;
use Frosh\Tools\Components\ComposerAudit\ComposerAuditService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ComposerAuditService::class)]
class ComposerAuditServiceTest extends TestCase
{
    /**
     * @var list<array{\ReflectionProperty, mixed}>
     */
    private array $composerState = [];

    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        InstalledVersions::getAllRawData();
        foreach ([
            [InstalledVersions::class, 'installed'],
            [InstalledVersions::class, 'installedByVendor'],
            [ClassLoader::class, 'registeredLoaders'],
        ] as [$class, $name]) {
            $property = new \ReflectionProperty($class, $name);
            $this->composerState[] = [$property, $property->getValue()];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->composerState as [$property, $value]) {
            $property->setValue(null, $value);
        }

        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }
        $this->tempDirs = [];
    }

    #[DataProvider('sourceProvider')]
    public function testReportsSourcesOfAffectedVersions(bool $pluginFirst, string $projectVersion): void
    {
        $project = $this->dataset('shopware/production', __DIR__ . '/./', $projectVersion);
        $plugin = $this->dataset('shopsy/shopsyklaviyo6', __DIR__ . '/custom/plugins/Klaviyo', '7.10.0');
        $this->setDatasets($pluginFirst ? [$plugin, $project, $plugin] : [$project, $plugin, $project]);

        $result = $this->audit();

        static::assertSame(1, $result['packages']);
        static::assertSame(1, $result['vulnerable']);
        static::assertCount(1, $result['advisories']);
        $advisory = $result['advisories'][0];
        static::assertSame('guzzlehttp/guzzle', $advisory['packageName']);
        static::assertSame('7.10.0', $advisory['installedVersion']);
        $expectedSources = $projectVersion === '7.10.0' ? ['project', 'shopsy/shopsyklaviyo6'] : ['shopsy/shopsyklaviyo6'];
        static::assertEqualsCanonicalizing($expectedSources, $advisory['installedSources']);
    }

    public static function sourceProvider(): iterable
    {
        yield 'patched project is registered first' => [false, '7.15.3'];
        yield 'bundled plugin is registered first' => [true, '7.15.3'];
        yield 'same vulnerable version in project and plugin' => [false, '7.10.0'];
        yield 'same vulnerable version with plugin registered first' => [true, '7.10.0'];
    }

    public function testKeepsDifferentVulnerableVersionsSeparate(): void
    {
        $this->setDatasets([
            $this->dataset('shopware/production', __DIR__, '7.9.0'),
            $this->dataset('shopsy/shopsyklaviyo6', __DIR__ . '/custom/plugins/Klaviyo', '7.10.0'),
        ]);

        $result = $this->audit();

        static::assertSame(1, $result['vulnerable']);
        static::assertCount(2, $result['advisories']);
        $byVersion = array_column($result['advisories'], 'installedSources', 'installedVersion');
        static::assertSame(['project'], $byVersion['7.9.0']);
        static::assertSame(['shopsy/shopsyklaviyo6'], $byVersion['7.10.0']);
    }

    public function testUsesInstallPathForUnnamedBundledSource(): void
    {
        $path = __DIR__ . '/custom/plugins/Unnamed';
        $this->setDatasets([$this->dataset('__root__', $path, '7.10.0')]);

        static::assertSame([$path], $this->audit()['advisories'][0]['installedSources']);
    }

    public function testReportsAbandonedPackagesFromInstalledJson(): void
    {
        $root = $this->tempRoot();
        $this->writeInstalledJson($root, [
            ['name' => 'swiftmailer/swiftmailer', 'version' => 'v6.3.0', 'abandoned' => 'symfony/mailer'],
            ['name' => 'foo/bar', 'version' => '1.2.3', 'abandoned' => true],
            ['name' => 'guzzlehttp/guzzle', 'version' => '7.10.0'],
        ]);
        $this->setDatasets([$this->dataset('shopware/production', $root, '7.10.0')]);

        $abandoned = $this->audit()['abandoned'];

        static::assertCount(2, $abandoned);
        static::assertSame(['foo/bar', 'swiftmailer/swiftmailer'], array_column($abandoned, 'packageName'));
        $byName = array_column($abandoned, null, 'packageName');
        static::assertSame('v6.3.0', $byName['swiftmailer/swiftmailer']['installedVersion']);
        static::assertSame('symfony/mailer', $byName['swiftmailer/swiftmailer']['replacement']);
        static::assertNull($byName['foo/bar']['replacement']);
    }

    public function testMergesAbandonedSourcesAcrossVendorDirs(): void
    {
        $projectRoot = $this->tempRoot();
        $pluginRoot = $this->tempRoot();
        $packages = [['name' => 'foo/bar', 'version' => '1.2.3', 'abandoned' => true]];
        $this->writeInstalledJson($projectRoot, $packages);
        $this->writeInstalledJson($pluginRoot, $packages);

        $this->setDatasets([
            $this->dataset('shopware/production', $projectRoot, '7.10.0'),
            $this->dataset('shopsy/shopsyklaviyo6', $pluginRoot, '7.10.0'),
        ]);

        $abandoned = $this->audit()['abandoned'];

        static::assertCount(1, $abandoned);
        static::assertEqualsCanonicalizing(
            ['shopware/production', 'shopsy/shopsyklaviyo6'],
            $abandoned[0]['installedSources'],
        );
    }

    public function testAcknowledgesAdvisoriesIgnoredInComposerJson(): void
    {
        $root = $this->tempRoot();
        $this->writeComposerJson($root, [
            'ignore' => ['test-advisory' => 'The sandbox is not used in this project'],
        ]);
        $this->setDatasets([$this->dataset('shopware/production', __DIR__, '7.10.0')]);

        $result = $this->audit($root);

        static::assertCount(1, $result['advisories']);
        static::assertSame('The sandbox is not used in this project', $result['advisories'][0]['acknowledgement']);
        static::assertSame(
            ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_COMPOSER,
            $result['advisories'][0]['acknowledgementSource'],
        );
        static::assertSame(0, $result['vulnerable']);
    }

    public function testAcknowledgesAbandonedPackagesIgnoredInComposerJson(): void
    {
        $root = $this->tempRoot();
        $this->writeInstalledJson($root, [
            ['name' => 'foo/bar', 'version' => '1.2.3', 'abandoned' => true],
        ]);
        $this->writeComposerJson($root, [
            'ignore-abandoned' => ['foo/bar' => 'Replacement is planned'],
        ]);
        $this->setDatasets([$this->dataset('shopware/production', $root, '7.10.0')]);

        $abandoned = $this->audit($root)['abandoned'];

        static::assertCount(1, $abandoned);
        static::assertSame('Replacement is planned', $abandoned[0]['acknowledgement']);
        static::assertSame(
            ComposerAuditService::ACKNOWLEDGEMENT_SOURCE_COMPOSER,
            $abandoned[0]['acknowledgementSource'],
        );
    }

    private function tempRoot(): string
    {
        $dir = sys_get_temp_dir() . '/frosh-tools-audit-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * @param list<array<string, mixed>> $packages
     */
    private function writeInstalledJson(string $root, array $packages): void
    {
        $composerDir = $root . '/vendor/composer';
        if (!is_dir($composerDir)) {
            mkdir($composerDir, 0777, true);
        }

        file_put_contents(
            $composerDir . '/installed.json',
            \json_encode(['packages' => $packages], \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $audit
     */
    private function writeComposerJson(string $root, array $audit): void
    {
        file_put_contents(
            $root . '/composer.json',
            \json_encode(['config' => ['audit' => $audit]], \JSON_THROW_ON_ERROR),
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    }

    /**
     * @return array<string, mixed>
     */
    private function dataset(string $name, string $path, string $version): array
    {
        return [
            'root' => ['name' => $name, 'install_path' => $path],
            'versions' => [
                'guzzlehttp/guzzle' => ['pretty_version' => $version, 'version' => $version . '.0'],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $datasets
     */
    private function setDatasets(array $datasets): void
    {
        // Composer has no public API for replacing all datasets. Restore these globals in tearDown.
        $vendors = [];
        $loaders = [];
        foreach ($datasets as $index => $dataset) {
            $vendor = __DIR__ . '/vendor-' . $index;
            $vendors[$vendor] = $dataset;
            $loaders[$vendor] = new ClassLoader($vendor);
        }
        (new \ReflectionProperty(InstalledVersions::class, 'installed'))->setValue(null, []);
        (new \ReflectionProperty(InstalledVersions::class, 'installedByVendor'))->setValue(null, $vendors);
        (new \ReflectionProperty(ClassLoader::class, 'registeredLoaders'))->setValue(null, $loaders);
    }

    /**
     * @return array<string, mixed>
     */
    private function audit(?string $projectDir = null): array
    {
        $projectDir ??= __DIR__;

        $client = new MockHttpClient(new MockResponse(json_encode([
            'advisories' => [
                'guzzlehttp/guzzle' => [[
                    'advisoryId' => 'test-advisory',
                    'title' => 'Test vulnerability',
                    'affectedVersions' => '<7.15.0',
                    'severity' => 'high',
                ]],
            ],
        ], \JSON_THROW_ON_ERROR)));
        $service = new ComposerAuditService(
            $client,
            new ArrayAdapter(),
            $this->createStub(Connection::class),
            '6.7.0.0',
            $projectDir,
            new ComposerAuditIgnoreConfig($projectDir),
        );

        return $service->audit();
    }
}
