<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { formatMoney, naturalCompare } from '../money';
import { useAuthStore } from '../stores/auth';
import { uuid } from '../uuid';

const REFRESH_MS = 10000;

const { t, locale } = useI18n();
const auth = useAuthStore();
const router = useRouter();
const { busy, message, run } = useForm();

const tables = ref([]);
const loaded = ref(false);
const area = ref(null);
const onlyMine = ref(true);
const opening = ref(null);
let timer = null;

const seeAll = computed(() => auth.can('tables.view_all'));
const canOrder = computed(() => auth.can('orders.create'));
const areas = computed(() => [...new Set(tables.value.map((tbl) => tbl.area || ''))].sort(naturalCompare));
const visible = computed(() => tables.value
    .filter((tbl) => area.value === null || (tbl.area || '') === area.value)
    .filter((tbl) => !seeAll.value || !onlyMine.value || tbl.mine)
    .sort((a, b) => naturalCompare(a.name, b.name)));
const money = (n) => formatMoney(n, auth.settings.currency || 'RWF', locale.value);

async function load() {
    tables.value = (await api.get('/pos/tables')).data;
    if (seeAll.value && !loaded.value && !tables.value.some((tbl) => tbl.mine)) onlyMine.value = false;
    loaded.value = true;
}

async function refresh() {
    if (document.visibilityState !== 'visible' || opening.value) return;
    try {
        await load();
    } catch {
        /* next refresh tries again; actions show their own errors */
    }
}

onMounted(() => {
    run(load);
    timer = setInterval(refresh, REFRESH_MS);
    document.addEventListener('visibilitychange', refresh);
});
onUnmounted(() => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', refresh);
});

async function openTable(tbl) {
    if (tbl.order) {
        // People who only bill and take payments go straight to the bill.
        const billOnly = !canOrder.value && auth.can('bills.print', 'payments.take', 'payments.confirm');
        router.push({ name: billOnly ? 'bill' : 'order', params: { id: tbl.order.id } });
        return;
    }
    if (!canOrder.value) return;
    opening.value = tbl.id;
    const order = await run(() => api.post(`/tables/${tbl.id}/order`, { client_uuid: uuid() }));
    opening.value = null;
    if (order) router.push({ name: 'order', params: { id: order.id } });
}

function minutesSince(iso) {
    return Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 60000));
}

const statusClass = {
    free: 'border-emerald-300 bg-white',
    occupied: 'border-amber-400 bg-amber-50',
    billed: 'border-sky-500 bg-sky-50',
};
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-2xl font-bold">{{ t('service.title') }}</h1>
            <div v-if="seeAll" role="group" :aria-label="t('service.show')" class="inline-flex overflow-hidden rounded-lg ring-1 ring-slate-300">
                <button
                    v-for="mine in [true, false]"
                    :key="String(mine)"
                    type="button"
                    class="min-h-11 px-4 font-semibold"
                    :class="onlyMine === mine ? 'bg-slate-800 text-white' : 'bg-white text-slate-700'"
                    :aria-pressed="onlyMine === mine"
                    @click="onlyMine = mine"
                >
                    {{ mine ? t('service.mine') : t('service.all') }}
                </button>
            </div>
        </div>

        <div v-if="areas.length > 1" class="flex gap-2 overflow-x-auto pb-1">
            <button type="button" class="min-h-11 shrink-0 rounded-full px-4 font-medium" :class="area === null ? 'bg-sky-700 text-white' : 'bg-white ring-1 ring-slate-300'" @click="area = null">{{ t('service.allAreas') }}</button>
            <button
                v-for="a in areas"
                :key="a"
                type="button"
                class="min-h-11 shrink-0 rounded-full px-4 font-medium"
                :class="area === a ? 'bg-sky-700 text-white' : 'bg-white ring-1 ring-slate-300'"
                @click="area = a"
            >
                {{ a || t('tables.noArea') }}
            </button>
        </div>

        <p v-if="message" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!loaded && !message" class="text-slate-600">{{ t('app.loading') }}</p>
        <p v-else-if="loaded && !visible.length" class="card text-slate-600">{{ seeAll ? t('service.noTables') : t('service.noneAssigned') }}</p>

        <ul class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
            <li v-for="tbl in visible" :key="tbl.id">
                <button
                    type="button"
                    class="flex min-h-32 w-full flex-col justify-between rounded-2xl border-2 p-3 text-left shadow-sm transition active:scale-[0.98] disabled:opacity-60"
                    :class="statusClass[tbl.status]"
                    :disabled="busy || (!tbl.order && !canOrder)"
                    :aria-label="`${tbl.name}, ${t(`service.status.${tbl.status}`)}`"
                    @click="openTable(tbl)"
                >
                    <span class="flex items-start justify-between gap-2">
                        <span class="text-2xl font-bold">{{ tbl.name }}</span>
                        <span v-if="tbl.order?.draft_count" class="rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white">
                            {{ t('service.notSent', tbl.order.draft_count) }}
                        </span>
                    </span>
                    <span v-if="tbl.order" class="space-y-0.5">
                        <span class="block text-lg font-semibold tabular-nums">{{ money(tbl.order.total) }}</span>
                        <span class="block text-sm text-slate-600">#{{ tbl.order.number }} · {{ t('service.minutes', { n: minutesSince(tbl.order.opened_at) }) }}</span>
                    </span>
                    <span v-else class="text-sm font-medium text-emerald-800">{{ opening === tbl.id ? t('app.loading') : t('service.status.free') }}</span>
                    <span v-if="(tbl.order?.waiter.name || tbl.waiter?.name) && !tbl.mine" class="mt-1 block truncate text-xs text-slate-500">
                        {{ tbl.order?.waiter.name || tbl.waiter?.name }}
                    </span>
                </button>
            </li>
        </ul>
    </section>
</template>
