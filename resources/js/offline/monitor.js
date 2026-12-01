import { computed } from 'vue';
import { markReachable, markUnreachable, online } from '../composables/connection';
import { agent, checkAgent, connectionState, loadAgentConfig } from './agent';

/**
 * Watches both links: the cloud (is the internet back?) and the venue agent (is it there, what is waiting?).
 * Faster while something is wrong, slower when all is well.
 */
let timer = null;
let users = 0;

export const state = computed(() => connectionState(online.value, agent));

async function probeCloud() {
    try {
        const response = await fetch('/api/setup/status', { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
        if (response.ok) markReachable();
        else markUnreachable();
    } catch {
        markUnreachable();
    }
}

async function cycle() {
    if (!online.value) await probeCloud(); // nothing else tells us the internet is back while working offline
    if (agent.url) await checkAgent();
    const calm = online.value && state.value === 'synced';
    timer = setTimeout(cycle, calm ? 30000 : 8000);
}

/** Start watching (several screens may ask; one timer runs). Returns a stop function. */
export function watchConnection() {
    users++;
    if (users === 1) {
        loadAgentConfig().then(() => {
            if (users > 0 && timer === null) cycle();
        });
    }
    return () => {
        users = Math.max(0, users - 1);
        if (users === 0) {
            clearTimeout(timer);
            timer = null;
        }
    };
}
