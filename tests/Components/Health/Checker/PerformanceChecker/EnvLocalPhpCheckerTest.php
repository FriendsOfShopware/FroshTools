<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Health\Checker\PerformanceChecker;

use Frosh\Tools\Components\Health\Checker\PerformanceChecker\EnvLocalPhpChecker;
use Frosh\Tools\Components\Health\HealthCollection;
use Frosh\Tools\Components\Health\SettingsResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(EnvLocalPhpChecker::class)]
class EnvLocalPhpCheckerTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/frosh-tools-env-local-php-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    #[DataProvider('envFileProvider')]
    public function testInfoWhenEnvFileIsNotDumped(string $envFile): void
    {
        touch($this->projectDir . '/' . $envFile);

        $collection = $this->collect('prod');

        static::assertCount(1, $collection);

        $result = $collection->first();
        static::assertInstanceOf(SettingsResult::class, $result);
        static::assertSame('env-local-php', $result->id);
        static::assertSame(SettingsResult::INFO, $result->state);
        static::assertSame('missing', $result->current);
        static::assertSame('dumped', $result->recommended);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function envFileProvider(): iterable
    {
        yield '.env' => ['.env'];
        yield '.env.dist' => ['.env.dist'];
    }

    public function testDoesNothingWithOnlyEnvLocal(): void
    {
        touch($this->projectDir . '/.env.local');

        static::assertCount(0, $this->collect('prod'));
    }

    public function testDoesNothingWhenEnvIsDumped(): void
    {
        touch($this->projectDir . '/.env');
        touch($this->projectDir . '/.env.local.php');

        static::assertCount(0, $this->collect('prod'));
    }

    public function testDoesNothingWithoutEnvFiles(): void
    {
        static::assertCount(0, $this->collect('prod'));
    }

    #[DataProvider('nonProdEnvironmentProvider')]
    public function testDoesNothingOutsideProduction(string $environment): void
    {
        touch($this->projectDir . '/.env');

        static::assertCount(0, $this->collect($environment));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonProdEnvironmentProvider(): iterable
    {
        yield 'dev' => ['dev'];
        yield 'test' => ['test'];
    }

    private function collect(string $environment): HealthCollection
    {
        $collection = new HealthCollection();
        (new EnvLocalPhpChecker($this->projectDir, $environment))->collect($collection);

        return $collection;
    }
}
