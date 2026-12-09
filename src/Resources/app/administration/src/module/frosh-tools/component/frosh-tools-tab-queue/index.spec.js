import { describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@friendsofshopware/vitest-shopware-admin-bridge/test-utils';
import { createAcl, mountRegistered } from '../../../../../test/helpers.js';
import '../../../../mixin/sortable-table.js';
import './index.js';

const TRANSPORTS = [
    {
        name: 'async',
        type: 'doctrine',
        size: 2,
        browsable: true,
        workerLastSeenSeconds: 10,
    },
    {
        name: 'failed',
        type: 'doctrine',
        size: 1,
        browsable: false,
        workerLastSeenSeconds: 400,
    },
];

function createFailedTransport(overrides = {}) {
    return {
        ...TRANSPORTS[1],
        browsable: true,
        failureTransport: true,
        ...overrides,
    };
}

function createService(overrides = {}) {
    return {
        getQueueTransports: vi.fn().mockResolvedValue(TRANSPORTS),
        getQueueMessages: vi.fn().mockResolvedValue({
            messages: [{ id: 'msg-1', class: 'App\\Message\\Ping' }],
        }),
        retryQueueMessage: vi.fn().mockResolvedValue({}),
        retryAllQueueMessages: vi.fn().mockResolvedValue({
            retried: 3,
            complete: true,
            error: null,
        }),
        deleteQueueMessage: vi.fn().mockResolvedValue({}),
        purgeQueueTransport: vi.fn().mockResolvedValue({}),
        resetQueue: vi.fn().mockResolvedValue({}),
        ...overrides,
    };
}

async function createWrapper({
    service = createService(),
    canUpdate = true,
    searchTerm = '',
} = {}) {
    return mountRegistered('frosh-tools-tab-queue', {
        provide: {
            repositoryFactory: { create: () => ({}) },
            froshToolsService: service,
            acl: createAcl(canUpdate, 'frosh_tools_queue:update'),
            froshToolsSearch: { searchTerm },
        },
    });
}

describe('frosh-tools-tab-queue', () => {
    it('loads transports and filters them by search', async () => {
        const wrapper = await createWrapper({ searchTerm: 'failed' });
        await flushPromises();

        expect(wrapper.vm.visibleTransports).toEqual([TRANSPORTS[1]]);
        expect(wrapper.vm.workerState(TRANSPORTS[0])).toBe('active');
        expect(wrapper.vm.workerState(TRANSPORTS[1])).toBe('stale');
    });

    it('formats ages and short class names', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.formatAge(null)).toBe('–');
        expect(wrapper.vm.formatAge(12)).toBe('12s');
        expect(wrapper.vm.formatAge(125)).toBe('2m');
        expect(wrapper.vm.formatAge(3700)).toBe('1h 1m');
        expect(wrapper.vm.shortClassName('App\\Message\\Ping')).toBe('Ping');
    });

    it('browses a transport and retries a message', async () => {
        const service = createService();
        const wrapper = await createWrapper({ service });
        await flushPromises();

        wrapper.vm.openBrowseModal(TRANSPORTS[0]);
        await flushPromises();

        expect(service.getQueueMessages).toHaveBeenCalledWith('async', 10);
        expect(wrapper.vm.browseMessages).toHaveLength(1);

        await wrapper.vm.retryMessage({
            id: 'msg-1',
            originalTransport: 'async',
        });
        await flushPromises();

        expect(service.retryQueueMessage).toHaveBeenCalledWith(
            'async',
            'msg-1'
        );
    });

    it('retries all messages of a failure transport', async () => {
        const transport = createFailedTransport({ size: 3 });
        const service = createService({
            getQueueTransports: vi.fn().mockResolvedValue([transport]),
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();

        wrapper.vm.openBrowseModal(transport);
        await flushPromises();

        expect(wrapper.vm.canRetryAll).toBe(true);
        expect(wrapper.find('.frosh-tab-queue__retry-all-btn').exists()).toBe(
            true
        );

        wrapper.vm.showRetryAllModal = true;
        await wrapper.vm.retryAllMessages();
        await flushPromises();

        expect(service.retryAllQueueMessages).toHaveBeenCalledWith('failed');
        expect(wrapper.vm.showRetryAllModal).toBe(false);
        expect(service.getQueueMessages).toHaveBeenCalledTimes(2);
        expect(service.getQueueTransports).toHaveBeenCalledTimes(2);
    });

    it('asks again until retry all has handled every message', async () => {
        const transport = createFailedTransport();
        const service = createService({
            retryAllQueueMessages: vi
                .fn()
                .mockResolvedValueOnce({
                    retried: 1000,
                    complete: false,
                    error: null,
                })
                .mockResolvedValueOnce({
                    retried: 5,
                    complete: true,
                    error: null,
                }),
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();
        const notifySuccess = vi.spyOn(wrapper.vm, 'createNotificationSuccess');

        wrapper.vm.openBrowseModal(transport);
        await wrapper.vm.retryAllMessages();

        expect(service.retryAllQueueMessages).toHaveBeenCalledTimes(2);
        expect(notifySuccess).toHaveBeenCalledWith({
            message: 'Messages sent back to their original transport: 1005',
        });
    });

    it('goes on after a retry all error and reports it at the end', async () => {
        const service = createService({
            retryAllQueueMessages: vi
                .fn()
                .mockResolvedValueOnce({
                    retried: 999,
                    complete: false,
                    error: 'Unknown transport "removed"',
                })
                .mockResolvedValueOnce({
                    retried: 5,
                    complete: true,
                    error: null,
                }),
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();
        const notifySuccess = vi.spyOn(wrapper.vm, 'createNotificationSuccess');
        const notifyError = vi.spyOn(wrapper.vm, 'createNotificationError');

        wrapper.vm.openBrowseModal(createFailedTransport());
        await wrapper.vm.retryAllMessages();

        expect(service.retryAllQueueMessages).toHaveBeenCalledTimes(2);
        expect(notifySuccess).toHaveBeenCalledWith({
            message: 'Messages sent back to their original transport: 1004',
        });
        expect(notifyError).toHaveBeenCalledWith({
            message: 'Unknown transport "removed"',
        });
    });

    it('shows only the error when no message could be retried', async () => {
        const service = createService({
            retryAllQueueMessages: vi.fn().mockResolvedValue({
                retried: 0,
                complete: true,
                error: 'Unknown transport "removed"',
            }),
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();
        const notifySuccess = vi.spyOn(wrapper.vm, 'createNotificationSuccess');
        const notifyError = vi.spyOn(wrapper.vm, 'createNotificationError');

        wrapper.vm.openBrowseModal(createFailedTransport());
        await wrapper.vm.retryAllMessages();

        expect(notifySuccess).not.toHaveBeenCalled();
        expect(notifyError).toHaveBeenCalledWith({
            message: 'Unknown transport "removed"',
        });
    });

    it('stops asking when a retry all request makes no progress', async () => {
        const transport = createFailedTransport();
        const service = createService({
            retryAllQueueMessages: vi
                .fn()
                .mockResolvedValueOnce({
                    retried: 1000,
                    complete: false,
                    error: null,
                })
                .mockResolvedValue({
                    retried: 0,
                    complete: false,
                    error: null,
                }),
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();
        const notifyInfo = vi.spyOn(wrapper.vm, 'createNotificationInfo');

        wrapper.vm.openBrowseModal(transport);
        await wrapper.vm.retryAllMessages();

        expect(service.retryAllQueueMessages).toHaveBeenCalledTimes(2);
        expect(notifyInfo).toHaveBeenCalledWith({
            message:
                'Messages sent back to their original transport: 1000. Some messages were not checked and are still in the transport.',
        });
    });

    it('shows retry all only on failure transports with update privileges', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.openBrowseModal(
            createFailedTransport({ type: 'Redis', retryable: false })
        );
        expect(wrapper.vm.canRetryAll).toBe(true);

        wrapper.vm.openBrowseModal({ ...TRANSPORTS[0], retryable: true });
        expect(wrapper.vm.canRetryAll).toBe(false);
        await flushPromises();
        expect(wrapper.find('.frosh-tab-queue__retry-all-btn').exists()).toBe(
            false
        );

        const readOnly = await createWrapper({ canUpdate: false });
        await flushPromises();
        readOnly.vm.openBrowseModal(createFailedTransport());
        expect(readOnly.vm.canRetryAll).toBe(false);
    });

    it('disables retry all when the transport is empty', async () => {
        const emptyTransport = createFailedTransport({ size: 0 });
        const service = createService({
            getQueueTransports: vi.fn().mockResolvedValue([emptyTransport]),
            getQueueMessages: vi.fn().mockResolvedValue({ messages: [] }),
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();

        wrapper.vm.openBrowseModal(emptyTransport);
        await flushPromises();

        expect(wrapper.vm.canRetryAll).toBe(true);
        expect(wrapper.vm.isBrowseTransportEmpty).toBe(true);
        expect(
            wrapper
                .find('.frosh-tab-queue__retry-all-btn')
                .attributes('disabled')
        ).toBeDefined();
    });

    it('treats a transport with unknown size but no fetched messages as empty', async () => {
        const service = createService({
            getQueueMessages: vi.fn().mockResolvedValue({ messages: [] }),
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();

        wrapper.vm.openBrowseModal({
            ...TRANSPORTS[0],
            size: null,
        });
        expect(wrapper.vm.isBrowseTransportEmpty).toBe(false);

        await flushPromises();
        expect(wrapper.vm.isBrowseTransportEmpty).toBe(true);
    });

    it('enables retry all when a fetch finds messages in a transport counted as empty', async () => {
        const emptyTransport = createFailedTransport({ size: 0 });
        const getQueueMessages = vi
            .fn()
            .mockResolvedValueOnce({ messages: [] })
            .mockResolvedValue({
                messages: [{ id: 'msg-1', class: 'App\\Message\\Ping' }],
            });
        const service = createService({
            getQueueTransports: vi.fn().mockResolvedValue([emptyTransport]),
            getQueueMessages,
        });
        const wrapper = await createWrapper({ service });
        await flushPromises();

        wrapper.vm.openBrowseModal(emptyTransport);
        await flushPromises();
        expect(wrapper.vm.isBrowseTransportEmpty).toBe(true);

        await wrapper.vm.fetchMessages();
        await flushPromises();

        expect(wrapper.vm.browseTransport.size).toBe(0);
        expect(wrapper.vm.isBrowseTransportEmpty).toBe(false);
        expect(
            wrapper
                .find('.frosh-tab-queue__retry-all-btn')
                .attributes('disabled')
        ).toBeUndefined();
    });

    it('does not open the browse modal for non-browsable transports', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.openBrowseModal(TRANSPORTS[1]);

        expect(wrapper.vm.browseTransport).toBeNull();
    });

    it('hides reset and purge actions without update privileges', async () => {
        const wrapper = await createWrapper({ canUpdate: false });
        await flushPromises();

        expect(wrapper.vm.canUpdate).toBe(false);
        expect(wrapper.text()).not.toContain('frosh-tools.resetQueue');
    });
});
