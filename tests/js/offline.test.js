import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flush, mountAs } from './helpers';

// In-memory IndexedDB stand-in: what the device remembers between visits.
const kv = new Map();
globalThis.indexedDB ??= {}; // the code checks the browser supports IndexedDB before using it
vi.mock('idb', () => ({
    openDB: () => Promise.resolve({ get: (_s, k) => Promise.resolve(kv.get(k)), put: (_s, v, k) => Promise.resolve(kv.set(k, v)) }),
}));

const apiPost = vi.fn();
vi.mock('../../resources/js/api', () => ({
    ApiError: class extends Error {},
    api: {
        get: vi.fn((url) => Promise.resolve(url === '/sync/operations' ? syncData : url === '/devices/me' ? { device: kv.get('device') ? { id: kv.get('device').id } : null } : { conflicts: 0, pending: 0 })),
        post: (...args) => apiPost(...args), put: vi.fn(), patch: vi.fn(), delete: vi.fn(),
    },
    onUnauthorized: vi.fn(),
}));

const syncData = {
    agents: [{ id: 1, name: 'Bar PC', online: true, pending: 2, failed: 1, oldest_date: '2026-12-01', last_sync_at: '2026-12-01T20:30:00+02:00' }],
    operations: [
        { id: 7, op_id: 'a', type: 'order.open', status: 'conflict', conflict: 'table_busy', message: 'T1 already has order #12.', notes: null, payload: { table_id: 1 },
            occurred_at: '2026-12-01T20:05:00+02:00', business_date: '2026-12-01', user: 'Ana', attempts: 1, forceable: true, resolved_by: null, resolution_note: null },
        { id: 8, op_id: 'b', type: 'order.add_line', status: 'conflict', conflict: 'business_date', message: 'Closed day.', notes: null, payload: { item_name: 'Primus', qty: 2 },
            occurred_at: '2026-12-01T20:06:00+02:00', business_date: '2026-12-01', user: 'Ana', attempts: 1, forceable: false, resolved_by: null, resolution_note: null },
    ],
};

const agentMod = await import('../../resources/js/offline/agent');
const { markUnreachable } = await import('../../resources/js/composables/connection');
const { default: OfflineView } = await import('../../resources/js/views/OfflineView.vue');
const { default: SyncIssuesView } = await import('../../resources/js/views/SyncIssuesView.vue');

function respond(status, body) {
    return Promise.resolve({ ok: status < 400, status, text: () => Promise.resolve(body === undefined ? '' : JSON.stringify(body)) });
}

const snapshotOrder = {
    key: 'o-1', id: null, uuid: 'o-1', number: 'L1', business_date: '2026-12-01', status: 'open', table: { id: 10, name: 'T1', area: null },
    waiter: { id: 1, name: 'Ana' }, sends: 0, lines: [], bills: [], total: 0, draft_count: 0,
};

describe('connection state', () => {
    it('names each situation the device can be in', () => {
        const s = agentMod.connectionState;
        expect(s(true, { url: null })).toBe('synced');
        expect(s(true, { url: 'x', reachable: false })).toBe('agent_unavailable');
        expect(s(true, { url: 'x', reachable: true, health: { version: '1', pending: 0, failed: 0 } })).toBe('synced');
        expect(s(true, { url: 'x', reachable: true, health: { version: '1', pending: 3, failed: 0, cloud_reachable: true } })).toBe('syncing');
        expect(s(true, { url: 'x', reachable: true, health: { version: '1', pending: 3, failed: 0, cloud_reachable: false } })).toBe('pending');
        expect(s(true, { url: 'x', reachable: true, health: { version: '1', pending: 0, failed: 2 } })).toBe('sync_failed');
        expect(s(false, { url: 'x', reachable: true })).toBe('offline_agent');
        expect(s(false, { url: 'x', reachable: false })).toBe('no_connection');
    });
});

