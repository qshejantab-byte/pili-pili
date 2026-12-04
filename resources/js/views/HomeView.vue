<script setup>
import {
    BadgeCheck, CalendarCheck2, CircleAlert, CircleCheck, Clock3, HandCoins, LayoutGrid, Package, Printer, Receipt, RefreshCw, Tag, TrendingUp, Wallet,
} from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api } from '../api';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

const { t, locale } = useI18n();
const auth = useAuthStore();
const data = ref(null);
const failed = ref(false);
let timer = null;

const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);
const dateLabel = computed(() => (data.value
    ? new Date(`${data.value.business_date}T12:00:00`).toLocaleDateString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { weekday: 'long', day: 'numeric', month: 'long' })
    : ''));
const greeting = computed(() => {
    const h = new Date().getHours();
    return t(h < 12 ? 'dashboard.morning' : h < 18 ? 'dashboard.afternoon' : 'dashboard.evening', { name: auth.user?.name?.split(' ')[0] });
});

async function load() {
    if (document.visibilityState !== 'visible') return;
    try {
        data.value = await api.get('/dashboard');
        failed.value = false;
    } catch {
        failed.value = !data.value;
    }
}
onMounted(() => {
    load();
    timer = setInterval(load, 60000);
});
onUnmounted(() => clearInterval(timer));

const methods = computed(() => {
    const by = data.value?.sales?.by_method ?? {};
    const total = Object.values(by).reduce((a, b) => a + Math.max(0, b), 0);
    return [
        { key: 'cash', color: 'bg-stone-900' },
        { key: 'momo', color: 'bg-amber-400' },
        { key: 'card', color: 'bg-blue-600' },
    ].map((m) => ({ ...m, value: by[m.key] ?? 0, share: total ? Math.max(0, by[m.key] ?? 0) / total : 0 }));
});

const hours = computed(() => {
    const byHour = data.value?.by_hour ?? {};
    const keys = Object.keys(byHour);
    if (!keys.length) return [];
    const first = Math.min(...keys.map(Number));
    const last = Math.max(...keys.map(Number), first + 5);
    const max = Math.max(...Object.values(byHour), 1);
    return Array.from({ length: last - first + 1 }, (_, i) => {
        const h = String(first + i).padStart(2, '0');
        return { h, value: byHour[h] ?? 0, height: Math.round(((byHour[h] ?? 0) / max) * 100) };
    });
});

const tableStats = computed(() => {
    const tb = data.value?.tables;
    if (!tb) return null;
    const free = tb.free ?? 0;
    const occupied = tb.occupied ?? 0;
    const billed = tb.billed ?? 0;
    return { free, occupied, billed, total: free + occupied + billed };
});

/** Things that need someone's attention, most urgent first. Only what the server sent for this user. */
const attention = computed(() => {
    const d = data.value;
    if (!d) return [];
    const list = [];
    if (d.previous_day_open) list.push({ tone: 'bad', icon: CalendarCheck2, text: t('dashboard.previousDayOpen', { date: d.previous_day_open }), to: { name: 'day-close' } });
    if (d.sales && !d.sales.reconciled) list.push({ tone: 'bad', icon: CircleAlert, text: t('dashboard.notReconciled'), to: { name: 'day-close' } });
    if (d.printing && !d.printing.agent_online) list.push({ tone: 'bad', icon: Printer, text: t('alerts.agentOffline'), to: { name: 'print-status' } });
    if (d.printing?.failed) list.push({ tone: 'bad', icon: Printer, text: t('alerts.deadJobs', d.printing.failed), to: { name: 'print-status' } });
    if (d.printing?.down) list.push({ tone: 'warn', icon: Printer, text: t('alerts.printersDown', d.printing.down), to: { name: 'print-status' } });
    if (d.pending_payments) list.push({ tone: 'warn', icon: BadgeCheck, text: t('dashboard.pendingPayments', d.pending_payments), to: { name: 'pending-payments' } });
    if (d.sales?.refunds_due) list.push({ tone: 'warn', icon: HandCoins, text: t('dayClose.refundsDue', { amount: money(d.sales.refunds_due) }), to: { name: 'day-close' } });
    if (d.electronic_issues?.open_incidents) list.push({ tone: 'bad', icon: BadgeCheck, text: t('dashboard.openIncidents', d.electronic_issues.open_incidents), to: { name: 'pending-payments' } });
    if (d.electronic_issues?.failed_today) list.push({ tone: 'warn', icon: BadgeCheck, text: t('dashboard.failedPayments', d.electronic_issues.failed_today), to: { name: 'reports', query: { tab: 'electronic' } } });
    if (d.sync_conflicts) list.push({ tone: 'bad', icon: RefreshCw, text: t('dashboard.syncConflicts', d.sync_conflicts), to: { name: 'sync-issues' } });
    if (d.refunds_today?.outstanding && !d.sales?.refunds_due) list.push({ tone: 'warn', icon: HandCoins, text: t('dashboard.refundsOutstanding', { amount: money(d.refunds_today.outstanding) }), to: { name: 'reports', query: { tab: 'refunds' } } });
    if (d.stock_attention) list.push({ tone: 'warn', icon: Package, text: t('stock.attention', d.stock_attention), to: { name: 'stock' } });
    return list;
});

