<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import AgentsPanel from '../components/AgentsPanel.vue';
import BaseModal from '../components/BaseModal.vue';
import FoundPrinterPicker from '../components/FoundPrinterPicker.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';

const PAPER_SIZES = [58, 80, 112];
// How each printer is reached. The first four are printed by a print service on a venue PC, the last two by a phone or tablet.
const TRANSPORTS = ['network', 'usb_spooler', 'usb_serial', 'bluetooth_serial', 'web_bluetooth', 'web_usb'];
const ON_PC = ['usb_spooler', 'usb_serial', 'bluetooth_serial'];
const BAUD_RATES = [9600, 19200, 38400, 57600, 115200];
const CODEPAGES = ['cp858', 'cp850', 'cp437', 'wpc1252'];

const { t } = useI18n();
const { busy, errors, message, run } = useForm();

const printers = ref([]);
const agents = ref([]);
const editing = ref(null);
// 'pick': choose a printer a print service found on its PC. 'manual': type the connection (any kind).
const mode = ref('manual');

const onPc = computed(() => ON_PC.includes(editing.value?.transport));
const canSave = computed(() => {
    const e = editing.value;
    if (!e?.name) return false;
    if (mode.value === 'pick') return picked.value;
    if (e.transport === 'network') return !!e.ip;
    if (onPc.value) return !!e.address && !!e.agent_id;
    return true;
});

const fallbackOptions = computed(() => printers.value.filter((p) => p.id !== editing.value?.id));

async function load() {
    const [p, a] = await Promise.all([api.get('/printers'), api.get('/agents')]);
    printers.value = p.data;
    agents.value = a.data.filter((x) => !x.revoked);
}
onMounted(() => run(load));

function open(p = null) {
    // A new printer starts from the list of found printers; an existing one shows its settings.
    mode.value = p ? 'manual' : 'pick';
    editing.value = {
        id: p?.id ?? null,
        name: p?.name ?? '',
        transport: p?.transport ?? 'network',
        ip: p?.ip ?? '',
        port: p?.port ?? 9100,
        address: p?.address ?? '',
        baud_rate: p?.baud_rate ?? null,
        agent_id: p?.agent_id ?? null,
        paper_mm: p?.paper_mm ?? 80,
        is_cashier: p?.is_cashier ?? false,
        fallback_printer_id: p?.fallback_printer_id ?? null,
        codepage: p?.codepage ?? 'cp858',
        active: p?.active ?? true,
    };
}

function pickFound(f) {
    const e = editing.value;
    Object.assign(e, { transport: f.transport, address: f.address, agent_id: f.agent_id, ip: '', baud_rate: null });
    if (!e.name) e.name = f.name.slice(0, 60);
    if (f.paper_mm && !e.id) e.paper_mm = f.paper_mm;
}

const picked = computed(() => mode.value === 'pick' && onPc.value && !!editing.value?.address && !!editing.value?.agent_id);

async function save() {
    const e = editing.value;
    const body = { ...e, port: Number(e.port), paper_mm: Number(e.paper_mm), baud_rate: e.baud_rate ? Number(e.baud_rate) : null };
    delete body.id;
    // Only what this connection uses is sent; the server clears the rest.
    const unused = {
        network: ['address', 'baud_rate'],
        usb_spooler: ['ip', 'port', 'baud_rate'],
        usb_serial: ['ip', 'port'],
        bluetooth_serial: ['ip', 'port', 'baud_rate'],
        web_bluetooth: ['ip', 'port', 'address', 'baud_rate', 'agent_id'],
        web_usb: ['ip', 'port', 'address', 'baud_rate', 'agent_id'],
    }[e.transport];
    for (const key of unused) delete body[key];
    if (await run(() => (e.id ? api.patch(`/printers/${e.id}`, body) : api.post('/printers', body)))) {
        editing.value = null;
        await run(load);
    }
}

const testSent = ref(null);

async function testPrint(p) {
    testSent.value = null;
    if (await run(() => api.post(`/printers/${p.id}/test-print`))) testSent.value = p.id;
}

