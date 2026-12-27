<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\Log;

use Frosh\Tools\Components\LineReader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Finder\Finder;

class LogReader
{
    /**
     * Ordered by severity, lowest first.
     */
    public const LEVELS = ['DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];

    private const ENTRY_MATCH = '/^\[(?<date>[^\]]+)\] (?<channel>\S+)\.(?<level>DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY): ?(?<message>.*)$/s';

    /**
     * Lines without a log header belong to the entry above them, e.g. a stack trace. Files that are
     * not written by Monolog have no headers at all, so the lines must not pile up without limit.
     */
    private const MAX_CONTINUATION_LINES = 500;

    private const MAX_MESSAGE_LENGTH = 2000;

    private readonly string $logDir;

    public function __construct(
        #[Autowire(param: 'kernel.logs_dir')]
        string $logDir,
        private readonly int $maxScannedLines = 200000,
    ) {
        $this->logDir = rtrim($logDir, '/') . '/';
    }

    /**
     * @return list<array{name: string, size: int, lastModified: string}> last changed first
     */
    public function getFiles(): array
    {
        if (!is_dir($this->logDir)) {
            return [];
        }

        $finder = new Finder();
        $finder
            ->in($this->logDir)
            ->files()
            ->ignoreDotFiles(true)
            ->sortByChangedTime()
            ->reverseSorting()
        ;

        $files = [];

        foreach ($finder->getIterator() as $file) {
            try {
                $files[] = [
                    'name' => $file->getRelativePathname(),
                    'size' => (int) $file->getSize(),
                    'lastModified' => (new \DateTimeImmutable('@' . $file->getMTime()))->format(\DATE_ATOM),
                ];
            } catch (\RuntimeException) {
                // Removed by the log rotation since the directory was read
            }
        }

        return $files;
    }

    /**
     * Only names returned by getFiles() resolve to a path, which prevents path traversal.
     */
    public function getFilePath(string $name): ?string
    {
        return \in_array($name, array_column($this->getFiles(), 'name'), true) ? $this->logDir . $name : null;
    }

    /**
     * Searches a log file from its end, so the newest entries come first.
     *
     * @param string|null $minLevel one of LEVELS, entries below it are skipped
     *
     * @return array{entries: list<array{date: string|null, channel: string|null, level: string|null, message: string}>, hasMore: bool, scanLimitReached: bool}
     */
    public function search(
        string $filePath,
        ?string $minLevel = null,
        ?\DateTimeInterface $since = null,
        ?\DateTimeInterface $until = null,
        ?string $query = null,
        int $limit = 20,
        int $offset = 0,
    ): array {
        $levels = $minLevel === null ? null : \array_slice(self::LEVELS, (int) array_search($minLevel, self::LEVELS, true));
        $scanLimitReached = false;
        $entries = [];
        $skipped = 0;

        foreach ($this->readEntries($filePath, $scanLimitReached) as $entry) {
            // Entries are read backwards in time, everything that follows is older
            if ($since !== null && $entry['date'] !== null && $entry['date'] < $since) {
                break;
            }

            if (($since !== null || $until !== null) && $entry['date'] === null) {
                continue;
            }

            if ($until !== null && $entry['date'] > $until) {
                continue;
            }

            if ($levels !== null && !\in_array($entry['level'], $levels, true)) {
                continue;
            }

            if ($query !== null && $query !== '' && mb_stripos($entry['message'], $query) === false) {
                continue;
            }

            if ($skipped < $offset) {
                ++$skipped;
                continue;
            }

            if (\count($entries) === $limit) {
                return ['entries' => $entries, 'hasMore' => true, 'scanLimitReached' => false];
            }

            $entries[] = [
                'date' => $entry['date']?->format(\DATE_ATOM),
                'channel' => $entry['channel'],
                'level' => $entry['level'],
                'message' => mb_strlen($entry['message']) > self::MAX_MESSAGE_LENGTH
                    ? mb_substr($entry['message'], 0, self::MAX_MESSAGE_LENGTH) . '… [truncated]'
                    : $entry['message'],
            ];
        }

        return ['entries' => $entries, 'hasMore' => false, 'scanLimitReached' => $scanLimitReached];
    }

    /**
     * @return \Generator<array{date: \DateTimeImmutable|null, channel: string|null, level: string|null, message: string}>
     */
    private function readEntries(string $filePath, bool &$scanLimitReached): \Generator
    {
        $continuation = [];
        $scannedLines = 0;

        foreach (LineReader::readLinesBackwards($filePath) as $line) {
            if (++$scannedLines > $this->maxScannedLines) {
                $scanLimitReached = true;

                break;
            }

            // Log files can contain arbitrary bytes, which cannot be encoded as JSON
            $line = mb_scrub($line, 'UTF-8');

            $entry = $this->parseHeader($line);
            if ($entry !== null) {
                if ($continuation !== []) {
                    $entry['message'] .= "\n" . implode("\n", array_reverse($continuation));
                    $continuation = [];
                }

                yield $entry;
                continue;
            }

            if (trim($line) === '') {
                continue;
            }

            $continuation[] = $line;

            if (\count($continuation) >= self::MAX_CONTINUATION_LINES) {
                yield from $this->rawEntries($continuation);
                $continuation = [];
            }
        }

        yield from $this->rawEntries($continuation);
    }

    /**
     * @return array{date: \DateTimeImmutable, channel: string, level: string, message: string}|null
     */
    private function parseHeader(string $line): ?array
    {
        if (preg_match(self::ENTRY_MATCH, $line, $matches) !== 1) {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($matches['date']);
        } catch (\Exception) {
            return null;
        }

        return [
            'date' => $date,
            'channel' => $matches['channel'],
            'level' => $matches['level'],
            'message' => $matches['message'],
        ];
    }

    /**
     * @param list<string> $lines
     *
     * @return \Generator<array{date: null, channel: null, level: null, message: string}>
     */
    private function rawEntries(array $lines): \Generator
    {
        foreach ($lines as $line) {
            yield ['date' => null, 'channel' => null, 'level' => null, 'message' => $line];
        }
    }
}
