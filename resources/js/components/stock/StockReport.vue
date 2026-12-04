<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../../api';
import { useForm } from '../../composables/useForm';

/**
 * Stock report between two business dates (reports.stock): per stock item, what was sent, given back, wasted,
 * received, adjusted and the count differences, plus the ledger check. Offline sales count once, on their own day.
 */
const { t } = useI18n();
const { busy, message, run } = useForm();
const kigaliToday = () => new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Kigali' });
const range = ref({ from: kigaliToday().slice(0, 8) + '01', to: kigaliToday() });
const onlyMoved = ref(true);
const report = ref(null);
const COLUMNS = ['sent', 'returned', 'wasted', 'consumed', 'received', 'adjusted', 'count_variance'];
const LABELS = { sent: 'sent', returned: 'returned', wasted: 'wasted', consumed: 'consumed', received: 'received', adjusted: 'adjusted', count_variance: 'countVariance' };

async function load() {
    const data = await run(() => api.get(`/stock/report?from=${range.value.from}&to=${range.value.to}`));
    if (data) report.value = data;
}
onMounted(load);

const rows = computed(() => (report.value?.items ?? []).filter((r) => !onlyMoved.value || r.moved));
const unit = (u) => t(`stock.units.${u}`);
const STATUS_BADGE = { ok: 'badge-ok', low: 'badge-warn', out: 'badge-bad', unknown: 'badge-neutral' };
</script>

<template>
    <div class="space-y-4">
        <form class="flex flex-wrap items-end gap-3" @submit.prevent="load">
            <div>
                <label for="r-from" class="label">{{ t('stock.report.from') }}</label>
                <input id="r-from" v-model="range.from" type="date" class="field" required>
            </div>
            <div>
                <label for="r-to" class="label">{{ t('stock.report.to') }}</label>
                <input id="r-to" v-model="range.to" type="date" class="field" required>
            </div>
            <button type="submit" class="btn-primary" :disabled="busy" data-test="report-show">{{ t('stock.report.show') }}</button>
            <label class="flex min-h-11 items-center gap-2 text-sm">
                <input v-model="onlyMoved" type="checkbox" class="check">
                <span>{{ t('stock.report.onlyMoved') }}</span>
            </label>
        </form>
        <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>

        <template v-if="report">
            <p v-if="report.mismatches.length" class="alert-bad" role="alert">{{ t('stock.report.ledgerBad', { names: report.mismatches.map((m) => m.name).join(', ') }) }}</p>
            <p v-else class="alert-ok" data-test="ledger-ok">{{ t('stock.report.ledgerOk') }}</p>
            <p v-if="!report.items.length" class="text-sm text-stone-600">{{ t('stock.report.empty') }}</p>

            <div v-else class="panel overflow-x-auto">
                <table class="data-table min-w-max" data-test="stock-report">
                    <thead>
                        <tr>
                            <th />
                            <th v-for="c in COLUMNS" :key="c" class="text-right">{{ t(`stock.report.${LABELS[c]}`) }}</th>
                            <th class="text-right!">{{ t('stock.report.level') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.id">
                            <td class="whitespace-nowrap font-medium">{{ r.name }} <span class="text-stone-400">({{ unit(r.unit) }})</span></td>
                            <td v-for="c in COLUMNS" :key="c" class="num text-right" :class="{ 'font-semibold': c === 'consumed', 'text-stone-400': r[c] === '0' }">{{ r[c] }}</td>
                            <td class="num text-right whitespace-nowrap"><span :class="STATUS_BADGE[r.status]">{{ r.status === 'unknown' ? '—' : r.balance }}</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="hint">{{ t('stock.report.consumedHint') }}</p>
        </template>
    </div>
</template>
