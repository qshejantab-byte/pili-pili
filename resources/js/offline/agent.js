import { openDB } from 'idb';
import { reactive } from 'vue';
import { api } from '../api';
import { setDeviceIdentity } from '../deviceIdentity';

export { uuid } from '../uuid';

/**
 * The venue agent as seen from a device (Phase 7).
 *
 * - While online, this device registers once (POST /api/devices) and keeps its device key in IndexedDB, with
 *   the agent's venue address (settings.agent_lan_url).
 * - When the cloud cannot be reached, the device talks to the agent on the venue network with that key,
 *   and staff sign in with their PIN at the agent. Nothing is queued in the browser: the agent's outbox is the
 *   single durable copy, so a closed tab or a crashed tablet loses nothing that was confirmed.
 */

let dbPromise = null;
function db() {
    if (typeof indexedDB === 'undefined') return null;
    dbPromise ??= openDB('pili-offline', 1, { upgrade: (d) => d.createObjectStore('kv') });
    return dbPromise;
}

async function kvGet(key) {
    try {
        return (await (await db())?.get('kv', key)) ?? null;
    } catch {
        return null;
    }
}

async function kvSet(key, value) {
    try {
        await (await db())?.put('kv', value, key);
    } catch {
        /* storage unavailable (private window): offline mode will not be available on this device */
    }
}

export const agent = reactive({
    url: null, // https://pos-agent.venue.lan:8443
    device: null, // { id, key }
    reachable: false,
    health: null, // full health when the device is recognised
    checkedAt: null,
    token: null, // PIN session at the agent
    user: null,
});

export class AgentError extends Error {
    constructor(status, body) {
        super(body?.message || `HTTP ${status}`);
        this.status = status;
        this.body = body || {};
        this.code = body?.code || null;
        this.errors = body?.errors || {};
    }

    field(name) {
        return this.errors[name]?.[0] ?? null;
    }
}

/** Loads what this device remembers (agent address and device key). */
export async function loadAgentConfig() {
    agent.url = await kvGet('agent_url');
    agent.device = await kvGet('device');
    setDeviceIdentity(agent.device);
    try {
        agent.token = sessionStorage.getItem('pili.agent_token');
    } catch {
        agent.token = null;
    }
    return agent;
}

/**
 * After an online sign-in: remember the print station address and register this device if it has no key yet
 * (or if the cloud no longer recognises it). Every device registers, with or without the offline service:
 * the cloud uses its key to apply this device's print settings (Settings → Devices).
 */
export async function ensureDevice(settings) {
    const url = settings?.agent_lan_url ? settings.agent_lan_url.replace(/\/+$/, '') : null;
    await loadAgentConfig();
    if (url !== agent.url) {
        agent.url = url;
        await kvSet('agent_url', url);
    }

    // The cloud decides: a device switched off in Settings → Devices (or forgotten after a reset) registers again.
    // The print station learns new keys from the cloud within a minute.
    let recognised = Boolean(agent.device);
    if (agent.device) {
        try {
            recognised = (await api.get('/devices/me'))?.device?.id === agent.device.id;
        } catch {
            recognised = true; // no answer now: keep the key
        }
    }
    if (!recognised) {
        const name = deviceName();
        const created = await api.post('/devices', { name });
        agent.device = { id: created.id, key: created.key };
        await kvSet('device', { ...agent.device });
        setDeviceIdentity(agent.device);
    }
}

function deviceName() {
    const ua = typeof navigator === 'undefined' ? '' : navigator.userAgent;
    const kind = /iPad|Tablet|Android(?!.*Mobile)/i.test(ua) ? 'Tablet' : /Mobile|iPhone/i.test(ua) ? 'Phone' : 'Computer';
    return `${kind} ${new Date().toISOString().slice(0, 10)}`;
}

/** Calls the agent. Times out after 6 s (a venue network answers fast or not at all). */
export async function agentRequest(method, path, body) {
    if (!agent.url) throw new AgentError(0, { code: 'agent_not_configured' });
    const headers = { Accept: 'application/json', 'Accept-Language': document.documentElement.lang || 'en' };
    if (agent.device) headers['X-Pili-Device'] = `${agent.device.id}.${agent.device.key}`;
    if (agent.token) headers.Authorization = `Bearer ${agent.token}`;
    if (body !== undefined) headers['Content-Type'] = 'application/json';

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 6000);
    let response;
    try {
        response = await fetch(`${agent.url}${path}`, {
            method, headers, body: body === undefined ? undefined : JSON.stringify(body), signal: controller.signal, credentials: 'omit',
        });
    } catch {
        agent.reachable = false;
        throw new AgentError(0, { code: 'agent_unreachable' });
    } finally {
        clearTimeout(timer);
    }
    agent.reachable = true;
    const text = await response.text();
    const data = text ? JSON.parse(text) : null;
    if (!response.ok) {
        if (response.status === 401 && data?.code === 'unauthenticated') setAgentSession(null, null);
        throw new AgentError(response.status, data);
    }
    return data;
}

export async function checkAgent() {
    try {
        agent.health = await agentRequest('GET', '/v1/health');
    } catch {
        agent.health = null;
    }
    agent.checkedAt = Date.now();
    return agent.reachable;
}

export function setAgentSession(token, user) {
    agent.token = token;
    agent.user = user;
    try {
        if (token) sessionStorage.setItem('pili.agent_token', token);
        else sessionStorage.removeItem('pili.agent_token');
    } catch {
        /* the session then lasts until the page is reloaded */
    }
}

/**
 * One of: synced, syncing, pending, sync_failed, agent_unavailable (cloud fine, agent not answering),
 * offline_agent (internet down, agent available), no_connection.
 */
export function connectionState(cloudOnline, a = agent) {
    const h = a.health;
    if (!cloudOnline) return a.reachable ? 'offline_agent' : 'no_connection';
    if (!a.url) return 'synced';
    if (!a.reachable) return 'agent_unavailable';
    if (!h || h.version === undefined) return 'synced';
    if (h.failed > 0) return 'sync_failed';
    if (h.pending > 0) return h.cloud_reachable ? 'syncing' : 'pending';
    return 'synced';
}