/** The last 7 business days, as bars (net sales). */
const trend = computed(() => {
    const days = data.value?.trend ?? [];
    const max = Math.max(1, ...days.map((d) => d.net_sales));
    return days.map((d) => ({
        ...d,
        height: Math.round((Math.max(0, d.net_sales) / max) * 100),
        label: new Date(`${d.date}T12:00:00`).toLocaleDateString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { weekday: 'short' }),
    }));
});
const salesHint = computed(() => {
    const orders = t('dashboard.ordersN', data.value.sales.orders);
    return data.value.average_order === undefined ? orders : `${orders} · ${t('dashboard.averageOrder')} ${money(data.value.average_order)}`;
});

const quick = computed(() => [
    { name: 'service', icon: LayoutGrid, label: t('nav.service'), text: t('dashboard.quick.service'), perm: ['tables.view_all', 'tables.view_assigned'] },
    { name: 'shift', icon: Wallet, label: t('nav.shift'), text: t('dashboard.quick.shift'), perm: ['shifts.open_own', 'shifts.close_own'] },
    { name: 'pending-payments', icon: BadgeCheck, label: t('nav.pendingPayments'), text: t('dashboard.quick.pending'), perm: ['payments.confirm'] },
    { name: 'day-close', icon: CalendarCheck2, label: t('nav.dayClose'), text: t('dashboard.quick.dayClose'), perm: ['reports.dayclose', 'dayclose.approve'] },
    { name: 'pricing', icon: Tag, label: t('nav.pricing'), text: t('dashboard.quick.pricing'), perm: ['prices.manage', 'events.manage', 'sponsors.manage'] },
].filter((q) => auth.can(...q.perm)));
</script>

