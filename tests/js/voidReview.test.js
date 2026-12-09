import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const { api, state } = vi.hoisted(() => {
    const state = { list: null };
    const api = {
        get: vi.fn(async () => structuredClone(state.list)),
        post: vi.fn(async (url) => ({ id: 1, reinstated: url.endsWith('/reject') })),
    };
    return { api, state };
});
vi.mock('../../resources/js/api', () => ({ ApiError: class extends Error {}, api }));

const { default: VoidsView } = await import('../../resources/js/views/VoidsView.vue');
const { default: VoidDialog } = await import('../../resources/js/components/corrections/VoidDialog.vue');
const { officeOf } = await import('../../resources/js/office');

const entry = (over = {}) => ({
    id: 1, created_at: '2026-12-09T08:00:00Z', business_date: '2026-12-09', order: { id: 3, number: 12, table: 'T4', status: 'open' },
    item_name: 'Primus', qty: 2, amount: 3000, reason: 'Customer changed mind', note: null, disposition: 'return_to_stock',
    voided_by: 'Alice', own: false, review_status: 'pending', reviewed_by: null, reviewed_at: null, review_note: null,
    automatic: false, reinstated: false, recoverable: true, ...over,
});
const dialog = () => document.querySelector('[role=dialog]');
const dialogButton = (text) => [...dialog().querySelectorAll('button')].find((b) => b.textContent.trim() === text);

beforeEach(() => {
    vi.clearAllMocks();
    state.list = { pending: [entry()], decided: [] };
});

describe('VoidsView', () => {
    it('belongs to the back office', () => {
        expect(officeOf('voids')).toBe('back');
    });

    it('shows who voided what, where and why', async () => {
        const wrapper = mountAs(VoidsView, ['voids.approve']);
        await flush();
        const card = wrapper.find('[data-test="void-1"]').text();
        expect(card).toContain('2 × Primus');
        expect(card).toContain('3,000 RWF');
        expect(card).toContain('Voided by Alice');
        expect(card).toContain('Table T4 · Order 12');
        expect(card).toContain('Customer changed mind');
        expect(card).toContain('Back to stock');
        wrapper.unmount();
    });

    it('never offers to decide on your own void', async () => {
        state.list.pending = [entry({ own: true })];
        const wrapper = mountAs(VoidsView, ['voids.approve']);
        await flush();
        expect(wrapper.text()).toContain('another person must review it');
        expect(wrapper.findAll('button').some((b) => b.text() === 'Approve')).toBe(false);
        wrapper.unmount();
    });

    it('approves with an optional note', async () => {
        const wrapper = mountAs(VoidsView, ['voids.approve']);
        await flush();
        wrapper.findAll('button').find((b) => b.text() === 'Approve').trigger('click');
        await flush();
        expect(dialog().textContent).toContain('The void stays as it is.');
        dialogButton('Approve').click();
        await flush();
        expect(api.post).toHaveBeenCalledWith('/voids/1/approve', { note: null });
        wrapper.unmount();
    });

    it('rejecting needs a reason and says the item goes back on the order', async () => {
        const wrapper = mountAs(VoidsView, ['voids.approve']);
        await flush();
        wrapper.findAll('button').find((b) => b.text() === 'Reject').trigger('click');
        await flush();
        expect(document.querySelector('[data-test="decide-effect"]').textContent).toContain('goes back on the order');
        expect(dialogButton('Reject').disabled).toBe(true);
        const field = dialog().querySelector('textarea');
        field.value = 'It was served';
        field.dispatchEvent(new Event('input'));
        await flush();
        dialogButton('Reject').click();
        await flush();
        expect(api.post).toHaveBeenCalledWith('/voids/1/reject', { reason: 'It was served' });
        wrapper.unmount();
    });

    it('says plainly when a rejection cannot bring the item back', async () => {
        state.list.pending = [entry({ recoverable: false, order: { id: 3, number: 12, table: 'T4', status: 'paid' } })];
        const wrapper = mountAs(VoidsView, ['voids.approve']);
        await flush();
        wrapper.findAll('button').find((b) => b.text() === 'Reject').trigger('click');
        await flush();
        expect(document.querySelector('[data-test="decide-effect"]').textContent).toContain('recorded as not recovered');
        wrapper.unmount();
    });

    it('lists decisions with the name of the person who decided', async () => {
        state.list = {
            pending: [],
            decided: [
                entry({ id: 2, review_status: 'approved', reviewed_by: 'Owner', automatic: true }),
                entry({ id: 3, review_status: 'rejected', reviewed_by: 'Bob', reinstated: true, review_note: 'It was served' }),
                entry({ id: 4, review_status: 'rejected', reviewed_by: 'Bob', reinstated: false }),
            ],
        };
        const wrapper = mountAs(VoidsView, ['voids.approve']);
        await flush();
        expect(wrapper.text()).toContain('No void is waiting.');
        await wrapper.find('[data-test="tab-decided"]').trigger('click');
        expect(wrapper.find('[data-test="void-2"]').text()).toContain('Owner: approved automatically');
        expect(wrapper.find('[data-test="void-3"]').text()).toContain('Rejected by Bob: back on the order');
        expect(wrapper.find('[data-test="void-3"]').text()).toContain('It was served');
        expect(wrapper.find('[data-test="void-4"]').text()).toContain('Rejected by Bob: not recovered');
        wrapper.unmount();
    });
});

describe('VoidDialog and review', () => {
    it('tells staff a manager reviews the void; tells the Owner it is approved at once', async () => {
        const props = { line: { id: 4, item_name: 'Cake', active_qty: 1, unit_price: 2000 }, reasons: [] };
        const staff = mountAs(VoidDialog, [], { props });
        await flush();
        expect(document.querySelector('[data-test="void-review"]').textContent).toContain('goes back on the order');
        staff.unmount();

        const owner = mountAs(VoidDialog, [], { props });
        const { useAuthStore } = await import('../../resources/js/stores/auth');
        useAuthStore().user.is_owner = true;
        await flush();
        expect(document.querySelector('[data-test="void-review"]').textContent).toContain('approved at once');
        owner.unmount();
    });
});
