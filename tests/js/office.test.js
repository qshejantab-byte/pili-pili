import { describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import { flush, mountAs } from './helpers';
import { officeOf } from '../../resources/js/office';

const route = reactive({ name: 'service', fullPath: '/service', path: '/service' });
const push = vi.fn();
vi.mock('vue-router', async (original) => ({ ...(await original()), useRoute: () => route, useRouter: () => ({ push, replace: vi.fn() }) }));
vi.mock('../../resources/js/api', () => ({
    ApiError: class extends Error {},
    api: { get: vi.fn(() => Promise.resolve({})), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));
const { default: AppLayout } = await import('../../resources/js/layouts/AppLayout.vue');
const { useAuthStore } = await import('../../resources/js/stores/auth');

const MANAGER = ['backoffice.access', 'tables.view_all', 'shifts.open_own', 'printers.view_health', 'payments.confirm', 'reports.sales', 'stock.view', 'dayclose.approve', 'tables.assign'];
const navText = (wrapper) => wrapper.find('nav').text();

describe('front office and back office', () => {
    it('puts every screen in exactly one office (my account in both)', () => {
        expect(['service', 'order', 'bill', 'shift', 'pending-payments', 'print-status'].map(officeOf)).toEqual(Array(6).fill('front'));
        expect(['home', 'day-close', 'reports', 'stock', 'pricing', 'assign', 'users', 'settings', 'sync-issues'].map(officeOf)).toEqual(Array(9).fill('back'));
        expect(officeOf('account')).toBeNull();
    });

    it('shows a waiter the front office only, with no switch', async () => {
        route.name = 'service';
        const wrapper = mountAs(AppLayout, ['tables.view_assigned', 'orders.create', 'orders.send']);
        await flush();
        expect(navText(wrapper)).toContain('Tables');
        expect(navText(wrapper)).not.toContain('Overview');
        expect(wrapper.find('[data-test="office-switch"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('shows a manager only front-office screens in the front office, and switches to the back office', async () => {
        route.name = 'service';
        const wrapper = mountAs(AppLayout, MANAGER);
        await flush();
        const nav = navText(wrapper);
        for (const s of ['Tables', 'Till shift', 'Electronic payments', 'Print status']) expect(nav).toContain(s);
        for (const s of ['Overview', 'Reports', 'Stock', 'Day close', 'Assign tables']) expect(nav).not.toContain(s);
        expect(wrapper.find('[data-test="office-label"]').text()).toBe('Front office');
        await wrapper.find('[data-test="office-back"]').trigger('click');
        expect(push).toHaveBeenCalledWith({ name: 'home' });
        wrapper.unmount();
    });

    it('shows only back-office screens in the back office, and switches back to the front office', async () => {
        route.name = 'reports';
        push.mockClear();
        const wrapper = mountAs(AppLayout, MANAGER);
        await flush();
        const nav = navText(wrapper);
        for (const s of ['Overview', 'Day close', 'Reports', 'Stock', 'Assign tables']) expect(nav).toContain(s);
        for (const s of ['Tables', 'Till shift', 'Print status']) expect(nav).not.toContain(s);
        expect(wrapper.find('[data-test="office-label"]').text()).toBe('Back office');
        await wrapper.find('[data-test="office-front"]').trigger('click');
        expect(push).toHaveBeenCalledWith({ name: 'service' });
        wrapper.unmount();
    });

    it('is translated in French', async () => {
        route.name = 'home';
        const wrapper = mountAs(AppLayout, MANAGER, { locale: 'fr' });
        await flush();
        expect(wrapper.find('[data-test="office-switch"]').text()).toContain('Salle');
        expect(wrapper.find('[data-test="office-switch"]').text()).toContain('Gestion');
        wrapper.unmount();
    });

    it('always lands in the front office after sign-in', () => {
        mountAs({ template: '<div />' }, ['tables.view_assigned']).unmount();
        const auth = useAuthStore();
        expect(auth.homeRoute()).toBe('service');
        auth.permissions = ['shifts.open_own', 'backoffice.access'];
        expect(auth.homeRoute()).toBe('shift');
        auth.permissions = ['stock.view', 'backoffice.access']; // no front-office screen at all
        expect(auth.homeRoute()).toBe('home');
        auth.permissions = ['stock.view'];
        expect(auth.homeRoute()).toBe('account');
    });
});
