import { describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const menuTree = {
    data: [{
        id: 1, name: 'Drinks', active: true, sort_order: 0,
        categories: [{
            id: 10, menu_id: 1, name: 'Beer', active: true, sort_order: 0,
            items: [
                { id: 100, category_id: 10, department_id: 5, name: 'Primus', base_price: 1500, track_stock: false, active: true },
                { id: 101, category_id: 10, department_id: 5, name: 'Old stock', base_price: 900, track_stock: true, active: false, stock: { unit: 'bottle', balance: '12', status: 'low', min_level: '24' } },
            ],
        }],
    }],
};
const responses = {
    '/menu': menuTree,
    '/departments': { data: [{ id: 5, name: 'Bar', active: true, printer_id: null, printer: null, items_count: 2 }] },
    '/printers': { data: [] },
    '/dashboard': {
        business_date: '2026-12-04', window: {}, previous_day_open: null,
        sales: { net: 13200, orders: 1, paid: 13200, outstanding: 0, voided: 1500, discounts: 0, by_method: { cash: 9200, momo: 4000, card: 0 }, money_net: 13200, refunds_due: 0, promotions_absorbed: 500, reconciled: true, closed: false },
        by_hour: { 18: 9200, 19: 4000 }, tables: { free: 3, occupied: 2, billed: 1 }, open_orders: 3,
        shifts: [{ id: 1, user: 'Bob', opened_at: '2026-12-04T16:00:00+02:00', expected_cash: 29200 }],
        pending_payments: 2, printing: { printers: 3, down: 0, failed: 0, stuck: 0, agent_online: true }, active_rules: [{ id: 1, name: 'Happy hour' }],
    },
    '/tables': {
        data: [
            { id: 1, name: 'T10', area: 'Terrace', seats: 4, active: true, status: 'free' },
            { id: 2, name: 'T2', area: 'Terrace', seats: 4, active: true, status: 'free' },
            { id: 3, name: 'B1', area: null, seats: null, active: false, status: 'free' },
        ],
    },
};

vi.mock('../../resources/js/api', () => ({
    ApiError: class extends Error {},
    api: {
        get: vi.fn((url) => Promise.resolve(responses[url])),
        post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn(),
    },
}));

const { default: HomeView } = await import('../../resources/js/views/HomeView.vue');
const { default: AccountView } = await import('../../resources/js/views/AccountView.vue');
const { default: MenuView } = await import('../../resources/js/views/MenuView.vue');
const { default: TablesView } = await import('../../resources/js/views/TablesView.vue');

describe('HomeView', () => {
    it('shows the figures the server sends, what needs attention, and only the allowed shortcuts', async () => {
        const wrapper = mountAs(HomeView, ['reports.dayclose', 'payments.confirm', 'tables.view_all']);
        await flush();
        expect(wrapper.text()).toContain('13,200 RWF');
        expect(wrapper.text()).toContain('2 card/MoMo payments wait for confirmation');
        expect(wrapper.text()).toContain('Promotions cost the venue 500 RWF today');
        expect(wrapper.text()).toContain('nothing is owed by sponsors');
        expect(wrapper.text()).toContain('Happy hour');
        expect(wrapper.text()).toContain('Bob');
        expect(wrapper.text()).toContain('Confirm payments');
        expect(wrapper.text()).not.toContain('Pricing');
    });
});

describe('AccountView', () => {
    it('shows readable permission names, not raw keys', () => {
        const wrapper = mountAs(AccountView, ['tables.view_all', 'orders.send']);
        expect(wrapper.text()).toContain('See all tables');
        expect(wrapper.text()).toContain('Send to kitchen and bar');
        expect(wrapper.text()).not.toContain('perm.');
    });

    it('translates them in French', () => {
        const wrapper = mountAs(AccountView, ['orders.send'], { locale: 'fr' });
        expect(wrapper.text()).not.toContain('perm.');
        expect(wrapper.text()).not.toContain('Send to kitchen');
    });
});

describe('MenuView', () => {
    it('lists items with formatted prices and marks inactive ones', async () => {
        const wrapper = mountAs(MenuView, ['menu.manage', 'prices.manage']);
        await flush();
        expect(wrapper.text()).toContain('Primus');
        expect(wrapper.text()).toContain('1,500 RWF');
        expect(wrapper.find('.line-through').text()).toBe('Old stock');
        expect(wrapper.text()).toContain('Add item');
    });

    it('locks the price for a menu editor without the price permission', async () => {
        const wrapper = mountAs(MenuView, ['menu.manage']);
        await flush();
        expect(wrapper.find('[data-test="add-item"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Adding items also needs');

        await wrapper.findAll('button').find((b) => b.text().includes('Primus')).trigger('click');
        expect(document.querySelector('#eprice').disabled).toBe(true);
        expect(document.querySelector('#ename').disabled).toBe(false);
        wrapper.unmount();
    });

    it('lets a price manager change only the price', async () => {
        const wrapper = mountAs(MenuView, ['prices.manage']);
        await flush();
        await wrapper.findAll('button').find((b) => b.text().includes('Primus')).trigger('click');
        expect(document.querySelector('#eprice').disabled).toBe(false);
        expect(document.querySelector('#ename').disabled).toBe(true);
        expect(document.querySelector('#edept').disabled).toBe(true);
        wrapper.unmount();
    });

    it('shows the stock of items sold as they are and saves the stock part with the item', async () => {
        const { api } = await import('../../resources/js/api');
        api.patch.mockResolvedValueOnce({ id: 100, category_id: 10 });
        const wrapper = mountAs(MenuView, ['menu.manage', 'prices.manage', 'stock.manage']);
        await flush();
        expect(wrapper.find('[data-test="item-stock"]').text()).toBe('12 bottle');

        await wrapper.findAll('button').find((b) => b.text().includes('Primus')).trigger('click');
        document.querySelector('[data-test="track-stock"]').click();
        await flush();
        const qty = document.querySelector('[data-test="stock-quantity"]');
        qty.value = '24';
        qty.dispatchEvent(new Event('input'));
        qty.closest('form').dispatchEvent(new Event('submit'));
        await flush();
        expect(api.patch).toHaveBeenCalledWith('/items/100', expect.objectContaining({ stock: { track: true, unit: 'bottle', per_sale: '1', quantity: '24', min_level: '' } }));
        wrapper.unmount();
    });

    it('keeps the stock part locked without the stock permission', async () => {
        const wrapper = mountAs(MenuView, ['menu.manage', 'prices.manage']);
        await flush();
        await wrapper.findAll('button').find((b) => b.text().includes('Primus')).trigger('click');
        expect(document.querySelector('[data-test="stock-part"]').disabled).toBe(true);
        wrapper.unmount();
    });

    it('finds items by search', async () => {
        const wrapper = mountAs(MenuView, ['menu.manage', 'prices.manage']);
        await flush();
        await wrapper.find('#msearch').setValue('prim');
        expect(wrapper.find('[data-test="families"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Beer');
        await wrapper.find('#msearch').setValue('zzz');
        expect(wrapper.text()).toContain('No item matches.');
    });
});

describe('TablesView', () => {
    it('groups tables by area in natural order, with the no-area group last', async () => {
        const wrapper = mountAs(TablesView, ['tables.manage']);
        await flush();
        const headings = wrapper.findAll('h2').map((h) => h.text());
        expect(headings[0]).toContain('Terrace');
        expect(headings[1]).toContain('No area');

        const names = wrapper.findAll('ul li button span.text-lg').map((s) => s.text());
        expect(names).toEqual(['T2', 'T10', 'B1']);
    });

    it('previews a numbered range before creating it', async () => {
        const wrapper = mountAs(TablesView, ['tables.manage']);
        await flush();
        await wrapper.findAll('button').find((b) => b.text().includes('Add several')).trigger('click');
        expect(document.body.textContent).toContain('Creates 10 tables: T1 to T10.');
        wrapper.unmount();
    });
});
