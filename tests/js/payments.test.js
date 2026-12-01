import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const { api } = vi.hoisted(() => {
    const view = {
        automatic: { momo: true, card: false },
        pending: [{
            id: 5, method: 'momo', status: 'pending', amount: 14850, payer_phone: '250788123456', failure_reason: null, recorded_by: 'Bob', created_at: '2026-12-04T18:00:00+02:00',
            bill: 'B261204-0001', order: { id: 3, number: 1, table: 'T1' },
            provider: { name: 'mtn_momo', environment: 'sandbox', state: 'pending', merchant_reference: 'ref-1', provider_reference: 'ref-1', last_checked_at: null, last_error: null },
        }],
        failed: [],
        refunds: [
            { id: 8, payment_id: 2, method: 'card', amount: 4000, reason: 'Cake', refund_status: 'refund_due', refund_reference: null, refund_source: null, by: 'Sam', created_at: '2026-12-04T19:00:00+02:00', bill: 'B1', order_id: 3, payment_amount: 10000, provider_refund: null, auto_refund_blocker: null },
            { id: 9, payment_id: 4, method: 'momo', amount: 1000, reason: 'Fanta', refund_status: 'refund_due', refund_reference: null, refund_source: null, by: 'Sam', created_at: '2026-12-04T19:00:00+02:00', bill: 'B2', order_id: 4, payment_amount: 1000, provider_refund: null, auto_refund_blocker: 'mtn_refund_manual' },
        ],
        incidents: [{ id: 11, provider: 'mtn_momo', kind: 'late_success', reference: 'ref-2', evidence: { a: 1 }, status: 'open', resolution: null, resolution_note: null, resolved_by: null, resolved_at: null, created_at: '2026-12-04T20:00:00+02:00', payment: { id: 6, amount: 14850, method: 'momo', status: 'cancelled', bill: 'B3', order_id: 5 } }],
    };
    const api = {
        get: vi.fn(async () => structuredClone(view)),
        post: vi.fn(async () => ({ refund_status: 'refund_requested' })),
        put: vi.fn(), patch: vi.fn(), delete: vi.fn(),
    };
    return { api };
});
vi.mock('../../resources/js/api', () => ({ ApiError: class extends Error {}, api }));

const { default: PaymentPanel } = await import('../../resources/js/components/billing/PaymentPanel.vue');
const { default: ProviderPayment } = await import('../../resources/js/components/billing/ProviderPayment.vue');
const { default: PendingPaymentsView } = await import('../../resources/js/views/PendingPaymentsView.vue');
const { default: ConfirmHost } = await import('../../resources/js/components/ui/ConfirmHost.vue');
const settle = async () => { for (let i = 0; i < 6; i += 1) await flush(); };
const inDialog = (text) => [...document.querySelectorAll('[role=dialog] button')].find((b) => b.textContent.includes(text));

beforeEach(() => vi.clearAllMocks());

describe('PaymentPanel with automatic MoMo', () => {
    const bill = { id: 3, available: 14850, total: 14850 };

    it('needs the customer number, says the provider decides, and sends no reference of its own', async () => {
        const wrapper = mountAs(PaymentPanel, [], { props: { bill, automatic: { momo: true, card: false } } });
        await wrapper.findAll('[role=radio]').find((b) => b.text() === 'MTN MoMo').trigger('click');
        expect(wrapper.text()).toContain('Customer MTN MoMo number');
        expect(wrapper.text()).toContain('The payment counts only when MTN confirms it.');
        expect(wrapper.find('button[type=submit]').text()).toContain('Send 14,850 RWF request to the phone');
        expect(wrapper.find('button[type=submit]').attributes('disabled')).toBeDefined();

        await wrapper.find('#pphone3').setValue('0788 123 456');
        await wrapper.find('form').trigger('submit');
        expect(wrapper.emitted('pay')[0][0]).toEqual({ method: 'momo', amount: 14850, payer_phone: '0788 123 456' });
    });

    it('keeps the manual flow when the provider is not configured', async () => {
        const wrapper = mountAs(PaymentPanel, [], { props: { bill, automatic: { momo: false, card: false } } });
        await wrapper.findAll('[role=radio]').find((b) => b.text() === 'Card').trigger('click');
        expect(wrapper.find('button[type=submit]').text()).toContain('Request 14,850 RWF');
        expect(wrapper.find('#pref3').exists()).toBe(true);
    });
});

