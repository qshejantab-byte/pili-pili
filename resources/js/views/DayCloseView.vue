<script setup>
import { CalendarCheck2, CircleAlert, CircleCheck, Handshake, Lock, StickyNote } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api, ApiError } from '../api';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';
import { uuid } from '../uuid';

const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

const date = ref(null);
const today = ref(null);
const report = ref(null);
const close = ref(null);
const history = ref([]);
const corrections = ref(null);
const accountingCorrections = ref([]);
const showCorrections = ref(false);
const closing = ref(null); // { note }
const carrying = ref(null); // { ids: Set, reason }
const noteText = ref('');
let closeUuid = null;

const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);
const minus = (n) => (n ? `−${money(n)}` : money(0));
const dateTime = (iso) => (iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' }) : '—');
const canClose = computed(() => auth.can('dayclose.approve'));
const isOwner = computed(() => Boolean(auth.user?.is_owner));
const carryable = computed(() => (report.value?.unresolved ?? []).filter((o) => !o.carried_over && ['open', 'billed'].includes(o.status) && o.has_sent_items));

async function load(d = null) {
    const res = await api.get(`/day-close${d ? `?date=${d}` : ''}`);
    report.value = res.report;
    close.value = res.close;
    accountingCorrections.value = res.corrections ?? [];
    today.value = res.today;
    date.value = res.report.business_date;
    if (auth.can('reports.dayclose', 'dayclose.approve')) history.value = (await api.get('/day-closes')).data;
    corrections.value = null;
    showCorrections.value = false;
}
onMounted(() => run(() => load()));

async function loadCorrections() {
    showCorrections.value = !showCorrections.value;
    if (showCorrections.value && !corrections.value) corrections.value = await run(() => api.get(`/corrections?date=${date.value}`));
}

async function confirmClose() {
    closeUuid ??= uuid();
    const result = await run(async () => {
        try {
            return await api.post('/day-close', { business_date: date.value, note: closing.value.note || null, client_uuid: closeUuid });
        } catch (error) {
            if (error instanceof ApiError) closeUuid = null;
            throw error;
        }
    });
    if (result) {
        closeUuid = null;
        closing.value = null;
        await run(() => load(date.value));
    }
}

async function confirmCarry() {
    const c = carrying.value;
    const result = await run(() => api.post('/day-close/carry-over', { business_date: date.value, order_ids: [...c.ids], reason: c.reason }));
    if (result) {
        carrying.value = null;
        report.value = result.report;
    }
}

function toggleCarry(id) {
    const ids = new Set(carrying.value.ids);
    ids.has(id) ? ids.delete(id) : ids.add(id);
    carrying.value.ids = ids;
}

async function addNote() {
    const result = await run(() => api.post(`/day-closes/${close.value.id}/notes`, { note: noteText.value }));
    if (result) {
        close.value = result;
        noteText.value = '';
    }
}
</script>

<template>
    <section>
        <PageHeader :title="t('dayClose.title')" :subtitle="report ? t('dayClose.window', { from: dateTime(report.window.from), to: dateTime(report.window.to) }) : null">
            <template #actions>
                <label for="dcdate" class="sr-only">{{ t('dayClose.date') }}</label>
                <input id="dcdate" v-model="date" type="date" class="field num w-full sm:w-44" :max="today" @change="run(() => load(date))">
            </template>
        </PageHeader>
        <p v-if="message && !closing && !carrying" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!report && !message" :label="t('app.loading')" />

        <div v-if="report" class="space-y-5">
            <!-- Closed -->
            <div v-if="close" class="panel overflow-hidden ring-emerald-200">
                <div class="flex items-start gap-3 bg-emerald-50 px-4 py-4 sm:px-5">
                    <Lock class="mt-0.5 size-5 shrink-0 text-emerald-700" aria-hidden="true" />
                    <div class="min-w-0">
                        <p class="font-semibold text-emerald-900">{{ t('dayClose.closedBy', { name: close.closed_by, at: dateTime(close.closed_at) }) }}</p>
                        <p class="mt-0.5 text-sm text-emerald-900/80">{{ t('dayClose.frozen') }}</p>
                        <p v-if="close.note" class="mt-2 text-sm">{{ close.note }}</p>
                    </div>
                </div>
                <div v-if="close.notes.length || canClose" class="space-y-3 p-4 sm:px-5">
                    <ul v-if="close.notes.length" class="space-y-2 text-sm">
                        <li v-for="(n, i) in close.notes" :key="i" class="flex gap-2"><StickyNote class="mt-0.5 size-4 shrink-0 text-stone-400" aria-hidden="true" /><span>{{ n.note }} <span class="text-stone-500">— {{ n.by }}, {{ dateTime(n.at) }}</span></span></li>
                    </ul>
                    <form v-if="canClose" class="flex flex-col gap-2 sm:flex-row" novalidate @submit.prevent="addNote">
                        <label for="dcnote" class="sr-only">{{ t('dayClose.addNote') }}</label>
                        <input id="dcnote" v-model.trim="noteText" class="field" maxlength="500" :placeholder="t('dayClose.notePlaceholder')">
                        <button type="submit" class="btn-secondary shrink-0" :disabled="busy || !noteText">{{ t('dayClose.addNote') }}</button>
                    </form>
                </div>
            </div>

            <!-- Documented corrections (figures are kept as recorded; this explains them) -->
            <div v-if="accountingCorrections.length" class="alert-info" role="note">
                <StickyNote class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                <div>
                    <p class="font-semibold">{{ t('dayClose.corrections') }}</p>
                    <p v-for="c in accountingCorrections" :key="c.kind" class="mt-1 text-sm">{{ t('promotions.correctionLegacy', { date: c.business_date, amount: money(c.details.legacy_sponsor_total) }) }}</p>
                </div>
            </div>

            <!-- Blockers -->
            <div v-if="!close && report.blockers.length" class="alert-warn" role="status">
                <CircleAlert class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                <div>
                    <h2 class="font-semibold">{{ t('dayClose.blockersTitle') }}</h2>
                    <ul class="mt-1 list-disc space-y-1 pl-5 text-sm">
                        <li v-for="b in report.blockers" :key="b">{{ t(`dayClose.blockers.${b}`, { date: report.earlier_open_day, n: b === 'voids_to_review' ? report.voids.to_review : report.pending_payments }) }}</li>
                    </ul>
                    <ul v-if="report.reconciliation.problems.length" class="mt-2 list-disc pl-5 text-sm text-red-800">
                        <li v-for="p in report.reconciliation.problems" :key="p">{{ p }}</li>
                    </ul>
                </div>
            </div>

            <!-- Headline -->
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4 [&>*]:min-w-0">
                <div class="card"><p class="text-sm text-stone-600">{{ t('dayClose.net') }}</p><p class="num mt-2 text-2xl font-semibold">{{ money(report.sales.net) }}</p></div>
                <div class="card"><p class="text-sm text-stone-600">{{ t('dayClose.moneyNet') }}</p><p class="num mt-2 text-2xl font-semibold">{{ money(report.money.net) }}</p></div>
                <div class="card"><p class="text-sm text-stone-600">{{ t('dayClose.outstanding') }}</p><p class="num mt-2 text-2xl font-semibold" :class="report.sales.outstanding ? 'text-amber-700' : ''">{{ money(report.sales.outstanding) }}</p></div>
                <div class="card"><p class="text-sm text-stone-600">{{ t('dayClose.variance') }}</p><p class="num mt-2 text-2xl font-semibold" :class="report.cash.variance ? 'text-red-700' : 'text-emerald-700'">{{ money(report.cash.variance) }}</p></div>
            </div>

            <div class="grid gap-5 lg:grid-cols-2 [&>*]:min-w-0">
                <!-- Sales -->
                <div class="panel">
                    <div class="panel-head"><h2 class="section-title">{{ t('dayClose.sales', { n: report.sales.orders }) }}</h2></div>
                    <dl class="p-4 text-[0.9375rem] sm:px-5">
                        <div class="kv"><dt class="text-stone-600">{{ t('dayClose.gross') }}</dt><dd class="num">{{ money(report.sales.gross) }}</dd></div>
                        <div class="kv" :class="{ 'text-red-800': report.sales.voided }"><dt>{{ t('dayClose.voided') }}</dt><dd class="num">{{ minus(report.sales.voided) }}</dd></div>
                        <div class="kv" :class="{ 'text-red-800': report.sales.discounts }"><dt>{{ t('dayClose.discounts') }}</dt><dd class="num">{{ minus(report.sales.discounts) }}</dd></div>
                        <div class="kv"><dt class="text-stone-600">{{ t('dayClose.serviceCharge') }}</dt><dd class="num">+{{ money(report.sales.service_charge) }}</dd></div>
                        <div class="kv mt-1 border-t border-line pt-2 text-lg font-semibold"><dt>{{ t('dayClose.net') }}</dt><dd class="num">{{ money(report.sales.net) }}</dd></div>
                        <div class="kv text-stone-600"><dt>{{ t('dayClose.paidToward') }}</dt><dd class="num">{{ money(report.sales.paid) }}</dd></div>
                        <div class="kv font-semibold" :class="report.sales.outstanding ? 'text-amber-800' : 'text-emerald-800'"><dt>{{ t('dayClose.outstanding') }}</dt><dd class="num">{{ money(report.sales.outstanding) }}</dd></div>
                    </dl>
                </div>

                <!-- Money -->
                <div class="panel">
                    <div class="panel-head"><h2 class="section-title">{{ t('dayClose.money') }}</h2></div>
                    <div class="overflow-x-auto">
                        <table class="data-table">
                            <thead><tr><th /><th class="text-right!">{{ t('dayClose.received') }}</th><th class="text-right!">{{ t('dayClose.tips') }}</th><th class="text-right!">{{ t('dayClose.reversed') }}</th><th class="text-right!">{{ t('dayClose.netCol') }}</th></tr></thead>
                            <tbody>
                                <tr v-for="(m, key) in report.money.by_method" :key="key">
                                    <td class="whitespace-nowrap">{{ t(`billing.methods.${key}`) }} <span class="text-stone-400">({{ m.count }})</span></td>
                                    <td class="num text-right">{{ money(m.received) }}</td>
                                    <td class="num text-right">{{ money(m.tips) }}</td>
                                    <td class="num text-right" :class="m.reversed ? 'text-red-800' : 'text-stone-400'">{{ m.reversed ? minus(m.reversed) : '—' }}</td>
                                    <td class="num text-right font-semibold">{{ money(m.net) }}</td>
                                </tr>
                                <tr class="bg-surface-2 font-semibold">
                                    <td>{{ t('billing.total') }}</td>
                                    <td class="num text-right">{{ money(report.money.received) }}</td>
                                    <td class="num text-right">{{ money(report.money.tips) }}</td>
                                    <td class="num text-right" :class="report.money.reversed ? 'text-red-800' : 'text-stone-400'">{{ report.money.reversed ? minus(report.money.reversed) : '—' }}</td>
                                    <td class="num text-right">{{ money(report.money.net) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="report.money.refunds_due" class="alert-warn m-4 text-sm">{{ t('dayClose.refundsDue', { amount: money(report.money.refunds_due) }) }}</p>
                </div>
            </div>

            <!-- Cash -->
            <div class="panel min-w-0">
                <div class="panel-head"><h2 class="section-title">{{ t('dayClose.cash') }}</h2></div>
                <p v-if="!report.cash.shifts.length" class="px-5 py-4 text-sm text-stone-600">{{ t('dayClose.noShifts') }}</p>
                <div v-else class="overflow-x-auto">
                    <table class="data-table min-w-max">
                        <thead><tr><th>{{ t('dayClose.drawer') }}</th><th class="text-right!">{{ t('dayClose.float') }}</th><th class="text-right!">{{ t('dayClose.expected') }}</th><th class="text-right!">{{ t('dayClose.counted') }}</th><th class="text-right!">{{ t('dayClose.variance') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="s in report.cash.shifts" :key="s.id">
                                <td>{{ s.user }} <span v-if="s.status === 'open'" class="badge-warn ml-1">{{ t('dayClose.stillOpen') }}</span><div v-if="s.note" class="text-xs text-stone-500">{{ s.note }}</div></td>
                                <td class="num text-right">{{ money(s.opening_float) }}</td>
                                <td class="num text-right">{{ money(s.expected_cash) }}</td>
                                <td class="num text-right">{{ s.counted_cash === null ? '—' : money(s.counted_cash) }}</td>
                                <td class="num text-right font-semibold" :class="s.variance ? 'text-red-800' : 'text-emerald-800'">{{ s.variance === null ? '—' : money(s.variance) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="border-t border-line/70 px-4 py-3 text-sm sm:px-5" :class="report.cash.variance ? 'font-semibold text-red-800' : 'text-emerald-800'">{{ t('dayClose.cashSummary', { received: money(report.cash.received), returned: money(report.cash.returned), variance: money(report.cash.variance) }) }}</p>
            </div>

            <div class="grid gap-5 lg:grid-cols-2 [&>*]:min-w-0">
                <!-- Voids and corrections -->
                <div class="panel">
                    <div class="panel-head"><h2 class="section-title">{{ t('dayClose.voidsTitle') }}</h2></div>
                    <div class="space-y-2 p-4 text-sm sm:px-5">
                        <p>{{ t('dayClose.voidsSummary', { n: report.voids.count, stock: money(report.voids.return_to_stock), waste: money(report.voids.waste), none: money(report.voids.no_stock ?? 0) }) }}</p>
                        <p v-if="report.corrections_today.voids || report.corrections_today.reversals_on_earlier_orders || report.corrections_today.payments_on_earlier_orders" class="text-stone-600">
                            {{ t('dayClose.earlierCorrections', { voids: money(report.corrections_today.voids), reversals: money(report.corrections_today.reversals_on_earlier_orders), payments: money(report.corrections_today.payments_on_earlier_orders) }) }}
                        </p>
                        <button v-if="auth.can('reports.voids', 'reports.dayclose', 'dayclose.approve')" type="button" class="btn-ghost btn-sm -ml-2" :aria-expanded="showCorrections" @click="loadCorrections">{{ showCorrections ? t('dayClose.hideDetails') : t('dayClose.showDetails') }}</button>
                        <ul v-if="showCorrections && corrections" class="divide-y divide-line/70 rounded-xl border border-line">
                            <li v-for="v in corrections.voids" :key="`v${v.id}`" class="px-3 py-2">{{ v.qty }} × {{ v.item_name }} · {{ money(v.amount) }} · {{ v.reason }} · {{ v.disposition ? t(`voids.disposition.${v.disposition}`) : t('reports.values.no_stock') }} · {{ v.by }}</li>
                            <li v-for="r in corrections.reversals" :key="`r${r.id}`" class="px-3 py-2">{{ t('reversals.line', { method: t(`billing.methods.${r.method}`), amount: money(r.amount) }) }} · {{ r.reason }} · {{ t(`reversals.status.${r.refund_status}`) }} · {{ r.by }}</li>
                        </ul>
                    </div>
                </div>

                <!-- Promotions: what price rules cost the venue (never income, never owed by sponsors) -->
                <div class="panel">
                    <div class="panel-head"><h2 class="section-title flex items-center gap-2"><Handshake class="size-4 text-stone-500" aria-hidden="true" />{{ t('dayClose.sponsors') }}</h2><span class="num font-semibold">{{ money(report.promotions?.total_absorbed ?? 0) }}</span></div>
                    <p v-if="!report.promotions?.rules.length" class="px-5 py-4 text-sm text-stone-500">{{ t('dayClose.noSponsors') }}</p>
                    <ul v-else class="divide-y divide-line/70">
                        <li v-for="r in report.promotions.rules" :key="r.rule_id" class="flex justify-between gap-3 px-4 py-3 text-sm sm:px-5">
                            <span><span class="font-medium">{{ r.rule }}</span><span v-if="r.sponsor" class="text-stone-500"> · {{ t('dayClose.presentedWith', { sponsor: r.sponsor }) }}</span> <span class="text-stone-500">· {{ t('promotions.unitsN', r.units) }}</span></span>
                            <span class="num font-semibold">{{ money(r.absorbed) }}</span>
                        </li>
                    </ul>
                </div>
            </div>

            <!-- Unresolved orders -->
            <div v-if="report.unresolved.length" class="panel">
                <div class="panel-head">
                    <h2 class="section-title">{{ t('dayClose.unresolved') }}</h2>
                    <button v-if="!close && isOwner && carryable.length" type="button" class="btn-secondary btn-sm" @click="carrying = { ids: new Set(), reason: '' }">{{ t('dayClose.carryOver') }}</button>
                </div>
                <ul class="divide-y divide-line/70 text-sm">
                    <li v-for="o in report.unresolved" :key="o.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-5">
                        <span>{{ o.table }} #{{ o.number }} · {{ o.waiter }} · {{ t(`order.status.${o.status}`) }}<template v-if="o.business_date !== report.business_date"> · {{ o.business_date }}</template></span>
                        <span class="flex items-center gap-2">
                            <span class="num font-semibold">{{ money(o.outstanding) }}</span>
                            <span v-if="o.carried_over" class="badge-info">{{ t('dayClose.carried') }}</span>
                            <RouterLink :to="{ name: 'bill', params: { id: o.id } }" class="btn-secondary btn-sm">{{ t('dayClose.open') }}</RouterLink>
                        </span>
                    </li>
                </ul>
            </div>

            <!-- Close bar -->
            <div class="sticky bottom-20 z-10 flex flex-col gap-3 rounded-(--radius-panel) border border-line bg-white/95 p-3 shadow-(--shadow-float) backdrop-blur sm:flex-row sm:items-center md:bottom-4">
                <p class="flex flex-1 items-center gap-2 px-1 text-sm font-medium" :class="report.reconciliation.ok ? 'text-emerald-800' : 'text-red-800'">
                    <component :is="report.reconciliation.ok ? CircleCheck : CircleAlert" class="size-5 shrink-0" aria-hidden="true" />{{ report.reconciliation.ok ? t('dayClose.reconciled') : t('dayClose.notReconciled') }}
                </p>
                <button v-if="!close && canClose" type="button" class="btn-brand btn-lg" :disabled="busy || !report.can_close" @click="closing = { note: '' }"><CalendarCheck2 class="size-5" aria-hidden="true" />{{ t('dayClose.close', { date: report.business_date }) }}</button>
            </div>

            <div v-if="history.length" class="panel">
                <div class="panel-head"><h2 class="section-title">{{ t('dayClose.history') }}</h2></div>
                <ul class="divide-y divide-line/70 text-sm">
                    <li v-for="h in history" :key="h.id">
                        <button type="button" class="flex min-h-12 w-full flex-wrap items-center justify-between gap-2 px-4 text-left hover:bg-surface-2 sm:px-5" @click="run(() => load(h.business_date))">
                            <span class="font-medium"><span class="num">{{ h.business_date }}</span> · {{ h.closed_by }}</span>
                            <span class="num">{{ money(h.net_sales) }} · {{ money(h.money_net) }} <span :class="h.cash_variance ? 'text-red-700' : 'text-emerald-700'">({{ money(h.cash_variance) }})</span></span>
                        </button>
                    </li>
                </ul>
            </div>
        </div>

        <BaseModal v-if="closing" :title="t('dayClose.confirmTitle', { date: report.business_date })" :description="t('dayClose.confirmHint')" size="sm" @close="closing = null">
            <form id="dc-close" class="space-y-4" novalidate @submit.prevent="confirmClose">
                <dl class="rounded-xl bg-stone-100 px-4 py-2 text-sm">
                    <div class="kv"><dt>{{ t('dayClose.net') }}</dt><dd class="num font-semibold">{{ money(report.sales.net) }}</dd></div>
                    <div class="kv"><dt>{{ t('dayClose.moneyNet') }}</dt><dd class="num font-semibold">{{ money(report.money.net) }}</dd></div>
                    <div class="kv"><dt>{{ t('dayClose.variance') }}</dt><dd class="num font-semibold" :class="report.cash.variance && 'text-red-800'">{{ money(report.cash.variance) }}</dd></div>
                    <div class="kv"><dt>{{ t('dayClose.outstanding') }}</dt><dd class="num font-semibold">{{ money(report.sales.outstanding) }}</dd></div>
                </dl>
                <div>
                    <label for="dccnote" class="label">{{ t('dayClose.closeNote') }}</label>
                    <input id="dccnote" v-model.trim="closing.note" class="field" maxlength="255">
                </div>
                <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="closing = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="dc-close" class="btn-brand" :disabled="busy">{{ t('dayClose.confirm') }}</button>
            </template>
        </BaseModal>

        <BaseModal v-if="carrying" :title="t('dayClose.carryTitle')" :description="t('dayClose.carryHint')" @close="carrying = null">
            <form id="dc-carry" class="space-y-4" novalidate @submit.prevent="confirmCarry">
                <ul class="divide-y divide-line/70 rounded-xl border border-line">
                    <li v-for="o in carryable" :key="o.id">
                        <label class="flex min-h-12 items-center gap-3 px-3">
                            <input type="checkbox" class="check" :checked="carrying.ids.has(o.id)" @change="toggleCarry(o.id)">
                            <span class="flex-1">{{ o.table }} #{{ o.number }} · {{ o.waiter }}</span><span class="num font-semibold">{{ money(o.outstanding) }}</span>
                        </label>
                    </li>
                </ul>
                <div>
                    <label for="dcreason" class="label">{{ t('dayClose.carryReason') }}</label>
                    <input id="dcreason" v-model.trim="carrying.reason" class="field" maxlength="255" :placeholder="t('dayClose.carryReasonPlaceholder')">
                    <p v-if="errors.reason || message" class="error-text" role="alert">{{ errors.reason || message }}</p>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="carrying = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="dc-carry" class="btn-primary" :disabled="busy || !carrying.ids.size || !carrying.reason">{{ t('dayClose.carryConfirm', { n: carrying.ids.size }) }}</button>
            </template>
        </BaseModal>
    </section>
</template>
