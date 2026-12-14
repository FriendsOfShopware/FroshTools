<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\ComposerAudit;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the accepted advisories from `config.audit` in the project's composer.json, so
 * that `composer audit` and FroshTools share one list of ignores instead of requiring
 * every advisory to be acknowledged twice.
 *
 * Supported keys are `ignore` (advisory ids, CVEs, remote ids or package names),
 * `ignore-severity` and `ignore-abandoned`. Each accepts the list form or the
 * id => reason map form that Composer uses.
 */
class ComposerAuditIgnoreConfig
{
    private const DEFAULT_REASON = 'Ignored in composer.json';

    /**
     * @var array<string, string>
     */
    private array $ignoredIds = [];

    /**
     * @var array<string, string>
     */
    private array $ignoredSeverities = [];

    /**
     * @var array<string, string>
     */
    private array $ignoredAbandoned = [];

    private bool $loaded = false;

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @param array<string, mixed> $advisory
     */
    public function advisoryReason(array $advisory): ?string
    {
        $this->load();

        // Same precedence as Composer: package name, advisory id, severity, CVE and
        // finally the repository-specific remote id. The last matching rule wins.
        $reason = null;

        $packageName = \is_string($advisory['packageName'] ?? null) ? $advisory['packageName'] : '';
        if ($packageName !== '' && isset($this->ignoredIds[$packageName])) {
            $reason = $this->ignoredIds[$packageName];
        }

        $advisoryId = \is_string($advisory['advisoryId'] ?? null) ? $advisory['advisoryId'] : '';
        if ($advisoryId !== '' && isset($this->ignoredIds[$advisoryId])) {
            $reason = $this->ignoredIds[$advisoryId];
        }

        $severity = self::normalizeSeverity(\is_string($advisory['severity'] ?? null) ? $advisory['severity'] : '');
        if ($severity !== '' && isset($this->ignoredSeverities[$severity])) {
            $reason = $this->ignoredSeverities[$severity];
        }

        $cve = \is_string($advisory['cve'] ?? null) ? $advisory['cve'] : '';
        if ($cve !== '' && isset($this->ignoredIds[$cve])) {
            $reason = $this->ignoredIds[$cve];
        }

        foreach ($advisory['sources'] ?? [] as $source) {
            $remoteId = \is_array($source) && \is_string($source['remoteId'] ?? null) ? $source['remoteId'] : '';
            if ($remoteId !== '' && isset($this->ignoredIds[$remoteId])) {
                $reason = $this->ignoredIds[$remoteId];
                break;
            }
        }

        return $reason;
    }

    public function abandonedReason(string $packageName): ?string
    {
        $this->load();

        return $this->ignoredAbandoned[$packageName] ?? null;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;

        $path = $this->projectDir . '/composer.json';
        if (!is_file($path)) {
            return;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return;
        }

        try {
            $composer = \json_decode($contents, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }

        if (!\is_array($composer)) {
            return;
        }

        $audit = $composer['config']['audit'] ?? null;
        if (!\is_array($audit)) {
            return;
        }

        $this->ignoredIds = self::parseIgnoreList($audit['ignore'] ?? null);
        $this->ignoredSeverities = self::parseIgnoreList(
            $audit['ignore-severity'] ?? null,
            static fn (string $severity): string => \sprintf('%s severity is ignored in composer.json', $severity),
            self::normalizeSeverity(...),
        );
        $this->ignoredAbandoned = self::parseIgnoreList($audit['ignore-abandoned'] ?? null);
    }

    /**
     * @param callable(string): string $defaultReason
     * @param (callable(string): string)|null $normalizeKey
     *
     * @return array<string, string>
     */
    private static function parseIgnoreList(mixed $config, ?callable $defaultReason = null, ?callable $normalizeKey = null): array
    {
        if (!\is_array($config)) {
            return [];
        }

        $ignore = [];
        foreach ($config as $key => $value) {
            $apply = 'all';
            if (\is_array($value)) {
                // Detailed form: {"ID": {"apply": "audit|block|all", "reason": "..."}}
                $applyValue = $value['apply'] ?? 'all';
                $apply = \is_string($applyValue) ? $applyValue : 'all';
                $reason = $value['reason'] ?? null;
                $value = \is_string($reason) ? $reason : null;
            }

            if ($apply !== 'audit' && $apply !== 'all') {
                continue;
            }

            if (\is_int($key)) {
                if (!\is_string($value) || $value === '') {
                    continue;
                }
                $identifier = $value;
                $reason = '';
            } else {
                $identifier = $key;
                $reason = \is_string($value) ? trim($value) : '';
            }

            $identifier = trim($identifier);
            if ($identifier === '') {
                continue;
            }
            if ($normalizeKey !== null) {
                $identifier = $normalizeKey($identifier);
            }

            $ignore[$identifier] = $reason !== '' ? $reason : ($defaultReason !== null ? $defaultReason($identifier) : self::DEFAULT_REASON);
        }

        return $ignore;
    }

    private static function normalizeSeverity(string $severity): string
    {
        $severity = strtolower(trim($severity));

        return $severity === 'moderate' ? 'medium' : $severity;
    }
}
