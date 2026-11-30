import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/js/api', () => ({ api: { put: vi.fn() } }));
const { api } = await import('../../resources/js/api');
const { moveInList } = await import('../../resources/js/composables/reorder');

const run = (fn) => fn().catch(() => undefined);

describe('moveInList', () => {
    it('saves the new order and then updates the list', async () => {
        api.put.mockResolvedValue({ ids: [2, 1, 3] });
        const list = [{ id: 1 }, { id: 2 }, { id: 3 }];

        expect(await moveInList(list, 1, -1, '/menus/order', run)).toBe(true);
        expect(api.put).toHaveBeenCalledWith('/menus/order', { ids: [2, 1, 3] });
        expect(list.map((r) => r.id)).toEqual([2, 1, 3]);
    });

    it('keeps the list unchanged when the server refuses', async () => {
        api.put.mockRejectedValue(new Error('422'));
        const list = [{ id: 1 }, { id: 2 }];

        expect(await moveInList(list, 0, 1, '/x', run)).toBe(false);
        expect(list.map((r) => r.id)).toEqual([1, 2]);
    });

    it('ignores moves past either end', async () => {
        const list = [{ id: 1 }, { id: 2 }];
        expect(await moveInList(list, 0, -1, '/x', run)).toBe(false);
        expect(await moveInList(list, 1, 1, '/x', run)).toBe(false);
        expect(api.put).not.toHaveBeenCalled();
    });
});
