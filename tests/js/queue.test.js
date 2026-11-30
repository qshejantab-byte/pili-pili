import { describe, expect, it, vi } from 'vitest';
import { createSerialQueue } from '../../resources/js/composables/serialQueue';
import { uuid } from '../../resources/js/uuid';

describe('uuid', () => {
    it('makes RFC 4122 v4 ids, even without crypto.randomUUID (plain HTTP on the venue Wi-Fi)', () => {
        const original = crypto.randomUUID;
        try {
            Object.defineProperty(crypto, 'randomUUID', { value: undefined, configurable: true });
            const ids = new Set(Array.from({ length: 200 }, () => uuid()));
            expect(ids.size).toBe(200);
            ids.forEach((id) => expect(id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/));
        } finally {
            Object.defineProperty(crypto, 'randomUUID', { value: original, configurable: true });
        }
    });
});

describe('createSerialQueue', () => {
    it('runs tasks one at a time, in order', async () => {
        const log = [];
        const queue = createSerialQueue();
        const slow = (name, ms) => () => new Promise((r) => setTimeout(() => { log.push(name); r(name); }, ms));

        await Promise.all([queue.push(slow('a', 20)), queue.push(slow('b', 1)), queue.push(slow('c', 5))]);
        expect(log).toEqual(['a', 'b', 'c']);
        expect(queue.pending).toBe(0);
    });

    it('drops queued tasks after a failure and reports it once', async () => {
        const onError = vi.fn();
        const queue = createSerialQueue({ onError });
        const after = vi.fn();

        await Promise.all([queue.push(() => Promise.reject(new Error('409'))), queue.push(after), queue.push(after)]);
        expect(onError).toHaveBeenCalledTimes(1);
        expect(after).not.toHaveBeenCalled();

        await queue.push(after); // new taps work again
        expect(after).toHaveBeenCalledTimes(1);
    });
});
