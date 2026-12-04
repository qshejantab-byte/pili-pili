<script setup>
import { Clock3, LayoutGrid, Plus, Receipt, UserRound } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import EmptyState from '../components/ui/EmptyState.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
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
const counts = computed(() => ['occupied', 'billed', 'free'].map((s) => ({ s, n: visible.value.filter((x) => x.status === s).length })));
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

function elapsed(iso) {
    const m = minutesSince(iso);
    return m < 60 ? t('service.minutes', { n: m }) : t('service.hours', { h: Math.floor(m / 60), m: String(m % 60).padStart(2, '0') });
}

// Busy tables are dark and lit (the login panel), free ones stay calm: occupancy reads at a glance.
const tone = {
    free: { card: 'tile', pill: 'bg-transparent px-0 text-stone-500 ring-0' },
    occupied: { card: 'surface-night shadow-(--shadow-float) ring-1 ring-night-950 hover:brightness-110', pill: 'bg-white/10 text-white ring-white/15' },
    billed: { card: 'surface-night shadow-(--shadow-float) ring-1 ring-night-950 hover:brightness-110', pill: 'bg-sky-400/20 text-sky-200 ring-sky-300/30' },
};
const dot = { free: 'bg-emerald-500', occupied: 'bg-brand-500', billed: 'bg-sky-500' };
</script>

<template>
    <section>
        <PageHeader :title="t('service.title')">
            <template #subtitle>
                <span class="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <span v-for="c in counts" :key="c.s" class="inline-flex items-center gap-1.5"><span class="size-2 rounded-full" :class="dot[c.s]" aria-hidden="true" /><span class="num font-semibold text-stone-900">{{ c.n }}</span> {{ t(`service.status.${c.s}`) }}</span>
                </span>
            </template>
            <template v-if="seeAll" #actions>
                <div role="group" :aria-label="t('service.show')" class="segmented w-full sm:w-auto">
                    <button v-for="mine in [true, false]" :key="String(mine)" type="button" class="segment flex-1" :aria-pressed="onlyMine === mine" @click="onlyMine = mine">
                        {{ mine ? t('service.mine') : t('service.all') }}
                    </button>
                </div>
            </template>
        </PageHeader>

        <div v-if="areas.length > 1" class="scroll-row mb-5">
            <button type="button" class="chip" :aria-pressed="area === null" @click="area = null">{{ t('service.allAreas') }}</button>
            <button v-for="a in areas" :key="a" type="button" class="chip" :aria-pressed="area === a" @click="area = a">{{ a || t('tables.noArea') }}</button>
        </div>

        <p v-if="message" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!loaded && !message" :label="t('app.loading')" />
        <EmptyState v-else-if="loaded && !visible.length" :icon="LayoutGrid" :title="seeAll ? t('service.noTables') : t('service.noneAssigned')" />

        <ul class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-6">
            <li v-for="tbl in visible" :key="tbl.id">
                <button
                    type="button"
                    class="group relative flex min-h-[9rem] w-full flex-col rounded-(--radius-panel) p-4 text-left transition-[transform,filter,box-shadow] duration-150 select-none active:scale-[0.985] disabled:opacity-55"
                    :class="tone[tbl.status].card"
                    :disabled="busy || (!tbl.order && !canOrder)"
                    :aria-label="`${tbl.name}, ${t(`service.status.${tbl.status}`)}`"
                    :data-test="`table-tile-${tbl.name}`"
                    @click="openTable(tbl)"
                >
                    <span class="flex items-start justify-between gap-2">
                        <span class="text-[1.625rem] leading-none font-semibold tracking-[-0.03em]">{{ tbl.name }}</span>
                        <span v-if="tbl.order?.draft_count" class="badge bg-brand-600 text-white shadow-(--shadow-ember) ring-brand-500">{{ t('service.notSent', tbl.order.draft_count) }}</span>
                        <span v-else class="badge" :class="tone[tbl.status].pill"><span class="size-1.5 rounded-full" :class="dot[tbl.status]" aria-hidden="true" />{{ t(`service.status.${tbl.status}`) }}</span>
                    </span>
                    <span v-if="tbl.order" class="mt-auto pt-4">
                        <span class="num block text-[1.375rem] leading-tight font-semibold tracking-tight text-white">{{ money(tbl.order.total) }}</span>
                        <span class="mt-1 flex items-center gap-3 text-[0.8125rem] text-night-400">
                            <span class="inline-flex items-center gap-1"><Receipt class="size-3.5" aria-hidden="true" />#{{ tbl.order.number }}</span>
                            <span class="inline-flex items-center gap-1"><Clock3 class="size-3.5" aria-hidden="true" />{{ elapsed(tbl.order.opened_at) }}</span>
                        </span>
                    </span>
                    <span v-else class="mt-auto flex items-center gap-1.5 pt-4 text-sm font-medium text-stone-500 transition-colors group-hover:text-brand-700">
                        <template v-if="opening === tbl.id"><LoadingSpinner /></template>
                        <template v-else-if="canOrder"><Plus class="size-4" aria-hidden="true" />{{ t('service.newOrder') }}</template>
                        <template v-else>{{ t('service.status.free') }}</template>
                    </span>
                    <span v-if="(tbl.order?.waiter.name || tbl.waiter?.name) && !tbl.mine" class="mt-2 flex items-center gap-1 truncate text-xs" :class="tbl.order ? 'text-night-400' : 'text-stone-500'">
                        <UserRound class="size-3 shrink-0" aria-hidden="true" />{{ tbl.order?.waiter.name || tbl.waiter?.name }}
                    </span>
                </button>
            </li>
        </ul>
    </section>
</template>
