import template from './template.twig';
import './style.scss';

const { Component } = Shopware;

// Composer dependency advisories, grouped by package. Owns its own fetch because
// the package-grouped detail is richer than the flattened findings on Overview.
Component.register('frosh-tools-security-dependencies', {
    template,
    inject: ['froshToolsService'],

    data() {
        return {
            isLoading: true,
            copiedCommand: null,
            result: {
                packages: 0,
                vulnerable: 0,
                advisories: [],
                abandoned: [],
                error: null,
                cachedAt: null,
            },
        };
    },

    created() {
        this.load();
    },

    computed: {
        hasError() {
            return Boolean(this.result.error);
        },
        hasAdvisories() {
            return (
                Array.isArray(this.result.advisories) &&
                this.result.advisories.length > 0
            );
        },
        abandoned() {
            return Array.isArray(this.result.abandoned)
                ? this.result.abandoned
                : [];
        },
        hasAbandoned() {
            return this.abandoned.length > 0;
        },
        openAbandoned() {
            return this.abandoned.filter((pkg) => !this.isAccepted(pkg));
        },
        hasOpenAbandoned() {
            return this.openAbandoned.length > 0;
        },
        openAdvisories() {
            return (this.result.advisories || []).filter(
                (advisory) => !this.isAccepted(advisory)
            );
        },
        hasOpenAdvisories() {
            return this.openAdvisories.length > 0;
        },
        acknowledgedOnly() {
            return (
                (this.hasAdvisories || this.hasAbandoned) &&
                !this.hasOpenAdvisories &&
                !this.hasOpenAbandoned
            );
        },
        openPackageCount() {
            return new Set(
                this.openAdvisories.map((advisory) => advisory.packageName)
            ).size;
        },
        groupedAdvisories() {
            const groups = {};
            for (const advisory of this.result.advisories || []) {
                // The same package can be installed at different versions across vendor
                // dirs (project root vs. a plugin's bundled copy), so group by both.
                const key = `${advisory.packageName}@${advisory.installedVersion || ''}`;
                if (!groups[key]) {
                    groups[key] = {
                        packageName: advisory.packageName,
                        installedVersion: advisory.installedVersion,
                        sources: advisory.installedSources || [],
                        advisories: [],
                    };
                }
                groups[key].advisories.push(advisory);
            }
            return Object.values(groups);
        },

        affectedPackages() {
            // Unique, sorted list of packages that still have an open advisory.
            return [
                ...new Set(
                    this.groupedAdvisories
                        .filter((group) =>
                            group.advisories.some(
                                (advisory) => !this.isAccepted(advisory)
                            )
                        )
                        .map((group) => group.packageName)
                ),
            ].sort();
        },

        // Update only the affected packages explicitly. `--with-dependencies` is
        // still required so Composer may also bump their dependencies when a
        // patched version needs it — but unrelated packages stay untouched.
        updateCommand() {
            const pkgs = this.affectedPackages;
            if (pkgs.length === 0) {
                return 'composer update --with-dependencies';
            }
            return `composer update ${pkgs.join(' ')} --with-dependencies`;
        },
    },

    methods: {
        // Acknowledged (composer.json / acknowledged_checks) or hidden via
        // disabled_checks both no longer count as an open problem.
        isAccepted(item) {
            return Boolean(item.acknowledgement) || item.disabled === true;
        },

        acceptedReason(item) {
            if (item.acknowledgement) {
                return item.acknowledgement;
            }
            if (item.disabled === true) {
                return this.$t('frosh-tools.tabs.composerAudit.disabledReason');
            }
            return null;
        },

        async load(forceRefresh = false) {
            this.isLoading = true;
            try {
                const data =
                    await this.froshToolsService.getComposerAudit(forceRefresh);
                this.result = {
                    packages: data.packages || 0,
                    vulnerable: data.vulnerable || 0,
                    advisories: data.advisories || [],
                    abandoned: data.abandoned || [],
                    error: data.error || null,
                    cachedAt: data.cachedAt || null,
                };
            } catch (e) {
                this.result = {
                    packages: 0,
                    vulnerable: 0,
                    advisories: [],
                    abandoned: [],
                    error: e?.message || 'Unknown error',
                    cachedAt: null,
                };
            } finally {
                this.isLoading = false;
            }
        },

        async refresh() {
            await this.load(true);
        },

        cachedAtLabel() {
            if (!this.result.cachedAt) {
                return null;
            }
            try {
                return new Date(this.result.cachedAt * 1000).toLocaleString();
            } catch {
                return null;
            }
        },

        advisoryVariant(advisory) {
            if (advisory.disabled === true) {
                return 'muted';
            }
            if (advisory.acknowledgement) {
                return 'info';
            }

            return this.severityVariant(advisory.severity);
        },

        advisoryLabel(advisory) {
            if (advisory.disabled === true) {
                return this.$t('frosh-tools.tabs.composerAudit.disabledLabel');
            }
            if (advisory.acknowledgement) {
                return this.$t('frosh-tools.info');
            }

            return this.severityLabel(advisory.severity);
        },

        severityVariant(severity) {
            switch ((severity || '').toLowerCase()) {
                case 'critical':
                case 'high':
                    return 'danger';
                case 'medium':
                case 'moderate':
                    return 'warning';
                case 'low':
                    return 'info';
                default:
                    return 'muted';
            }
        },

        severityLabel(severity) {
            if (!severity) {
                return this.$t(
                    'frosh-tools.tabs.composerAudit.severityUnknown'
                );
            }
            return severity.charAt(0).toUpperCase() + severity.slice(1);
        },

        sourceLabel(source) {
            if (source === 'project') {
                return this.$t('frosh-tools.tabs.composerAudit.sourceProject');
            }
            return this.$t('frosh-tools.tabs.composerAudit.sourceBundled', {
                source,
            });
        },

        openUrl(url) {
            if (!url) return;
            window.open(url, '_blank', 'noopener');
        },

        async copyCommand(command) {
            try {
                await navigator.clipboard.writeText(command);
                this.copiedCommand = command;
                setTimeout(() => {
                    if (this.copiedCommand === command) {
                        this.copiedCommand = null;
                    }
                }, 2000);
            } catch {
                this.createNotificationError({
                    message: command,
                });
            }
        },
    },
});
