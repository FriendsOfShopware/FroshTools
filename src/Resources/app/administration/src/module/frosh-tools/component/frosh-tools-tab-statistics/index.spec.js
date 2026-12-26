import { describe, expect, it, vi } from 'vitest';
import {
    allowConsoleMessage,
    flushPromises,
} from '@friendsofshopware/vitest-shopware-admin-bridge/test-utils';
import {
    createTestRouter,
    mountRegistered,
} from '../../../../../test/helpers.js';
import '../../../../mixin/sortable-table.js';
import './index.js';

const CACHE_STATS = {
    opcache: {
        hitRate: 97.5,
        hits: 1000,
        misses: 10,
        usedMemory: 50,
        wastedMemory: 5,
        wastedPercentage: 1.2,
        totalMemory: 128,
        cachedScripts: 10,
        maxCachedScripts: 20,
        internedStringsUsedMemory: 2,
        internedStringsFreeMemory: 4,
        lastRestart: null,
    },
    redis: [],
};

const DB_STATS = {
    server: {
        version: '8.0.36',
        uptime: 3600,
        queriesPerSecond: 1.2,
        threads: 4,
        slowQueries: 0,
        questions: 100,
    },
    tables: [
        {
            name: 'product',
            engine: 'InnoDB',
            rows: 10,
            dataSize: 80,
            indexSize: 20,
            totalSize: 100,
        },
        {
            name: 'order',
            engine: 'InnoDB',
            rows: 4,
            dataSize: 30,
            indexSize: 10,
            totalSize: 40,
        },
    ],
};

async function createWrapper({
    fail = false,
    section = 'runtime',
    service = null,
} = {}) {
    const router = await createTestRouter({ section });

    return mountRegistered('frosh-tools-tab-statistics', {
        stubs: {
            'ft-hero-state': {
                props: ['body'],
                template:
                    '<div class="ft-hero-state"><p class="ft-hero-state__body">{{ body }}</p><slot name="actions" /></div>',
            },
        },
        global: { plugins: [router] },
        provide: {
            froshToolsService: service || {
                getCacheStatistics: fail
                    ? vi.fn().mockRejectedValue(new Error('cache fail'))
                    : vi.fn().mockResolvedValue(CACHE_STATS),
                getDatabaseStatistics: fail
                    ? vi.fn().mockRejectedValue(new Error('db fail'))
                    : vi.fn().mockResolvedValue(DB_STATS),
            },
        },
    });
}

describe('frosh-tools-tab-statistics', () => {
    it('loads cache and database statistics', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.cacheStats).toEqual(CACHE_STATS);
        expect(wrapper.vm.largestTableSize).toBe(100);
        expect(wrapper.vm.isLoading).toBe(false);
        expect(wrapper.vm.hitRateVariant(97)).toBe('success');
        expect(wrapper.vm.hitRateVariant(82)).toBe('warning');
        expect(wrapper.vm.fillVariant(91)).toBe('danger');
        expect(wrapper.vm.formatUptime(90000)).toBe('1d 1h 0m');
        expect(wrapper.vm.tableSizeWidth(50)).toBe(50);
    });

    it('keeps panels empty when statistics fail to load', async () => {
        allowConsoleMessage('[frosh-tools] failed to load cache statistics');
        allowConsoleMessage('[frosh-tools] failed to load database statistics');

        const wrapper = await createWrapper({ fail: true });
        await flushPromises();

        expect(wrapper.vm.cacheStats).toBeNull();
        expect(wrapper.vm.dbStats).toBeNull();
        expect(wrapper.vm.largestTableSize).toBe(0);
    });
    it('keeps PHP, Redis and database diagnostics on distinct deep-linked pages', async () => {
        const wrapper = await createWrapper({ section: 'database' });
        await flushPromises();
        expect(wrapper.text()).toContain('product');
        expect(wrapper.text()).not.toContain('OPcache');
        await wrapper.vm.$router.push({ query: { section: 'redis' } });
        await flushPromises();
        expect(wrapper.find('ft-empty-stub').attributes('title')).toBe(
            'No Redis connections reported'
        );
        expect(wrapper.text()).not.toContain('product');
        await wrapper.vm.$router.push({ query: { section: 'invalid' } });
        await flushPromises();
        expect(wrapper.text()).toContain('OPcache');
        wrapper.unmount();
    });

    it('lists everything that uses a Redis server', async () => {
        const service = {
            getCacheStatistics: vi.fn().mockResolvedValue({
                ...CACHE_STATS,
                redis: [
                    {
                        name: 'messenger.transport.async',
                        usedBy: [
                            'messenger.transport.async',
                            'shopware.increment.user_activity',
                        ],
                        version: '7.2.0',
                        uptime: 60,
                        hits: 9,
                        misses: 1,
                        hitRate: 90,
                        usedMemory: 1024,
                        peakMemory: 2048,
                        maxMemory: 0,
                        evictedKeys: 0,
                        expiredKeys: 0,
                        totalKeys: 3,
                        connectedClients: 1,
                        opsPerSec: 1,
                    },
                ],
            }),
            getDatabaseStatistics: vi.fn().mockResolvedValue(DB_STATS),
        };
        const wrapper = await createWrapper({ section: 'redis', service });
        await flushPromises();
        expect(wrapper.find('.frosh-tab-statistics__used-by').text()).toBe(
            'Used by: messenger.transport.async, shopware.increment.user_activity'
        );
        expect(wrapper.find('ft-empty-stub').exists()).toBe(false);
        wrapper.unmount();
    });

    it('shows a partial database failure and retries without dropping PHP data', async () => {
        allowConsoleMessage('[frosh-tools] failed to load database statistics');
        const service = {
            getCacheStatistics: vi.fn().mockResolvedValue(CACHE_STATS),
            getDatabaseStatistics: vi
                .fn()
                .mockRejectedValueOnce(new Error('Database unavailable'))
                .mockResolvedValue(DB_STATS),
        };
        const wrapper = await createWrapper({ section: 'database', service });
        await flushPromises();
        expect(wrapper.find('.ft-hero-state__body').text()).toBe(
            'Database unavailable'
        );
        await wrapper.find('button').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('product');
        expect(wrapper.find('.ft-hero-state').exists()).toBe(false);
        expect(service.getCacheStatistics).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });
});
