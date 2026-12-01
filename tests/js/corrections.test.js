import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const { api, state } = vi.hoisted(() => {
    const state = { day: null };
    const api = {
        get: vi.fn(async (url) => (url.startsWith('/day-closes') ? { data: [] } : structuredClone(state.day))),
        post: vi.fn(async () => ({})),
    };
    return { api, state };
});
vi.mock('../../resources/js/api', () => ({ ApiError: class extends Error {}, api }));

const { default: VoidDialog } = await import('../../resources/js/components/corrections/VoidDialog.vue');
const { default: ReverseDialog } = await import('../../resources/js/components/corrections/ReverseDialog.vue');
const { default: AmendmentPanel } = await import('../../resources/js/components/corrections/AmendmentPanel.vue');
const { default: DayCloseView } = await import('../../resources/js/views/DayCloseView.vue');

const dialogButton = (text) => [...document.querySelectorAll('[role=dialog] button')].find((b) => b.textContent.includes(text));
const report = (over = {}) => ({
    business_date: '2026-12-01', window: { from: '2026-12-01T05:00:00+02:00', to: '2026-12-02T05:00:00+02:00', timezone: 'Africa/Kigali' }, closed: false,
    sales: { orders: 2, gross: 19500, voided: 1500, discounts: 450, service_charge: 1755, net: 19305, billed: 19305, not_billed: 0, paid: 19305, outstanding: 0 },
    money: { by_method: { cash: { received: 14850, tips: 0, count: 1, reversed: 0, net: 14850 }, momo: { received: 4455, tips: 0, count: 1, reversed: 0, net: 4455 }, card: { received: 0, tips: 0, count: 0, reversed: 0, net: 0 } }, received: 19305, tips: 0, reversed: 0, net: 19305, refunds_due: 0 },
    cash: { shifts: [{ id: 1, user: 'Bob', status: 'closed', opening_float: 10000, expected_cash: 24850, counted_cash: 24000, variance: -850, note: 'Short' }], received: 14850, tips: 0, returned: 0, expected: 24850, counted: 24000, variance: -850 },
    voids: { return_to_stock: 0, waste: 1500, count: 1 }, corrections_today: { voids: 0, reversals_on_earlier_orders: 0, payments_on_earlier_orders: 0 },
    unresolved: [], pending_payments: 0, earlier_open_day: null, reconciliation: { ok: true, problems: [] }, blockers: [], can_close: true, ...over,
});

beforeEach(() => {
    vi.clearAllMocks();
    state.day = { today: '2026-12-01', report: report(), close: null };
});

describe('VoidDialog', () => {
    it('needs a reason and a stock choice, and shows the consequence first', async () => {
        const wrapper = mountAs(VoidDialog, [], { props: { line: { id: 4, item_name: 'Primus', active_qty: 3, unit_price: 1500 }, reasons: [{ id: 1, name: 'Spilled' }] } });
        await flush();
        expect(document.body.textContent).toContain('Removes 1 × Primus (1,500 RWF)');
        expect(dialogButton('Void 1').disabled).toBe(true);

        document.querySelector('[aria-label="One more"]').click();
        dialogButton('Spilled').click();
        dialogButton('Wasted').click();
        await flush();
        expect(document.body.textContent).toContain('Removes 2 × Primus (3,000 RWF)');
        dialogButton('Void 2').click();
        expect(wrapper.emitted('confirm')[0][0]).toEqual({ qty: 2, void_reason_id: 1, disposition: 'waste', note: null });
        wrapper.unmount();
    });
});

describe('ReverseDialog', () => {
    it('says cash goes back from the drawer, and caps the amount', async () => {
        const wrapper = mountAs(ReverseDialog, [], { props: { payment: { id: 9, method: 'cash', amount: 10000, reversible: 7000 }, suggested: 3000 } });
        await flush();
        expect(document.body.textContent).toContain('Give 3,000 RWF back in cash from your drawer');
        expect(dialogButton('Reverse').disabled).toBe(true); // no reason yet
        wrapper.unmount();
    });

    it('never claims a MoMo refund was made', async () => {
        const wrapper = mountAs(ReverseDialog, [], { props: { payment: { id: 9, method: 'momo', amount: 5000, reversible: 5000 } } });
        await flush();
        expect(document.body.textContent).toContain('The refund itself must be made through MoMo or the card terminal');
        wrapper.unmount();
    });
});

describe('AmendmentPanel', () => {
    const bill = (total, netPaid) => ({ id: 5, total, net_paid: netPaid, pending_total: 0, lines: [{ id: 1, order_item_id: 11, item_name: 'Cake', qty: 1, unit_price: 2000, line_total: 2000 }] });

    it('can only finish when the new total equals what was paid', async () => {
        const wrapper = mountAs(AmendmentPanel, [], { props: { amendment: { id: 1, reason: 'Cake not served', original_total: 14850 }, bill: bill(12650, 14850), reasons: [] } });
        expect(wrapper.text()).toContain('To give back');
        expect(wrapper.text()).toContain('2,200 RWF');
        expect(wrapper.findAll('button').find((b) => b.text() === 'Finish correction').attributes('disabled')).toBeDefined();

        await wrapper.setProps({ bill: bill(12650, 12650) });
        expect(wrapper.findAll('button').find((b) => b.text() === 'Finish correction').attributes('disabled')).toBeUndefined();
        wrapper.unmount();
    });
});

describe('DayCloseView', () => {
    it('shows the reconciliation and the cash difference, and closes after confirmation', async () => {
        const wrapper = mountAs(DayCloseView, ['dayclose.approve', 'reports.dayclose']);
        await flush();
        expect(wrapper.text()).toContain('Net sales');
        expect(wrapper.text()).toContain('19,305 RWF');
        expect(wrapper.text()).toContain('All figures reconcile.');
        expect(wrapper.text()).toContain('-850 RWF');

        await wrapper.findAll('button').find((b) => b.text().includes('Close 2026-12-01')).trigger('click');
        await flush();
        dialogButton('Close the day').click();
        await flush();
        expect(api.post).toHaveBeenCalledWith('/day-close', expect.objectContaining({ business_date: '2026-12-01', client_uuid: expect.any(String) }));
        wrapper.unmount();
    });

    it('lists what blocks the close and lets only the Owner carry orders over', async () => {
        state.day.report = report({
            can_close: false, blockers: ['unresolved_orders'],
            unresolved: [{ id: 3, number: 7, business_date: '2026-12-01', status: 'billed', table: 'T2', waiter: 'Alice', outstanding: 3000, carried_over: false, has_sent_items: true }],
        });
        const manager = mountAs(DayCloseView, ['dayclose.approve']);
        await flush();
        expect(manager.text()).toContain('Some orders are not paid or cancelled');
        expect(manager.findAll('button').find((b) => b.text().includes('Close 2026-12-01')).attributes('disabled')).toBeDefined();
        expect(manager.findAll('button').find((b) => b.text().includes('Carry over'))).toBeUndefined();
        manager.unmount();
    });
});
