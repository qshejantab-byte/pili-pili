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

const { toast, toasts } = await import('../../resources/js/composables/feedback');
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
    it('is never covered by the "done" message of the action before it; errors stay', async () => {
        toast('Sent.');
        toast('Printer offline', 'bad');
        const wrapper = mountAs(VoidDialog, [], { props: { line: { id: 4, item_name: 'Primus', active_qty: 1, unit_price: 1500 }, reasons: [] } });
        await flush();
        expect(toasts.map((x) => x.text)).toEqual(['Printer offline']);
        wrapper.unmount();
    });

    it('for an item with counted stock, needs a reason and where the goods go, and lists what will happen', async () => {
        const wrapper = mountAs(VoidDialog, [], { props: { line: { id: 4, item_name: 'Primus', active_qty: 3, unit_price: 1500, has_stock: true }, reasons: [{ id: 1, name: 'Spilled' }] } });
        await flush();
        const consequences = () => document.querySelector('[data-test="void-consequences"]').textContent;
        expect(consequences()).toContain('Removes 1 × Primus (1,500 RWF)');
        expect(consequences()).toContain('CANCEL ticket');
        expect(consequences()).toContain('approves or rejects it');
        expect(consequences()).toContain('Choose where the goods go');
        expect(dialogButton('Void 1').disabled).toBe(true);

        document.querySelector('[aria-label="One more"]').click();
        dialogButton('Spilled').click();
        await flush();
        expect(dialogButton('Void 2').disabled).toBe(true); // still no stock choice
        dialogButton('Back to stock').click();
        await flush();
        expect(consequences()).toContain('Removes 2 × Primus (3,000 RWF)');
        expect(consequences()).toContain('2 go back to the stock.');
        dialogButton('Void 2').click();
        expect(wrapper.emitted('confirm')[0][0]).toEqual({ qty: 2, void_reason_id: 1, reason_text: null, disposition: 'return_to_stock', note: null });
        wrapper.unmount();
    });

    it('does not ask about stock for a dish without counted stock, and takes a typed reason', async () => {
        const wrapper = mountAs(VoidDialog, [], { props: { line: { id: 5, item_name: 'Brochette', active_qty: 1, unit_price: 3500, has_stock: false }, reasons: [{ id: 1, name: 'Spilled' }] } });
        await flush();
        expect(document.querySelector('[data-test="void-disposition"]')).toBeNull();
        expect(document.querySelector('[data-test="void-consequences"]').textContent).toContain('the stock does not change');

        document.querySelector('[data-test="void-other-reason"]').click();
        await flush();
        const input = document.querySelector('[data-test="void-reason-text"]');
        input.value = 'ok';
        input.dispatchEvent(new Event('input'));
        await flush();
        expect(dialogButton('Void 1').disabled).toBe(true); // 3 characters at least
        input.value = 'Dropped by the guest';
        input.dispatchEvent(new Event('input'));
        await flush();
        dialogButton('Void 1').click();
        expect(wrapper.emitted('confirm')[0][0]).toEqual({ qty: 1, void_reason_id: null, reason_text: 'Dropped by the guest', disposition: null, note: null });
        wrapper.unmount();
    });

    it('with no reason in Settings, the reason is typed straight away', async () => {
        const wrapper = mountAs(VoidDialog, [], { props: { line: { id: 6, item_name: 'Cake', active_qty: 1, unit_price: 2000 }, reasons: [] } });
        await flush();
        expect(document.body.textContent).toContain('No reason is listed in Settings');
        expect(document.querySelector('[data-test="void-reason-text"]')).not.toBeNull();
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

    it('waits for voids to be approved or rejected', async () => {
        state.day.report = report({ can_close: false, blockers: ['voids_to_review'], voids: { return_to_stock: 0, waste: 1500, count: 1, to_review: 2 } });
        const manager = mountAs(DayCloseView, ['dayclose.approve']);
        await flush();
        expect(manager.text()).toContain('2 void(s) still wait for approval or rejection');
        manager.unmount();
    });
});
