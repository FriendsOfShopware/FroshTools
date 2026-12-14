import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises } from '@friendsofshopware/vitest-shopware-admin-bridge/test-utils';
import { mountRegistered } from '../../../../../test/helpers.js';
import './index.js';

const AUDIT = {
    packages: 12,
    vulnerable: 2,
    advisories: [
        {
            packageName: 'symfony/http-kernel',
            installedVersion: '6.4.0',
            installedSources: ['project'],
            severity: 'high',
        },
        {
            packageName: 'symfony/http-kernel',
            installedVersion: '6.4.0',
            installedSources: ['project'],
            severity: 'medium',
        },
        {
            packageName: 'guzzlehttp/guzzle',
            installedVersion: '7.0.0',
            installedSources: ['shopsy/shopsyklaviyo6'],
            severity: 'low',
        },
    ],
};

async function createWrapper(result = AUDIT) {
    return mountRegistered('frosh-tools-security-dependencies', {
        provide: {
            froshToolsService: {
                getComposerAudit: vi.fn().mockResolvedValue(result),
            },
        },
    });
}

describe('frosh-tools-security-dependencies', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('groups advisories by package version and builds an update command', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.groupedAdvisories).toHaveLength(2);
        expect(wrapper.vm.affectedPackages).toEqual([
            'guzzlehttp/guzzle',
            'symfony/http-kernel',
        ]);
        expect(wrapper.vm.updateCommand).toBe(
            'composer update guzzlehttp/guzzle symfony/http-kernel --with-dependencies'
        );
        expect(wrapper.vm.severityVariant('moderate')).toBe('warning');
        expect(
            wrapper.find('.frosh-security-dependencies__howto').exists()
        ).toBe(true);
    });

    it('shows an acknowledged advisory as info and leaves it out of the update command', async () => {
        const wrapper = await createWrapper({
            packages: 2,
            vulnerable: 1,
            advisories: [
                {
                    id: 'composer-audit-1',
                    packageName: 'symfony/http-kernel',
                    installedVersion: '6.4.0',
                    severity: 'high',
                    title: 'Reviewed advisory',
                    acknowledgement: 'Reviewed the advisory',
                },
                {
                    id: 'composer-audit-2',
                    packageName: 'guzzlehttp/guzzle',
                    installedVersion: '7.0.0',
                    severity: 'low',
                    title: 'Open advisory',
                },
            ],
        });
        await flushPromises();

        expect(wrapper.vm.openAdvisories).toHaveLength(1);
        expect(wrapper.vm.affectedPackages).toEqual(['guzzlehttp/guzzle']);
        expect(wrapper.text()).toContain('Reviewed the advisory');
        expect(
            wrapper.find('.frosh-security-dependencies__reason').text()
        ).toBe('Reviewed the advisory');
    });

    it('copies the update command to the clipboard', async () => {
        const writeText = vi.fn().mockResolvedValue();
        vi.stubGlobal('navigator', { clipboard: { writeText } });

        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.vm.copyCommand(wrapper.vm.updateCommand);
        expect(writeText).toHaveBeenCalledWith(wrapper.vm.updateCommand);
        expect(wrapper.vm.copiedCommand).toBe(wrapper.vm.updateCommand);
    });

    it('shows project and bundled origins for each affected version', async () => {
        const wrapper = await createWrapper({
            packages: 1,
            vulnerable: 1,
            advisories: [
                {
                    packageName: 'guzzlehttp/guzzle',
                    installedVersion: '7.9.0',
                    installedSources: ['project'],
                },
                {
                    packageName: 'guzzlehttp/guzzle',
                    installedVersion: '7.10.0',
                    installedSources: [
                        'shopsy/shopsyklaviyo6',
                        'vendor/other-plugin',
                    ],
                },
            ],
        });
        await flushPromises();

        const groups = wrapper.findAll('.frosh-security-dependencies__group');
        expect(groups).toHaveLength(2);
        expect(groups[0].text()).toContain('7.9.0');
        expect(groups[0].text()).toContain('Project root');
        expect(groups[1].text()).toContain('7.10.0');
        expect(groups[1].text()).toContain(
            'Bundled from shopsy/shopsyklaviyo6'
        );
        expect(groups[1].text()).toContain('Bundled from vendor/other-plugin');

        wrapper.unmount();
    });

    it('renders cached advisories without source metadata', async () => {
        const wrapper = await createWrapper({
            packages: 1,
            vulnerable: 1,
            advisories: [
                {
                    packageName: 'guzzlehttp/guzzle',
                    installedVersion: '7.10.0',
                },
            ],
        });
        await flushPromises();

        expect(
            wrapper.find('.frosh-security-dependencies__group').text()
        ).toContain('7.10.0');
        expect(
            wrapper.find('.frosh-security-dependencies__group-sources').exists()
        ).toBe(false);

        wrapper.unmount();
    });

    it('lists abandoned packages with their suggested replacement', async () => {
        const wrapper = await createWrapper({
            packages: 2,
            vulnerable: 0,
            advisories: [],
            abandoned: [
                {
                    packageName: 'swiftmailer/swiftmailer',
                    installedVersion: 'v6.3.0',
                    replacement: 'symfony/mailer',
                    installedSources: ['project'],
                },
                {
                    packageName: 'foo/bar',
                    installedVersion: '1.2.3',
                    replacement: null,
                },
            ],
        });
        await flushPromises();

        expect(wrapper.vm.hasAbandoned).toBe(true);
        expect(wrapper.vm.abandoned).toHaveLength(2);

        const items = wrapper.findAll(
            '.frosh-security-dependencies__abandoned'
        );
        expect(items).toHaveLength(2);
        expect(items[0].text()).toContain('swiftmailer/swiftmailer');
        expect(items[0].text()).toContain('symfony/mailer');
        expect(items[1].text()).toContain('foo/bar');
        expect(wrapper.text()).toContain('No replacement suggested');

        wrapper.unmount();
    });

    it('treats abandoned packages acknowledged in composer.json as accepted', async () => {
        const wrapper = await createWrapper({
            packages: 1,
            vulnerable: 0,
            advisories: [],
            abandoned: [
                {
                    packageName: 'foo/bar',
                    installedVersion: '1.2.3',
                    replacement: null,
                    acknowledgement: 'Replacement is planned',
                    acknowledgementSource: 'composer.json',
                },
            ],
        });
        await flushPromises();

        expect(wrapper.vm.hasOpenAbandoned).toBe(false);
        expect(wrapper.vm.openAbandoned).toHaveLength(0);
        expect(wrapper.vm.acknowledgedOnly).toBe(true);
        expect(
            wrapper.find('.frosh-security-dependencies__reason').text()
        ).toBe('Replacement is planned');

        wrapper.unmount();
    });

    it('treats advisories and abandoned packages disabled in the plugin configuration as accepted', async () => {
        const hiddenAdvisory = {
            packageName: 'symfony/http-kernel',
            installedVersion: '6.4.0',
            severity: 'critical',
            title: 'Hidden advisory',
            disabled: true,
        };
        const wrapper = await createWrapper({
            packages: 2,
            vulnerable: 1,
            advisories: [
                hiddenAdvisory,
                {
                    packageName: 'guzzlehttp/guzzle',
                    installedVersion: '7.0.0',
                    severity: 'low',
                    title: 'Open advisory',
                    disabled: false,
                },
            ],
            abandoned: [
                {
                    packageName: 'foo/bar',
                    installedVersion: '1.2.3',
                    replacement: null,
                    disabled: true,
                },
            ],
        });
        await flushPromises();

        expect(wrapper.vm.openAdvisories).toHaveLength(1);
        expect(wrapper.vm.openAbandoned).toHaveLength(0);
        expect(wrapper.vm.affectedPackages).toEqual(['guzzlehttp/guzzle']);
        expect(wrapper.vm.advisoryVariant(hiddenAdvisory)).toBe('muted');
        expect(wrapper.vm.advisoryLabel(hiddenAdvisory)).toBe('Hidden');
        expect(
            wrapper.find('.frosh-security-dependencies__reason').text()
        ).toBe('Hidden by the plugin configuration (disabled_checks).');

        wrapper.unmount();
    });

    it('hides the update instructions when every advisory is hidden', async () => {
        const wrapper = await createWrapper({
            packages: 1,
            vulnerable: 0,
            advisories: [
                {
                    packageName: 'foo/bar',
                    installedVersion: '1.0.0',
                    severity: 'critical',
                    title: 'Hidden advisory',
                    disabled: true,
                },
            ],
        });
        await flushPromises();

        expect(wrapper.vm.hasOpenAdvisories).toBe(false);
        expect(wrapper.vm.affectedPackages).toEqual([]);
        expect(
            wrapper.find('.frosh-security-dependencies__howto').exists()
        ).toBe(false);

        wrapper.unmount();
    });

    it('does not render the abandoned panel when there are none', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.hasAbandoned).toBe(false);
        expect(
            wrapper.findAll('.frosh-security-dependencies__abandoned')
        ).toHaveLength(0);

        wrapper.unmount();
    });
});
