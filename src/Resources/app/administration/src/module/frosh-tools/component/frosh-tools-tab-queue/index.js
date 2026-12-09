import template from './template.twig';
import './style.scss';
import { PRIVILEGE } from '../../acl/privileges.js';

const { Component, Mixin } = Shopware;

Component.register('frosh-tools-tab-queue', {
    template,
    inject: {
        repositoryFactory: { from: 'repositoryFactory' },
        froshToolsService: { from: 'froshToolsService' },
        acl: { from: 'acl' },
        froshToolsSearch: { default: null },
    },
    mixins: [
        Mixin.getByName('notification'),
        Mixin.getByName('frosh-sortable-table'),
    ],

    data() {
        return {
            transports: [],
            showResetModal: false,
            purgeTransportCandidate: null,
            isLoading: true,
            loadError: null,
            browseTransport: null,
            browseLimit: 10,
            browseLoading: false,
            browseMessages: null,
            browseError: null,
            expandedMessages: {},
            messageActionsBusy: false,
            showRetryAllModal: false,
        };
    },

    created() {
        this.createdComponent();
    },

    computed: {
        searchTerm() {
            return this.froshToolsSearch?.searchTerm ?? '';
        },

        visibleTransports() {
            return this.filterRows(this.transports, this.searchTerm, [
                'name',
                'type',
            ]);
        },

        canUpdate() {
            return this.acl.can(PRIVILEGE.QUEUE_UPDATE);
        },

        canRetryAll() {
            // Retry all consumes the transport, so unlike single retries it does not
            // depend on the transport listing messages.
            return (
                this.canUpdate &&
                this.browseTransport?.failureTransport === true
            );
        },

        isBrowseTransportEmpty() {
            // Fetched messages are newer than the transport size, which only
            // refreshes after message actions.
            if (Array.isArray(this.browseMessages)) {
                return this.browseMessages.length === 0;
            }

            return this.browseTransport?.size === 0;
        },
    },

    methods: {
        async refresh() {
            await this.createdComponent();
        },
        async createdComponent() {
            this.isLoading = true;
            this.loadError = null;

            try {
                this.transports =
                    await this.froshToolsService.getQueueTransports();
            } catch (error) {
                this.transports = [];
                this.loadError = error?.response?.data?.error ?? error.message;
                this.createNotificationError({ message: this.loadError });
            } finally {
                this.isLoading = false;
            }
        },
        async resetQueue() {
            this.isLoading = true;

            try {
                await this.froshToolsService.resetQueue();
                this.showResetModal = false;
                this.createNotificationSuccess({
                    message: this.$t('frosh-tools.tabs.queue.reset.success'),
                });
            } catch (error) {
                this.createNotificationError({
                    message: error?.response?.data?.error ?? error.message,
                });
            }

            await this.createdComponent();
        },
        openBrowseModal(transport) {
            if (!transport.browsable) {
                return;
            }

            this.browseTransport = transport;
            this.browseMessages = null;
            this.browseError = null;
            this.expandedMessages = {};
            this.fetchMessages();
        },
        closeBrowseModal() {
            this.browseTransport = null;
            this.browseMessages = null;
            this.browseError = null;
        },
        async fetchMessages() {
            if (!this.browseTransport) {
                return;
            }

            this.browseLoading = true;
            this.browseError = null;
            this.expandedMessages = {};

            try {
                const limit = Math.min(
                    100,
                    Math.max(1, Number(this.browseLimit) || 10)
                );
                this.browseLimit = limit;
                const result = await this.froshToolsService.getQueueMessages(
                    this.browseTransport.name,
                    limit
                );
                this.browseMessages = result.messages;
            } catch (error) {
                this.browseMessages = null;
                this.browseError =
                    error?.response?.data?.error ?? error.message;
            } finally {
                this.browseLoading = false;
            }
        },
        toggleMessage(index) {
            this.expandedMessages = {
                ...this.expandedMessages,
                [index]: !this.expandedMessages[index],
            };
        },
        async retryMessage(message) {
            this.messageActionsBusy = true;
            try {
                await this.froshToolsService.retryQueueMessage(
                    this.browseTransport.name,
                    message.id
                );
                this.createNotificationSuccess({
                    message: this.$t(
                        'frosh-tools.tabs.queue.browse.retrySuccess',
                        {
                            transport: message.originalTransport,
                        }
                    ),
                });
                await this.afterMessageAction();
            } catch (error) {
                this.createNotificationError({
                    message: error?.response?.data?.error ?? error.message,
                });
            } finally {
                this.messageActionsBusy = false;
            }
        },
        async deleteMessage(message) {
            this.messageActionsBusy = true;
            try {
                await this.froshToolsService.deleteQueueMessage(
                    this.browseTransport.name,
                    message.id
                );
                this.createNotificationSuccess({
                    message: this.$t(
                        'frosh-tools.tabs.queue.browse.deleteSuccess'
                    ),
                });
                await this.afterMessageAction();
            } catch (error) {
                this.createNotificationError({
                    message: error?.response?.data?.error ?? error.message,
                });
            } finally {
                this.messageActionsBusy = false;
            }
        },
        async retryAllMessages() {
            this.showRetryAllModal = false;
            this.messageActionsBusy = true;
            const transportName = this.browseTransport.name;
            try {
                // One request handles a limited number of messages. Ask again while
                // messages remain and the previous request still made progress. A
                // failed message does not stop the run; the first error is shown at
                // the end.
                let retried = 0;
                let firstError = null;
                let result;
                do {
                    result =
                        await this.froshToolsService.retryAllQueueMessages(
                            transportName
                        );
                    retried += result.retried;
                    firstError ??= result.error;
                } while (!result.complete && result.retried > 0);

                if (retried > 0 || !firstError) {
                    const notify = result.complete
                        ? this.createNotificationSuccess
                        : this.createNotificationInfo;
                    notify({
                        message: this.$t(
                            result.complete
                                ? 'frosh-tools.tabs.queue.browse.retryAllSuccess'
                                : 'frosh-tools.tabs.queue.browse.retryAllIncomplete',
                            { count: retried }
                        ),
                    });
                }

                if (firstError) {
                    this.createNotificationError({ message: firstError });
                }
            } catch (error) {
                this.createNotificationError({
                    message: error?.response?.data?.error ?? error.message,
                });
            } finally {
                this.messageActionsBusy = false;
            }
            // Refresh also after errors: retryAll may have moved part of the messages.
            await this.afterMessageAction();
        },
        async afterMessageAction() {
            await Promise.all([this.fetchMessages(), this.refreshTransports()]);
        },
        async refreshTransports() {
            try {
                this.transports =
                    await this.froshToolsService.getQueueTransports();
            } catch {
                // Keep showing the previous transport list on refresh errors.
                return;
            }
            if (this.browseTransport) {
                this.browseTransport =
                    this.transports.find(
                        (transport) =>
                            transport.name === this.browseTransport.name
                    ) ?? this.browseTransport;
            }
        },
        askPurgeTransport(transport) {
            this.purgeTransportCandidate = transport;
        },
        async purgeTransport() {
            const transport = this.purgeTransportCandidate;
            this.purgeTransportCandidate = null;
            this.isLoading = true;
            try {
                await this.froshToolsService.purgeQueueTransport(
                    transport.name
                );
                this.createNotificationSuccess({
                    message: this.$t(
                        'frosh-tools.tabs.queue.transports.purgeSuccess',
                        {
                            name: transport.name,
                        }
                    ),
                });
            } catch (error) {
                this.createNotificationError({
                    message: error?.response?.data?.error ?? error.message,
                });
            }
            await this.createdComponent();
        },
        formatAge(seconds) {
            if (seconds === null || seconds === undefined) {
                return '–';
            }
            if (seconds < 60) {
                return `${seconds}s`;
            }
            if (seconds < 3600) {
                return `${Math.floor(seconds / 60)}m`;
            }
            if (seconds < 86400) {
                return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m`;
            }
            return `${Math.floor(seconds / 86400)}d ${Math.floor((seconds % 86400) / 3600)}h`;
        },
        workerState(transport) {
            if (
                transport.workerLastSeenSeconds === null ||
                transport.workerLastSeenSeconds === undefined
            ) {
                return 'unknown';
            }
            return transport.workerLastSeenSeconds <= 120 ? 'active' : 'stale';
        },
        formatTimestamp(value) {
            const date = value ? new Date(value) : null;
            if (!date || Number.isNaN(date.getTime())) {
                return '';
            }

            return date.toLocaleString(this.$i18n.locale, {
                dateStyle: 'medium',
                timeStyle: 'medium',
            });
        },
        shortClassName(className) {
            const parts = String(className).split('\\');
            return parts[parts.length - 1];
        },
        formatBody(body) {
            if (typeof body === 'string') {
                return body;
            }

            return JSON.stringify(body, null, 2);
        },
    },
});
