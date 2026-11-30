import { api } from '../api';

/**
 * Swaps list[index] with its neighbour and saves the new order.
 * The list only changes after the server accepted it.
 */
export async function moveInList(list, index, delta, url, run) {
    const target = index + delta;
    if (target < 0 || target >= list.length) return false;

    const next = [...list];
    [next[index], next[target]] = [next[target], next[index]];
    const ok = await run(() => api.put(url, { ids: next.map((row) => row.id) }));
    if (ok) list.splice(0, list.length, ...next);
    return Boolean(ok);
}
