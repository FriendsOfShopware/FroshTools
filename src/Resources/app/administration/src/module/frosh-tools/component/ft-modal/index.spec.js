import { afterEach, describe, expect, it } from 'vitest';
import {
    flushPromises,
    mountShopwareComponent,
} from '@friendsofshopware/vitest-shopware-admin-bridge/test-utils';
import '../ft-icon/index.js';
import './index.js';

async function createWrapper({ props = {}, slots = {} } = {}) {
    return mountShopwareComponent('ft-modal', {
        props,
        slots: {
            default: '<p>Body content</p>',
            ...slots,
        },
        attachTo: document.body,
        global: {
            stubs: {
                'ft-icon': true,
                teleport: true,
            },
        },
    });
}

describe('ft-modal', () => {
    it('labels dialogs from custom header content', async () => {
        const wrapper = await createWrapper({
            slots: { header: '<h2>Queue messages</h2>' },
        });
        const id = wrapper
            .find('[role="dialog"]')
            .attributes('aria-labelledby');
        expect(wrapper.find(`#${id}`).text()).toBe('Queue messages');
        wrapper.unmount();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('renders as an accessible dialog labelled by its title', async () => {
        const wrapper = await createWrapper({
            props: { title: 'Confirm action' },
        });

        const dialog = wrapper.find('[role="dialog"]');
        expect(dialog.exists()).toBe(true);
        expect(dialog.attributes('aria-modal')).toBe('true');

        const titleId = dialog.attributes('aria-labelledby');
        expect(titleId).toBeTruthy();
        expect(wrapper.find(`#${titleId}`).text()).toBe('Confirm action');
    });

    it('emits close when Escape is pressed', async () => {
        const wrapper = await createWrapper({
            props: { title: 'Dialog' },
        });

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('moves focus into the dialog on open', async () => {
        const wrapper = await createWrapper({
            props: { title: 'Dialog' },
            slots: {
                footer: '<button type="button" class="footer-btn">Save</button>',
            },
        });
        await wrapper.vm.$nextTick();
        await flushPromises();

        const dialog = wrapper.find('[role="dialog"]').element;
        expect(dialog.contains(document.activeElement)).toBe(true);
    });

    it('keeps Tab focus cycling inside the dialog', async () => {
        const wrapper = await createWrapper({
            props: { title: 'Dialog' },
            slots: {
                footer: '<button type="button" class="footer-btn">Save</button>',
            },
        });
        await wrapper.vm.$nextTick();
        await flushPromises();

        const focusable = wrapper.vm.focusableElements();
        expect(focusable.length).toBeGreaterThan(1);

        const last = focusable[focusable.length - 1];
        last.focus();
        const event = new KeyboardEvent('keydown', {
            key: 'Tab',
            bubbles: true,
            cancelable: true,
        });
        wrapper.vm.onKeydown(event);

        expect(event.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(focusable[0]);

        const shiftEvent = new KeyboardEvent('keydown', {
            key: 'Tab',
            shiftKey: true,
            bubbles: true,
            cancelable: true,
        });
        wrapper.vm.onKeydown(shiftEvent);

        expect(shiftEvent.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(last);
    });

    it('restores focus to the previously focused element on close', async () => {
        const trigger = document.createElement('button');
        document.body.appendChild(trigger);
        trigger.focus();

        const wrapper = await createWrapper({
            props: { title: 'Dialog' },
        });
        await wrapper.vm.$nextTick();
        await flushPromises();

        expect(document.activeElement).not.toBe(trigger);

        wrapper.unmount();

        expect(document.activeElement).toBe(trigger);
    });

    it('closes on backdrop click only when closeOnBackdrop is enabled', async () => {
        const wrapper = await createWrapper({
            props: { title: 'Dialog' },
        });

        await wrapper.find('.ft-modal').trigger('mousedown');
        expect(wrapper.emitted('close')).toHaveLength(1);

        const persistent = await createWrapper({
            props: { title: 'Dialog', closeOnBackdrop: false },
        });
        await persistent.find('.ft-modal').trigger('mousedown');
        expect(persistent.emitted('close')).toBeUndefined();

        persistent.unmount();
    });

    it('lets only the topmost of stacked dialogs handle the keyboard', async () => {
        const outer = await createWrapper({
            props: { title: 'Browse' },
            slots: {
                footer: '<button type="button">Retry all</button>',
            },
        });
        const inner = await createWrapper({
            props: { title: 'Confirm' },
            slots: {
                footer: '<button type="button">Cancel</button><button type="button">Confirm</button>',
            },
        });
        await flushPromises();

        const [firstInner] = inner.vm.focusableElements();
        firstInner.focus();

        const tab = new KeyboardEvent('keydown', {
            key: 'Tab',
            bubbles: true,
            cancelable: true,
        });
        document.dispatchEvent(tab);

        // Tab from an element other than the last is left to the browser.
        expect(tab.defaultPrevented).toBe(false);
        expect(document.activeElement).toBe(firstInner);

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        expect(inner.emitted('close')).toHaveLength(1);
        expect(outer.emitted('close')).toBeUndefined();

        inner.unmount();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));

        expect(outer.emitted('close')).toHaveLength(1);

        outer.unmount();
    });
});