<template>
    <section>
        <!-- Hero: the login panel's night and ember, with today's key figures for those allowed to see them -->
        <header class="surface-night mb-6 overflow-hidden rounded-[1.5rem] px-5 py-6 shadow-(--shadow-float) ring-1 ring-night-950 sm:px-8 sm:py-8" data-test="hero">
            <p class="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-sm text-night-400">
                <span class="capitalize">{{ dateLabel }}</span>
                <template v-if="data?.sales">
                    <span v-if="data.sales.closed" class="rounded-full bg-white/10 px-2 py-0.5 text-xs font-semibold text-night-300">{{ t('dashboard.dayClosed') }}</span>
                    <span v-else class="inline-flex items-center gap-1.5 rounded-full bg-emerald-400/15 px-2 py-0.5 text-xs font-semibold text-emerald-300"><span class="size-1.5 rounded-full bg-emerald-400" aria-hidden="true" />{{ t('dashboard.dayOpen') }}</span>
                </template>
            </p>
            <h1 class="mt-2 text-[1.875rem] leading-[1.08] font-semibold tracking-[-0.03em] text-white sm:text-[2.5rem]">{{ greeting }}</h1>
            <dl v-if="data?.sales" class="mt-7 grid grid-cols-2 gap-x-6 gap-y-6 border-t border-white/10 pt-6 lg:grid-cols-4" data-test="hero-figures">
                <RouterLink :to="{ name: 'day-close' }" class="group -m-2 rounded-xl p-2 transition-colors hover:bg-white/[0.05]">
                    <dt class="flex items-center gap-2 text-sm text-night-400"><TrendingUp class="size-4 text-brand-400" aria-hidden="true" />{{ t('dashboard.netSales') }}</dt>
                    <dd class="display-num mt-2 text-[1.375rem] whitespace-nowrap text-white sm:text-[2.25rem]">{{ money(data.sales.net) }}</dd>
                    <dd class="mt-1.5 text-[0.8125rem] text-night-400">{{ salesHint }}</dd>
                </RouterLink>
                <div>
                    <dt class="flex items-center gap-2 text-sm text-night-400"><Wallet class="size-4" aria-hidden="true" />{{ t('dashboard.moneyIn') }}</dt>
                    <dd class="display-num mt-2 text-[1.375rem] whitespace-nowrap text-white sm:text-[2.25rem]">{{ money(data.sales.money_net) }}</dd>
                    <dd class="mt-1.5 text-[0.8125rem] text-night-400">{{ t('dashboard.afterReversals') }}</dd>
                </div>
                <div>
                    <dt class="flex items-center gap-2 text-sm text-night-400"><Receipt class="size-4" aria-hidden="true" />{{ t('dashboard.toCollect') }}</dt>
                    <dd class="display-num mt-2 text-[1.375rem] whitespace-nowrap sm:text-[2.25rem]" :class="data.sales.outstanding ? 'text-amber-300' : 'text-white'">{{ money(data.sales.outstanding) }}</dd>
                    <dd class="mt-1.5 text-[0.8125rem] text-night-400">{{ t('dashboard.openOrdersN', data.open_orders ?? 0) }}</dd>
                </div>
                <div>
                    <dt class="flex items-center gap-2 text-sm text-night-400"><CircleAlert class="size-4" aria-hidden="true" />{{ t('dashboard.voidsDiscounts') }}</dt>
                    <dd class="display-num mt-2 text-[1.375rem] whitespace-nowrap text-white sm:text-[2.25rem]">{{ money(data.sales.voided + data.sales.discounts) }}</dd>
                    <dd class="mt-1.5 text-[0.8125rem] text-night-400">{{ t('dashboard.voidsDiscountsHint', { voids: money(data.sales.voided), discounts: money(data.sales.discounts) }) }}</dd>
                </div>
            </dl>
        </header>

        <LoadingSpinner v-if="!data && !failed" :label="t('app.loading')" />
        <p v-if="failed" class="alert-bad" role="alert">{{ t('app.offline') }}</p>

        <template v-if="data">
            <!-- Attention -->
            <ul v-if="attention.length" class="mb-6 grid gap-2 lg:grid-cols-2">
                <li v-for="(a, i) in attention" :key="i">
                    <RouterLink :to="a.to" :class="a.tone === 'bad' ? 'alert-bad' : 'alert-warn'" class="items-center font-medium transition hover:brightness-[0.98]">
                        <component :is="a.icon" class="size-5 shrink-0" aria-hidden="true" />
                        <span class="flex-1">{{ a.text }}</span>
                        <span class="text-sm font-semibold underline underline-offset-2">{{ t('alerts.open') }}</span>
                    </RouterLink>
                </li>
            </ul>

            <div v-if="data.sales || tableStats || data.shifts" class="grid gap-5 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                <div class="space-y-5">
                    <!-- Payments by method -->
                    <div v-if="data.sales" class="panel">
                        <div class="panel-head">
                            <h2 class="section-title">{{ t('dashboard.byMethod') }}</h2>
                            <span class="num text-sm font-semibold text-stone-700">{{ money(data.sales.money_net) }}</span>
                        </div>
                        <div class="p-4 sm:p-5">
                            <div class="flex h-3 overflow-hidden rounded-full bg-stone-100" role="img" :aria-label="t('dashboard.byMethod')">
                                <span v-for="m in methods" :key="m.key" :class="m.color" :style="{ width: `${m.share * 100}%` }" />
                            </div>
                            <dl class="mt-4 grid grid-cols-3 gap-3">
                                <div v-for="m in methods" :key="m.key">
                                    <dt class="flex items-center gap-2 text-sm text-stone-600"><span class="size-2.5 rounded-sm" :class="m.color" aria-hidden="true" />{{ t(`billing.methods.${m.key}`) }}</dt>
                                    <dd class="num mt-1 font-semibold">{{ money(m.value) }}</dd>
                                </div>
                            </dl>
                            <p v-if="data.sales.promotions_absorbed" class="mt-4 border-t border-line/70 pt-3 text-sm text-stone-600">
                                {{ t('dashboard.sponsorsOwe', { amount: money(data.sales.promotions_absorbed) }) }}
                            </p>
                        </div>
                    </div>

                    <!-- Sales by hour -->
                    <div v-if="data.sales" class="panel">
                        <div class="panel-head"><h2 class="section-title">{{ t('dashboard.byHour') }}</h2></div>
                        <div class="p-4 sm:p-5">
                            <p v-if="!hours.length" class="text-sm text-stone-500">{{ t('dashboard.noPaymentsYet') }}</p>
                            <div v-else class="flex h-36 items-end gap-1.5" role="img" :aria-label="t('dashboard.byHour')">
                                <div v-for="b in hours" :key="b.h" class="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1.5" :title="`${b.h}:00 · ${money(b.value)}`">
                                    <span class="w-full rounded-t-md transition-[height]" :class="b.value ? 'bg-brand-500' : 'bg-stone-100'" :style="{ height: `${Math.max(b.height, 3)}%` }" />
                                    <span class="num text-[0.6875rem] text-stone-500">{{ b.h }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="space-y-5">
                    <!-- Floor -->
                    <div v-if="tableStats" class="panel">
                        <div class="panel-head">
                            <h2 class="section-title">{{ t('dashboard.floor') }}</h2>
                            <RouterLink :to="{ name: 'service' }" class="text-sm font-semibold text-brand-700 hover:underline">{{ t('alerts.open') }}</RouterLink>
                        </div>
                        <div class="grid grid-cols-3 divide-x divide-line/70">
                            <div v-for="k in ['occupied', 'billed', 'free']" :key="k" class="px-4 py-4 text-center">
                                <p class="num text-2xl font-semibold">{{ tableStats[k] }}</p>
                                <p class="mt-1 text-sm text-stone-600">{{ t(`service.status.${k}`) }}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Open drawers -->
                    <div v-if="data.shifts" class="panel">
                        <div class="panel-head"><h2 class="section-title">{{ t('dashboard.openDrawers') }}</h2><span class="badge-neutral">{{ data.shifts.length }}</span></div>
                        <p v-if="!data.shifts.length" class="px-5 py-4 text-sm text-stone-500">{{ t('dashboard.noOpenDrawers') }}</p>
                        <ul v-else class="divide-y divide-line/70">
                            <li v-for="s in data.shifts" :key="s.id" class="flex items-center justify-between gap-3 px-4 py-3 sm:px-5">
                                <span class="flex items-center gap-3">
                                    <span class="grid size-8 place-items-center rounded-full bg-stone-100 text-stone-600"><Clock3 class="size-4" aria-hidden="true" /></span>
                                    <span><span class="block font-medium">{{ s.user }}</span><span class="block text-xs text-stone-500">{{ t('shift.since', { time: new Date(s.opened_at).toLocaleTimeString(locale === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' }) }) }}</span></span>
                                </span>
                                <span class="text-right"><span class="num block font-semibold">{{ money(s.expected_cash) }}</span><span class="block text-xs text-stone-500">{{ t('dashboard.inDrawer') }}</span></span>
                            </li>
                        </ul>
                    </div>

                    <!-- Pricing now -->
                    <div v-if="data.active_rules" class="panel">
                        <div class="panel-head">
                            <h2 class="section-title">{{ t('dashboard.pricesNow') }}</h2>
                            <RouterLink :to="{ name: 'pricing' }" class="text-sm font-semibold text-brand-700 hover:underline">{{ t('alerts.open') }}</RouterLink>
                        </div>
                        <p v-if="!data.active_rules.length" class="px-5 py-4 text-sm text-stone-500">{{ t('dashboard.noRulesNow') }}</p>
                        <ul v-else class="flex flex-wrap gap-2 p-4 sm:p-5">
                            <li v-for="r in data.active_rules" :key="r.id" class="badge-brand px-2.5 py-1 text-[0.8125rem]"><Tag class="size-3.5" aria-hidden="true" />{{ r.name }}</li>
                        </ul>
                    </div>

                    <div v-if="data.sales && !attention.length" class="alert-ok items-center">
                        <CircleCheck class="size-5 shrink-0" aria-hidden="true" />
                        <span>{{ t('dashboard.allGood') }}</span>
                    </div>
                </div>
            </div>

            <!-- Performance (Phase 9): each panel only when the server sent it for this person -->
            <div v-if="data.trend || data.departments || data.voids_today || data.refunds_today" class="mt-5 grid gap-5 lg:grid-cols-2" data-test="performance">
                <div v-if="data.trend" class="panel">
                    <div class="panel-head">
                        <h2 class="section-title">{{ t('dashboard.trend') }}</h2>
                        <RouterLink :to="{ name: 'reports', query: { tab: 'summary' } }" class="text-sm font-semibold text-brand-700 hover:underline">{{ t('dashboard.allReports') }}</RouterLink>
                    </div>
                    <div class="p-4 sm:p-5">
                        <div class="flex h-32 items-end gap-2" role="img" :aria-label="t('dashboard.trendHint')">
                            <div v-for="d in trend" :key="d.date" class="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1.5" :title="`${d.date} · ${money(d.net_sales)}`">
                                <span class="w-full rounded-t-md" :class="d.net_sales ? 'bg-brand-500' : 'bg-stone-100'" :style="{ height: `${Math.max(d.height, 3)}%` }" />
                                <span class="text-[0.6875rem] text-stone-500">{{ d.label }}</span>
                            </div>
                        </div>
                        <p class="mt-2 text-xs text-stone-500">{{ t('dashboard.trendHint') }}</p>
                    </div>
                </div>

                <div v-if="data.top_items" class="panel">
                    <div class="panel-head"><h2 class="section-title">{{ t('dashboard.topItems') }}</h2></div>
                    <p v-if="!data.top_items.length" class="px-5 py-4 text-sm text-stone-500">{{ t('dashboard.noSalesYet') }}</p>
                    <ol v-else class="divide-y divide-line/70">
                        <li v-for="(it, i) in data.top_items" :key="it.item" class="flex items-center justify-between gap-3 px-4 py-2.5 sm:px-5">
                            <span class="min-w-0 truncate"><span class="num mr-2 text-stone-400">{{ i + 1 }}</span>{{ it.item }} <span class="text-sm text-stone-500">· {{ t('dashboard.soldN', { n: it.sold }) }}</span></span>
                            <span class="num font-semibold">{{ money(it.item_sales) }}</span>
                        </li>
                    </ol>
                </div>

                <div v-if="data.departments" class="panel">
                    <div class="panel-head"><h2 class="section-title">{{ t('dashboard.departments') }}</h2></div>
                    <p v-if="!data.departments.length" class="px-5 py-4 text-sm text-stone-500">{{ t('dashboard.noSalesYet') }}</p>
                    <ul v-else class="space-y-3 p-4 sm:p-5">
                        <li v-for="d in data.departments" :key="d.department">
                            <p class="flex justify-between gap-3 text-sm"><span class="font-medium">{{ d.department }}</span><span class="num">{{ money(d.item_sales) }}</span></p>
                            <span class="mt-1 block h-2 overflow-hidden rounded-full bg-stone-100"><span class="block h-full rounded-full bg-stone-800" :style="{ width: `${d.share / 100}%` }" /></span>
                        </li>
                    </ul>
                </div>

                <div v-if="data.staff" class="panel">
                    <div class="panel-head"><h2 class="section-title">{{ t('dashboard.staffToday') }}</h2></div>
                    <p v-if="!data.staff.length" class="px-5 py-4 text-sm text-stone-500">{{ t('dashboard.noSalesYet') }}</p>
                    <ul v-else class="divide-y divide-line/70">
                        <li v-for="s in data.staff" :key="s.name" class="flex items-center justify-between gap-3 px-4 py-2.5 sm:px-5">
                            <span class="min-w-0 truncate">{{ s.name }} <span class="text-sm text-stone-500">· {{ t('dashboard.ordersN', s.orders) }}</span></span>
                            <span class="num font-semibold">{{ money(s.item_sales) }}</span>
                        </li>
                    </ul>
                </div>

                <div v-if="data.voids_today || data.refunds_today" class="panel">
                    <dl class="grid grid-cols-2 divide-x divide-line/70">
                        <div v-if="data.voids_today" class="p-4 sm:p-5">
                            <dt class="text-sm text-stone-600">{{ t('dashboard.voidsToday') }}</dt>
                            <dd class="num mt-1 text-xl font-semibold">{{ money(data.voids_today.amount) }}</dd>
                            <dd class="text-xs text-stone-500">{{ data.voids_today.count }}×</dd>
                        </div>
                        <div v-if="data.refunds_today" class="p-4 sm:p-5">
                            <dt class="text-sm text-stone-600">{{ t('dashboard.refundsToday') }}</dt>
                            <dd class="num mt-1 text-xl font-semibold">{{ money(data.refunds_today.reversed) }}</dd>
                        </div>
                    </dl>
                </div>
            </div>

            <!-- Quick actions -->
            <div v-if="quick.length" class="mt-6">
                <h2 class="eyebrow mb-3">{{ t('dashboard.quickTitle') }}</h2>
                <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <li v-for="q in quick" :key="q.name">
                        <RouterLink :to="{ name: q.name }" class="card group flex h-full items-start gap-4 transition hover:ring-line-strong hover:shadow-(--shadow-raise)">
                            <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-stone-900 text-white transition group-hover:bg-brand-600"><component :is="q.icon" class="size-5" aria-hidden="true" /></span>
                            <span><span class="block font-semibold">{{ q.label }}</span><span class="mt-0.5 block text-sm text-stone-600">{{ q.text }}</span></span>
                        </RouterLink>
                    </li>
                </ul>
            </div>
        </template>
    </section>
</template>