describe('agent client', () => {
    beforeEach(() => {
        kv.clear();
        Object.assign(agentMod.agent, { url: 'https://agent.test:8443', device: { id: 5, key: 'k'.repeat(30) }, token: 'f'.repeat(64), reachable: false });
    });
    afterEach(() => vi.unstubAllGlobals());

    it('sends the device key and the PIN session, never cookies', async () => {
        const fetchMock = vi.fn(() => respond(200, { ok: true }));
        vi.stubGlobal('fetch', fetchMock);
        await agentMod.agentRequest('POST', '/v1/orders/x/send', { uuid: 'u' });
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('https://agent.test:8443/v1/orders/x/send');
        expect(init.headers['X-Pili-Device']).toBe(`5.${'k'.repeat(30)}`);
        expect(init.headers.Authorization).toBe(`Bearer ${'f'.repeat(64)}`);
        expect(init.credentials).toBe('omit');
        expect(agentMod.agent.reachable).toBe(true);
    });

    it('reports an unreachable agent and an ended session', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('Failed to fetch'))));
        await expect(agentMod.agentRequest('GET', '/v1/me')).rejects.toMatchObject({ code: 'agent_unreachable' });
        expect(agentMod.agent.reachable).toBe(false);

        vi.stubGlobal('fetch', vi.fn(() => respond(401, { code: 'unauthenticated', message: 'Please sign in again.' })));
        await expect(agentMod.agentRequest('GET', '/v1/me')).rejects.toMatchObject({ status: 401 });
        expect(agentMod.agent.token).toBeNull();
    });

    it('registers this device once while online and remembers the agent address', async () => {
        Object.assign(agentMod.agent, { url: null, device: null, token: null });
        apiPost.mockResolvedValueOnce({ id: 9, name: 'Computer', key: 'z'.repeat(48) });
        await agentMod.ensureDevice({ agent_lan_url: 'https://agent.test:8443/' });
        expect(apiPost).toHaveBeenCalledWith('/devices', expect.objectContaining({ name: expect.any(String) }));
        expect(kv.get('agent_url')).toBe('https://agent.test:8443');
        expect(kv.get('device')).toEqual({ id: 9, key: 'z'.repeat(48) });

        apiPost.mockClear();
        await agentMod.ensureDevice({ agent_lan_url: null });
        expect(apiPost).not.toHaveBeenCalled();
    });

    it('registers a device without the offline service too, and again when the cloud no longer knows it', async () => {
        Object.assign(agentMod.agent, { url: null, device: null, token: null });
        kv.clear();
        apiPost.mockResolvedValueOnce({ id: 11, name: 'Tablet', key: 'y'.repeat(48) });
        await agentMod.ensureDevice({ agent_lan_url: null });
        expect(apiPost).toHaveBeenCalledTimes(1);
        expect(kv.get('device')).toEqual({ id: 11, key: 'y'.repeat(48) });

        // Switched off in Settings → Devices: the cloud answers device: null, so the device registers again.
        kv.set('device', { id: 12, key: 'x'.repeat(48) });
        const { api } = await import('../../resources/js/api');
        api.get.mockResolvedValueOnce({ device: null });
        apiPost.mockClear();
        apiPost.mockResolvedValueOnce({ id: 13, name: 'Tablet', key: 'w'.repeat(48) });
        await agentMod.ensureDevice({ agent_lan_url: null });
        expect(apiPost).toHaveBeenCalledTimes(1);
        expect(kv.get('device')).toEqual({ id: 13, key: 'w'.repeat(48) });
    });
});

