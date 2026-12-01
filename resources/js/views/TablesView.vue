<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import BaseModal from '../components/BaseModal.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { naturalCompare } from '../money';

const { t } = useI18n();
const { busy, errors, message, run } = useForm();

const tables = ref([]);
const editing = ref(null); // single table
const bulk = ref(null); // numbered range

const areas = computed(() => {
    const groups = new Map();
    [...tables.value]
        .sort((a, b) => naturalCompare(a.name, b.name))
        .forEach((tbl) => {
            const key = tbl.area || '';
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(tbl);
        });
    return [...groups.entries()]
        .sort(([a], [b]) => (a === '') - (b === '') || naturalCompare(a, b))
        .map(([name, list]) => ({ name, tables: list }));
});
const areaNames = computed(() => areas.value.map((a) => a.name).filter(Boolean));
const bulkPreview = computed(() => {
    const b = bulk.value;
    if (!b || !Number(b.from) || !Number(b.to) || Number(b.to) < Number(b.from)) return '';
    const count = Number(b.to) - Number(b.from) + 1;
    return t('tables.bulkPreview', { first: `${b.prefix}${b.from}`, last: `${b.prefix}${b.to}`, count }, count);
});

async function load() {
    tables.value = (await api.get('/tables')).data;
}
onMounted(() => run(load));

function open(tbl = null, area = '') {
    editing.value = { id: tbl?.id ?? null, name: tbl?.name ?? '', area: tbl?.area ?? area, seats: tbl?.seats ?? '', active: tbl?.active ?? true };
}

function openBulk(area = '') {
    bulk.value = { prefix: 'T', from: 1, to: 10, area, seats: 4 };
}

const nullable = (v) => (v === '' || v === null ? null : v);

async function save() {
    const e = editing.value;
    const body = { name: e.name, area: nullable(e.area), seats: nullable(e.seats) === null ? null : Number(e.seats), active: e.active };
    if (await run(() => (e.id ? api.patch(`/tables/${e.id}`, body) : api.post('/tables', body)))) {
        editing.value = null;
        await run(load);
    }
}

async function saveBulk() {
    const b = bulk.value;
    const body = {
        prefix: b.prefix ?? '', from: Number(b.from), to: Number(b.to),
        area: nullable(b.area), seats: nullable(b.seats) === null ? null : Number(b.seats),
    };
    if (await run(() => api.post('/tables/bulk', body))) {
        bulk.value = null;
        await run(load);
    }
}

