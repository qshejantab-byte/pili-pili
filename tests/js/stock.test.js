import { DOMWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';
import { convert, fromMicro, toMicro } from '../../resources/js/stock';

/** Dialogs are teleported to <body>: find their fields there. */
const inDialog = (selector) => new DOMWrapper(document.querySelector(selector));
const allInDialog = (selector) => [...document.querySelectorAll(selector)];

const UNITS = { g: { kind: 'mass', factor: 1 }, kg: { kind: 'mass', factor: 1000 }, l: { kind: 'volume', factor: 1000 }, ml: { kind: 'volume', factor: 1 }, bottle: { kind: 'bottle', factor: 1 } };
const item = (over) => ({ id: 1, name: 'Beef', unit: 'kg', units: ['g', 'kg'], active: true, balance: '9.5', balance_base: '9500.000', min_level: '3', status: 'ok', counted_at: '2026-12-01T10:00:00+02:00', last_movement_at: null, ...over });
const ITEMS = [
    item(),
    item({ id: 2, name: 'Cooking oil', unit: 'l', units: ['ml', 'l'], balance: '0.4', min_level: '1', status: 'low' }),
    item({ id: 3, name: 'Primus bottle', unit: 'bottle', units: ['bottle'], balance: '0', min_level: null, status: 'out' }),
    item({ id: 4, name: 'Salt', unit: 'g', units: ['g', 'kg'], balance: '0', min_level: null, status: 'unknown', counted_at: null }),
];

vi.mock('../../resources/js/api', () => ({
    ApiError: class extends Error {},
    api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));
const { api } = await import('../../resources/js/api');
const { default: StockView } = await import('../../resources/js/views/StockView.vue');
const { default: StockMoveDialog } = await import('../../resources/js/components/stock/StockMoveDialog.vue');
const { default: RecipesPanel } = await import('../../resources/js/components/stock/RecipesPanel.vue');
const { default: StockReport } = await import('../../resources/js/components/stock/StockReport.vue');

beforeEach(() => {
    vi.clearAllMocks();
    api.get.mockImplementation((url) => Promise.resolve(url === '/stock' ? { units: UNITS, items: ITEMS } : { data: [], last_page: 1, total: 0 }));
});

describe('exact quantities', () => {
    it('adds and converts without floating point', () => {
        expect(fromMicro(toMicro('0.1') + toMicro('0.2'))).toBe('0.3');
        expect(fromMicro(toMicro('9,5') - toMicro('9.8'))).toBe('-0.3');
        expect(fromMicro(convert('250', 'g', 'kg', UNITS))).toBe('0.25');
        expect(toMicro('abc')).toBeNull();
        expect(toMicro('1e3')).toBeNull();
    });
});

describe('StockView', () => {
    it('shows levels with clear statuses and the alert, and only the allowed actions', async () => {
        const wrapper = mountAs(StockView, ['stock.view', 'stock.receive']);
        await flush();
        const text = wrapper.text();
        expect(text).toContain('2 stock items are low or out');
        expect(text).toContain('9.5 kg');
        expect(text).toContain('Not counted yet');
        expect(text).toContain('the level is unknown, which is not the same as zero');
        expect(wrapper.find('[data-test="receive-Beef"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="count-Beef"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="adjust-Beef"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="new-stock-item"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="tab-report"]').exists()).toBe(false);

        await wrapper.findAll('.chip')[1].trigger('click'); // low or out
        expect(wrapper.text()).not.toContain('Beef');
        expect(wrapper.text()).toContain('Cooking oil');
        wrapper.unmount();
    });

    it('offers a first count for an item never counted, and management actions with the right permissions', async () => {
        const wrapper = mountAs(StockView, ['stock.manage', 'stock.count', 'stock.adjust', 'reports.stock']);
        await flush();
        expect(wrapper.find('[data-test="opening-Salt"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="count-Beef"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="waste-Beef"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="new-stock-item"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="tab-report"]').exists()).toBe(true);
        wrapper.unmount();
    });

    it('is fully translated in French', async () => {
        const wrapper = mountAs(StockView, ['stock.view', 'stock.count'], { locale: 'fr' });
        await flush();
        expect(wrapper.text()).toContain('Pas encore compté');
        expect(wrapper.text()).toContain('Inventaire');
        expect(wrapper.text()).not.toMatch(/stock\.[a-z]/);
        wrapper.unmount();
    });
});

describe('StockMoveDialog', () => {
    it('shows the count difference and needs a confirmation and a reason before posting', async () => {
        api.post.mockResolvedValue({ item: item({ balance: '9.2' }), movement: {} });
        const wrapper = mountAs(StockMoveDialog, ['stock.count'], { props: { item: item(), type: 'count', units: UNITS } });
        await inDialog('[data-test="move-qty"]').setValue('9200');
        await inDialog('#move-unit').setValue('g');
        expect(inDialog('[data-test="variance"]').text()).toContain('-0.3 kg');
        const save = () => document.querySelector('[data-test="move-save"]');
        expect(save().disabled).toBe(true);
        await inDialog('[data-test="move-reason"]').setValue('Weekly count');
        expect(save().disabled).toBe(true);
        await inDialog('[data-test="confirm-variance"]').setValue(true);
        expect(save().disabled).toBe(false);
        await inDialog('#stock-move').trigger('submit');
        await flush();
        expect(api.post).toHaveBeenCalledWith('/stock/items/1/movements', expect.objectContaining({
            type: 'count', quantity: '9200', unit: 'g', reason: 'Weekly count', seen_balance: '9500.000',
        }));
        expect(wrapper.emitted('saved')[0][0].balance).toBe('9.2');
        wrapper.unmount();
    });

    it('sends the same request id when Save is pressed again', async () => {
        api.post.mockRejectedValueOnce(new TypeError('network')).mockResolvedValueOnce({ item: item(), movement: {} });
        const wrapper = mountAs(StockMoveDialog, ['stock.receive'], { props: { item: item(), type: 'receive', units: UNITS } });
        await inDialog('[data-test="move-qty"]').setValue('5');
        await inDialog('#stock-move').trigger('submit');
        await flush();
        await inDialog('#stock-move').trigger('submit');
        await flush();
        const [first, second] = api.post.mock.calls.map((c) => c[1].client_uuid);
        expect(second).toBe(first);
        wrapper.unmount();
    });
});

describe('RecipesPanel', () => {
    it('edits a recipe with units of the right kind and saves the lines', async () => {
        api.get.mockImplementation((url) => Promise.resolve(url === '/recipes'
            ? { items: [{ id: 100, name: 'Brochette', category: 'Mains', active: true, recipe: null }] }
            : { current_id: null, versions: [] }));
        api.put.mockResolvedValue({ recipe: { id: 9, version: 1, lines: [] } });
        const wrapper = mountAs(RecipesPanel, ['stock.recipes'], { props: { stock: ITEMS, units: UNITS } });
        await flush();
        expect(wrapper.text()).toContain('No recipe: uses no stock');
        await wrapper.find('[data-test="recipe-Brochette"]').trigger('click');
        await flush();
        await inDialog('[data-test="recipe-add-line"]').trigger('click');
        await inDialog('#rl-item-0').setValue('1');
        expect(allInDialog('#rl-unit-0 option').map((o) => o.value)).toEqual(['g', 'kg']);
        await inDialog('#rl-unit-0').setValue('g');
        await inDialog('#rl-qty-0').setValue('200');
        await inDialog('#recipe-form').trigger('submit');
        await flush();
        expect(api.put).toHaveBeenCalledWith('/recipes/100', { lines: [{ stock_item_id: 1, quantity: '200', unit: 'g' }] });
        wrapper.unmount();
    });
});

describe('StockReport', () => {
    it('shows the totals and the ledger check', async () => {
        api.get.mockResolvedValue({
            from: '2026-12-01', to: '2026-12-01', mismatches: [],
            items: [{ id: 1, name: 'Beef', unit: 'kg', status: 'ok', balance: '9.4', sent: '1', returned: '0.2', wasted_after_send: '0.4', consumed: '0.4', wasted: '0.4', received: '0', adjusted: '0', count_variance: '0', moved: true }],
        });
        const wrapper = mountAs(StockReport, ['reports.stock']);
        await flush();
        expect(wrapper.find('[data-test="ledger-ok"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="stock-report"]').text()).toContain('Beef');
        expect(wrapper.text()).toContain('Used = sent − back from voids − waste after sending.');
        wrapper.unmount();
    });
});
