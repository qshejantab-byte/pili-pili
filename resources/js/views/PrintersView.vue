<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import AgentsPanel from '../components/AgentsPanel.vue';
import BaseModal from '../components/BaseModal.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';

const PAPER_SIZES = [58, 80, 112];
const CODEPAGES = ['cp858', 'cp850', 'cp437', 'wpc1252'];

const { t } = useI18n();
const { busy, errors, message, run } = useForm();

const printers = ref([]);
const editing = ref(null);

const fallbackOptions = computed(() => printers.value.filter((p) => p.id !== editing.value?.id));

async function load() {
    printers.value = (await api.get('/printers')).data;
}
onMounted(() => run(load));

function open(p = null) {
    editing.value = {
        id: p?.id ?? null,
        name: p?.name ?? '',
        ip: p?.ip ?? '',
        port: p?.port ?? 9100,
        paper_mm: p?.paper_mm ?? 80,
        is_cashier: p?.is_cashier ?? false,
        fallback_printer_id: p?.fallback_printer_id ?? null,
        codepage: p?.codepage ?? 'cp858',
        active: p?.active ?? true,
    };
}

async function save() {
    const e = editing.value;
    const body = { ...e, port: Number(e.port), paper_mm: Number(e.paper_mm) };
    delete body.id;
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
            <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('printers.title') }}</h1>
            <button type="button" class="btn-primary" @click="open()">+ {{ t('printers.add') }}</button>
        </div>
        <p class="text-stone-600">{{ t('printers.intro') }}</p>
        <p v-if="message && !editing" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!printers.length && !busy" class="card text-stone-600">{{ t('printers.empty') }}</p>

        <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <li v-for="p in printers" :key="p.id">
                <button type="button" class="card w-full space-y-1 text-left transition hover:border-stone-300 hover:shadow-(--shadow-raise)" :class="!p.active && 'opacity-60'" @click="open(p)">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-lg font-semibold">{{ p.name }}</span>
                        <span class="rounded-full bg-stone-100 px-2 py-0.5 text-sm">{{ p.paper_mm }} mm</span>
                    </div>
                    <div class="font-mono text-sm text-stone-600">{{ p.ip }}:{{ p.port }}</div>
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
                <div class="grid grid-cols-3 gap-3">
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
                            :class="editing.paper_mm === size ? 'border-stone-900 bg-stone-50 ring-2 ring-stone-900/10' : 'border-stone-200'"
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
                <div v-if="editing.id" class="flex flex-wrap items-center gap-2 rounded-lg bg-stone-50 p-3">
                    <button type="button" class="btn-secondary" :disabled="busy || !editing.active" @click="testPrint(editing)">{{ t('printers.testPrint') }}</button>
                    <span v-if="testSent === editing.id" class="text-sm text-emerald-800" role="status">{{ t('printers.testQueued') }}</span>
                    <span v-else class="text-sm text-stone-500">{{ t('printers.testHint') }}</span>
                </div>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex flex-wrap justify-between gap-2">
                    <button v-if="editing.id" type="button" class="btn-danger" :disabled="busy" @click="remove">{{ t('common.delete') }}</button>
                    <div class="ml-auto flex gap-2">
                        <button type="button" class="btn-secondary" @click="editing = null">{{ t('common.cancel') }}</button>
                        <button type="submit" class="btn-primary" :disabled="busy || !editing.name || !editing.ip">{{ t('common.save') }}</button>
                    </div>
                </div>
            </form>
        </BaseModal>

        <AgentsPanel />
    </section>
</template>
