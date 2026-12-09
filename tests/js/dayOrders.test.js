import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const { api, state } = vi.hoisted(() => {
    const state = { data: null };
    const api = { get: vi.fn(async () => structuredClone(state.data)) };
    return { api, state };
});
vi.mock('../../resources/js/api', () => ({ ApiError: class extends Error {}, api }));

const { default: OrdersView } = await import('../../resources/js/views/OrdersView.vue');
const { officeOf } = await import('../../resources/js/office');

const order = (over = {}) => ({
    id: 1, number: 1, status: 'open', table: 'T1', waiter: { id: 7, name: 'Alice' }, opened_at: '2026-12-09T08:00:00Z', closed_at: null,
    items: [{ name: 'Primus', qty: 2 }, { name: 'Brochette', qty: 1 }], not_sent: 0, amount: 6500, bill_total: null, ...over,
});

beforeEach(() => {
    vi.clearAllMocks();
    state.data = { date: '2026-12-09', today: '2026-12-09', all: false, orders: [order()] };
});

describe('OrdersView', () => {
    it('belongs to the front office', () => {
        expect(officeOf('orders')).toBe('front');
    });

    it("shows a waiter their own orders of the day, live", async () => {
        state.data.orders = [order({ not_sent: 1 }), order({ id: 2, number: 2, table: 'T3', status: 'paid', amount: 3500, bill_total: 3850, closed_at: '2026-12-09T09:00:00Z' })];
        const wrapper = mountAs(OrdersView, ['orders.create']);
        await flush();
        expect(api.get).toHaveBeenCalledWith('/pos/orders');
        expect(wrapper.text()).toContain('The orders you serve on this day.');
        expect(wrapper.find('[data-test="live"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="people"]').exists()).toBe(false);
        const first = wrapper.find('[data-test="order-1"]').text();
        expect(first).toContain('Order 1 · Table T1');
        expect(first).toContain('2 × Primus, 1 × Brochette');
        expect(first).toContain('1 item(s) not sent yet');
        expect(first).toContain('Open order');
        const paid = wrapper.find('[data-test="order-2"]').text();
        expect(paid).toContain('Paid');
        expect(paid).toContain('3,850 RWF'); // the bill, with its service charge
        expect(paid).not.toContain('Open order');
        expect(wrapper.text()).toContain('10,350 RWF'); // 6 500 + 3 850
        wrapper.unmount();
    });

    it("shows managers everyone's orders by person, and filters by person", async () => {
        state.data = {
            date: '2026-12-09', today: '2026-12-09', all: true,
            orders: [order(), order({ id: 2, number: 2, waiter: { id: 8, name: 'Bob' }, amount: 2000 }), order({ id: 3, number: 3, waiter: { id: 8, name: 'Bob' }, status: 'void', items: [], amount: 0 })],
        };
        const wrapper = mountAs(OrdersView, ['orders.view_all']);
        await flush();
        expect(wrapper.text()).toContain('Every order on this day, by person.');
        const chips = wrapper.find('[data-test="people"]').text();
        expect(chips).toContain('Everyone · 3');
        expect(chips).toContain('Alice · 1 · 6,500 RWF');
        expect(chips).toContain('Bob · 2 · 2,000 RWF');
        expect(wrapper.find('[data-test="order-1"]').text()).toContain('Alice');

        await wrapper.findAll('[data-test="people"] button').find((b) => b.text().startsWith('Bob')).trigger('click');
        expect(wrapper.find('[data-test="order-1"]').exists()).toBe(false);
        expect(wrapper.findAll('[data-test^="order-"]')).toHaveLength(2);
        wrapper.unmount();
    });

    it('looks at an earlier day on request, without links to change it', async () => {
        const wrapper = mountAs(OrdersView, ['orders.create']);
        await flush();
        state.data = { date: '2026-12-08', today: '2026-12-09', all: false, orders: [order()] };
        await wrapper.find('#day-orders-date').setValue('2026-12-08');
        await wrapper.find('#day-orders-date').trigger('change');
        await flush();
        expect(api.get).toHaveBeenLastCalledWith('/pos/orders?date=2026-12-08');
        expect(wrapper.find('[data-test="live"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Open order');
        expect(wrapper.findAll('button').some((b) => b.text() === 'Today')).toBe(true);
        wrapper.unmount();
    });
});
