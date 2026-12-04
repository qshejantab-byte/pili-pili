<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatMoney } from '../../money';

/**
 * One report table as the server sends it: { key, columns: [{key, type, translate}], rows, totals }.
 * Money is formatted, codes are translated, the "by hour" table gets bars. Wide tables scroll inside the panel.
 */
const props = defineProps({ table: { type: Object, required: true } });
const { t, te, locale } = useI18n();
const money = (n) => formatMoney(n ?? 0, 'RWF', locale.value);

function cell(col, value) {
    if (value === null || value === undefined || value === '') return '—';
    if (col.translate) return te(`reports.values.${value}`) ? t(`reports.values.${value}`) : value;
    switch (col.type) {
        case 'money': return money(value);
        case 'percent': return `${(value / 100).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { maximumFractionDigits: 1 })} %`;
        case 'int': return value.toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB');
        case 'datetime': return new Date(value).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' });
        default: return value;
    }
}

const numeric = (col) => ['money', 'int', 'percent'].includes(col.type);
const max = computed(() => Math.max(1, ...props.table.rows.map((r) => Math.abs(r.item_sales ?? 0))));
const bars = computed(() => props.table.key === 'by_hour');
</script>

<template>
    <div class="panel break-inside-avoid" :data-test="`table-${table.key}`">
        <div class="panel-head"><h2 class="section-title">{{ t(`reports.tables.${table.key}`) }}</h2></div>
        <p v-if="!table.rows.length" class="px-5 py-4 text-sm text-stone-500">{{ t('reports.empty') }}</p>
        <div v-else class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th v-for="c in table.columns" :key="c.key" :class="{ 'text-right!': numeric(c) }">{{ t(`reports.cols.${c.key}`) }}</th>
                        <th v-if="bars" class="w-1/3 print:hidden!" />
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(r, i) in table.rows" :key="i">
                        <td v-for="c in table.columns" :key="c.key" :class="numeric(c) ? 'num text-right whitespace-nowrap' : 'min-w-24'">{{ cell(c, r[c.key]) }}</td>
                        <td v-if="bars" class="print:hidden!"><span class="block h-2.5 rounded-full bg-brand-500" :style="{ width: `${Math.max(2, (Math.abs(r.item_sales) / max) * 100)}%` }" /></td>
                    </tr>
                </tbody>
                <tfoot v-if="table.totals && table.rows.length > 1">
                    <tr class="font-semibold">
                        <td v-for="(c, n) in table.columns" :key="c.key" :class="{ 'num text-right whitespace-nowrap': numeric(c) }" class="border-t border-stone-300 px-3 py-2.5">
                            {{ n === 0 ? t('reports.total') : (c.key in table.totals ? cell(c, table.totals[c.key]) : '') }}
                        </td>
                        <td v-if="bars" class="print:hidden!" />
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</template>
