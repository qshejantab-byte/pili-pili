<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import EmptyState from '../components/ui/EmptyState.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import StatTile from '../components/ui/StatTile.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { formatMoney, naturalCompare } from '../money';
import { useAuthStore } from '../stores/auth';

/**
 * Front office "Orders" (owner decision, 2026-12-09): the orders of one business day.
 * A waiter sees the orders they serve; with "See all orders" (Manager, Cashier, Owner) everyone's, by person.
 * Today's list refreshes every 20 seconds while the screen is visible.
 */
const REFRESH_MS = 20000;
const ACTIVE = ['open', 'billed', 'amending'];
const { t, locale } = useI18n();
const auth = useAuthStore();
const { message, run } = useForm();
const data = ref(null);
const date = ref(null); // null = today
const person = ref(null); // waiter id, or null = everyone
let timer = null;

const money = (n) => formatMoney(n, auth.settings?.currency ?? 'RWF', locale.value);
const time = (iso) => new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' });
const value = (o) => o.bill_total ?? o.amount; // the bill (discounts, service charge) once there is one
const isToday = computed(() => !data.value || data.value.date === data.value.today);

const orders = computed(() => (data.value?.orders ?? []).filter((o) => person.value === null || o.waiter.id === person.value));
const totals = computed(() => ({
    count: orders.value.length,
    active: orders.value.filter((o) => ACTIVE.includes(o.status)).length,
    paid: orders.value.filter((o) => o.status === 'paid').length,
    amount: orders.value.filter((o) => o.status !== 'void').reduce((s, o) => s + value(o), 0),
}));
// One chip per person who served an order this day (everyone's view only).
const people = computed(() => {
    const byId = new Map();
    for (const o of data.value?.orders ?? []) {
        const p = byId.get(o.waiter.id) ?? { id: o.waiter.id, name: o.waiter.name, count: 0, amount: 0 };
        p.count += 1;
        if (o.status !== 'void') p.amount += value(o);
        byId.set(o.waiter.id, p);
    }
    return [...byId.values()].sort((a, b) => naturalCompare(a.name, b.name));
});
const statusClass = (s) => ({ open: 'badge-info', billed: 'badge-warn', amending: 'badge-warn', paid: 'badge-ok', void: 'badge-neutral' }[s] ?? 'badge-neutral');
const itemsText = (o) => o.items.map((i) => `${i.qty} × ${i.name}`).join(', ');

async function load() {
    const query = date.value ? `?date=${date.value}` : '';
    data.value = await api.get(`/pos/orders${query}`);
}
async function refresh() {
    if (document.visibilityState !== 'visible' || !isToday.value) return;
    try { await load(); } catch { /* keep the last list; the next refresh tries again */ }
}
watch(date, () => run(load));
onMounted(() => {
    run(load);
    timer = setInterval(refresh, REFRESH_MS);
});
onUnmounted(() => clearInterval(timer));
</script>

<template>
    <section class="space-y-5">
        <PageHeader :title="t('dayOrders.title')" :subtitle="data?.all ? t('dayOrders.introAll') : t('dayOrders.introMine')">
            <template #actions>
                <label for="day-orders-date" class="sr-only">{{ t('dayOrders.day') }}</label>
                <input id="day-orders-date" type="date" class="field w-auto" :max="data?.today" :value="data?.date" @change="date = $event.target.value || null">
                <button v-if="!isToday" type="button" class="btn-secondary btn-sm" @click="date = null">{{ t('dayOrders.today') }}</button>
            </template>
        </PageHeader>
        <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>
        <p v-if="data && isToday" class="text-sm text-stone-500" data-test="live">{{ t('dayOrders.live') }}</p>

        <div v-if="data" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatTile :label="t('dayOrders.orders')" :value="totals.count" />
            <StatTile :label="t('dayOrders.active')" :value="totals.active" tone="brand" />
            <StatTile :label="t('dayOrders.paid')" :value="totals.paid" tone="ok" />
            <StatTile :label="t('dayOrders.amount')" :value="money(totals.amount)" :hint="t('dayOrders.amountHint')" />
        </div>

        <div v-if="data?.all && people.length" class="flex flex-wrap gap-2" data-test="people">
            <button type="button" class="btn-sm" :class="person === null ? 'btn-primary' : 'btn-secondary'" @click="person = null">
                {{ t('dayOrders.everyone') }} · {{ data.orders.length }}
            </button>
            <button v-for="p in people" :key="p.id" type="button" class="btn-sm" :class="person === p.id ? 'btn-primary' : 'btn-secondary'" @click="person = p.id">
                {{ p.name }} · {{ p.count }} · {{ money(p.amount) }}
            </button>
        </div>

        <EmptyState v-if="data && !orders.length" :title="isToday ? t('dayOrders.noneToday') : t('dayOrders.none')" />
        <ul class="space-y-3">
            <li v-for="o in orders" :key="o.id" class="card space-y-1.5" :data-test="`order-${o.id}`">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p class="font-semibold">
                        {{ t('dayOrders.number', { n: o.number }) }} · {{ t('dayOrders.table', { name: o.table }) }}
                        <span class="ml-1" :class="statusClass(o.status)">{{ t(`order.status.${o.status}`) }}</span>
                    </p>
                    <p class="font-semibold tabular-nums">{{ money(value(o)) }}</p>
                </div>
                <p class="text-sm text-stone-600">
                    {{ t('dayOrders.opened', { time: time(o.opened_at) }) }}<template v-if="o.closed_at"> · {{ t('dayOrders.closed', { time: time(o.closed_at) }) }}</template><template v-if="data.all"> · {{ o.waiter.name }}</template>
                </p>
                <p v-if="o.items.length" class="text-sm text-stone-800">{{ itemsText(o) }}</p>
                <p v-else-if="o.status !== 'void'" class="text-sm text-stone-500">{{ t('dayOrders.nothingSent') }}</p>
                <p v-if="o.not_sent" class="text-sm text-amber-800">{{ t('dayOrders.notSent', { n: o.not_sent }) }}</p>
                <RouterLink v-if="isToday && ACTIVE.includes(o.status)" :to="{ name: 'order', params: { id: o.id } }" class="btn-secondary btn-sm mt-1 inline-flex">
                    {{ t('dayOrders.open') }}
                </RouterLink>
            </li>
        </ul>
    </section>
</template>
