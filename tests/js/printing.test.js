import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const { api, health } = vi.hoisted(() => {
    const health = {
        agents: [{ id: 1, name: 'Bar PC', online: false, last_seen_at: null, outbox_pending: 2, revoked: false }],
        printers: [
            { id: 1, name: 'Kitchen', active: true, state: 'offline', detail: 'connect: timed out', queued: 1, sending: 0, dead: 1 },
            { id: 2, name: 'Bar', active: true, state: 'online', detail: null, queued: 0, sending: 0, dead: 0 },
        ],
        problems: [{ id: 9, kind: 'order', status: 'dead', printer: { id: 1, name: 'Kitchen', active: true }, attempts: 5, last_error: 'connect: timed out', copy_no: 0, summary: 'T1 #3 · Kitchen', created_at: '2026-11-30T10:00:00+02:00' }],
    };
    const api = {
        get: vi.fn(async (url) => {
            if (url === '/printers/health') return health;
            if (url === '/alerts') return { dead_jobs: 1, stuck_jobs: 0, printers_down: 1, agent_offline: false };
            if (url === '/agents') return { data: [] };
            if (url.endsWith('/preview')) return { lines: ['KITCHEN', '1 x Brochette'] };
            return {};
        }),
        post: vi.fn(async (url) => (url === '/agents'
            ? { agent: { id: 2, name: 'Kitchen PC' }, token: '7|secret-token', server_url: 'https://pos.example.com' }
            : {})),
    };
    return { api, health };
});

vi.mock('../../resources/js/api', () => ({ ApiError: class extends Error {}, api }));
vi.mock('vue-router', () => ({
    useRoute: () => ({ name: 'service', fullPath: '/service' }), // on Home the attention list shows printing problems instead
    useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

const { default: PrintStatusView } = await import('../../resources/js/views/PrintStatusView.vue');
const { default: AgentsPanel } = await import('../../resources/js/components/AgentsPanel.vue');
const { default: AppLayout } = await import('../../resources/js/layouts/AppLayout.vue');

const button = (wrapper, text) => wrapper.findAll('button').find((b) => b.text().includes(text));

beforeEach(() => vi.clearAllMocks());

describe('PrintStatusView', () => {
    it('shows the offline service, printer states and failed tickets', async () => {
        const wrapper = mountAs(PrintStatusView, ['printers.view_health']);
        await flush();

        expect(wrapper.text()).toContain('The print service is not answering');
        expect(wrapper.text()).toContain('Not reachable');
        expect(wrapper.text()).toContain('T1 #3 · Kitchen');
        expect(wrapper.text()).toContain('connect: timed out');
        // View only: no actions without the right permissions.
        expect(button(wrapper, 'Try again')).toBeUndefined();
        expect(button(wrapper, 'Cancel ticket')).toBeUndefined();
        wrapper.unmount();
    });

    it('lets a shift manager retry or print elsewhere, but not cancel', async () => {
        const wrapper = mountAs(PrintStatusView, ['printers.view_health', 'orders.reprint']);
        await flush();

        await button(wrapper, 'Try again').trigger('click');
        await flush();
        await flush();
        expect(api.post).toHaveBeenCalledWith('/print-jobs/9/retry', {});
        expect(button(wrapper, 'Cancel ticket')).toBeUndefined();

        await button(wrapper, 'Print elsewhere').trigger('click');
        await flush();
        const bar = [...document.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent.includes('Bar'));
        bar.click();
        await flush();
        expect(api.post).toHaveBeenCalledWith('/print-jobs/9/retry', { printer_id: 2 });
        wrapper.unmount();
    });

    it('previews the ticket text', async () => {
        const wrapper = mountAs(PrintStatusView, ['printers.manage']);
        await flush();
        await button(wrapper, 'View').trigger('click');
        await flush();
        expect(document.body.textContent).toContain('1 x Brochette');
        wrapper.unmount();
    });
});

describe('AgentsPanel', () => {
    it('shows the new key once, ready to save as config.json', async () => {
        const wrapper = mountAs(AgentsPanel, ['printers.manage']);
        await flush();
        await wrapper.find('#aname').setValue('Kitchen PC');
        await wrapper.find('form').trigger('submit');
        await flush();

        expect(document.body.textContent).toContain('"token": "7|secret-token"');
        expect(document.body.textContent).toContain('"server_url": "https://pos.example.com"');
        expect(document.body.textContent).toContain('shown only once');
        wrapper.unmount();
    });
});

describe('AppLayout printing alert', () => {
    it('warns people who can act on printing problems', async () => {
        const wrapper = mountAs(AppLayout, ['printers.view_health']);
        await flush();
        expect(wrapper.find('[role="alert"]').text()).toContain('1 ticket failed to print');
        wrapper.unmount();
    });

    it('does not poll or warn waiters', async () => {
        const wrapper = mountAs(AppLayout, ['orders.create']);
        await flush();
        expect(api.get).not.toHaveBeenCalledWith('/alerts');
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
        wrapper.unmount();
    });
});

void health;