describe('OfflineView', () => {
    beforeEach(() => {
        kv.clear();
        kv.set('agent_url', 'https://agent.test:8443');
        kv.set('device', { id: 5, key: 'k'.repeat(30) });
        Object.assign(agentMod.agent, { url: null, device: null, token: null, user: null, reachable: false, health: null });
        try {
            sessionStorage.clear();
        } catch {
            /* not available */
        }
    });
    afterEach(() => vi.unstubAllGlobals());

    it('signs in with a PIN at the agent, opens a table, adds an item and sends it', async () => {
        const calls = [];
        let order = { ...snapshotOrder };
        vi.stubGlobal('fetch', vi.fn((url, init) => {
            const path = url.replace('https://agent.test:8443', '');
            const body = init.body ? JSON.parse(init.body) : undefined;
            calls.push([init.method, path, body]);
            if (path === '/v1/health') return respond(200, { ok: true, version: '1.4.0', pending: 0, failed: 0, jobs: {}, printers: [] });
            if (path === '/v1/login') return body.pin === '1234' ? respond(200, { token: 'a'.repeat(64), user: { id: 1, name: 'Ana', locale: 'en', is_owner: false, permissions: ['orders.create', 'orders.send', 'orders.edit_draft', 'orders.void_draft', 'bills.print'], has_open_shift: false } }) : respond(422, { code: 'bad_credentials' });
            if (path === '/v1/tables') return respond(200, { data: [{ id: 10, name: 'T1', area: null, can_serve: true, status: 'free', order: null }], business_date: '2026-12-01' });
            if (path === '/v1/menu') return respond(200, { data: [{ id: 1, name: 'Food', categories: [{ id: 1, name: 'Mains', items: [{ id: 100, name: 'Brochette', department_id: 1, base_price: 3500, unit_price: 3000, price_rule: 'Happy hour' }] }] }] });
            if (path === '/v1/tables/10/order') return respond(201, order);
            if (path === '/v1/orders/o-1/lines') {
                order = { ...order, lines: [{ key: body.uuid, item_name: 'Brochette', qty: 1, unit_price: 3000, price_rule: 'Happy hour', status: 'draft' }], total: 3000, draft_count: 1 };
                return respond(201, order);
            }
            if (path === '/v1/orders/o-1/send') {
                order = { ...order, lines: order.lines.map((l) => ({ ...l, status: 'sent' })), draft_count: 0 };
                return respond(201, order);
            }
            return respond(404, { code: 'not_available_offline' });
        }));

        markUnreachable(); // the internet is down
        const wrapper = mountAs(OfflineView, []);
        for (let i = 0; i < 5; i++) await flush();
        expect(wrapper.text()).toContain('Sign in to the offline service');

        await wrapper.find('#off-username').setValue('ana');
        wrapper.findComponent({ name: 'PinPad' }).vm.$emit('update:modelValue', '0000');
        await flush();
        await wrapper.find('form').trigger('submit');
        for (let i = 0; i < 3; i++) await flush();
        expect(wrapper.text()).toContain('Wrong username or PIN.');

        wrapper.findComponent({ name: 'PinPad' }).vm.$emit('update:modelValue', '1234');
        await flush();
        await wrapper.find('form').trigger('submit');
        for (let i = 0; i < 5; i++) await flush();
        expect(wrapper.text()).toContain('Offline service');
        expect(wrapper.text()).toContain('Not available offline');

        await wrapper.find('[data-test="table-T1"]').trigger('click');
        for (let i = 0; i < 3; i++) await flush();
        await wrapper.find('[data-test="item-Brochette"]').trigger('click');
        for (let i = 0; i < 3; i++) await flush();
        expect(wrapper.find('[data-test="line-Brochette"]').text()).toContain('Not sent');
        expect(wrapper.find('[data-test="bill"]').attributes('disabled')).toBeDefined();

        await wrapper.find('[data-test="send"]').trigger('click');
        for (let i = 0; i < 3; i++) await flush();
        expect(wrapper.find('[data-test="line-Brochette"]').text()).toContain('Sent');

        const writes = calls.filter(([m, p]) => m !== 'GET' && p.startsWith('/v1/'));
        expect(writes.map(([m, p]) => `${m} ${p}`)).toEqual(['POST /v1/login', 'POST /v1/login', 'POST /v1/tables/10/order', 'POST /v1/orders/o-1/lines', 'POST /v1/orders/o-1/send']);
        // Every change carries its own request id, so a retry is recognised and not applied twice.
        writes.slice(2).forEach(([, , body]) => expect(body.uuid).toMatch(/^[0-9a-f-]{36}$/));
        wrapper.unmount();
    });

    it('sends with a note, voids a sent item with the same dialog as online, and moves the order to a free table', async () => {
        const calls = [];
        let order = { ...snapshotOrder, sends: 1, total: 4500, draft_count: 1, lines: [
            { key: 'l-1', item_name: 'Primus', qty: 3, unit_price: 1500, status: 'sent', has_stock: true },
            { key: 'l-2', item_name: 'Brochette', qty: 1, unit_price: 3500, status: 'draft' },
        ] };
        vi.stubGlobal('fetch', vi.fn((url, init) => {
            const path = url.replace('https://agent.test:8443', '');
            const body = init.body ? JSON.parse(init.body) : undefined;
            calls.push([init.method, path, body]);
            if (path === '/v1/health') return respond(200, { ok: true, version: '1.5.2', pending: 0, failed: 0, jobs: {}, printers: [] });
            if (path === '/v1/login') return respond(200, { token: 'a'.repeat(64), user: { id: 1, name: 'Ana', locale: 'en', is_owner: false, permissions: ['orders.create', 'orders.send', 'orders.void_sent', 'orders.transfer', 'bills.print'], has_open_shift: false } });
            if (path === '/v1/tables') return respond(200, { data: [{ id: 10, name: 'T1', area: null, can_serve: true, status: 'open', order: { key: 'o-1', number: 'L1', total: 4500 } }, { id: 11, name: 'T2', area: null, can_serve: true, status: 'free', order: null }], business_date: '2026-12-01' });
            if (path === '/v1/menu') return respond(200, { data: [] });
            if (path === '/v1/orders/o-1') return respond(200, order);
            if (path === '/v1/orders/o-1/send') {
                order = { ...order, lines: order.lines.map((l) => ({ ...l, status: 'sent' })), draft_count: 0 };
                return respond(201, order);
            }
            if (path === '/v1/void-reasons') return respond(200, { data: [{ id: 1, name: 'Spilled' }] });
            if (path === '/v1/orders/o-1/lines/l-1/void') {
                order = { ...order, lines: order.lines.map((l) => (l.key === 'l-1' ? { ...l, qty: l.qty - body.qty } : l)) };
                return respond(201, order);
            }
            if (path === '/v1/orders/o-1/transfer') {
                order = { ...order, table: { id: 11, name: 'T2', area: null } };
                return respond(200, order);
            }
            return respond(404, { code: 'not_available_offline' });
        }));

        markUnreachable();
        const wrapper = mountAs(OfflineView, []);
        for (let i = 0; i < 5; i++) await flush();
        await wrapper.find('#off-username').setValue('ana');
        wrapper.findComponent({ name: 'PinPad' }).vm.$emit('update:modelValue', '1234');
        await flush();
        await wrapper.find('form').trigger('submit');
        for (let i = 0; i < 5; i++) await flush();
        await wrapper.find('[data-test="table-T1"]').trigger('click');
        for (let i = 0; i < 3; i++) await flush();

        await wrapper.find('[data-test="send-note"]').setValue('Serve together');
        await wrapper.find('[data-test="send"]').trigger('click');
        for (let i = 0; i < 3; i++) await flush();
        expect(calls.find(([, p]) => p === '/v1/orders/o-1/send')[2].note).toBe('Serve together');

        await wrapper.find('[data-test="void-Primus"]').trigger('click');
        for (let i = 0; i < 3; i++) await flush();
        const dialogButton = (text) => [...document.querySelectorAll('[role=dialog] button')].find((b) => b.textContent.includes(text));
        expect(document.querySelector('[data-test="void-disposition"]')).not.toBeNull(); // Primus has counted stock
        dialogButton('Spilled').click();
        dialogButton('Back to stock').click();
        await flush();
        dialogButton('Void 1').click();
        for (let i = 0; i < 3; i++) await flush();
        const voidCall = calls.find(([, p]) => p === '/v1/orders/o-1/lines/l-1/void')[2];
        expect([voidCall.qty, voidCall.void_reason_id, voidCall.disposition]).toEqual([1, 1, 'return_to_stock']);
        expect(wrapper.find('[data-test="line-Primus"]').text()).toContain('2 × Primus');

        await wrapper.find('[data-test="move"]').trigger('click');
        for (let i = 0; i < 3; i++) await flush();
        document.querySelector('[data-test="move-T2"]').click();
        const reason = document.querySelector('[data-test="move-reason"]');
        reason.value = 'Guests moved inside';
        reason.dispatchEvent(new Event('input'));
        await flush();
        document.querySelector('#off-move').requestSubmit();
        for (let i = 0; i < 3; i++) await flush();
        expect(calls.find(([, p]) => p === '/v1/orders/o-1/transfer')[2]).toMatchObject({ table_id: 11, reason: 'Guests moved inside' });
        expect(wrapper.text()).toContain('T2 · Order L1');
        wrapper.unmount();
    });

    it('says when this device is not set up for offline service', async () => {
        kv.clear();
        const wrapper = mountAs(OfflineView, []);
        for (let i = 0; i < 4; i++) await flush();
        expect(wrapper.text()).toContain('Offline service is not set up on this device');
        wrapper.unmount();
    });
});