async function remove() {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('common.confirmDelete'), confirm: t('common.confirm'), tone: 'danger' })) return;
    if (await run(() => api.delete(`/tables/${editing.value.id}`).then(() => true))) {
        editing.value = null;
        await run(load);
    }
}
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('tables.title') }}</h1>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn-secondary" @click="openBulk()">+ {{ t('tables.addSeveral') }}</button>
                <button type="button" class="btn-primary" @click="open()">+ {{ t('tables.add') }}</button>
            </div>
        </div>
        <p v-if="message && !editing && !bulk" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!tables.length && !busy" class="card text-stone-600">{{ t('tables.empty') }}</p>

        <div v-for="a in areas" :key="a.name" class="card space-y-3">
            <div class="flex items-center justify-between gap-2">
                <h2 class="section-title text-lg">{{ a.name || t('tables.noArea') }} <span class="text-sm font-normal text-stone-500">({{ a.tables.length }})</span></h2>
                <button type="button" class="btn-secondary btn-sm" @click="open(null, a.name)">+ {{ t('common.add') }}</button>
            </div>
            <ul class="grid grid-cols-3 gap-2 sm:grid-cols-4 md:grid-cols-6 xl:grid-cols-8">
                <li v-for="tbl in a.tables" :key="tbl.id">
                    <button
                        type="button"
                        class="flex aspect-square w-full flex-col items-center justify-center rounded-xl border-2 p-1 text-center"
                        :class="tbl.active ? 'border-emerald-300 bg-emerald-50 hover:bg-emerald-100' : 'border-dashed border-stone-300 bg-stone-50 text-stone-400'"
                        @click="open(tbl)"
                    >
                        <span class="text-lg font-bold break-all">{{ tbl.name }}</span>
                        <span v-if="tbl.seats" class="text-xs text-stone-600">{{ t('tables.seatsShort', tbl.seats) }}</span>
                        <span v-if="!tbl.active" class="text-xs">{{ t('common.inactive') }}</span>
                    </button>
                </li>
            </ul>
        </div>

        <datalist id="areas">
            <option v-for="name in areaNames" :key="name" :value="name" />
        </datalist>

        <BaseModal v-if="editing" :title="editing.id ? editing.name : t('tables.add')" @close="editing = null">
            <form class="space-y-4" novalidate @submit.prevent="save">
                <div class="grid gap-3 sm:grid-cols-3">
                    <div>
                        <label for="tname" class="label">{{ t('tables.name') }}</label>
                        <input id="tname" v-model.trim="editing.name" class="field" maxlength="30" required>
                        <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
                    </div>
                    <div>
                        <label for="tarea" class="label">{{ t('tables.area') }}</label>
                        <input id="tarea" v-model.trim="editing.area" class="field" maxlength="60" list="areas" :placeholder="t('tables.areaPlaceholder')">
                    </div>
                    <div>
                        <label for="tseats" class="label">{{ t('tables.seats') }}</label>
                        <input id="tseats" v-model="editing.seats" type="number" min="1" max="99" inputmode="numeric" class="field">
                        <p v-if="errors.seats" class="error-text">{{ errors.seats }}</p>
                    </div>
                </div>
                <label class="flex min-h-11 items-center gap-3">
                    <input v-model="editing.active" type="checkbox" class="check">
                    <span>{{ t('tables.activeHint') }}</span>
                </label>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex flex-wrap justify-between gap-2">
                    <button v-if="editing.id" type="button" class="btn-danger" :disabled="busy" @click="remove">{{ t('common.delete') }}</button>
                    <div class="ml-auto flex gap-2">
                        <button type="button" class="btn-secondary" @click="editing = null">{{ t('common.cancel') }}</button>
                        <button type="submit" class="btn-primary" :disabled="busy || !editing.name">{{ t('common.save') }}</button>
                    </div>
                </div>
            </form>
        </BaseModal>

        <BaseModal v-if="bulk" :title="t('tables.addSeveral')" @close="bulk = null">
            <form class="space-y-4" novalidate @submit.prevent="saveBulk">
                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label for="bprefix" class="label">{{ t('tables.prefix') }}</label>
                        <input id="bprefix" v-model.trim="bulk.prefix" class="field" maxlength="20">
                    </div>
                    <div>
                        <label for="bfrom" class="label">{{ t('tables.from') }}</label>
                        <input id="bfrom" v-model="bulk.from" type="number" min="1" inputmode="numeric" class="field">
                    </div>
                    <div>
                        <label for="bto" class="label">{{ t('tables.to') }}</label>
                        <input id="bto" v-model="bulk.to" type="number" min="1" inputmode="numeric" class="field">
                    </div>
                </div>
                <p v-if="errors.from || errors.to" class="error-text">{{ errors.from || errors.to }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label for="barea" class="label">{{ t('tables.area') }}</label>
                        <input id="barea" v-model.trim="bulk.area" class="field" maxlength="60" list="areas" :placeholder="t('tables.areaPlaceholder')">
                    </div>
                    <div>
                        <label for="bseats" class="label">{{ t('tables.seats') }}</label>
                        <input id="bseats" v-model="bulk.seats" type="number" min="1" max="99" inputmode="numeric" class="field">
                    </div>
                </div>
                <p v-if="bulkPreview" class="rounded-lg bg-stone-100 p-3 text-sm" role="status">{{ bulkPreview }}</p>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="bulk = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !bulkPreview">{{ t('common.create') }}</button>
                </div>
            </form>
        </BaseModal>
    </section>
</template>
