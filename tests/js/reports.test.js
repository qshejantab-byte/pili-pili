import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const SUMMARY = {
    report: 'summary', from: '2026-12-04', to: '2026-12-04',
    cards: [{ key: 'net_sales', value: 19305, type: 'money' }, { key: 'orders', value: 2, type: 'int' }],
    tables: [
        { key: 'sales', columns: [{ key: 'line', type: 'text', translate: true }, { key: 'amount', type: 'money', translate: false }], rows: [{ line: 'gross', amount: 19500 }, { line: 'voided', amount: -1500 }], totals: null },
        { key: 'by_method', columns: [{ key: 'method', type: 'text', translate: true }, { key: 'received', type: 'money', translate: false }], rows: [{ method: 'cash', received: 14850 }, { method: 'momo', received: 1000 }], totals: { received: 15850 } },
    ],
};
const DASHBOARD = {
    business_date: '2026-12-04', window: {}, previous_day_open: null,
    sales: { net: 19305, orders: 2, paid: 0, outstanding: 0, voided: 0, discounts: 0, by_method: { cash: 0, momo: 0, card: 0 }, money_net: 0, refunds_due: 0, promotions_absorbed: 0, reconciled: true, closed: false },
    by_hour: {}, average_order: 9652, trend: [{ date: '2026-12-03', net_sales: 0, collected: 0 }, { date: '2026-12-04', net_sales: 19305, collected: 18305 }],
    top_items: [{ item: 'Primus', sold: 6, item_sales: 9000 }], staff: [{ name: 'Ana', orders: 2, item_sales: 18000 }],
    departments: [{ department: 'Bar', item_sales: 9000, share: 5000 }], refunds_today: { reversed: 1000, outstanding: 1000 },
    electronic_issues: { pending: 0, failed_today: 0, open_incidents: 1 }, sync_conflicts: 0,
};

vi.mock('../../resources/js/api', () => ({
    ApiError: class extends Error {},
    api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));
vi.mock('vue-router', async (original) => ({ ...(await original()), useRoute: () => ({ query: {} }), useRouter: () => ({ replace: vi.fn() }) }));
const { api } = await import('../../resources/js/api');
const { default: ReportsView } = await import('../../resources/js/views/ReportsView.vue');
const { default: ImportView } = await import('../../resources/js/views/ImportView.vue');
const { default: HomeView } = await import('../../resources/js/views/HomeView.vue');

beforeEach(() => vi.clearAllMocks());

describe('ReportsView', () => {
    it('shows only the reports the person may see, with translated and formatted figures', async () => {
        api.get.mockResolvedValue(SUMMARY);
        const wrapper = mountAs(ReportsView, ['reports.sales', 'reports.payments']);
        await flush();
        const tabs = wrapper.findAll('[role=tab]').map((b) => b.text());
        expect(tabs).toEqual(['Summary', 'By hour', 'By item', 'By staff', 'Payment methods', 'Refunds and reversals', 'Electronic payments']);
        expect(api.get).toHaveBeenCalledWith(expect.stringMatching(/^\/reports\/summary\?from=\d{4}-\d{2}-\d{2}&to=/));
        expect(wrapper.find('[data-test="card-net_sales"]').text()).toContain('19,305 RWF');
        expect(wrapper.text()).toContain('Items sent');
        expect(wrapper.text()).toContain('MTN MoMo');
        expect(wrapper.find('[data-test="table-by_method"] tfoot').text()).toContain('15,850 RWF');
        wrapper.unmount();
    });

    it('exports every table as CSV with translated headers and raw numbers', async () => {
        api.get.mockResolvedValue(SUMMARY);
        let csv = '';
        globalThis.URL.createObjectURL = vi.fn((blob) => { blob.text().then((x) => { csv = x; }); return 'blob:x'; });
        globalThis.URL.revokeObjectURL = vi.fn();
        const wrapper = mountAs(ReportsView, ['reports.sales'], { locale: 'fr' });
        await flush();
        await wrapper.find('[data-test="report-csv"]').trigger('click');
        await flush();
        expect(csv).toContain('Moyen,Reçu');
        expect(csv).toContain('Espèces,14850');
        wrapper.unmount();
    });
});

describe('ImportView', () => {
    it('checks a file, lists every problem, and offers the import only for a clean file', async () => {
        api.post.mockResolvedValueOnce({ kind: 'menu', rows: 2, valid: false, imported: false, errors: [{ row: 3, column: 'price', message: 'Enter the price' }], warnings: [], preview: [] })
            .mockResolvedValueOnce({ kind: 'menu', rows: 2, valid: true, imported: false, errors: [], warnings: ['Department "Bar" will be created without a printer.'], preview: [{ family: 'Beer', item: 'Primus' }] })
            .mockResolvedValueOnce({ kind: 'menu', rows: 2, valid: true, imported: true, errors: [], warnings: [], preview: [] });
        const locked = mountAs(ImportView, ['menu.manage', 'prices.manage']);
        expect(locked.find('[data-test="import-locked"]').exists()).toBe(true);
        locked.unmount();
        const wrapper = mountAs(ImportView, ['menu.manage', 'prices.manage', 'stock.manage']);
        expect(wrapper.find('[data-test="import-locked"]').exists()).toBe(false);
        const input = wrapper.find('[data-test="import-file"]');
        Object.defineProperty(input.element, 'files', { value: [new File(['family,item'], 'products.csv', { type: 'text/csv' })] });
        await input.trigger('change');

        await wrapper.find('[data-test="import-check"]').trigger('click');
        await flush();
        expect(wrapper.find('[data-test="import-errors"]').text()).toContain('Row 3 · price: Enter the price');
        expect(wrapper.find('[data-test="import-go"]').exists()).toBe(false);

        await wrapper.find('[data-test="import-check"]').trigger('click');
        await flush();
        expect(wrapper.text()).toContain('will be created without a printer');
        await wrapper.find('[data-test="import-go"]').trigger('click');
        await flush();
        expect(api.post.mock.calls.map((c) => c[1].get('mode'))).toEqual(['check', 'check', 'import']);
        expect(wrapper.find('[data-test="import-done"]').exists()).toBe(true);
        wrapper.unmount();
    });
});

describe('HomeView performance panels', () => {
    it('shows trend, best sellers, staff, departments and payment issues from the server', async () => {
        api.get.mockResolvedValue(DASHBOARD);
        const wrapper = mountAs(HomeView, ['reports.sales', 'reports.department', 'reports.payments']);
        await flush();
        const text = wrapper.text();
        expect(text).toContain('Average order 9,652 RWF');
        expect(text).toContain('Best sellers today');
        expect(text).toContain('Primus');
        expect(text).toContain('1 payment mismatch to check');
        expect(text).toContain('Refunds still owed: 1,000 RWF');
        wrapper.unmount();
    });

    it('shows none of it when the server sends none of it (waiter)', async () => {
        api.get.mockResolvedValue({ business_date: '2026-12-04', window: {}, previous_day_open: null });
        const wrapper = mountAs(HomeView, ['orders.create']);
        await flush();
        expect(wrapper.find('[data-test="performance"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('RWF');
        wrapper.unmount();
    });
});
