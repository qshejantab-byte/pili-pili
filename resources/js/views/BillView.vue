<script setup>
import {
    ArrowLeft, BadgePercent, CircleAlert, CircleCheck, Eye, FileClock, Printer, Receipt, RotateCcw, Scissors, Tag, Undo2, Wallet,
} from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import BaseModal from '../components/BaseModal.vue';
import DiscountDialog from '../components/billing/DiscountDialog.vue';
import PaymentPanel from '../components/billing/PaymentPanel.vue';
import ProviderPayment from '../components/billing/ProviderPayment.vue';
import SplitDialog from '../components/billing/SplitDialog.vue';
import AmendmentPanel from '../components/corrections/AmendmentPanel.vue';
import ReverseDialog from '../components/corrections/ReverseDialog.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api, ApiError } from '../api';
import { confirmAction, toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';
import { uuid } from '../uuid';

const REFRESH_MS = 8000;

const { t, locale } = useI18n();
const auth = useAuthStore();
const route = useRoute();
const { busy, errors, message, run } = useForm();

const orderId = computed(() => Number(route.params.id));
const data = ref(null);
const notice = ref(null);
const customerLocale = ref(null);
const showHistory = ref(false);
const splitting = ref(null);
const discounting = ref(null);
const preview = ref(null);
const confirming = ref(null); // { payment, reference }
const failing = ref(null); // { payment, reason }
const reversing = ref(null); // { payment, suggested }
const refunding = ref(null); // { reversal, reference }
const amending = ref(null); // { bill, reason }
// Kept until the server gives a definite answer, so a retried request never records twice.
const pendingUuids = {};
let timer = null;

const can = (...keys) => auth.can(...keys);
const money = (n) => formatMoney(n, data.value?.settings.currency || 'RWF', locale.value);
const time = (iso) => new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' });
const activeBills = computed(() => data.value?.bills.filter((b) => b.status !== 'superseded') ?? []);
const oldBills = computed(() => data.value?.bills.filter((b) => b.status === 'superseded') ?? []);
const unbilledTotal = computed(() => (data.value?.unbilled ?? []).reduce((s, l) => s + l.qty * l.unit_price, 0));
const orderPaid = computed(() => data.value?.order.status === 'paid');
const hasPending = computed(() => activeBills.value.some((b) => b.payments.some((p) => p.status === 'pending')));
const hasPayments = (bill) => bill.payments.some((p) => ['pending', 'confirmed'].includes(p.status));
// The open version being amended (same number as the original paid bill).
const amendedBill = computed(() => {
    if (!data.value?.amendment) return null;
    const original = data.value.bills.find((b) => b.id === data.value.amendment.original_bill_id);
    return activeBills.value.find((b) => b.status === 'open' && b.number === original?.number) ?? null;
});
const modalOpen = computed(() => Boolean(splitting.value || discounting.value || confirming.value || failing.value || reversing.value || refunding.value || amending.value));
const orderTone = { open: 'badge-warn', billed: 'badge-info', paid: 'badge-ok', amending: 'badge-pending', void: 'badge-neutral' };
const payTone = { confirmed: 'badge-ok', pending: 'badge-pending', failed: 'badge-bad', cancelled: 'badge-neutral', expired: 'badge-neutral' };

async function load() {
    data.value = await api.get(`/orders/${orderId.value}/billing`);
    customerLocale.value ??= data.value.settings.default_locale;
}

onMounted(() => {
    run(load);
    timer = setInterval(() => {
        if (document.visibilityState === 'visible' && !busy.value && !modalOpen.value) {
            load().catch(() => {});
        }
    }, REFRESH_MS);
});
onUnmounted(() => clearInterval(timer));

function show(text) {
    notice.value = text;
    toast(text);
    setTimeout(() => { if (notice.value === text) notice.value = null; }, 4000);
}

/** Runs a money action once: the same id is reused if the answer was lost, and dropped after a definite answer. */
async function once(key, fn) {
    pendingUuids[key] ??= uuid();
    const result = await run(async () => {
        try {
            return await fn(pendingUuids[key]);
        } catch (error) {
            if (error instanceof ApiError) delete pendingUuids[key]; // a definite "no": the next try is a new request
            throw error; // a lost answer keeps the id, so the retry cannot record twice
        }
    });
    if (result) delete pendingUuids[key];
    return result;
}

async function printBill() {
    const result = await once(`bill-${orderId.value}`, (id) => api.post(`/orders/${orderId.value}/bills`, { client_uuid: id, locale: customerLocale.value }));
    if (result) {
        data.value = result;
        show(t('billing.billPrinted'));
    }
}

async function pay(bill, body, reset) {
    const result = await once(`pay-${bill.id}`, (id) => api.post(`/bills/${bill.id}/payments`, { ...body, client_uuid: id }));
    if (result) {
        reset();
        show(result.status === 'pending' ? t('billing.waitingConfirmation') : t('billing.paymentRecorded'));
        await run(load);
    }
}

async function reprintBill(bill) {
    if (await run(() => api.post(`/bills/${bill.id}/print`))) {
        show(t('billing.sentToPrinter'));
        await run(load);
    }
}

async function reprintReceipt(bill) {
    if (await run(() => api.post(`/bills/${bill.id}/receipt/print`))) {
        show(t('billing.sentToPrinter'));
        await run(load);
    }
}

async function toggleServiceCharge(bill) {
    const result = await run(() => api.post(`/bills/${bill.id}/service-charge`, { waived: !bill.service_charge_waived }));
    if (result) data.value = result;
}

async function applyDiscount(body) {
    const result = await run(() => api.post(`/bills/${discounting.value.id}/discount`, body));
    if (result) {
        data.value = result;
        discounting.value = null;
    }
}

async function split(parts) {
    const bill = splitting.value;
    const result = await once(`split-${bill.id}`, (id) => api.post(`/bills/${bill.id}/split`, { client_uuid: id, parts }));
    if (result) {
        data.value = result;
        splitting.value = null;
        show(t('billing.splitDone'));
    }
}

async function showPreview(bill, type) {
    const result = await run(() => api.get(`/bills/${bill.id}/preview?type=${type}`));
    if (result) preview.value = { title: `${bill.label} · ${t(`billing.previewType.${type}`)}`, lines: result.lines };
}

async function cancelPayment(payment) {
    const body = payment.provider ? t('epay.cancelBody') : t('billing.cancelPaymentConfirm');
    if (!await confirmAction({ title: payment.provider ? t('epay.cancelTitle') : t('billing.cancelPayment'), body, confirm: t('billing.cancelPayment'), tone: 'danger' })) return;
    await run(() => api.post(`/payments/${payment.id}/cancel`));
    await run(load);
}

/** Asks the provider now (the server verifies; nothing is concluded here). */
async function checkPayment(payment) {
    const result = await run(() => api.post(`/payments/${payment.id}/check`));
    if (result?.status === 'confirmed') show(t('billing.paymentConfirmed'));
    await run(load);
}

const refundTone = { cash_returned: 'badge-neutral', refund_due: 'badge-warn', refund_requested: 'badge-pending', refund_failed: 'badge-bad', refunded: 'badge-ok' };
const providerOf = (r) => t(`epay.providers.${r.method === 'card' ? 'pesapal' : 'mtn_momo'}`);

async function providerRefund(r) {
    const provider = providerOf(r);
    if (!await confirmAction({ title: t('epay.requestRefundTitle', { provider }), body: t('epay.requestRefundBody', { amount: money(r.amount), provider }), confirm: t('epay.requestRefund', { provider }) })) return;
    const result = await run(() => api.post(`/reversals/${r.id}/provider-refund`));
    if (result) show(result.refund_status === 'refund_requested' ? t('epay.refundRequested') : t(`epay.refundStatus.${result.refund_status}`));
    await run(load);
}

async function confirmPayment() {
    const c = confirming.value;
    if (await run(() => api.post(`/payments/${c.payment.id}/confirm`, { provider_reference: c.reference }))) {
        confirming.value = null;
        show(t('billing.paymentConfirmed'));
        await run(load);
    }
}

async function reverse(body) {
    const p = reversing.value.payment;
    const result = await once(`reverse-${p.id}`, (id) => api.post(`/payments/${p.id}/reverse`, { ...body, client_uuid: id }));
    if (result) {
        reversing.value = null;
        show(result.refund_status === 'cash_returned' ? t('reversals.cashDone') : t('reversals.refundDue'));
        await run(load);
    }
}

async function markRefunded() {
    const r = refunding.value;
    if (await run(() => api.post(`/reversals/${r.reversal.id}/refunded`, { refund_reference: r.reference }))) {
        refunding.value = null;
        await run(load);
    }
}

async function startAmendment() {
    const a = amending.value;
    const result = await once(`amend-${a.bill.id}`, (id) => api.post(`/bills/${a.bill.id}/amend`, { client_uuid: id, reason: a.reason }));
    if (result) {
        amending.value = null;
        show(t('amendments.started'));
        await run(load);
    }
}

async function amendRemove(lineId, body, done) {
    const amendment = data.value.amendment;
    const result = await once(`amend-remove-${lineId}`, (id) => api.post(`/amendments/${amendment.id}/items/${lineId}/remove`, { ...body, client_uuid: id }));
    if (result) {
        done();
        await run(load);
    }
}

async function amendAdd(body, done) {
    const amendment = data.value.amendment;
    const result = await once(`amend-add-${body.item_id}`, (id) => api.post(`/amendments/${amendment.id}/items`, { ...body, client_uuid: id }));
    if (result) {
        done();
        await run(load);
    }
}

async function finishAmendment() {
    if (!await confirmAction({ title: t('amendments.finish'), body: t('amendments.finishConfirm'), confirm: t('amendments.finish'), tone: 'brand' })) return;
    if (await run(() => api.post(`/amendments/${data.value.amendment.id}/finish`))) {
        show(t('amendments.finished'));
        await run(load);
    }
}

async function failPayment() {
    const f = failing.value;
    if (await run(() => api.post(`/payments/${f.payment.id}/fail`, { reason: f.reason }))) {
        failing.value = null;
        await run(load);
    }
}
</script>

<template>
    <section>
        <header class="mb-5 flex flex-wrap items-center gap-3 sm:mb-6">
            <RouterLink :to="{ name: 'order', params: { id: orderId } }" class="btn-secondary btn-icon size-11 shrink-0" :aria-label="t('billing.backToOrder')"><ArrowLeft class="size-5" aria-hidden="true" /></RouterLink>
            <div v-if="data" class="min-w-0 flex-1">
                <h1 class="flex items-baseline gap-2 truncate text-[1.5rem] leading-tight font-semibold tracking-[-0.025em] sm:text-[1.75rem]">
                    {{ t('billing.title') }} · {{ data.order.table.name }} <span class="num text-lg font-medium text-stone-600">#{{ data.order.number }}</span>
                </h1>
                <p class="mt-1 flex items-center gap-2 text-sm text-stone-600">{{ data.order.waiter.name }} <span :class="orderTone[data.order.status]">{{ t(`order.status.${data.order.status}`) }}</span></p>
            </div>
        </header>

        <p v-if="message && !modalOpen && !data?.amendment" class="alert-bad mb-4" role="alert"><CircleAlert class="size-5 shrink-0" aria-hidden="true" /><span>{{ message }}</span></p>
        <p v-if="notice" class="sr-only" role="status">{{ notice }}</p>
        <LoadingSpinner v-if="!data && !message" :label="t('app.loading')" />

        <div v-if="data" class="space-y-5">
            <p v-if="orderPaid" class="flex items-center justify-center gap-3 rounded-(--radius-panel) bg-emerald-700 p-4 text-lg font-semibold text-white" role="status">
                <CircleCheck class="size-6" aria-hidden="true" />{{ t('billing.orderPaid') }}
            </p>

            <div v-if="can('payments.take') && !data.shift && !orderPaid" class="alert-warn items-center justify-between">
                <span class="flex items-center gap-2"><Wallet class="size-5 shrink-0" aria-hidden="true" />{{ t('billing.noShift') }}</span>
                <RouterLink :to="{ name: 'shift' }" class="btn-secondary btn-sm">{{ t('billing.openShift') }}</RouterLink>
            </div>

            <!-- Not yet billed -->
            <div v-if="data.order.draft_count" class="alert-warn">{{ t('billing.unsentWarning', data.order.draft_count) }}</div>
            <div v-if="data.unbilled.length && !orderPaid" class="panel">
                <div class="panel-head">
                    <h2 class="section-title">{{ activeBills.length ? t('billing.newItems') : t('billing.toBill') }}</h2>
                    <span class="num text-lg font-semibold">{{ money(unbilledTotal) }}</span>
                </div>
                <ul class="divide-y divide-line/70 px-4 sm:px-5">
                    <li v-for="l in data.unbilled" :key="l.order_item_id" class="flex justify-between gap-3 py-2 text-[0.9375rem]">
                        <span><span class="num font-semibold">{{ l.qty }}</span> × {{ l.item_name }}</span><span class="num">{{ money(l.qty * l.unit_price) }}</span>
                    </li>
                </ul>
                <div v-if="can('bills.print')" class="flex flex-col gap-3 border-t border-line p-4 sm:flex-row sm:items-center sm:px-5">
                    <div role="group" :aria-label="t('billing.customerLanguage')" class="segmented">
                        <button v-for="l in ['en', 'fr']" :key="l" type="button" class="segment min-h-10 flex-1" :aria-pressed="customerLocale === l" @click="customerLocale = l">{{ t(`lang.${l}`) }}</button>
                    </div>
                    <button type="button" class="btn-brand btn-lg flex-1" :disabled="busy || data.order.draft_count > 0" @click="printBill"><Receipt class="size-5" aria-hidden="true" />{{ t('billing.printBill') }}</button>
                </div>
            </div>

            <AmendmentPanel
                v-if="data.amendment && amendedBill"
                :amendment="data.amendment"
                :bill="amendedBill"
                :reasons="data.void_reasons"
                :stock-line-ids="data.stock_line_ids ?? []"
                :currency="data.settings.currency"
                :busy="busy"
                :errors="errors"
                :message="message"
                @remove="amendRemove"
                @add="amendAdd"
                @finish="finishAmendment"
            />

            <!-- Bills -->
            <article v-for="bill in activeBills" :key="bill.id" class="panel overflow-hidden">
                <div class="panel-head">
                    <div>
                        <h2 class="num text-lg font-semibold">{{ bill.label }}</h2>
                        <p class="text-sm text-stone-500">
                            <template v-if="bill.origin === 'split'">{{ t('billing.origin.split') }} · </template>
                            <template v-if="bill.origin === 'supplement'">{{ t('billing.origin.supplement') }} · </template>
                            {{ time(bill.created_at) }} · {{ t(`lang.${bill.locale}`) }}
                        </p>
                    </div>
                    <span :class="bill.status === 'paid' ? 'badge-ok' : 'badge-info'" class="px-2.5 py-1 text-[0.8125rem]">{{ t(`billing.status.${bill.status}`) }}</span>
                </div>

                <div class="grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
                    <!-- Receipt -->
                    <div class="p-4 sm:p-5 lg:border-r lg:border-line">
                        <ul class="divide-y divide-dashed divide-line text-[0.9375rem]">
                            <li v-for="l in bill.lines" :key="l.id" class="flex justify-between gap-3 py-2">
                                <span class="min-w-0 break-words">
                                    <span class="num font-semibold">{{ l.qty }}×</span> {{ l.item_name }}<span v-if="l.qty > 1" class="num text-stone-500"> @ {{ money(l.unit_price) }}</span>
                                    <span v-if="l.price_rule" class="mt-0.5 flex items-center gap-1 text-xs font-medium text-brand-700"><Tag class="size-3" aria-hidden="true" />{{ l.price_rule }}</span>
                                </span>
                                <span class="num shrink-0">{{ money(l.line_total) }}</span>
                            </li>
                        </ul>

                        <dl class="mt-3 border-t border-line pt-3 text-[0.9375rem]">
                            <div class="kv"><dt class="text-stone-600">{{ t('billing.subtotal') }}</dt><dd class="num">{{ money(bill.subtotal) }}</dd></div>
                            <div v-if="bill.discount" class="kv text-emerald-800">
                                <dt>{{ t('billing.discount') }}<template v-if="bill.discount_type === 'percent'"> {{ bill.discount_value }}%</template> <span class="text-stone-500">({{ bill.discount_reason }})</span></dt>
                                <dd class="num">−{{ money(bill.discount) }}</dd>
                            </div>
                            <div v-if="bill.service_charge || bill.service_charge_waived" class="kv">
                                <dt class="text-stone-600">
                                    {{ t('billing.serviceCharge', { percent: bill.service_charge_percent }) }}
                                    <button
                                        v-if="bill.status === 'open' && !hasPayments(bill) && can('bills.print') && (bill.service_charge_waived || data.settings.service_charge_optional)"
                                        type="button"
                                        class="ml-2 text-sm font-semibold text-brand-700 hover:underline"
                                        :disabled="busy"
                                        @click="toggleServiceCharge(bill)"
                                    >
                                        {{ bill.service_charge_waived ? t('billing.restore') : t('billing.remove') }}
                                    </button>
                                </dt>
                                <dd class="num" :class="bill.service_charge_waived && 'text-stone-400 line-through'">{{ money(bill.service_charge) }}</dd>
                            </div>
                            <div class="kv mt-1 border-t border-line pt-2 text-lg font-semibold"><dt>{{ t('billing.total') }}</dt><dd class="num">{{ money(bill.total) }}</dd></div>
                            <div v-if="bill.credit" class="kv text-emerald-800"><dt>{{ t('reversals.credit') }}</dt><dd class="num">{{ money(bill.credit) }}</dd></div>
                            <div v-if="bill.net_paid" class="kv text-emerald-800"><dt>{{ t('billing.paid') }}</dt><dd class="num">{{ money(bill.net_paid) }}</dd></div>
                            <div v-if="bill.pending_total" class="kv text-violet-800"><dt>{{ t('billing.pending') }}</dt><dd class="num">{{ money(bill.pending_total) }}</dd></div>
                        </dl>
                        <div v-if="bill.status === 'open'" class="surface-night mt-4 flex items-baseline justify-between rounded-2xl px-5 py-4 shadow-(--shadow-float)" data-test="to-pay">
                            <span class="font-semibold text-night-300">{{ t('billing.balance') }}</span><span class="display-num text-white">{{ money(bill.balance) }}</span>
                        </div>
                    </div>

                    <!-- Money -->
                    <div class="space-y-4 border-t border-line p-4 sm:p-5 lg:border-t-0">
                        <ul v-if="bill.payments.length" class="space-y-2">
                            <li v-for="p in bill.payments" :key="p.id" class="rounded-xl border border-line bg-white p-3 text-sm">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-semibold">{{ t(`billing.methods.${p.method}`) }} · <span class="num">{{ money(p.amount) }}</span></span>
                                    <span :class="payTone[p.status]">{{ t(`billing.paymentStatus.${p.status}`) }}</span>
                                </div>
                                <div class="mt-1 text-stone-600">
                                    {{ p.recorded_by.name }} · {{ time(p.created_at) }}
                                    <template v-if="p.tip"> · {{ t('billing.tip') }} {{ money(p.tip) }}</template>
                                    <template v-if="p.tendered"> · {{ t('billing.received') }} {{ money(p.tendered) }}</template>
                                    <template v-if="p.change"> · {{ t('billing.change') }} {{ money(p.change) }}</template>
                                    <template v-if="p.provider_reference"> · {{ p.provider_reference }}</template>
                                    <template v-if="p.payer_phone"> · {{ p.payer_phone }}</template>
                                    <template v-if="p.failure_reason"> · {{ p.failure_reason }}</template>
                                </div>
                                <p v-if="p.provider && p.status === 'confirmed'" class="mt-1 text-xs font-medium text-emerald-800">{{ t('epay.verifiedBy', { provider: t(`epay.providers.${p.provider.name}`), reference: p.provider.financial_reference }) }}</p>
                                <p v-if="p.provider && ['failed', 'cancelled'].includes(p.status)" class="mt-1 text-xs text-stone-500">{{ t('epay.failedRetry') }}</p>
                                <ProviderPayment
                                    v-if="p.provider && p.status === 'pending'"
                                    class="mt-3"
                                    :payment="p"
                                    :busy="busy"
                                    :can-cancel="p.recorded_by.id === auth.user.id || can('payments.confirm')"
                                    @check="checkPayment(p)"
                                    @cancel="cancelPayment(p)"
                                />
                                <div v-else-if="!p.provider && ['pending', 'expired'].includes(p.status) && bill.status === 'open'" class="mt-3 flex flex-wrap gap-2">
                                    <button v-if="can('payments.confirm')" type="button" class="btn-primary btn-sm" :disabled="busy" @click="confirming = { payment: p, reference: p.provider_reference || '' }"><CircleCheck class="size-4" aria-hidden="true" />{{ t('billing.confirmReceived') }}</button>
                                    <button v-if="can('payments.confirm')" type="button" class="btn-secondary btn-sm" :disabled="busy" @click="failing = { payment: p, reason: '' }">{{ t('billing.markFailed') }}</button>
                                    <button v-if="p.status === 'pending' && (p.recorded_by.id === auth.user.id || can('payments.confirm'))" type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="cancelPayment(p)">{{ t('billing.cancelPayment') }}</button>
                                    <span v-if="!can('payments.confirm') && p.status === 'pending'" class="self-center text-xs text-stone-500">{{ t('billing.needsConfirmer') }}</span>
                                </div>
                            </li>
                        </ul>

                        <div v-if="bill.refund_due > 0" class="alert-warn font-semibold" role="alert"><CircleAlert class="size-5 shrink-0" aria-hidden="true" />{{ t('reversals.refundDueBanner', { amount: money(bill.refund_due) }) }}</div>
                        <div v-if="bill.status === 'open' && can('payments.reverse') && bill.reversible_payments.some((p) => p.reversible > 0) && (bill.refund_due > 0 || data.order.status !== 'amending')">
                            <h3 class="eyebrow mb-2">{{ t('reversals.reverseFrom') }}</h3>
                            <ul class="flex flex-wrap gap-2">
                                <li v-for="p in bill.reversible_payments.filter((x) => x.reversible > 0)" :key="p.id">
                                    <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="reversing = { payment: p, suggested: bill.refund_due || p.reversible }">
                                        <Undo2 class="size-4" aria-hidden="true" />{{ t('reversals.reverseButton', { method: t(`billing.methods.${p.method}`), amount: money(p.reversible) }) }}
                                    </button>
                                </li>
                            </ul>
                        </div>
                        <ul v-if="bill.reversals.length" class="space-y-2 text-sm">
                            <li v-for="r in bill.reversals" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-red-100 bg-red-50/70 px-3 py-2.5">
                                <span>{{ t('reversals.line', { method: t(`billing.methods.${r.method}`), amount: money(r.amount) }) }} · {{ r.reason }} · {{ r.by }}</span>
                                <span class="flex flex-wrap items-center gap-2">
                                    <span :class="refundTone[r.refund_status]">{{ t(`epay.refundStatus.${r.refund_status}`) }}</span>
                                    <button v-if="r.refund_status === 'refund_due' && r.auto_refund_blocker === null && can('payments.reverse')" type="button" class="btn-primary btn-sm" :disabled="busy" @click="providerRefund(r)">
                                        {{ t('epay.requestRefund', { provider: providerOf(r) }) }}
                                    </button>
                                    <button v-if="['refund_due', 'refund_requested', 'refund_failed'].includes(r.refund_status) && can('payments.reverse')" type="button" class="btn-secondary btn-sm" @click="refunding = { reversal: r, reference: '' }">{{ t('reversals.markRefunded') }}</button>
                                </span>
                                <span v-if="r.auto_refund_blocker && r.method !== 'cash'" class="w-full text-xs text-stone-500">{{ t('epay.blocker', { reason: t(`epay.blockers.${r.auto_refund_blocker}`) }) }}</span>
                                <span v-if="r.provider_refund?.message && r.refund_status !== 'refunded'" class="w-full text-xs text-stone-500">{{ r.provider_refund.message }}</span>
                            </li>
                        </ul>

                        <PaymentPanel
                            v-if="bill.status === 'open' && bill.available > 0 && can('payments.take') && data.shift"
                            :bill="bill"
                            :tips-enabled="data.settings.tips_enabled"
                            :automatic="data.automatic"
                            :currency="data.settings.currency"
                            :busy="busy"
                            :errors="errors"
                            @pay="(body, reset) => pay(bill, body, reset)"
                        />
                        <p v-else-if="bill.status === 'paid' && !bill.payments.length" class="text-sm text-stone-500">{{ t('billing.paid') }}</p>
                        <p v-else-if="bill.status === 'open' && !bill.payments.length" class="flex h-full min-h-24 items-center justify-center rounded-xl border border-dashed border-stone-300 px-4 text-center text-sm text-stone-500">{{ t('billing.noPaymentYet') }}</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t border-line bg-surface-2/70 px-4 py-3 sm:px-5">
                    <template v-if="bill.status === 'open'">
                        <button v-if="bill.bill_prints === 0 ? can('bills.print') : can('bills.reprint')" type="button" class="btn-secondary btn-sm" :disabled="busy || !data.cashier_printers.length" @click="reprintBill(bill)">
                            <Printer class="size-4" aria-hidden="true" />{{ bill.bill_prints === 0 ? t('billing.print') : t('billing.reprint') }}
                        </button>
                        <button v-if="can('pricing.apply_discount') && !hasPayments(bill)" type="button" class="btn-secondary btn-sm" :disabled="busy" @click="discounting = bill"><BadgePercent class="size-4" aria-hidden="true" />{{ t('billing.discount') }}</button>
                        <button v-if="can('bills.split') && !hasPayments(bill) && bill.lines.reduce((s, l) => s + l.qty, 0) > 1" type="button" class="btn-secondary btn-sm" :disabled="busy" @click="splitting = bill"><Scissors class="size-4" aria-hidden="true" />{{ t('billing.split') }}</button>
                        <button type="button" class="btn-ghost btn-sm" :disabled="busy" @click="showPreview(bill, 'bill')"><Eye class="size-4" aria-hidden="true" />{{ t('billing.preview') }}</button>
                    </template>
                    <template v-else-if="bill.has_receipt">
                        <button v-if="bill.receipt_prints === 0 ? can('bills.print') : can('bills.reprint')" type="button" class="btn-secondary btn-sm" :disabled="busy || !data.cashier_printers.length" @click="reprintReceipt(bill)">
                            <Printer class="size-4" aria-hidden="true" />{{ bill.receipt_prints === 0 ? t('billing.printReceipt') : t('billing.reprintReceipt') }}
                        </button>
                        <button type="button" class="btn-ghost btn-sm" :disabled="busy" @click="showPreview(bill, 'receipt')"><Eye class="size-4" aria-hidden="true" />{{ t('billing.previewReceipt') }}</button>
                        <button v-if="can('orders.amend_paid') && !data.amendment && data.order.status === 'paid'" type="button" class="btn-secondary btn-sm ml-auto border-violet-200 text-violet-800 hover:bg-violet-50" :disabled="busy" @click="amending = { bill, reason: '' }"><RotateCcw class="size-4" aria-hidden="true" />{{ t('amendments.start') }}</button>
                    </template>
                    <span v-if="!data.cashier_printers.length" class="text-xs text-stone-500">{{ t('billing.noPrinter') }}</span>
                </div>
            </article>

            <div v-if="oldBills.length">
                <button type="button" class="btn-ghost btn-sm -ml-2" :aria-expanded="showHistory" @click="showHistory = !showHistory"><FileClock class="size-4" aria-hidden="true" />{{ t('billing.history', { n: oldBills.length }) }}</button>
                <ul v-if="showHistory" class="panel mt-2 divide-y divide-line/70">
                    <li v-for="b in oldBills" :key="b.id" class="flex justify-between gap-2 px-4 py-2.5 text-sm text-stone-600">
                        <span>{{ b.label }} · {{ t('billing.status.superseded') }} · {{ time(b.created_at) }}</span><span class="num line-through">{{ money(b.total) }}</span>
                    </li>
                </ul>
            </div>
            <p v-if="hasPending" class="hint">{{ t('billing.autoRefresh') }}</p>
        </div>

        <SplitDialog v-if="splitting" :bill="splitting" :currency="data.settings.currency" :busy="busy" :message="message" @close="splitting = null" @split="split" />
        <DiscountDialog v-if="discounting" :bill="discounting" :busy="busy" :errors="errors" :message="message" @close="discounting = null" @apply="applyDiscount" />

        <BaseModal v-if="confirming" :title="t('billing.confirmTitle')" :description="t('billing.confirmHint')" size="sm" @close="confirming = null">
            <form id="confirm-pay" class="space-y-4" novalidate @submit.prevent="confirmPayment">
                <p class="flex items-baseline justify-between rounded-xl bg-stone-100 px-4 py-3"><span>{{ t(`billing.methods.${confirming.payment.method}`) }}</span><strong class="num text-lg">{{ money(confirming.payment.amount) }}</strong></p>
                <div>
                    <label for="cref" class="label">{{ t('billing.reference') }}</label>
                    <input id="cref" v-model.trim="confirming.reference" class="field font-mono" maxlength="100" autocomplete="off" required>
                    <p v-if="errors.provider_reference || message" class="error-text" role="alert">{{ errors.provider_reference || message }}</p>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="confirming = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="confirm-pay" class="btn-brand" :disabled="busy || !confirming.reference">{{ t('billing.confirmReceived') }}</button>
            </template>
        </BaseModal>

        <BaseModal v-if="failing" :title="t('billing.failTitle')" size="sm" @close="failing = null">
            <form id="fail-pay" class="space-y-3" novalidate @submit.prevent="failPayment">
                <label for="freason" class="label">{{ t('billing.failReason') }}</label>
                <input id="freason" v-model.trim="failing.reason" class="field" maxlength="255" required>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="failing = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="fail-pay" class="btn-danger" :disabled="busy || !failing.reason">{{ t('billing.markFailed') }}</button>
            </template>
        </BaseModal>

        <ReverseDialog
            v-if="reversing"
            :payment="reversing.payment"
            :suggested="reversing.suggested"
            :currency="data.settings.currency"
            :busy="busy"
            :errors="errors"
            :message="message"
            @close="reversing = null"
            @confirm="reverse"
        />

        <BaseModal v-if="refunding" :title="t('reversals.markRefundedTitle')" :description="t('reversals.markRefundedHint', { amount: money(refunding.reversal.amount) })" size="sm" @close="refunding = null">
            <form id="refund-form" class="space-y-3" novalidate @submit.prevent="markRefunded">
                <label for="rref" class="label">{{ t('billing.reference') }}</label>
                <input id="rref" v-model.trim="refunding.reference" class="field font-mono" maxlength="100" autocomplete="off">
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="refunding = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="refund-form" class="btn-primary" :disabled="busy || !refunding.reference">{{ t('reversals.markRefunded') }}</button>
            </template>
        </BaseModal>

        <BaseModal v-if="amending" :title="t('amendments.startTitle', { label: amending.bill.label })" @close="amending = null">
            <form id="amend-form" class="space-y-4" novalidate @submit.prevent="startAmendment">
                <p class="alert border-violet-200 bg-violet-50 text-sm text-violet-950">{{ t('amendments.startHint') }}</p>
                <div>
                    <label for="areason" class="label">{{ t('amendments.reason') }}</label>
                    <input id="areason" v-model.trim="amending.reason" class="field" maxlength="255" :placeholder="t('amendments.reasonPlaceholder')">
                    <p v-if="errors.reason || message" class="error-text" role="alert">{{ errors.reason || message }}</p>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="amending = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="amend-form" class="btn-primary" :disabled="busy || !amending.reason">{{ t('amendments.start') }}</button>
            </template>
        </BaseModal>

        <BaseModal v-if="preview" :title="preview.title" size="sm" @close="preview = null">
            <pre class="overflow-x-auto rounded-xl border border-line bg-[#fffdf8] p-4 font-mono text-xs leading-snug text-stone-800">{{ preview.lines.join('\n') }}</pre>
        </BaseModal>
    </section>
</template>
