import { beforeEach, describe, expect, it, vi } from 'vitest';
import FroshTools from './frosh-tools.js';

describe('FroshTools queue API', () => {
    let service;

    beforeEach(() => {
        service = Object.create(FroshTools.prototype);
        service.httpClient = {
            get: vi.fn().mockResolvedValue({ data: {} }),
            post: vi.fn().mockResolvedValue({ data: {} }),
            delete: vi.fn().mockResolvedValue({ data: {} }),
        };
        service.getApiBasePath = () => '/_action/frosh-tools';
        service.getBasicHeaders = () => ({});
    });

    it('encodes transport names in every queue route', async () => {
        const name = 'priority/messages?# queue';
        const encodedName = encodeURIComponent(name);

        await service.getQueueMessages(name);
        await service.retryQueueMessage(name, 'message/id');
        await service.retryAllQueueMessages(name);
        await service.deleteQueueMessage(name, 'message/id');
        await service.purgeQueueTransport(name);

        expect(service.httpClient.get).toHaveBeenCalledWith(
            `/_action/frosh-tools/queue/transport/${encodedName}/messages`,
            expect.any(Object)
        );
        expect(service.httpClient.post).toHaveBeenCalledWith(
            `/_action/frosh-tools/queue/transport/${encodedName}/messages/message%2Fid/retry`,
            {},
            expect.any(Object)
        );
        expect(service.httpClient.post).toHaveBeenCalledWith(
            `/_action/frosh-tools/queue/transport/${encodedName}/retry-all`,
            {},
            expect.any(Object)
        );
        expect(service.httpClient.delete).toHaveBeenNthCalledWith(
            1,
            `/_action/frosh-tools/queue/transport/${encodedName}/messages/message%2Fid`,
            expect.any(Object)
        );
        expect(service.httpClient.delete).toHaveBeenNthCalledWith(
            2,
            `/_action/frosh-tools/queue/transport/${encodedName}`,
            expect.any(Object)
        );
    });

    it('fetches the shop id with the current verified authentication headers', async () => {
        service.getBasicHeaders = () => ({
            Authorization: 'Bearer verified-token',
        });
        service.httpClient.get.mockResolvedValue({
            data: { shopId: 'verified-shop-id' },
        });

        expect(await service.getAppsShopId()).toEqual({
            shopId: 'verified-shop-id',
        });
        expect(service.httpClient.get).toHaveBeenCalledWith(
            '/_action/frosh-tools/apps/shop-id',
            {
                headers: { Authorization: 'Bearer verified-token' },
            }
        );
    });

    it('requests the security SBOM as a blob attachment', async () => {
        await service.getSecuritySbom();
        await service.getSecuritySbom(true);

        expect(service.httpClient.get).toHaveBeenNthCalledWith(
            1,
            '/_action/frosh-tools/security/sbom',
            {
                headers: {},
                params: {},
                responseType: 'blob',
            }
        );
        expect(service.httpClient.get).toHaveBeenNthCalledWith(
            2,
            '/_action/frosh-tools/security/sbom',
            {
                headers: {},
                params: { includeDev: 1 },
                responseType: 'blob',
            }
        );
    });

    it('fetches the data integrity check results', async () => {
        service.httpClient.get.mockResolvedValue({
            data: [{ id: 'duplicate-delivery-times' }],
        });

        expect(await service.dataIntegrityStatus()).toEqual([
            { id: 'duplicate-delivery-times' },
        ]);
        expect(service.httpClient.get).toHaveBeenCalledWith(
            '/_action/frosh-tools/data-integrity/status',
            { headers: {}, params: {} }
        );
    });

    it('bypasses the cached data integrity results on refresh', async () => {
        service.httpClient.get.mockResolvedValue({ data: [] });

        await service.dataIntegrityStatus(true);

        expect(service.httpClient.get).toHaveBeenCalledWith(
            '/_action/frosh-tools/data-integrity/status',
            { headers: {}, params: { refresh: 1 } }
        );
    });
});
