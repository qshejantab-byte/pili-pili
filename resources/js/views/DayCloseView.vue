<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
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
const showCorrections = ref(false);
const closing = ref(null); // { note }
const carrying = ref(null); // { ids: Set, reason }
const noteText = ref('');
let closeUuid = null;

const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);
const minus = (n) => (n ? `−${money(n)}` : money(0));
const dateTime = (iso) => (iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—');
const canClose = computed(() => auth.can('dayclose.approve'));
const isOwner = computed(() => Boolean(auth.user?.is_owner));
const carryable = computed(() => (report.value?.unresolved ?? []).filter((o) => !o.carried_over && ['open', 'billed'].includes(o.status) && o.has_sent_items));

async function load(d = null) {
    const res = await api.get(`/day-close${d ? `?date=${d}` : ''}`);
    report.value = res.report;
    close.value = res.close;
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
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-2xl font-bold">{{ t('dayClose.title') }}</h1>
            <div class="flex items-center gap-2">
                <label for="dcdate" class="sr-only">{{ t('dayClose.date') }}</label>
                <input id="dcdate" v-model="date" type="date" class="field w-auto" :max="today" @change="run(() => load(date))">
            </div>
        </div>
        <p v-if="message && !closing && !carrying" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!report && !message" class="text-slate-600">{{ t('app.loading') }}</p>

        <template v-if="report">
            <p class="text-sm text-slate-600">{{ t('dayClose.window', { from: dateTime(report.window.from), to: dateTime(report.window.to) }) }}</p>

            <div v-if="close" class="card space-y-2 bg-emerald-50 ring-emerald-200">
                <p class="text-lg font-bold text-emerald-900">✓ {{ t('dayClose.closedBy', { name: close.closed_by, at: dateTime(close.closed_at) }) }}</p>
                <p v-if="close.note" class="text-sm">{{ close.note }}</p>
                <p class="text-sm text-slate-600">{{ t('dayClose.frozen') }}</p>
                <ul v-if="close.notes.length" class="space-y-1 text-sm">
                    <li v-for="(n, i) in close.notes" :key="i" class="rounded bg-white px-2 py-1">{{ n.note }} <span class="text-slate-500">— {{ n.by }}, {{ dateTime(n.at) }}</span></li>
                </ul>
                <form v-if="canClose" class="flex gap-2" novalidate @submit.prevent="addNote">
                    <label for="dcnote" class="sr-only">{{ t('dayClose.addNote') }}</label>
                    <input id="dcnote" v-model.trim="noteText" class="field" maxlength="500" :placeholder="t('dayClose.notePlaceholder')">
                    <button type="submit" class="btn-secondary shrink-0" :disabled="busy || !noteText">{{ t('dayClose.addNote') }}</button>
                </form>
            </div>

            <!-- Blockers -->
            <div v-if="!close && report.blockers.length" class="card space-y-2 bg-amber-50 ring-amber-200" role="status">
                <h2 class="font-semibold text-amber-950">{{ t('dayClose.blockersTitle') }}</h2>
                <ul class="list-disc space-y-1 pl-5 text-amber-950">
                    <li v-for="b in report.blockers" :key="b">{{ t(`dayClose.blockers.${b}`, { date: report.earlier_open_day, n: report.pending_payments }) }}</li>
                </ul>
                <ul v-if="report.reconciliation.problems.length" class="list-disc pl-5 text-sm text-red-800">
                    <li v-for="p in report.reconciliation.problems" :key="p">{{ p }}</li>
                </ul>
            </div>

            <!-- Sales -->
            <div class="grid gap-4 lg:grid-cols-2">
                <div class="card space-y-2">
                    <h2 class="text-lg font-semibold">{{ t('dayClose.sales', { n: report.sales.orders }) }}</h2>
                    <dl class="space-y-1 text-sm">
                        <div class="flex justify-between"><dt>{{ t('dayClose.gross') }}</dt><dd class="tabular-nums">{{ money(report.sales.gross) }}</dd></div>
                        <div class="flex justify-between" :class="{ 'text-red-800': report.sales.voided }"><dt>{{ t('dayClose.voided') }}</dt><dd class="tabular-nums">{{ minus(report.sales.voided) }}</dd></div>
                        <div class="flex justify-between" :class="{ 'text-red-800': report.sales.discounts }"><dt>{{ t('dayClose.discounts') }}</dt><dd class="tabular-nums">{{ minus(report.sales.discounts) }}</dd></div>
                        <div class="flex justify-between"><dt>{{ t('dayClose.serviceCharge') }}</dt><dd class="tabular-nums">+{{ money(report.sales.service_charge) }}</dd></div>
                        <div class="flex justify-between border-t border-slate-200 pt-1 text-base font-bold"><dt>{{ t('dayClose.net') }}</dt><dd class="tabular-nums">{{ money(report.sales.net) }}</dd></div>
                        <div class="flex justify-between text-slate-600"><dt>{{ t('dayClose.paidToward') }}</dt><dd class="tabular-nums">{{ money(report.sales.paid) }}</dd></div>
                        <div class="flex justify-between font-semibold" :class="report.sales.outstanding ? 'text-amber-800' : 'text-emerald-800'"><dt>{{ t('dayClose.outstanding') }}</dt><dd class="tabular-nums">{{ money(report.sales.outstanding) }}</dd></div>
                    </dl>
                </div>

                <div class="card space-y-2">
                    <h2 class="text-lg font-semibold">{{ t('dayClose.money') }}</h2>
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-slate-600"><th class="font-medium" /><th class="text-right font-medium">{{ t('dayClose.received') }}</th><th class="text-right font-medium">{{ t('dayClose.tips') }}</th><th class="text-right font-medium">{{ t('dayClose.reversed') }}</th><th class="text-right font-medium">{{ t('dayClose.netCol') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(m, key) in report.money.by_method" :key="key" class="border-t border-slate-100">
                                <td class="py-1">{{ t(`billing.methods.${key}`) }} <span class="text-slate-500">({{ m.count }})</span></td>
                                <td class="text-right tabular-nums">{{ money(m.received) }}</td>
                                <td class="text-right tabular-nums">{{ money(m.tips) }}</td>
                                <td class="text-right tabular-nums" :class="m.reversed ? 'text-red-800' : 'text-slate-400'">{{ m.reversed ? minus(m.reversed) : '—' }}</td>
                                <td class="text-right font-semibold tabular-nums">{{ money(m.net) }}</td>
                            </tr>
                            <tr class="border-t-2 border-slate-300 font-bold">
                                <td class="py-1">{{ t('billing.total') }}</td>
                                <td class="text-right tabular-nums">{{ money(report.money.received) }}</td>
                                <td class="text-right tabular-nums">{{ money(report.money.tips) }}</td>
                                <td class="text-right tabular-nums" :class="report.money.reversed ? 'text-red-800' : 'text-slate-400'">{{ report.money.reversed ? minus(report.money.reversed) : '—' }}</td>
                                <td class="text-right tabular-nums">{{ money(report.money.net) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="report.money.refunds_due" class="rounded bg-amber-50 p-2 text-sm text-amber-950">{{ t('dayClose.refundsDue', { amount: money(report.money.refunds_due) }) }}</p>
                </div>
            </div>

            <!-- Cash -->
            <div class="card space-y-2">
                <h2 class="text-lg font-semibold">{{ t('dayClose.cash') }}</h2>
                <p v-if="!report.cash.shifts.length" class="text-sm text-slate-600">{{ t('dayClose.noShifts') }}</p>
                <div class="overflow-x-auto">
                    <table v-if="report.cash.shifts.length" class="w-full min-w-max text-sm">
                        <thead><tr class="text-left text-slate-600"><th class="font-medium">{{ t('dayClose.drawer') }}</th><th class="text-right font-medium">{{ t('dayClose.float') }}</th><th class="text-right font-medium">{{ t('dayClose.expected') }}</th><th class="text-right font-medium">{{ t('dayClose.counted') }}</th><th class="text-right font-medium">{{ t('dayClose.variance') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="s in report.cash.shifts" :key="s.id" class="border-t border-slate-100">
                                <td class="py-1">{{ s.user }} <span v-if="s.status === 'open'" class="font-semibold text-amber-800">({{ t('dayClose.stillOpen') }})</span><div v-if="s.note" class="text-xs text-slate-500">{{ s.note }}</div></td>
                                <td class="text-right tabular-nums">{{ money(s.opening_float) }}</td>
                                <td class="text-right tabular-nums">{{ money(s.expected_cash) }}</td>
                                <td class="text-right tabular-nums">{{ s.counted_cash === null ? '—' : money(s.counted_cash) }}</td>
                                <td class="text-right font-semibold tabular-nums" :class="s.variance ? 'text-red-800' : 'text-emerald-800'">{{ s.variance === null ? '—' : money(s.variance) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-sm" :class="report.cash.variance ? 'font-semibold text-red-800' : 'text-emerald-800'">{{ t('dayClose.cashSummary', { received: money(report.cash.received), returned: money(report.cash.returned), variance: money(report.cash.variance) }) }}</p>
            </div>

            <!-- Voids and corrections -->
            <div class="card space-y-2">
                <h2 class="text-lg font-semibold">{{ t('dayClose.voidsTitle') }}</h2>
                <p class="text-sm">{{ t('dayClose.voidsSummary', { n: report.voids.count, stock: money(report.voids.return_to_stock), waste: money(report.voids.waste) }) }}</p>
                <p v-if="report.corrections_today.voids || report.corrections_today.reversals_on_earlier_orders || report.corrections_today.payments_on_earlier_orders" class="text-sm text-slate-600">
                    {{ t('dayClose.earlierCorrections', { voids: money(report.corrections_today.voids), reversals: money(report.corrections_today.reversals_on_earlier_orders), payments: money(report.corrections_today.payments_on_earlier_orders) }) }}
                </p>
                <button v-if="auth.can('reports.voids', 'reports.dayclose', 'dayclose.approve')" type="button" class="text-sm text-sky-700 underline" @click="loadCorrections">{{ showCorrections ? t('dayClose.hideDetails') : t('dayClose.showDetails') }}</button>
                <div v-if="showCorrections && corrections" class="space-y-2 text-sm">
                    <ul class="divide-y divide-slate-100">
                        <li v-for="v in corrections.voids" :key="`v${v.id}`" class="py-1">{{ v.qty }} × {{ v.item_name }} · {{ money(v.amount) }} · {{ v.reason }} · {{ t(`voids.disposition.${v.disposition}`) }} · {{ v.by }}</li>
                        <li v-for="r in corrections.reversals" :key="`r${r.id}`" class="py-1">{{ t('reversals.line', { method: t(`billing.methods.${r.method}`), amount: money(r.amount) }) }} · {{ r.reason }} · {{ t(`reversals.status.${r.refund_status}`) }} · {{ r.by }}</li>
                    </ul>
                </div>
            </div>

            <!-- Unresolved orders -->
            <div v-if="report.unresolved.length" class="card space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-semibold">{{ t('dayClose.unresolved') }}</h2>
                    <button v-if="!close && isOwner && carryable.length" type="button" class="btn-secondary min-h-10 px-3 text-sm" @click="carrying = { ids: new Set(), reason: '' }">{{ t('dayClose.carryOver') }}</button>
                </div>
                <ul class="divide-y divide-slate-100 text-sm">
                    <li v-for="o in report.unresolved" :key="o.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span>{{ o.table }} #{{ o.number }} · {{ o.waiter }} · {{ t(`order.status.${o.status}`) }}<template v-if="o.business_date !== report.business_date"> · {{ o.business_date }}</template></span>
                        <span class="flex items-center gap-2">
                            <span class="font-semibold tabular-nums">{{ money(o.outstanding) }}</span>
                            <span v-if="o.carried_over" class="rounded-full bg-sky-100 px-2 py-0.5 text-xs font-bold text-sky-900">{{ t('dayClose.carried') }}</span>
                            <RouterLink :to="{ name: 'bill', params: { id: o.id } }" class="btn-secondary min-h-10 px-2 text-xs">{{ t('dayClose.open') }}</RouterLink>
                        </span>
                    </li>
                </ul>
            </div>

            <p class="text-sm" :class="report.reconciliation.ok ? 'text-emerald-800' : 'font-semibold text-red-800'">{{ report.reconciliation.ok ? t('dayClose.reconciled') : t('dayClose.notReconciled') }}</p>

            <div v-if="!close && canClose" class="sticky bottom-0 -mx-4 flex items-center justify-end gap-3 bg-slate-100/90 px-4 py-3 backdrop-blur sm:mx-0 sm:rounded-xl">
                <button type="button" class="btn-primary text-lg" :disabled="busy || !report.can_close" @click="closing = { note: '' }">{{ t('dayClose.close', { date: report.business_date }) }}</button>
            </div>

            <div v-if="history.length" class="card space-y-2">
                <h2 class="text-lg font-semibold">{{ t('dayClose.history') }}</h2>
                <ul class="divide-y divide-slate-100 text-sm">
                    <li v-for="h in history" :key="h.id">
                        <button type="button" class="flex min-h-11 w-full flex-wrap items-center justify-between gap-2 text-left" @click="run(() => load(h.business_date))">
                            <span class="font-medium">{{ h.business_date }} · {{ h.closed_by }}</span>
                            <span class="tabular-nums">{{ money(h.net_sales) }} · {{ money(h.money_net) }} <span :class="h.cash_variance ? 'text-red-700' : 'text-emerald-700'">({{ money(h.cash_variance) }})</span></span>
                        </button>
                    </li>
                </ul>
            </div>
        </template>

        <BaseModal v-if="closing" :title="t('dayClose.confirmTitle', { date: report.business_date })" @close="closing = null">
            <form class="space-y-3" novalidate @submit.prevent="confirmClose">
                <dl class="space-y-1 rounded-lg bg-slate-50 p-3 text-sm">
                    <div class="flex justify-between"><dt>{{ t('dayClose.net') }}</dt><dd class="font-semibold tabular-nums">{{ money(report.sales.net) }}</dd></div>
                    <div class="flex justify-between"><dt>{{ t('dayClose.moneyNet') }}</dt><dd class="font-semibold tabular-nums">{{ money(report.money.net) }}</dd></div>
                    <div class="flex justify-between"><dt>{{ t('dayClose.variance') }}</dt><dd class="font-semibold tabular-nums" :class="report.cash.variance && 'text-red-800'">{{ money(report.cash.variance) }}</dd></div>
                    <div class="flex justify-between"><dt>{{ t('dayClose.outstanding') }}</dt><dd class="font-semibold tabular-nums">{{ money(report.sales.outstanding) }}</dd></div>
                </dl>
                <p class="text-sm text-slate-600">{{ t('dayClose.confirmHint') }}</p>
                <label for="dccnote" class="label">{{ t('dayClose.closeNote') }}</label>
                <input id="dccnote" v-model.trim="closing.note" class="field" maxlength="255">
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="closing = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy">{{ t('dayClose.confirm') }}</button>
                </div>
            </form>
        </BaseModal>

        <BaseModal v-if="carrying" :title="t('dayClose.carryTitle')" @close="carrying = null">
            <form class="space-y-3" novalidate @submit.prevent="confirmCarry">
                <p class="text-sm text-slate-600">{{ t('dayClose.carryHint') }}</p>
                <ul class="space-y-1">
                    <li v-for="o in carryable" :key="o.id">
                        <label class="flex min-h-11 items-center gap-3">
                            <input type="checkbox" class="size-5" :checked="carrying.ids.has(o.id)" @change="toggleCarry(o.id)">
                            <span>{{ o.table }} #{{ o.number }} · {{ o.waiter }} · {{ money(o.outstanding) }}</span>
                        </label>
                    </li>
                </ul>
                <label for="dcreason" class="label">{{ t('dayClose.carryReason') }}</label>
                <input id="dcreason" v-model.trim="carrying.reason" class="field" maxlength="255" :placeholder="t('dayClose.carryReasonPlaceholder')">
                <p v-if="errors.reason || message" class="error-text" role="alert">{{ errors.reason || message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="carrying = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !carrying.ids.size || !carrying.reason">{{ t('dayClose.carryConfirm', { n: carrying.ids.size }) }}</button>
                </div>
            </form>
        </BaseModal>
    </section>
</template>
