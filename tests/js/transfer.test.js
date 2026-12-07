import { DOMWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const inDialog = (selector) => new DOMWrapper(document.querySelector(selector));
const ORDER = { id: 7, number: 4, status: 'open', table: { id: 1, name: 'T1' } };
const TABLES = {
    data: [
        { id: 1, name: 'T1', area: 'Terrace', status: 'occupied', order: { id: 7 } },
        { id: 2, name: 'T2', area: 'Terrace', status: 'occupied', order: { id: 8 } },
        { id: 3, name: 'T3', area: 'Inside', status: 'free', order: null },
        { id: 4, name: 'T10', area: 'Inside', status: 'free', order: null },
    ],
};

vi.mock('../../resources/js/api', () => ({
    ApiError: class extends Error {
        constructor(status, body) { super(body?.message); this.status = status; this.body = body; this.errors = body?.errors ?? {}; }
    },
    api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));
const { api, ApiError } = await import('../../resources/js/api');
const { default: TransferDialog } = await import('../../resources/js/components/orders/TransferDialog.vue');

beforeEach(() => {
    vi.clearAllMocks();
    api.get.mockResolvedValue(TABLES);
});

describe('TransferDialog', () => {
    it('offers only free tables and moves the order with a reason', async () => {
        api.post.mockResolvedValue({ ...ORDER, table: { id: 3, name: 'T3' }, transfers: [{ from: 'T1', to: 'T3' }] });
        const wrapper = mountAs(TransferDialog, ['orders.transfer'], { props: { order: ORDER } });
        await flush();
        expect(document.querySelector('[data-test="transfer-to-T2"]')).toBeNull();
        expect(document.querySelector('[data-test="transfer-to-T1"]')).toBeNull();
        expect(document.body.textContent).toContain('Nothing is printed again');
        const confirm = () => document.querySelector('[data-test="transfer-confirm"]');
        expect(confirm().disabled).toBe(true);
        await inDialog('[data-test="transfer-to-T3"]').trigger('click');
        expect(confirm().disabled).toBe(true); // a reason is required
        await inDialog('[data-test="transfer-reason"]').setValue('Customers moved');
        expect(confirm().textContent).toContain('Move to T3');
        await inDialog('#transfer-form').trigger('submit');
        await flush();
        expect(api.post).toHaveBeenCalledWith('/orders/7/transfer', expect.objectContaining({ table_id: 3, reason: 'Customers moved', client_uuid: expect.any(String) }));
        expect(wrapper.emitted('moved')[0][0].table.name).toBe('T3');
        wrapper.unmount();
    });

    it('shows the refusal when the table was taken meanwhile, and never merges', async () => {
        api.post.mockRejectedValue(new ApiError(409, { message: 'Table T3 already has an open order. Choose a free table: orders are never merged.', code: 'transfer_table_busy' }));
        const wrapper = mountAs(TransferDialog, ['orders.transfer'], { props: { order: ORDER } });
        await flush();
        await inDialog('[data-test="transfer-to-T3"]').trigger('click');
        await inDialog('[data-test="transfer-reason"]').setValue('Bigger table');
        await inDialog('#transfer-form').trigger('submit');
        await flush();
        expect(document.querySelector('[data-test="transfer-error"]').textContent).toContain('orders are never merged');
        expect(wrapper.emitted('moved')).toBeUndefined();
        wrapper.unmount();
    });

    it('is translated in French', async () => {
        const wrapper = mountAs(TransferDialog, ['orders.transfer'], { props: { order: ORDER }, locale: 'fr' });
        await flush();
        expect(document.body.textContent).toContain('Déplacer T1 vers une autre table');
        expect(document.body.textContent).toContain('Clients déplacés');
        wrapper.unmount();
    });
});
