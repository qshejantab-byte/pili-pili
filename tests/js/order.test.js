import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const WAITER = ['tables.view_assigned', 'orders.create', 'orders.edit_draft', 'orders.void_draft', 'orders.send'];

const { FakeApiError, api, state, makeOrder } = vi.hoisted(() => {
class FakeApiError extends Error {
    constructor(status, body = {}) {
        super(body.message);
        this.status = status;
        this.body = body;
        this.errors = body.errors || {};
    }
}

const state = { order: null, nextLineId: 100 };
const menu = {
    data: [{ id: 1, name: 'Food', categories: [{ id: 10, name: 'Mains', items: [{ id: 5, name: 'Brochette', price: 3500, department_id: 1 }] }] }],
};

function makeOrder() {
    return {
        id: 7, number: 3, business_date: '2026-11-30', status: 'open', table: { id: 1, name: 'T1', area: null },
        waiter: { id: 1, name: 'Alice' }, opened_at: '2026-11-30T10:00:00+02:00', total: 0, draft_count: 0, lines: [], batches: [],
    };
}
function recompute() {
    state.order.total = state.order.lines.reduce((s, l) => s + l.qty * l.unit_price, 0);
    state.order.draft_count = state.order.lines.filter((l) => l.status === 'draft').length;
    return structuredClone(state.order);
}

const api = {
    get: vi.fn(async (url) => (url === '/pos/menu' ? menu : structuredClone(state.order))),
    post: vi.fn(async (url, body) => {
        if (url.endsWith('/items')) {
            state.order.lines.push({ id: state.nextLineId++, item_id: body.item_id, item_name: 'Brochette', qty: body.qty, note: null, unit_price: 3500, base_price: 3500, price_overridden: false, status: 'draft', send_batch_id: null });
            return recompute();
        }
        if (url.endsWith('/send')) {
            state.order.lines.forEach((l) => { if (l.status === 'draft') { l.status = 'sent'; l.send_batch_id = 1; } });
            state.order.batches = [{ id: 1, sent_at: '2026-11-30T10:05:00+02:00', sent_by: { id: 1, name: 'Alice' }, print_jobs: [{ id: 1, printer: 'Kitchen', copy_no: 0, status: 'queued' }] }];
            return { batch_id: 1, replayed: false, order: recompute() };
        }
        return recompute();
    }),
    patch: vi.fn(async (url, body) => {
        const id = Number(url.split('/').pop());
        Object.assign(state.order.lines.find((l) => l.id === id), body);
        return recompute();
    }),
    put: vi.fn(),
    delete: vi.fn(),
};


    return { FakeApiError, api, state, makeOrder };
});

vi.mock('../../resources/js/api', () => ({ ApiError: FakeApiError, api }));
vi.mock('vue-router', () => ({
    useRoute: () => ({ params: { id: '7' } }),
    useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

const { default: OrderView } = await import('../../resources/js/views/OrderView.vue');

const button = (wrapper, text) => wrapper.findAll('button').find((b) => b.text().includes(text));
const settle = async () => { for (let i = 0; i < 5; i += 1) await flush(); };

beforeEach(() => {
    state.order = makeOrder();
    state.nextLineId = 100;
    vi.clearAllMocks();
});

describe('OrderView', () => {
    it('shows the families first, then the items of the chosen family', async () => {
        const wrapper = mountAs(OrderView, WAITER);
        await settle();
        expect(wrapper.text()).toContain('Choose a family');
        expect(button(wrapper, 'Brochette')).toBeUndefined();
        await button(wrapper, 'Mains').trigger('click');
        expect(button(wrapper, 'Brochette')).toBeDefined();
        await wrapper.find('[data-test="back-to-families"]').trigger('click');
        expect(button(wrapper, 'Brochette')).toBeUndefined();
        wrapper.unmount();
    });

    it('adds a line on the first tap and increases its quantity on the next taps, in order', async () => {
        const wrapper = mountAs(OrderView, WAITER);
        await settle();
        await button(wrapper, 'Mains').trigger('click');

        const tile = button(wrapper, 'Brochette');
        await tile.trigger('click');
        await tile.trigger('click');
        await tile.trigger('click');
        await settle();

        expect(api.post).toHaveBeenCalledTimes(1);
        expect(api.post.mock.calls[0][1]).toMatchObject({ item_id: 5, qty: 1, client_uuid: expect.stringMatching(/^[0-9a-f-]{36}$/) });
        expect(api.patch.mock.calls.map((c) => c[1].qty)).toEqual([2, 3]);
        expect(wrapper.text()).toContain('10,500 RWF');
        wrapper.unmount();
    });

    it('reuses the same id when Send is retried after a lost answer, so it can never send twice', async () => {
        const wrapper = mountAs(OrderView, WAITER);
        await settle();
        await button(wrapper, 'Mains').trigger('click');
        await button(wrapper, 'Brochette').trigger('click');
        await settle();

        const realPost = api.post.getMockImplementation();
        api.post.mockImplementationOnce(async () => { throw new TypeError('Failed to fetch'); });
        await button(wrapper, 'Send 1 item').trigger('click');
        await settle();
        expect(wrapper.text()).toContain('Cannot reach the server');

        api.post.mockImplementation(realPost);
        await button(wrapper, 'Send 1 item').trigger('click');
        await settle();

        const sends = api.post.mock.calls.filter((c) => c[0].endsWith('/send'));
        expect(sends).toHaveLength(2);
        expect(sends[0][1].client_uuid).toBe(sends[1][1].client_uuid);
        expect(wrapper.text()).toContain('Sent to the kitchen and bar.');
        expect(wrapper.text()).toContain('1× Brochette');
        wrapper.unmount();
    });

    it('sends the optional note for the whole send with it, then clears it', async () => {
        const wrapper = mountAs(OrderView, WAITER);
        await settle();
        await button(wrapper, 'Mains').trigger('click');
        await button(wrapper, 'Brochette').trigger('click');
        await settle();
        await wrapper.find('[data-test="send-note"]').setValue(' Serve together ');
        await button(wrapper, 'Send 1 item').trigger('click');
        await settle();
        const send = api.post.mock.calls.find((c) => c[0].endsWith('/send'));
        expect(send[1].note).toBe('Serve together');
        wrapper.unmount();
    });

    it('shows the server message and reloads when another device changed the order', async () => {
        const wrapper = mountAs(OrderView, WAITER);
        await settle();
        api.post.mockImplementationOnce(async () => { throw new FakeApiError(409, { message: 'This order can no longer be changed here. Reload it.', code: 'order_not_open' }); });
        state.order.status = 'void';

        await button(wrapper, 'Mains').trigger('click');
        await button(wrapper, 'Brochette').trigger('click');
        await settle();

        expect(wrapper.text()).toContain('can no longer be changed');
        expect(wrapper.text()).toContain('This order is closed');
        expect(api.get).toHaveBeenCalledWith('/orders/7');
        wrapper.unmount();
    });

    it('hides Send and line controls the user is not allowed to use', async () => {
        state.order.lines.push({ id: 1, item_id: 5, item_name: 'Brochette', qty: 1, note: null, unit_price: 3500, base_price: 3500, price_overridden: false, status: 'draft', send_batch_id: null });
        const wrapper = mountAs(OrderView, ['tables.view_assigned', 'orders.create']);
        await settle();

        expect(button(wrapper, 'Send')).toBeUndefined();
        expect(wrapper.find('[aria-label="Remove Brochette"]').exists()).toBe(false);
        expect(wrapper.find('[aria-label="One more Brochette"]').attributes('disabled')).toBeDefined();
        wrapper.unmount();
    });
});
