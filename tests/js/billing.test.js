import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const { api, state, FakeApiError } = vi.hoisted(() => {
    class FakeApiError extends Error {
        constructor(status, body = {}) {
            super(body.message);
            this.status = status;
            this.body = body;
            this.errors = body.errors || {};
        }
    }
    const state = { billing: null };
    const api = {
        get: vi.fn(async () => structuredClone(state.billing)),
        post: vi.fn(async () => ({ status: 'confirmed' })),
    };
    return { api, state, FakeApiError };
});

vi.mock('../../resources/js/api', () => ({ ApiError: FakeApiError, api }));
vi.mock('vue-router', () => ({
    useRoute: () => ({ params: { id: '7' }, name: 'bill' }),
    useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}));

const { default: PaymentPanel } = await import('../../resources/js/components/billing/PaymentPanel.vue');
const { default: SplitDialog } = await import('../../resources/js/components/billing/SplitDialog.vue');
const { default: BillView } = await import('../../resources/js/views/BillView.vue');

const bill = (over = {}) => ({
    id: 3, label: 'B261130-0001', status: 'open', origin: 'new', locale: 'en', created_at: '2026-11-30T20:00:00+02:00',
    lines: [
        { id: 31, item_name: 'Brochette', qty: 2, unit_price: 3500, line_total: 7000 },
        { id: 32, item_name: 'Primus', qty: 3, unit_price: 1500, line_total: 4500 },
    ],
    subtotal: 11500, discount: 0, discount_type: null, service_charge: 1150, service_charge_percent: '10', service_charge_waived: false,
    total: 12650, paid_total: 0, pending_total: 0, available: 12650, balance: 12650, has_receipt: false, bill_prints: 1, receipt_prints: 0,
    payments: [], reversible_payments: [], reversals: [], net_paid: over.paid_total ?? 0, credit: 0, refund_due: 0, reversed_total: 0, ...over,
});
const billing = (over = {}) => ({
    order: { id: 7, number: 3, status: 'billed', table: { id: 1, name: 'T1' }, waiter: { id: 1, name: 'Alice' }, draft_count: 0, sent_total: 11500 },
    unbilled: [], bills: [bill()],
    settings: { currency: 'RWF', tips_enabled: true, service_charge_optional: true, default_locale: 'en' },
    cashier_printers: [{ id: 1, name: 'Till' }], shift: { id: 5, opened_at: '2026-11-30T08:00:00+02:00' }, amendment: null, void_reasons: [], sent_lines: [], ...over,
});
const button = (wrapper, text) => wrapper.findAll('button').find((b) => b.text().includes(text));

beforeEach(() => {
    vi.clearAllMocks();
    state.billing = billing();
});

describe('PaymentPanel', () => {
    it('works out the change and offers quick cash amounts', async () => {
        const wrapper = mountAs(PaymentPanel, [], { props: { bill: bill() } });
        await wrapper.find('#ptendered3').setValue(20000);
        expect(wrapper.text()).toContain('Change to give: 7,350 RWF');
        expect(wrapper.text()).toContain('13,000 RWF');
        expect(wrapper.text()).toContain('15,000 RWF');

        await wrapper.find('form').trigger('submit');
        expect(wrapper.emitted('pay')[0][0]).toEqual({ method: 'cash', amount: 12650, tendered: 20000 });
        wrapper.unmount();
    });

    it('refuses too little cash and more than the balance', async () => {
        const wrapper = mountAs(PaymentPanel, [], { props: { bill: bill() } });
        await wrapper.find('#ptendered3').setValue(10000);
        expect(wrapper.text()).toContain('2,650 RWF missing');
        expect(wrapper.find('button[type=submit]').attributes('disabled')).toBeDefined();

        await wrapper.find('#ptendered3').setValue('');
        await wrapper.find('#pamount3').setValue(12651);
        expect(wrapper.find('button[type=submit]').attributes('disabled')).toBeDefined();
        await wrapper.find('#pamount3').setValue(1.5);
        expect(wrapper.find('button[type=submit]').attributes('disabled')).toBeDefined();
        wrapper.unmount();
    });

    it('requests MoMo as pending, with the phone number', async () => {
        const wrapper = mountAs(PaymentPanel, [], { props: { bill: bill() } });
        await wrapper.findAll('[role=radio]').find((b) => b.text() === 'MTN MoMo').trigger('click');
        await wrapper.find('#pphone3').setValue('+250 788 123 456');
        expect(wrapper.text()).toContain('Request 12,650 RWF');
        await wrapper.find('form').trigger('submit');
        expect(wrapper.emitted('pay')[0][0]).toEqual({ method: 'momo', amount: 12650, payer_phone: '+250 788 123 456' });
        wrapper.unmount();
    });
});

