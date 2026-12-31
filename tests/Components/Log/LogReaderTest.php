<?php

declare(strict_types=1);

namespace Frosh\Tools\Tests\Components\Log;

use Frosh\Tools\Components\Log\LogReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(LogReader::class)]
class LogReaderTest extends TestCase
{
    private const LOG = <<<'LOG'
        [2026-01-01T08:00:00.000000+00:00] app.INFO: Started [] []
        [2026-01-01T09:00:00.000000+00:00] app.ERROR: Payment failed {"exception":"[object] (RuntimeException: boom
        [stacktrace]
        #0 PaymentHandler.php(10): pay()
        "} []
        [2026-01-01T10:00:00.000000+00:00] messenger.WARNING: Retrying message [] []
        [2026-01-01T11:00:00.000000+00:00] app.CRITICAL: Database gone [] []

        LOG;

    private string $logDir;

    private LogReader $reader;

    protected function setUp(): void
    {
        $this->logDir = sys_get_temp_dir() . '/frosh-tools-log-reader-' . bin2hex(random_bytes(6));
        (new Filesystem())->dumpFile($this->logDir . '/dev.log', self::LOG);
        $this->reader = new LogReader($this->logDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->logDir);
    }

    public function testOnlyListedFilesResolveToAPath(): void
    {
        (new Filesystem())->dumpFile($this->logDir . '/sub/other.log', 'x');

        $names = array_column($this->reader->getFiles(), 'name');
        sort($names);

        static::assertSame(['dev.log', 'sub/other.log'], $names);
        static::assertSame($this->logDir . '/sub/other.log', $this->reader->getFilePath('sub/other.log'));
        static::assertNull($this->reader->getFilePath('sub/../dev.log'));
        static::assertNull($this->reader->getFilePath('../../etc/passwd'));
    }

    public function testMissingLogDirHasNoFiles(): void
    {
        static::assertSame([], (new LogReader($this->logDir . '/missing'))->getFiles());
    }

    public function testNewestEntriesComeFirstAndKeepTheirStackTrace(): void
    {
        $result = $this->search();

        static::assertSame(['CRITICAL', 'WARNING', 'ERROR', 'INFO'], array_column($result['entries'], 'level'));
        static::assertSame('messenger', $result['entries'][1]['channel']);
        static::assertSame('2026-01-01T09:00:00+00:00', $result['entries'][2]['date']);
        static::assertStringEndsWith("boom\n[stacktrace]\n#0 PaymentHandler.php(10): pay()\n\"} []", $result['entries'][2]['message']);
        static::assertFalse($result['hasMore']);
    }

    public function testFiltersByMinimumLevel(): void
    {
        static::assertSame(['CRITICAL', 'ERROR'], array_column($this->search(minLevel: 'ERROR')['entries'], 'level'));
    }

    public function testFiltersByInclusiveTimeRange(): void
    {
        $result = $this->search(since: '2026-01-01T10:00:00+01:00', until: '2026-01-01T10:00:00+00:00');

        static::assertSame(['WARNING', 'ERROR'], array_column($result['entries'], 'level'));
    }

    public function testTimeRangeFindsEntriesWrittenOutOfOrder(): void
    {
        (new Filesystem())->dumpFile($this->logDir . '/dev.log', <<<'LOG'
            [2026-01-01T10:00:00+00:00] app.ERROR: Newer [] []
            [2026-01-01T09:00:00+00:00] app.INFO: Older [] []
            LOG);

        static::assertSame(['ERROR'], array_column($this->search(since: '2026-01-01T09:30:00+00:00')['entries'], 'level'));
    }

    public function testFiltersByTextInMessageAndStackTrace(): void
    {
        static::assertSame(['CRITICAL'], array_column($this->search(query: 'database')['entries'], 'level'));
        static::assertSame(['ERROR'], array_column($this->search(query: 'paymenthandler.php')['entries'], 'level'));
    }

    public function testPagesThroughMatches(): void
    {
        $first = $this->search(limit: 2);
        $second = $this->search(limit: 2, offset: 2);

        static::assertTrue($first['hasMore']);
        static::assertSame(['ERROR', 'INFO'], array_column($second['entries'], 'level'));
        static::assertFalse($second['hasMore']);
    }

    public function testFilesWithoutLogHeadersAreReturnedLineByLine(): void
    {
        (new Filesystem())->dumpFile($this->logDir . '/plain.log', implode("\n", range(1, 1200)));

        $path = $this->logDir . '/plain.log';
        static::assertSame(['1200', '1199'], array_column($this->reader->search($path, limit: 2)['entries'], 'message'));
        static::assertSame(['1'], array_column($this->reader->search($path, offset: 1199)['entries'], 'message'));
        static::assertSame([], $this->reader->search($path, minLevel: 'DEBUG')['entries']);
        static::assertSame([], $this->reader->search($path, since: new \DateTimeImmutable('2020-01-01'))['entries']);
    }

    public function testInvalidBytesAndLongMessagesCanBeEncoded(): void
    {
        (new Filesystem())->dumpFile($this->logDir . '/dev.log', '[2026-01-01T08:00:00+00:00] app.ERROR: ' . "\xff" . str_repeat('ä', 3000));

        $message = $this->search()['entries'][0]['message'];

        static::assertStringEndsWith('ä… [truncated]', $message);
        static::assertNotFalse(json_encode($message));
    }

    public function testReportsWhenTheFileIsTooLargeToBeSearchedCompletely(): void
    {
        $result = (new LogReader($this->logDir, 2))->search($this->logDir . '/dev.log', query: 'Started');

        static::assertSame([], $result['entries']);
        static::assertTrue($result['scanLimitReached']);
    }

    /**
     * @return array{entries: list<array{date: string|null, channel: string|null, level: string|null, message: string}>, hasMore: bool, scanLimitReached: bool}
     */
    private function search(?string $minLevel = null, ?string $since = null, ?string $until = null, ?string $query = null, int $limit = 20, int $offset = 0): array
    {
        return $this->reader->search(
            $this->logDir . '/dev.log',
            $minLevel,
            $since === null ? null : new \DateTimeImmutable($since),
            $until === null ? null : new \DateTimeImmutable($until),
            $query,
            $limit,
            $offset,
        );
    }
}
