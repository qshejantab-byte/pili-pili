<script setup>
import { Download, Package, Printer } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import PageHeader from '../components/ui/PageHeader.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import ReportTable from '../components/reports/ReportTable.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

/**
 * Reports (Phase 9, docs/REPORTS.md): one period, one tab per report the person may see. The server computes
 * everything from the same records as the day close; this screen only shows, prints (A4) and exports CSV.
 */
const { t, te, locale } = useI18n();
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const { busy, message, run } = useForm();

const REPORTS = {
    summary: 'reports.sales', hours: 'reports.sales', items: 'reports.sales', departments: 'reports.department', staff: 'reports.sales',
    payments: 'reports.payments', discounts: 'reports.discounts', promotions: 'reports.sponsors', voids: 'reports.voids',
    refunds: 'reports.payments', electronic: 'reports.payments', print: 'reports.print', shifts: 'reports.dayclose',
};
const tabs = computed(() => Object.keys(REPORTS).filter((r) => auth.can(REPORTS[r])));
const tab = ref(tabs.value.includes(route.query.tab) ? route.query.tab : tabs.value[0]);

// Business days in Kigali (YYYY-MM-DD). The "today" of a day that started at 05:00 is good enough for presets;
// the server decides which business day each record belongs to.
const kigali = (d = new Date()) => d.toLocaleDateString('en-CA', { timeZone: 'Africa/Kigali' });
const shift = (date, days) => { const d = new Date(`${date}T12:00:00Z`); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10); };
const today = kigali();
const PRESETS = {
    today: [today, today], yesterday: [shift(today, -1), shift(today, -1)], week: [shift(today, -6), today],
    month: [`${today.slice(0, 8)}01`, today],
    lastMonth: [shift(`${today.slice(0, 8)}01`, -1).slice(0, 8) + '01', shift(`${today.slice(0, 8)}01`, -1)],
};
const range = ref({ from: route.query.from ?? today, to: route.query.to ?? route.query.from ?? today });
const preset = computed(() => Object.keys(PRESETS).find((k) => PRESETS[k][0] === range.value.from && PRESETS[k][1] === range.value.to));
const report = ref(null);

async function load() {
    if (!tab.value) return;
    router.replace({ query: { tab: tab.value, from: range.value.from, to: range.value.to } });
    const data = await run(() => api.get(`/reports/${tab.value}?from=${range.value.from}&to=${range.value.to}`));
    if (data) report.value = data;
}
onMounted(load);
watch([tab, range], load, { deep: true });

const money = (n) => formatMoney(n ?? 0, 'RWF', locale.value);
const cardValue = (c) => (c.type === 'money' ? money(c.value) : c.value.toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB'));

const printReport = () => window.print();

/** CSV of every table of the report: translated headers, raw numbers (RWF without separators) for spreadsheets. */
function downloadCsv() {
    const quote = (v) => (v === null || v === undefined ? '' : /[",;\n]/.test(String(v)) ? `"${String(v).replace(/"/g, '""')}"` : String(v));
    const label = (col, v) => (col.translate && te(`reports.values.${v}`) ? t(`reports.values.${v}`) : v);
    const lines = [];
    for (const table of report.value.tables) {
        lines.push(quote(t(`reports.tables.${table.key}`)));
        lines.push(table.columns.map((c) => quote(t(`reports.cols.${c.key}`) || c.key)).join(','));
        table.rows.forEach((r) => lines.push(table.columns.map((c) => quote(label(c, r[c.key]))).join(',')));
        lines.push('');
    }
    const BOM = String.fromCharCode(0xfeff); // lets Excel read the accents (UTF-8)
    const CRLF = String.fromCharCode(13, 10);
    const blob = new Blob([BOM + lines.join(CRLF)], { type: 'text/csv;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `pili-${tab.value}-${range.value.from}-${range.value.to}.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
}
</script>

<template>
    <section>
        <PageHeader :title="t('reports.title')" :subtitle="t('reports.intro')" class="print:hidden!">
            <template #actions>
                <button type="button" class="btn-secondary" :disabled="!report" data-test="report-print" @click="printReport"><Printer class="size-5" aria-hidden="true" />{{ t('reports.print') }}</button>
                <button type="button" class="btn-secondary" :disabled="!report" data-test="report-csv" @click="downloadCsv"><Download class="size-5" aria-hidden="true" />{{ t('reports.csv') }}</button>
            </template>
        </PageHeader>

        <!-- Printed heading (A4) -->
        <div class="mb-4 hidden print:block">
            <h1 class="text-xl font-semibold">{{ t(`reports.tabs.${tab}`) }}</h1>
            <p class="text-sm">{{ t('reports.printedFor', { venue: auth.settings?.venue_name ?? '', from: range.from, to: range.to }) }}</p>
        </div>

        <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden!">
            <div class="scroll-row flex max-w-full gap-2">
                <button v-for="(r, k) in PRESETS" :key="k" type="button" class="chip" :aria-pressed="preset === k" @click="range = { from: r[0], to: r[1] }">{{ t(`reports.presets.${k}`) }}</button>
            </div>
            <div class="flex gap-2">
                <label class="block"><span class="label">{{ t('reports.from') }}</span><input v-model="range.from" type="date" class="field" :max="range.to" data-test="report-from"></label>
                <label class="block"><span class="label">{{ t('reports.to') }}</span><input v-model="range.to" type="date" class="field" :min="range.from" data-test="report-to"></label>
            </div>
        </div>

        <div role="tablist" class="mb-5 flex gap-1 overflow-x-auto border-b border-stone-200 [scrollbar-width:none] print:hidden!">
            <button
                v-for="x in tabs" :key="x" type="button" role="tab" :aria-selected="tab === x" :data-test="`report-tab-${x}`"
                class="-mb-px flex min-h-11 shrink-0 items-center border-b-2 px-3 text-[0.9375rem] font-semibold whitespace-nowrap transition"
                :class="tab === x ? 'border-brand-600 text-stone-900' : 'border-transparent text-stone-500 hover:text-stone-800'" @click="tab = x"
            >
                {{ t(`reports.tabs.${x}`) }}
            </button>
            <RouterLink v-if="auth.can('reports.stock')" :to="{ name: 'stock', query: { tab: 'report' } }" class="-mb-px flex min-h-11 shrink-0 items-center gap-1.5 border-b-2 border-transparent px-3 text-[0.9375rem] font-semibold whitespace-nowrap text-stone-500 hover:text-stone-800">
                <Package class="size-4" aria-hidden="true" />{{ t('reports.stockReport') }}
            </RouterLink>
        </div>

        <p v-if="message" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="busy && !report" :label="t('app.loading')" />

        <div v-if="report && report.report === tab" class="space-y-5" :class="{ 'opacity-60': busy }" data-test="report">
            <dl v-if="report.cards.length" class="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
                <div v-for="c in report.cards" :key="c.key" class="panel p-4" :data-test="`card-${c.key}`">
                    <dt class="text-sm text-stone-600">{{ t(`reports.cards.${c.key}`) }}</dt>
                    <dd class="num mt-1 text-xl font-semibold">{{ cardValue(c) }}</dd>
                </div>
            </dl>
            <p v-for="n in report.notes ?? []" :key="n" class="alert-info">{{ t(`reports.notes.${n}`) }}</p>
            <p v-if="['items', 'departments', 'hours', 'staff'].includes(tab)" class="hint">{{ t('reports.notes.items') }}</p>
            <ReportTable v-for="table in report.tables" :key="table.key" :table="table" />
        </div>
    </section>
</template>