describe('SplitDialog', () => {
    it('only allows a split where every unit is on exactly one bill', async () => {
        const wrapper = mountAs(SplitDialog, [], { props: { bill: bill() } });
        await flush();
        const split = () => [...document.querySelectorAll('[role=dialog] button')].find((b) => b.textContent.includes('Split into'));
        expect(split().disabled).toBe(true); // bill 2 is empty

        [...document.querySelectorAll('[aria-label="One more Primus on bill 2"]')][0].click();
        [...document.querySelectorAll('[aria-label="One more Primus on bill 2"]')][0].click();
        await flush();
        expect(split().disabled).toBe(false);
        split().click();
        expect(wrapper.emitted('split')[0][0]).toEqual([
            [{ line_id: 31, qty: 2 }, { line_id: 32, qty: 1 }],
            [{ line_id: 32, qty: 2 }],
        ]);
        wrapper.unmount();
    });
});

describe('BillView', () => {
    it('reuses the same id when a payment is retried after a lost answer', async () => {
        const wrapper = mountAs(BillView, ['payments.take', 'bills.print']);
        await flush();
        api.post.mockRejectedValueOnce(new TypeError('Failed to fetch'));
        await wrapper.find('#ptendered3').setValue(13000);
        await wrapper.find('form').trigger('submit');
        await flush();
        expect(wrapper.text()).toContain('Cannot reach the server');

        await wrapper.find('form').trigger('submit');
        await flush();
        const calls = api.post.mock.calls.filter(([url]) => url === '/bills/3/payments');
        expect(calls).toHaveLength(2);
        expect(calls[0][1].client_uuid).toBe(calls[1][1].client_uuid);
        expect(calls[1][1]).toMatchObject({ method: 'cash', amount: 12650, tendered: 13000 });
        wrapper.unmount();
    });

    it('only people who confirm payments see Confirm on a pending MoMo', async () => {
        state.billing = billing({ bills: [bill({ pending_total: 5000, available: 7650, payments: [
            { id: 9, method: 'momo', status: 'pending', amount: 5000, tip: 0, recorded_by: { id: 1, name: 'Test' }, created_at: '2026-11-30T20:05:00+02:00' },
        ] })] });
        const cashier = mountAs(BillView, ['payments.take']);
        await flush();
        expect(button(cashier, 'Confirm received')).toBeUndefined();
        expect(cashier.text()).toContain('A manager confirms it.');
        expect(cashier.text()).toContain('Waiting for confirmation');
        cashier.unmount();

        const manager = mountAs(BillView, ['payments.confirm']);
        await flush();
        expect(button(manager, 'Confirm received')).toBeDefined();
        manager.unmount();
    });

    it('asks to open a shift before taking payments, and shows a paid order clearly', async () => {
        state.billing = billing({ shift: null });
        const noShift = mountAs(BillView, ['payments.take']);
        await flush();
        expect(noShift.text()).toContain('Open your till shift to take payments.');
        expect(noShift.find('#pamount3').exists()).toBe(false);
        noShift.unmount();

        state.billing = billing({ order: { ...billing().order, status: 'paid' }, bills: [bill({ status: 'paid', paid_total: 12650, balance: 0, available: 0, has_receipt: true, receipt_prints: 1 })] });
        const paid = mountAs(BillView, ['payments.take', 'bills.reprint']);
        await flush();
        expect(paid.text()).toContain('Paid in full. The table is free.');
        expect(button(paid, 'Print receipt')).toBeDefined();
        paid.unmount();
    });
});