async function remove() {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('common.confirmDelete'), confirm: t('common.confirm'), tone: 'danger' })) return;
    if (await run(() => api.delete(`/printers/${editing.value.id}`).then(() => true))) {
        editing.value = null;
        await run(load);
    }
}
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="page-title">{{ t('printers.title') }}</h1>
            <button type="button" class="btn-primary" @click="open()">+ {{ t('printers.add') }}</button>
        </div>
        <p class="text-stone-600">{{ t('printers.intro') }}</p>
        <p v-if="message && !editing" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!printers.length && !busy" class="card text-stone-600">{{ t('printers.empty') }}</p>

        <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <li v-for="p in printers" :key="p.id">
                <button type="button" class="card w-full space-y-1 text-left transition hover:ring-line-strong hover:shadow-(--shadow-raise)" :class="!p.active && 'opacity-60'" @click="open(p)">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-lg font-semibold">{{ p.name }}</span>
                        <span class="rounded-full bg-stone-100 px-2 py-0.5 text-sm">{{ p.paper_mm }} mm</span>
                    </div>
                    <div class="font-mono text-sm text-stone-600">{{ p.location }}<span v-if="p.agent" class="font-sans"> · {{ t('printers.onAgent', { name: p.agent.name }) }}</span></div>
                    <div class="text-sm">
                        <span v-if="p.is_cashier" class="font-medium text-brand-800">{{ t('printers.cashier') }}</span>
                        <span v-if="p.is_cashier && p.departments.length"> · </span>
                        <span v-if="p.departments.length">{{ p.departments.map((d) => d.name).join(', ') }}</span>
                        <span v-if="!p.is_cashier && !p.departments.length" class="text-amber-800">{{ t('printers.unused') }}</span>
                    </div>
                    <div v-if="p.fallback" class="text-sm text-stone-500">{{ t('printers.fallbackShort', { name: p.fallback.name }) }}</div>
                    <div v-if="!p.active" class="text-sm font-medium">{{ t('common.inactive') }}</div>
                </button>
            </li>
        </ul>

        <BaseModal v-if="editing" :title="editing.id ? editing.name : t('printers.add')" @close="editing = null">
            <form class="space-y-4" novalidate @submit.prevent="save">
                <div>
                    <label for="pname" class="label">{{ t('printers.name') }}</label>
                    <input id="pname" v-model.trim="editing.name" class="field" maxlength="60" :placeholder="t('printers.namePlaceholder')" required>
                    <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="label mb-0">{{ mode === 'pick' ? t('printers.found.title') : t('printers.connection') }}</span>
                    <button type="button" class="text-sm text-brand-700 underline" data-test="printer-mode" @click="mode = mode === 'pick' ? 'manual' : 'pick'">
                        {{ mode === 'pick' ? t('printers.found.manual') : t('printers.found.pickInstead') }}
                    </button>
                </div>
                <template v-if="mode === 'pick'">
                    <p class="hint -mt-2">{{ t('printers.found.intro') }}</p>
                    <FoundPrinterPicker
                        :agents="agents"
                        :printers="printers"
                        :editing-id="editing.id"
                        :selected="picked ? editing : null"
                        @pick="pickFound"
                        @agents="agents = $event"
                    />
                    <p class="hint">{{ t('printers.found.notListed') }}</p>
                    <p v-if="errors.address || errors.agent_id || errors.transport" class="error-text">{{ errors.address || errors.agent_id || errors.transport }}</p>
                </template>
                <div v-if="mode === 'manual'">
                    <label for="ptransport" class="label sr-only">{{ t('printers.connection') }}</label>
                    <select id="ptransport" v-model="editing.transport" class="field" data-test="printer-transport">
                        <option v-for="c in TRANSPORTS" :key="c" :value="c">{{ t(`printers.transports.${c}`) }}</option>
                    </select>
                    <p class="hint">{{ t(`printers.transportHints.${editing.transport}`) }}</p>
                    <p v-if="errors.transport" class="error-text">{{ errors.transport }}</p>
                </div>
                <div v-if="mode === 'manual' && onPc" class="grid grid-cols-3 gap-3">
                    <div :class="editing.transport === 'usb_serial' ? 'col-span-2' : 'col-span-3'">
                        <label for="paddress" class="label">{{ editing.transport === 'usb_spooler' ? t('printers.windowsName') : t('printers.comPort') }}</label>
                        <input
                            id="paddress"
                            v-model.trim="editing.address"
                            class="field font-mono"
                            maxlength="120"
                            autocomplete="off"
                            :placeholder="editing.transport === 'usb_spooler' ? 'XP-80C' : 'COM5'"
                            required
                        >
                        <p v-if="errors.address" class="error-text">{{ errors.address }}</p>
                    </div>
                    <div v-if="editing.transport === 'usb_serial'">
                        <label for="pbaud" class="label">{{ t('printers.baud') }}</label>
                        <select id="pbaud" v-model="editing.baud_rate" class="field">
                            <option :value="null">{{ t('printers.baudAuto') }}</option>
                            <option v-for="b in BAUD_RATES" :key="b" :value="b">{{ b }}</option>
                        </select>
                        <p v-if="errors.baud_rate" class="error-text">{{ errors.baud_rate }}</p>
                    </div>
                </div>
                <div v-if="mode === 'manual' && (onPc || editing.transport === 'network')">
                    <label for="pagent" class="label">{{ t('printers.agent') }}</label>
                    <select id="pagent" v-model="editing.agent_id" class="field" :required="onPc">
                        <option :value="null" :disabled="onPc">{{ onPc ? t('printers.agentChoose') : t('printers.agentAny') }}</option>
                        <option v-for="a in agents" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                    <p v-if="onPc && !agents.length" class="hint">{{ t('printers.agentNone') }}</p>
                    <p v-if="errors.agent_id" class="error-text">{{ errors.agent_id }}</p>
                </div>
                <div v-if="mode === 'manual' && editing.transport === 'network'" class="grid grid-cols-3 gap-3">
                    <div class="col-span-2">
                        <label for="pip" class="label">{{ t('printers.ip') }}</label>
                        <input id="pip" v-model.trim="editing.ip" class="field font-mono" inputmode="decimal" placeholder="192.168.1.50" autocomplete="off" required>
                        <p v-if="errors.ip" class="error-text">{{ errors.ip }}</p>
                    </div>
                    <div>
                        <label for="pport" class="label">{{ t('printers.port') }}</label>
                        <input id="pport" v-model="editing.port" type="number" min="1" max="65535" inputmode="numeric" class="field font-mono">
                        <p v-if="errors.port" class="error-text">{{ errors.port }}</p>
                    </div>
                </div>
                <fieldset>
                    <legend class="label">{{ t('printers.paper') }}</legend>
                    <div class="grid grid-cols-3 gap-2">
                        <label
                            v-for="size in PAPER_SIZES"
                            :key="size"
                            class="flex min-h-12 cursor-pointer flex-col items-center justify-center rounded-lg border-2 p-2 text-center"
                            :class="editing.paper_mm === size ? 'border-stone-900 bg-surface-2 ring-2 ring-stone-900/10' : 'border-line'"
                        >
                            <input v-model="editing.paper_mm" type="radio" class="sr-only" :value="size">
                            <span class="font-semibold">{{ size }} mm</span>
                            <span class="text-xs text-stone-600">{{ t(`printers.size.${size}`) }}</span>
                        </label>
                    </div>
                    <p v-if="errors.paper_mm" class="error-text">{{ errors.paper_mm }}</p>
                </fieldset>
                <div>
                    <label for="pfallback" class="label">{{ t('printers.fallback') }}</label>
                    <select id="pfallback" v-model="editing.fallback_printer_id" class="field">
                        <option :value="null">{{ t('common.none') }}</option>
                        <option v-for="p in fallbackOptions" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <p v-if="errors.fallback_printer_id" class="error-text">{{ errors.fallback_printer_id }}</p>
                </div>
                <label class="flex min-h-11 items-center gap-3">
                    <input v-model="editing.is_cashier" type="checkbox" class="check">
                    <span>{{ t('printers.cashierHint') }}</span>
                </label>
                <label class="flex min-h-11 items-center gap-3">
                    <input v-model="editing.active" type="checkbox" class="check">
                    <span>{{ t('printers.activeHint') }}</span>
                </label>
                <div>
                    <label for="pcodepage" class="label">{{ t('printers.codepage') }}</label>
                    <select id="pcodepage" v-model="editing.codepage" class="field">
                        <option v-for="c in CODEPAGES" :key="c" :value="c">{{ t(`printers.codepages.${c}`) }}</option>
                    </select>
                    <p class="hint">{{ t('printers.codepageHint') }}</p>
                </div>
                <div v-if="editing.id" class="flex flex-wrap items-center gap-2 rounded-lg bg-surface-2 p-3">
                    <button type="button" class="btn-secondary" :disabled="busy || !editing.active" @click="testPrint(editing)">{{ t('printers.testPrint') }}</button>
                    <span v-if="testSent === editing.id" class="text-sm text-emerald-800" role="status">{{ t('printers.testQueued') }}</span>
                    <span v-else class="text-sm text-stone-500">{{ t('printers.testHint') }}</span>
                </div>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex flex-wrap justify-between gap-2">
                    <button v-if="editing.id" type="button" class="btn-danger" :disabled="busy" @click="remove">{{ t('common.delete') }}</button>
                    <div class="ml-auto flex gap-2">
                        <button type="button" class="btn-secondary" @click="editing = null">{{ t('common.cancel') }}</button>
                        <button type="submit" class="btn-primary" :disabled="busy || !canSave">{{ t('common.save') }}</button>
                    </div>
                </div>
            </form>
        </BaseModal>

        <AgentsPanel />
    </section>
</template>