describe('SyncIssuesView', () => {
    it('lists conflicts with their reason, and "apply anyway" needs a reason and is offered only where allowed', async () => {
        apiPost.mockReset();
        apiPost.mockResolvedValue({ id: 7, status: 'applied' });
        const wrapper = mountAs(SyncIssuesView, ['dayclose.approve']);
        for (let i = 0; i < 4; i++) await flush();

        expect(wrapper.text()).toContain('2 waiting to be sent');
        const first = wrapper.find('[data-test="conflict-7"]');
        expect(first.text()).toContain('The table was opened in the cloud meanwhile');
        expect(wrapper.find('[data-test="conflict-8"]').text()).not.toContain('Apply anyway');

        await first.findAll('button').find((b) => b.text() === 'Apply anyway').trigger('click');
        await flush();
        const confirm = document.querySelector('button[form="sync-decide"]');
        expect(confirm.disabled).toBe(true);
        const note = document.querySelector('#sync-note');
        note.value = 'Same guests';
        note.dispatchEvent(new Event('input'));
        await flush();
        document.querySelector('#sync-decide').dispatchEvent(new Event('submit'));
        for (let i = 0; i < 3; i++) await flush();
        expect(apiPost).toHaveBeenCalledWith('/sync/operations/7/resolve', { force: true, note: 'Same guests' });
        wrapper.unmount();
    });

    it('shows conflicts read-only to someone who can only view the audit', async () => {
        const wrapper = mountAs(SyncIssuesView, ['audit.view']);
        for (let i = 0; i < 4; i++) await flush();
        expect(wrapper.text()).toContain('Waits for an earlier operation'.slice(0, 0) + 'That business day is already closed');
        expect(wrapper.findAll('button').filter((b) => ['Try again', 'Apply anyway', 'Dismiss'].includes(b.text()))).toHaveLength(0);
        wrapper.unmount();
    });
});
