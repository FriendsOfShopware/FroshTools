<?php

declare(strict_types=1);

namespace Frosh\Tools\Components\ComposerAudit;

use Composer\Semver\Semver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the accepted advisories from `config.policy` or the legacy `config.audit` in the
 * project's composer.json, so that `composer audit` and FroshTools share one list of
 * ignores instead of requiring every advisory to be acknowledged twice.
 *
 * Supported keys are `policy.advisories.{ignore,ignore-id,ignore-severity}` and
 * `policy.abandoned.ignore`, or `audit.{ignore,ignore-severity,ignore-abandoned}`. As in
 * Composer, a configured policy section replaces its `config.audit` counterpart entirely.
 *
 * Settings that turn a whole audit off (`policy: false`, `advisories: false`,
 * `audit: ignore`) accept nothing here: findings stay visible unless accepted individually.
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

    /**
     * @var list<array{pattern: string, constraint: string|null, reason: string}>
     */
    private array $ignoredPackageRules = [];

    /**
     * @var list<array{pattern: string, constraint: string|null, reason: string}>
     */
    private array $ignoredAbandonedRules = [];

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
        $packageName = \is_string($advisory['packageName'] ?? null) ? $advisory['packageName'] : '';
        $installedVersion = \is_string($advisory['installedVersion'] ?? null) ? $advisory['installedVersion'] : null;
        $reason = self::matchPackageRules($this->ignoredPackageRules, $packageName, $installedVersion);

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

    public function abandonedReason(string $packageName, ?string $installedVersion = null): ?string
    {
        $this->load();

        return $this->ignoredAbandoned[$packageName]
            ?? self::matchPackageRules($this->ignoredAbandonedRules, $packageName, $installedVersion);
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

        $config = $composer['config'] ?? null;
        if (!\is_array($config)) {
            return;
        }

        $policy = $config['policy'] ?? [];
        if ($policy === false) {
            return;
        }

        $policy = \is_array($policy) ? $policy : [];
        $audit = \is_array($config['audit'] ?? null) ? $config['audit'] : [];

        if (isset($policy['advisories'])) {
            $this->loadAdvisoriesPolicy($policy['advisories']);
        } else {
            $this->ignoredIds = self::parseIgnoreList($audit['ignore'] ?? null);
            $this->ignoredSeverities = self::parseSeverities($audit['ignore-severity'] ?? null);
        }

        if (isset($policy['abandoned'])) {
            $abandoned = \is_array($policy['abandoned']) ? $policy['abandoned'] : [];
            $this->ignoredAbandonedRules = self::parsePackageRules($abandoned['ignore'] ?? null);
        } else {
            $this->ignoredAbandoned = self::parseIgnoreList($audit['ignore-abandoned'] ?? null);
        }
    }

    private function loadAdvisoriesPolicy(mixed $advisories): void
    {
        if (!\is_array($advisories)) {
            return;
        }

        $this->ignoredPackageRules = self::parsePackageRules($advisories['ignore'] ?? null);
        $this->ignoredSeverities = self::parseSeverities($advisories['ignore-severity'] ?? null);

        // `ignore` is documented for package names, but `composer audit` also matches advisory ids listed there.
        $this->ignoredIds = self::parseIgnoreList($advisories['ignore-id'] ?? null);
        foreach ($this->ignoredPackageRules as $rule) {
            if (!str_contains($rule['pattern'], '/') && $rule['constraint'] === null) {
                $this->ignoredIds[$rule['pattern']] ??= $rule['reason'];
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function parseSeverities(mixed $config): array
    {
        return self::parseIgnoreList(
            $config,
            static fn (string $severity): string => \sprintf('%s severity is ignored in composer.json', $severity),
            self::normalizeSeverity(...),
        );
    }

    /**
     * Parses the `ignore` format of `config.policy`: package name patterns with an optional
     * version constraint, and optionally several rules per package.
     *
     * @return list<array{pattern: string, constraint: string|null, reason: string}>
     */
    private static function parsePackageRules(mixed $config): array
    {
        if (!\is_array($config)) {
            return [];
        }

        $rules = [];
        foreach ($config as $key => $value) {
            $pattern = \is_int($key) ? $value : $key;
            if (!\is_string($pattern) || trim($pattern) === '') {
                continue;
            }

            $entries = \is_array($value) && isset($value[0]) ? $value : [$value];
            foreach ($entries as $entry) {
                if (!\is_array($entry)) {
                    $entry = ['reason' => \is_int($key) ? null : $entry];
                }

                if (($entry['on-audit'] ?? true) === false) {
                    continue;
                }

                $reason = \is_string($entry['reason'] ?? null) ? trim($entry['reason']) : '';
                $rules[] = [
                    'pattern' => trim($pattern),
                    'constraint' => isset($entry['constraint']) && \is_scalar($entry['constraint']) ? (string) $entry['constraint'] : null,
                    'reason' => $reason !== '' ? $reason : self::DEFAULT_REASON,
                ];
            }
        }

        return $rules;
    }

    /**
     * @param list<array{pattern: string, constraint: string|null, reason: string}> $rules
     */
    private static function matchPackageRules(array $rules, string $packageName, ?string $installedVersion): ?string
    {
        foreach ($rules as $rule) {
            $regex = '{^' . str_replace('\\*', '.*', preg_quote($rule['pattern'])) . '$}iD';
            if (preg_match($regex, $packageName) !== 1) {
                continue;
            }

            if ($rule['constraint'] === null || self::satisfies($installedVersion, $rule['constraint'])) {
                return $rule['reason'];
            }
        }

        return null;
    }

    private static function satisfies(?string $installedVersion, string $constraint): bool
    {
        if ($installedVersion === null || $installedVersion === '') {
            return false;
        }

        try {
            return Semver::satisfies($installedVersion, $constraint);
        } catch (\UnexpectedValueException) {
            // Keep the finding open when the versions cannot be compared.
            return false;
        }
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
                if (($value['on-audit'] ?? true) === false) {
                    // Same meaning as "apply": "block" in the `config.policy` format.
                    $apply = 'block';
                }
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
