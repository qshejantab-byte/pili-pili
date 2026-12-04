<script setup>
import { Printer, StickyNote, Tag } from 'lucide-vue-next';
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import EmptyState from '../components/ui/EmptyState.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

/**
 * Promotions and what they cost the venue. The venue absorbs every promotional discount; sponsors are shown
 * as attribution only and never owe anything (phase 4b correction, docs/PRICING.md).
 */
const { t, locale } = useI18n();
const auth = useAuthStore();
const { message, run } = useForm();

const from = ref('');
const to = ref('');
const report = ref(null);
const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);

async function load() {
    const q = new URLSearchParams();
    if (from.value) q.set('from', from.value);
    if (to.value) q.set('to', to.value);
    const result = await run(() => api.get(`/reports/sponsors${q.toString() ? `?${q}` : ''}`));
    if (result) {
        report.value = result;
        from.value = result.from;
        to.value = result.to;
    }
}
onMounted(load);
const printPage = () => window.print();
</script>

<template>
    <section class="max-w-5xl">
        <PageHeader :title="t('promotions.title')" :subtitle="t('promotions.intro')">
            <template #actions>
                <button type="button" class="btn-secondary w-full sm:w-auto print:hidden!" :disabled="!report" @click="printPage"><Printer class="size-4" aria-hidden="true" />{{ t('promotions.print') }}</button>
            </template>
        </PageHeader>

        <form class="panel mb-5 flex flex-col gap-3 p-4 sm:flex-row sm:items-end print:hidden!" novalidate @submit.prevent="load">
            <div class="flex-1"><label for="srfrom" class="label">{{ t('audit.from') }}</label><input id="srfrom" v-model="from" type="date" class="field num"></div>
            <div class="flex-1"><label for="srto" class="label">{{ t('audit.to') }}</label><input id="srto" v-model="to" type="date" class="field num" :min="from"></div>
            <button type="submit" class="btn-primary">{{ t('promotions.show') }}</button>
        </form>

        <p v-if="message" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!report && !message" :label="t('app.loading')" />

        <template v-if="report">
            <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div class="card"><p class="text-sm text-stone-600">{{ t('promotions.absorbed') }}</p><p class="num mt-2 text-2xl font-semibold">{{ money(report.total_absorbed) }}</p></div>
                <div class="card"><p class="text-sm text-stone-600">{{ t('promotions.rulesCount') }}</p><p class="num mt-2 text-2xl font-semibold">{{ report.rules.length }}</p></div>
                <div class="card col-span-2 sm:col-span-1"><p class="text-sm text-stone-600">{{ t('promotions.units') }}</p><p class="num mt-2 text-2xl font-semibold">{{ report.units }}</p></div>
            </div>

            <div v-if="report.corrections.length" class="alert-info mb-5" role="note">
                <StickyNote class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                <div>
                    <p class="font-semibold">{{ t('promotions.corrections') }}</p>
                    <p v-for="c in report.corrections" :key="`${c.kind}${c.business_date}`" class="mt-1 text-sm">{{ t('promotions.correctionLegacy', { date: c.business_date, amount: money(c.details.legacy_sponsor_total) }) }}</p>
                </div>
            </div>

            <EmptyState v-if="!report.rules.length" :icon="Tag" :title="t('promotions.none')" />

            <div v-for="r in report.rules" :key="r.rule_id" class="panel mb-4 break-inside-avoid">
                <div class="panel-head">
                    <div>
                        <h2 class="section-title flex items-center gap-2"><Tag class="size-4 text-brand-600" aria-hidden="true" />{{ r.rule }}</h2>
                        <p class="text-sm text-stone-500"><template v-if="r.event">{{ r.event }}</template><template v-if="r.event && r.sponsor"> · </template><template v-if="r.sponsor">{{ t('promotions.presentedWith', { sponsor: r.sponsor }) }}</template></p>
                    </div>
                    <span class="text-right"><span class="num block text-lg font-semibold">{{ money(r.absorbed) }}</span><span class="block text-xs text-stone-500">{{ t('promotions.absorbedCol') }}</span></span>
                </div>
                <div class="overflow-x-auto">
                    <table class="data-table min-w-max">
                        <thead><tr><th>{{ t('promotions.item') }}</th><th class="text-right!">{{ t('promotions.base') }}</th><th class="text-right!">{{ t('promotions.charged') }}</th><th class="text-right!">{{ t('promotions.unitsCol') }}</th><th class="text-right!">{{ t('promotions.sales') }}</th><th class="text-right!">{{ t('promotions.absorbedCol') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(l, i) in r.lines" :key="i">
                                <td>{{ l.item }}</td>
                                <td class="num text-right text-stone-500">{{ money(l.base_price) }}</td>
                                <td class="num text-right">{{ money(l.unit_price) }}</td>
                                <td class="num text-right">{{ l.units }}</td>
                                <td class="num text-right">{{ money(l.sales) }}</td>
                                <td class="num text-right font-semibold">{{ money(l.absorbed) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <p class="hint">{{ t('promotions.howCounted') }}</p>
        </template>
    </section>
</template>
