<script setup>
/*
 * Lists the printers each print service found on its PC (installed in Windows, USB and Bluetooth COM ports),
 * so a manager picks one instead of typing a Windows name or a COM port. Picking emits the connection to use.
 */
import { onBeforeUnmount, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Bluetooth, Printer, RefreshCw, Usb } from 'lucide-vue-next';
import { api } from '../api';

const props = defineProps({
    agents: { type: Array, required: true },
    printers: { type: Array, required: true },
    editingId: { type: Number, default: null },
    selected: { type: Object, default: null }, // { transport, address, agent_id }
});
const emit = defineEmits(['pick', 'agents']);
const { t, locale } = useI18n();
const time = (iso) => new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' });

/** Every printer this print service found, as the connection it would be saved with. */
function found(agent) {
    const list = [];
    for (const p of agent.devices?.printers ?? []) {
        list.push({ key: `w:${p.name}`, transport: 'usb_spooler', address: p.name, title: p.name, detail: [t(`printers.found.via.${p.via || 'other'}`), p.driver].filter(Boolean).join(' · '), icon: p.via === 'bluetooth' ? Bluetooth : (p.via === 'usb' ? Usb : Printer), guess: p.name + ' ' + (p.driver ?? '') });
    }
    for (const c of agent.devices?.ports ?? []) {
        const bt = c.via === 'bluetooth';
        list.push({ key: `c:${c.port}`, transport: bt ? 'bluetooth_serial' : 'usb_serial', address: c.port.toUpperCase(), title: c.name || c.port, detail: `${t(bt ? 'printers.found.bluetoothPort' : 'printers.found.usbPort')} · ${c.port}`, icon: bt ? Bluetooth : Usb, guess: c.name ?? '' });
    }
    return list;
}

/** The printer already saved with this connection (another one cannot use it). */
function takenBy(agent, f) {
    return props.printers.find((p) => p.id !== props.editingId && p.agent_id === agent.id && p.transport === f.transport
        && String(p.address ?? '').toLowerCase() === f.address.toLowerCase());
}

function isSelected(agent, f) {
    const s = props.selected;
    return !!s && s.agent_id === agent.id && s.transport === f.transport && String(s.address ?? '').toLowerCase() === f.address.toLowerCase();
}

function pick(agent, f) {
    // Most thermal printers say their width in their name (POS58, XP-80C).
    const paper = /(^|\D)58(\D|$)/.test(f.guess) ? 58 : (/(^|\D)80(\D|$)/.test(f.guess) ? 80 : null);
    emit('pick', { transport: f.transport, address: f.address, agent_id: agent.id, name: f.title, paper_mm: paper });
}

// "Find printers": the print service looks again at its next heartbeat; poll until the new list is in.
const looking = ref({});
let timer = null;
async function findNow(agent) {
    looking.value = { ...looking.value, [agent.id]: true };
    try {
        await api.post(`/agents/${agent.id}/find-devices`);
    } catch {
        looking.value = { ...looking.value, [agent.id]: false };
        return;
    }
    const until = Date.now() + 45_000;
    clearInterval(timer);
    timer = setInterval(async () => {
        let list;
        try {
            list = (await api.get('/agents')).data.filter((a) => !a.revoked);
        } catch {
            return;
        }
        emit('agents', list);
        const still = list.filter((a) => a.devices?.looking).map((a) => a.id);
        looking.value = Object.fromEntries(Object.keys(looking.value).map((id) => [id, still.includes(Number(id))]));
        if (!still.length || Date.now() > until) {
            clearInterval(timer);
            looking.value = {};
        }
    }, 2000);
}
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="space-y-3" data-test="found-printers">
        <p v-if="!agents.length" class="hint">{{ t('printers.found.noAgents') }}</p>
        <section v-for="agent in agents" :key="agent.id" class="rounded-lg border border-line p-3">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <span class="font-semibold">{{ agent.name }}</span>
                    <span class="ml-2 text-sm" :class="agent.online ? 'text-emerald-800' : 'text-stone-500'">{{ agent.online ? t('printers.found.online') : t('printers.found.offline') }}</span>
                    <div v-if="agent.devices?.found_at" class="text-xs text-stone-500">{{ t('printers.found.checked', { time: time(agent.devices.found_at) }) }}</div>
                </div>
                <button type="button" class="btn-secondary btn-sm" :disabled="!agent.online || looking[agent.id]" :data-test="`find-${agent.id}`" @click="findNow(agent)">
                    <RefreshCw class="size-4" :class="looking[agent.id] && 'animate-spin'" aria-hidden="true" />
                    {{ looking[agent.id] ? t('printers.found.looking') : t('printers.found.findNow') }}
                </button>
            </div>
            <p v-if="!agent.devices?.found_at" class="text-sm text-stone-600">{{ agent.online ? t('printers.found.notYet') : t('printers.found.startAgent') }}</p>
            <p v-else-if="!found(agent).length" class="text-sm text-stone-600">{{ t('printers.found.none') }}</p>
            <ul v-else class="space-y-2">
                <li v-for="f in found(agent)" :key="f.key">
                    <button
                        type="button"
                        class="flex w-full items-center gap-3 rounded-lg border-2 p-2 text-left"
                        :class="isSelected(agent, f) ? 'border-stone-900 bg-surface-2' : 'border-line hover:border-line-strong'"
                        :disabled="!!takenBy(agent, f)"
                        :aria-pressed="isSelected(agent, f)"
                        :data-test="`found-${f.key}`"
                        @click="pick(agent, f)"
                    >
                        <component :is="f.icon" class="size-5 shrink-0 text-stone-600" aria-hidden="true" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium">{{ f.title }}</span>
                            <span class="block truncate text-sm text-stone-600">{{ f.detail }}</span>
                            <span v-if="takenBy(agent, f)" class="block text-sm text-amber-800">{{ t('printers.found.taken', { name: takenBy(agent, f).name }) }}</span>
                        </span>
                        <span v-if="isSelected(agent, f)" class="text-sm font-semibold">{{ t('printers.found.selected') }}</span>
                    </button>
                </li>
            </ul>
        </section>
    </div>
</template>
