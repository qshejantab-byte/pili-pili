import { describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

const data = {
    tables: [
        { id: 1, name: 'T1', area: 'Terrace', status: 'free', waiter: null, has_order: false },
        { id: 2, name: 'T2', area: 'Terrace', status: 'occupied', waiter: { id: 9, name: 'Bob' }, has_order: true },
    ],
    waiters: [{ id: 8, name: 'Alice' }, { id: 9, name: 'Bob' }],
};

vi.mock('../../resources/js/api', () => ({
    ApiError: class extends Error {},
    api: { get: vi.fn(async () => data), post: vi.fn(async () => data) },
}));
const { api } = await import('../../resources/js/api');
const { default: AssignTablesView } = await import('../../resources/js/views/AssignTablesView.vue');

const button = (wrapper, text) => wrapper.findAll('button').find((b) => b.text().includes(text));

describe('AssignTablesView', () => {
    it('gives the selected free tables to the chosen waiter', async () => {
        const wrapper = mountAs(AssignTablesView, ['tables.assign']);
        await flush();
        await button(wrapper, 'Alice').trigger('click');
        await button(wrapper, 'T1').trigger('click');
        await button(wrapper, 'Give to Alice').trigger('click');
        await flush();

        expect(api.post).toHaveBeenCalledWith('/table-assignments', { user_id: 8, table_ids: [1] });
        expect(wrapper.text()).toContain('1 table given to Alice.');
    });

    it('explains that moving another waiter\'s table needs the transfer permission', async () => {
        const wrapper = mountAs(AssignTablesView, ['tables.assign']);
        await flush();
        await button(wrapper, 'Alice').trigger('click');
        await button(wrapper, 'T2').trigger('click');

        expect(wrapper.text()).toContain('needs the "Move a table to another waiter" permission');
        expect(button(wrapper, 'Give to Alice').attributes('disabled')).toBeDefined();
    });
});