describe('ProviderPayment', () => {
    it('shows a waiting card payment with the payment page and QR code, never "paid"', async () => {
        const payment = { id: 4, payer_phone: null, provider: { name: 'pesapal', environment: 'sandbox', state: 'pending', redirect_url: 'https://cybqa.pesapal.com/pay/abc', last_checked_at: null, last_error: null } };
        const wrapper = mountAs(ProviderPayment, [], { props: { payment, canCancel: true } });
        await settle();
        expect(wrapper.text()).toContain('Waiting for the customer to pay on the Pesapal page');
        expect(wrapper.text()).toContain('Only the provider\'s verified answer marks it as paid.');
        expect(wrapper.text()).toContain('Test mode');
        expect(wrapper.find('a[href="https://cybqa.pesapal.com/pay/abc"]').attributes('rel')).toContain('noopener');
        expect(wrapper.find('img').attributes('src')).toMatch(/^data:image\/png;base64,/);
        expect(wrapper.text()).not.toMatch(/\bPaid\b/);
        await wrapper.findAll('button').find((b) => b.text().includes('Check now')).trigger('click');
        expect(wrapper.emitted('check')).toHaveLength(1);
    });
});

describe('Electronic payments screen', () => {
    it('offers a provider refund only where the provider allows it, and explains the others', async () => {
        const wrapper = mountAs(PendingPaymentsView, ['payments.confirm', 'payments.reverse']);
        const host = mountAs(ConfirmHost, ['payments.confirm', 'payments.reverse']);
        await settle();
        expect(wrapper.text()).toContain('MTN MoMo · Automatic');
        expect(wrapper.text()).toContain('Card · Confirmed by hand');
        expect(wrapper.text()).toContain('Waiting for customer');

        await wrapper.findAll('[role=tab]').find((b) => b.text().includes('Refunds')).trigger('click');
        const refundButtons = wrapper.findAll('button').filter((b) => b.text().includes('Refund through'));
        expect(refundButtons).toHaveLength(1);
        expect(refundButtons[0].text()).toContain('Pesapal');
        expect(wrapper.text()).toContain('Manual refund: made in the MTN merchant portal');

        await refundButtons[0].trigger('click');
        await settle();
        expect(document.body.textContent).toContain('It counts as refunded only when the provider confirms it');
        inDialog('Refund through Pesapal').click();
        await settle();
        expect(api.post).toHaveBeenCalledWith('/reversals/8/provider-refund');
        wrapper.unmount();
        host.unmount();
    });

    it('resolves an incident only with a written note', async () => {
        const wrapper = mountAs(PendingPaymentsView, ['payments.confirm']);
        await settle();
        await wrapper.findAll('[role=tab]').find((b) => b.text().includes('Incidents')).trigger('click');
        expect(wrapper.text()).toContain('Paid after it was closed');
        expect(wrapper.findAll('[role=tab]').some((b) => b.text().includes('Refunds'))).toBe(false); // needs payments.reverse
        await wrapper.findAll('button').find((b) => b.text() === 'Resolve').trigger('click');
        await settle();
        expect(inDialog('Resolve').disabled).toBe(true);
        const note = document.querySelector('#rsnote');
        note.value = 'Refunded in the MTN portal, ref 99';
        note.dispatchEvent(new Event('input'));
        await settle();
        inDialog('Resolve').click();
        await settle();
        expect(api.post).toHaveBeenCalledWith('/incidents/11/resolve', { resolution: 'refunded_outside', note: 'Refunded in the MTN portal, ref 99' });
        wrapper.unmount();
    });
});
