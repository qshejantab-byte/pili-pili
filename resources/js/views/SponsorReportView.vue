<script setup>
import { Handshake, Printer } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import EmptyState from '../components/ui/EmptyState.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

/** What each sponsor owes the venue: sponsored units sold and not voided, at base price minus the price charged. */
const { t, locale } = useI18n();
const auth = useAuthStore();
const { message, run } = useForm();

const from = ref('');
const to = ref('');
const report = ref(null);
const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);
const units = computed(() => (report.value?.sponsors ?? []).reduce((n, s) => n + s.units, 0));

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
        <PageHeader :title="t('sponsorReport.title')" :subtitle="t('sponsorReport.intro')">
            <template #actions>
                <button type="button" class="btn-secondary w-full sm:w-auto print:hidden" :disabled="!report" @click="printPage"><Printer class="size-4" aria-hidden="true" />{{ t('sponsorReport.print') }}</button>
            </template>
        </PageHeader>

        <form class="panel mb-5 flex flex-col gap-3 p-4 sm:flex-row sm:items-end print:hidden" novalidate @submit.prevent="load">
            <div class="flex-1"><label for="srfrom" class="label">{{ t('audit.from') }}</label><input id="srfrom" v-model="from" type="date" class="field num"></div>
            <div class="flex-1"><label for="srto" class="label">{{ t('audit.to') }}</label><input id="srto" v-model="to" type="date" class="field num" :min="from"></div>
            <button type="submit" class="btn-primary">{{ t('sponsorReport.show') }}</button>
        </form>

        <p v-if="message" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!report && !message" :label="t('app.loading')" />

        <template v-if="report">
            <div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div class="card"><p class="text-sm text-stone-600">{{ t('sponsorReport.totalOwed') }}</p><p class="num mt-2 text-2xl font-semibold text-brand-700">{{ money(report.total) }}</p></div>
                <div class="card"><p class="text-sm text-stone-600">{{ t('sponsorReport.sponsors') }}</p><p class="num mt-2 text-2xl font-semibold">{{ report.sponsors.length }}</p></div>
                <div class="card col-span-2 sm:col-span-1"><p class="text-sm text-stone-600">{{ t('sponsorReport.unitsSold') }}</p><p class="num mt-2 text-2xl font-semibold">{{ units }}</p></div>
            </div>

            <EmptyState v-if="!report.sponsors.length" :icon="Handshake" :title="t('sponsorReport.none')" />

            <div v-for="s in report.sponsors" :key="s.id" class="panel mb-4 break-inside-avoid">
                <div class="panel-head">
                    <h2 class="section-title flex items-center gap-2"><Handshake class="size-4 text-brand-600" aria-hidden="true" />{{ s.name }}</h2>
                    <span class="num text-lg font-semibold">{{ money(s.owed) }}</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="data-table min-w-max">
                        <thead><tr><th>{{ t('sponsorReport.rule') }}</th><th>{{ t('billing.item') }}</th><th class="text-right">{{ t('sponsorReport.base') }}</th><th class="text-right">{{ t('sponsorReport.charged') }}</th><th class="text-right">{{ t('sponsorReport.share') }}</th><th class="text-right">{{ t('sponsorReport.unitsCol') }}</th><th class="text-right">{{ t('sponsorReport.owed') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(l, i) in s.lines" :key="i">
                                <td><span class="font-medium">{{ l.rule }}</span><span v-if="l.event" class="block text-xs text-stone-500">{{ l.event }}</span></td>
                                <td>{{ l.item }}</td>
                                <td class="num text-right text-stone-500">{{ money(l.base_price) }}</td>
                                <td class="num text-right">{{ money(l.unit_price) }}</td>
                                <td class="num text-right">{{ money(l.share) }}</td>
                                <td class="num text-right">{{ l.units }}</td>
                                <td class="num text-right font-semibold">{{ money(l.owed) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <p class="hint">{{ t('sponsorReport.howCounted') }}</p>
        </template>
    </section>
</template>
