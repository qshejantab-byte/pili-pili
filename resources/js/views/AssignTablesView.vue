<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { naturalCompare } from '../money';
import { useAuthStore } from '../stores/auth';

const { t } = useI18n();
const auth = useAuthStore();
const { busy, message, run } = useForm();

const tables = ref([]);
const waiters = ref([]);
const waiterId = ref(null);
const selected = ref(new Set());
const done = ref(null);

const waiter = computed(() => waiters.value.find((w) => w.id === waiterId.value) ?? null);
const areas = computed(() => {
    const groups = new Map();
    [...tables.value].sort((a, b) => naturalCompare(a.name, b.name)).forEach((tbl) => {
        const key = tbl.area || '';
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(tbl);
    });
    return [...groups.entries()].sort(([a], [b]) => (a === '') - (b === '') || naturalCompare(a, b));
});
const selectedTables = computed(() => tables.value.filter((tbl) => selected.value.has(tbl.id)));
// Moving a table that another waiter serves needs the transfer permission (the server checks it too).
const needsTransfer = computed(() => selectedTables.value.some((tbl) => tbl.waiter && tbl.waiter.id !== waiterId.value));
const canGive = computed(() => waiter.value && selected.value.size > 0 && (!needsTransfer.value || auth.can('tables.transfer'))
    && (needsTransfer.value || auth.can('tables.assign')));
const canRelease = computed(() => auth.can('tables.assign') && selectedTables.value.some((tbl) => tbl.waiter));

function apply(data) {
    tables.value = data.tables;
    waiters.value = data.waiters;
}
onMounted(() => run(async () => apply(await api.get('/table-assignments'))));

function toggle(tbl) {
    const next = new Set(selected.value);
    next.has(tbl.id) ? next.delete(tbl.id) : next.add(tbl.id);
    selected.value = next;
    done.value = null;
}

function selectArea(list) {
    const next = new Set(selected.value);
    const all = list.every((tbl) => next.has(tbl.id));
    list.forEach((tbl) => (all ? next.delete(tbl.id) : next.add(tbl.id)));
    selected.value = next;
}

async function give() {
    const data = await run(() => api.post('/table-assignments', { user_id: waiterId.value, table_ids: [...selected.value] }));
    if (data) {
        apply(data);
        done.value = t('assign.given', { n: selected.value.size, name: waiter.value.name }, selected.value.size);
        selected.value = new Set();
    }
}

async function release() {
    const data = await run(() => api.post('/table-assignments/release', { table_ids: [...selected.value] }));
    if (data) {
        apply(data);
        done.value = t('assign.released');
        selected.value = new Set();
    }
}
</script>

<template>
    <section class="space-y-4 pb-24">
        <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('assign.title') }}</h1>
        <p class="text-stone-600">{{ t('assign.intro') }}</p>

        <div class="card space-y-2 p-3 sm:p-4">
            <h2 class="section-title">{{ t('assign.chooseWaiter') }}</h2>
            <p v-if="!waiters.length && !busy" class="text-stone-600">{{ t('assign.noWaiters') }}</p>
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="w in waiters"
                    :key="w.id"
                    type="button"
                    class="min-h-12 rounded-lg px-4 font-semibold"
                    :class="waiterId === w.id ? 'bg-stone-900 text-white' : 'bg-stone-100 hover:bg-stone-200'"
                    :aria-pressed="waiterId === w.id"
                    @click="waiterId = w.id; done = null"
                >
                    {{ w.name }}
                </button>
            </div>
        </div>

        <div v-for="[area, list] in areas" :key="area" class="card space-y-3 p-3 sm:p-4">
            <div class="flex items-center justify-between gap-2">
                <h2 class="section-title">{{ area || t('tables.noArea') }}</h2>
                <button type="button" class="btn-secondary btn-sm" @click="selectArea(list)">{{ t('assign.selectArea') }}</button>
            </div>
            <ul class="grid grid-cols-3 gap-2 sm:grid-cols-4 md:grid-cols-6 xl:grid-cols-8">
                <li v-for="tbl in list" :key="tbl.id">
                    <button
                        type="button"
                        class="flex min-h-20 w-full flex-col items-center justify-center rounded-xl border-2 p-1 text-center"
                        :class="selected.has(tbl.id) ? 'border-stone-900 bg-stone-50 ring-2 ring-stone-900/10' : 'border-stone-200 bg-white'"
                        :aria-pressed="selected.has(tbl.id)"
                        @click="toggle(tbl)"
                    >
                        <span class="text-lg font-bold">{{ tbl.name }}</span>
                        <span class="w-full truncate text-xs" :class="tbl.waiter ? 'text-stone-700' : 'text-stone-400'">{{ tbl.waiter?.name || t('assign.nobody') }}</span>
                        <span v-if="tbl.has_order" class="text-xs text-amber-700">● {{ t('service.status.occupied') }}</span>
                    </button>
                </li>
            </ul>
        </div>

        <div class="fixed inset-x-0 bottom-[calc(4rem+env(safe-area-inset-bottom))] z-20 border-t border-stone-200 bg-white/95 p-3 shadow-(--shadow-float) backdrop-blur md:bottom-0 md:left-[5.25rem] xl:left-64">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-2">
                <p v-if="message" class="error-text w-full" role="alert">{{ message }}</p>
                <p v-else-if="done" class="w-full text-sm font-semibold text-emerald-800" role="status">{{ done }}</p>
                <p v-else-if="needsTransfer && !auth.can('tables.transfer')" class="w-full text-sm text-amber-800">{{ t('assign.needTransfer') }}</p>
                <span class="text-sm text-stone-600">{{ t('assign.selected', selected.size) }}</span>
                <button v-if="auth.can('tables.assign')" type="button" class="btn-secondary ml-auto" :disabled="busy || !canRelease" @click="release">{{ t('assign.release') }}</button>
                <button type="button" class="btn-primary" :class="!auth.can('tables.assign') && 'ml-auto'" :disabled="busy || !canGive" @click="give">
                    {{ waiter ? t('assign.giveTo', { name: waiter.name }) : t('assign.pickWaiterFirst') }}
                </button>
            </div>
        </div>
    </section>
</template>
