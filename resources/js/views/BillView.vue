<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import BaseModal from '../components/BaseModal.vue';
import DiscountDialog from '../components/billing/DiscountDialog.vue';
import PaymentPanel from '../components/billing/PaymentPanel.vue';
import SplitDialog from '../components/billing/SplitDialog.vue';
import AmendmentPanel from '../components/corrections/AmendmentPanel.vue';
import ReverseDialog from '../components/corrections/ReverseDialog.vue';
import { api, ApiError } from '../api';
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
const time = (iso) => new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit' });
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
    if (!window.confirm(t('billing.cancelPaymentConfirm'))) return;
    if (await run(() => api.post(`/payments/${payment.id}/cancel`))) await run(load);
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
    if (!window.confirm(t('amendments.finishConfirm'))) return;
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

const statusClass = {
    confirmed: 'bg-emerald-100 text-emerald-900',
    pending: 'bg-amber-100 text-amber-900',
    failed: 'bg-red-100 text-red-900',
    cancelled: 'bg-slate-100 text-slate-600',
    expired: 'bg-slate-100 text-slate-600',
};
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <RouterLink :to="{ name: 'order', params: { id: orderId } }" class="btn-secondary px-3">← {{ t('billing.backToOrder') }}</RouterLink>
            <div v-if="data" class="min-w-0">
                <h1 class="truncate text-2xl font-bold">{{ t('billing.title') }} · {{ data.order.table.name }} <span class="text-lg font-semibold text-slate-500">#{{ data.order.number }}</span></h1>
                <p class="text-sm text-slate-600">{{ data.order.waiter.name }} · {{ t(`order.status.${data.order.status}`) }}</p>
            </div>
        </div>

        <p v-if="message && !modalOpen && !data?.amendment" class="rounded-lg bg-red-50 p-3 text-red-800 ring-1 ring-red-200" role="alert">{{ message }}</p>
        <p v-if="notice" class="rounded-lg bg-emerald-50 p-3 font-semibold text-emerald-800 ring-1 ring-emerald-200" role="status">{{ notice }}</p>
        <p v-if="!data && !message" class="text-slate-600">{{ t('app.loading') }}</p>

        <template v-if="data">
            <p v-if="orderPaid" class="rounded-xl bg-emerald-600 p-4 text-center text-xl font-bold text-white" role="status">✓ {{ t('billing.orderPaid') }}</p>

            <div v-if="can('payments.take') && !data.shift && !orderPaid" class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-amber-50 p-3 text-amber-900 ring-1 ring-amber-200">
                <span>{{ t('billing.noShift') }}</span>
                <RouterLink :to="{ name: 'shift' }" class="btn-secondary min-h-10 px-3 text-sm">{{ t('billing.openShift') }}</RouterLink>
            </div>

            <!-- Not yet billed -->
            <div v-if="data.order.draft_count" class="rounded-lg bg-amber-50 p-3 text-amber-900 ring-1 ring-amber-200">{{ t('billing.unsentWarning', data.order.draft_count) }}</div>
            <div v-if="data.unbilled.length && !orderPaid" class="card space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-semibold">{{ activeBills.length ? t('billing.newItems') : t('billing.toBill') }}</h2>
                    <span class="font-semibold tabular-nums">{{ money(unbilledTotal) }}</span>
                </div>
                <ul class="text-sm">
                    <li v-for="l in data.unbilled" :key="l.order_item_id" class="flex justify-between gap-2 py-0.5">
                        <span>{{ l.qty }} × {{ l.item_name }}</span><span class="tabular-nums">{{ money(l.qty * l.unit_price) }}</span>
                    </li>
                </ul>
                <div v-if="can('bills.print')" class="flex flex-wrap items-center gap-2">
                    <div role="group" :aria-label="t('billing.customerLanguage')" class="inline-flex overflow-hidden rounded-lg ring-1 ring-slate-300">
                        <button v-for="l in ['en', 'fr']" :key="l" type="button" class="min-h-11 px-3 text-sm font-semibold" :class="customerLocale === l ? 'bg-slate-800 text-white' : 'bg-white'" :aria-pressed="customerLocale === l" @click="customerLocale = l">{{ t(`lang.${l}`) }}</button>
                    </div>
                    <button type="button" class="btn-primary flex-1 text-lg" :disabled="busy || data.order.draft_count > 0" @click="printBill">🧾 {{ t('billing.printBill') }}</button>
                </div>
            </div>

            <AmendmentPanel
                v-if="data.amendment && amendedBill"
                :amendment="data.amendment"
                :bill="amendedBill"
                :reasons="data.void_reasons"
                :currency="data.settings.currency"
                :busy="busy"
                :errors="errors"
                :message="message"
                @remove="amendRemove"
                @add="amendAdd"
                @finish="finishAmendment"
            />

            <!-- Bills -->
            <article v-for="bill in activeBills" :key="bill.id" class="card space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h2 class="text-lg font-bold">{{ bill.label }}</h2>
                        <p class="text-sm text-slate-600">
                            <template v-if="bill.origin === 'split'">{{ t('billing.origin.split') }} · </template>
                            <template v-if="bill.origin === 'supplement'">{{ t('billing.origin.supplement') }} · </template>
                            {{ time(bill.created_at) }} · {{ t(`lang.${bill.locale}`) }}
                        </p>
                    </div>
                    <span class="rounded-full px-3 py-1 text-sm font-bold" :class="bill.status === 'paid' ? 'bg-emerald-100 text-emerald-900' : 'bg-sky-100 text-sky-900'">{{ t(`billing.status.${bill.status}`) }}</span>
                </div>

                <ul class="divide-y divide-slate-100 text-sm">
                    <li v-for="l in bill.lines" :key="l.id" class="flex justify-between gap-2 py-1">
                        <span class="min-w-0 break-words"><span class="font-semibold tabular-nums">{{ l.qty }}×</span> {{ l.item_name }}<span v-if="l.qty > 1" class="text-slate-500"> @ {{ money(l.unit_price) }}</span></span>
                        <span class="shrink-0 tabular-nums">{{ money(l.line_total) }}</span>
                    </li>
                </ul>

                <dl class="space-y-1 border-t border-slate-200 pt-2 text-sm">
                    <div class="flex justify-between"><dt>{{ t('billing.subtotal') }}</dt><dd class="tabular-nums">{{ money(bill.subtotal) }}</dd></div>
                    <div v-if="bill.discount" class="flex justify-between text-emerald-800">
                        <dt>{{ t('billing.discount') }}<template v-if="bill.discount_type === 'percent'"> {{ bill.discount_value }}%</template> <span class="text-slate-500">({{ bill.discount_reason }})</span></dt>
                        <dd class="tabular-nums">−{{ money(bill.discount) }}</dd>
                    </div>
                    <div v-if="bill.service_charge || bill.service_charge_waived" class="flex items-center justify-between gap-2">
                        <dt>
                            {{ t('billing.serviceCharge', { percent: bill.service_charge_percent }) }}
                            <button
                                v-if="bill.status === 'open' && !hasPayments(bill) && can('bills.print') && (bill.service_charge_waived || data.settings.service_charge_optional)"
                                type="button"
                                class="ml-2 text-sky-700 underline"
                                :disabled="busy"
                                @click="toggleServiceCharge(bill)"
                            >
                                {{ bill.service_charge_waived ? t('billing.restore') : t('billing.remove') }}
                            </button>
                        </dt>
                        <dd class="tabular-nums" :class="bill.service_charge_waived && 'line-through text-slate-400'">{{ money(bill.service_charge) }}</dd>
                    </div>
                    <div class="flex justify-between text-lg font-bold"><dt>{{ t('billing.total') }}</dt><dd class="tabular-nums">{{ money(bill.total) }}</dd></div>
                    <div v-if="bill.credit" class="flex justify-between text-emerald-800"><dt>{{ t('reversals.credit') }}</dt><dd class="tabular-nums">{{ money(bill.credit) }}</dd></div>
                    <div v-if="bill.net_paid" class="flex justify-between text-emerald-800"><dt>{{ t('billing.paid') }}</dt><dd class="tabular-nums">{{ money(bill.net_paid) }}</dd></div>
                    <div v-if="bill.pending_total" class="flex justify-between text-amber-800"><dt>{{ t('billing.pending') }}</dt><dd class="tabular-nums">{{ money(bill.pending_total) }}</dd></div>
                    <div v-if="bill.status === 'open'" class="flex justify-between rounded-lg bg-slate-900 px-3 py-2 text-xl font-bold text-white">
                        <dt>{{ t('billing.balance') }}</dt><dd class="tabular-nums">{{ money(bill.balance) }}</dd>
                    </div>
                </dl>

                <!-- Payments -->
                <ul v-if="bill.payments.length" class="space-y-2">
                    <li v-for="p in bill.payments" :key="p.id" class="rounded-lg bg-slate-50 p-2 text-sm ring-1 ring-slate-200">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold">{{ t(`billing.methods.${p.method}`) }} · <span class="tabular-nums">{{ money(p.amount) }}</span></span>
                            <span class="rounded-full px-2 py-0.5 text-xs font-bold" :class="statusClass[p.status]">{{ t(`billing.paymentStatus.${p.status}`) }}</span>
                        </div>
                        <div class="text-slate-600">
                            {{ p.recorded_by.name }} · {{ time(p.created_at) }}
                            <template v-if="p.tip"> · {{ t('billing.tip') }} {{ money(p.tip) }}</template>
                            <template v-if="p.tendered"> · {{ t('billing.received') }} {{ money(p.tendered) }}</template>
                            <template v-if="p.change"> · {{ t('billing.change') }} {{ money(p.change) }}</template>
                            <template v-if="p.provider_reference"> · {{ p.provider_reference }}</template>
                            <template v-if="p.payer_phone"> · {{ p.payer_phone }}</template>
                            <template v-if="p.failure_reason"> · {{ p.failure_reason }}</template>
                        </div>
                        <div v-if="['pending', 'expired'].includes(p.status) && bill.status === 'open'" class="mt-2 flex flex-wrap gap-2">
                            <button v-if="can('payments.confirm')" type="button" class="btn-primary min-h-10 px-3 text-sm" :disabled="busy" @click="confirming = { payment: p, reference: p.provider_reference || '' }">{{ t('billing.confirmReceived') }}</button>
                            <button v-if="can('payments.confirm')" type="button" class="btn-secondary min-h-10 px-3 text-sm" :disabled="busy" @click="failing = { payment: p, reason: '' }">{{ t('billing.markFailed') }}</button>
                            <button v-if="p.status === 'pending' && (p.recorded_by.id === auth.user.id || can('payments.confirm'))" type="button" class="btn-secondary min-h-10 px-3 text-sm text-red-700" :disabled="busy" @click="cancelPayment(p)">{{ t('billing.cancelPayment') }}</button>
                            <span v-if="!can('payments.confirm') && p.status === 'pending'" class="self-center text-xs text-slate-500">{{ t('billing.needsConfirmer') }}</span>
                        </div>
                    </li>
                </ul>

                <div v-if="bill.refund_due > 0" class="rounded-lg bg-amber-100 p-3 font-semibold text-amber-950 ring-1 ring-amber-300" role="alert">
                    {{ t('reversals.refundDueBanner', { amount: money(bill.refund_due) }) }}
                </div>
                <div v-if="bill.status === 'open' && can('payments.reverse') && bill.reversible_payments.some((p) => p.reversible > 0) && (bill.refund_due > 0 || data.order.status !== 'amending')" class="space-y-1">
                    <h3 class="text-sm font-semibold text-slate-700">{{ t('reversals.reverseFrom') }}</h3>
                    <ul class="flex flex-wrap gap-2">
                        <li v-for="p in bill.reversible_payments.filter((x) => x.reversible > 0)" :key="p.id">
                            <button type="button" class="btn-secondary min-h-10 px-3 text-sm" :disabled="busy" @click="reversing = { payment: p, suggested: bill.refund_due || p.reversible }">
                                {{ t('reversals.reverseButton', { method: t(`billing.methods.${p.method}`), amount: money(p.reversible) }) }}
                            </button>
                        </li>
                    </ul>
                </div>
                <ul v-if="bill.reversals.length" class="space-y-1 text-sm">
                    <li v-for="r in bill.reversals" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-red-50 px-3 py-2 ring-1 ring-red-100">
                        <span>{{ t('reversals.line', { method: t(`billing.methods.${r.method}`), amount: money(r.amount) }) }} · {{ r.reason }} · {{ r.by }}</span>
                        <span class="flex items-center gap-2">
                            <span class="rounded-full px-2 py-0.5 text-xs font-bold" :class="r.refund_status === 'refund_due' ? 'bg-amber-200 text-amber-950' : 'bg-slate-200 text-slate-700'">{{ t(`reversals.status.${r.refund_status}`) }}</span>
                            <button v-if="r.refund_status === 'refund_due' && can('payments.reverse')" type="button" class="btn-secondary min-h-10 px-2 text-xs" @click="refunding = { reversal: r, reference: '' }">{{ t('reversals.markRefunded') }}</button>
                        </span>
                    </li>
                </ul>

                <PaymentPanel
                    v-if="bill.status === 'open' && bill.available > 0 && can('payments.take') && data.shift"
                    :bill="bill"
                    :tips-enabled="data.settings.tips_enabled"
                    :currency="data.settings.currency"
                    :busy="busy"
                    :errors="errors"
                    @pay="(body, reset) => pay(bill, body, reset)"
                />

                <div class="flex flex-wrap gap-2 border-t border-slate-100 pt-3">
                    <template v-if="bill.status === 'open'">
                        <button v-if="bill.bill_prints === 0 ? can('bills.print') : can('bills.reprint')" type="button" class="btn-secondary min-h-11 px-3 text-sm" :disabled="busy || !data.cashier_printers.length" @click="reprintBill(bill)">
                            {{ bill.bill_prints === 0 ? t('billing.print') : t('billing.reprint') }}
                        </button>
                        <button v-if="can('pricing.apply_discount') && !hasPayments(bill)" type="button" class="btn-secondary min-h-11 px-3 text-sm" :disabled="busy" @click="discounting = bill">{{ t('billing.discount') }}</button>
                        <button v-if="can('bills.split') && !hasPayments(bill) && bill.lines.reduce((s, l) => s + l.qty, 0) > 1" type="button" class="btn-secondary min-h-11 px-3 text-sm" :disabled="busy" @click="splitting = bill">{{ t('billing.split') }}</button>
                        <button type="button" class="btn-secondary min-h-11 px-3 text-sm" :disabled="busy" @click="showPreview(bill, 'bill')">{{ t('billing.preview') }}</button>
                    </template>
                    <template v-else-if="bill.has_receipt">
                        <button v-if="bill.receipt_prints === 0 ? can('bills.print') : can('bills.reprint')" type="button" class="btn-secondary min-h-11 px-3 text-sm" :disabled="busy || !data.cashier_printers.length" @click="reprintReceipt(bill)">
                            {{ bill.receipt_prints === 0 ? t('billing.printReceipt') : t('billing.reprintReceipt') }}
                        </button>
                        <button type="button" class="btn-secondary min-h-11 px-3 text-sm" :disabled="busy" @click="showPreview(bill, 'receipt')">{{ t('billing.previewReceipt') }}</button>
                        <button v-if="can('orders.amend_paid') && !data.amendment && data.order.status === 'paid'" type="button" class="btn-secondary min-h-11 px-3 text-sm text-violet-800" :disabled="busy" @click="amending = { bill, reason: '' }">{{ t('amendments.start') }}</button>
                    </template>
                    <span v-if="!data.cashier_printers.length" class="self-center text-xs text-slate-500">{{ t('billing.noPrinter') }}</span>
                </div>
            </article>

            <div v-if="oldBills.length" class="text-sm">
                <button type="button" class="text-sky-700 underline" @click="showHistory = !showHistory">{{ t('billing.history', { n: oldBills.length }) }}</button>
                <ul v-if="showHistory" class="mt-2 space-y-1">
                    <li v-for="b in oldBills" :key="b.id" class="flex justify-between gap-2 rounded bg-slate-50 px-2 py-1 text-slate-600">
                        <span>{{ b.label }} · {{ t('billing.status.superseded') }} · {{ time(b.created_at) }}</span><span class="tabular-nums line-through">{{ money(b.total) }}</span>
                    </li>
                </ul>
            </div>
            <p v-if="hasPending" class="text-xs text-slate-500">{{ t('billing.autoRefresh') }}</p>
        </template>

        <SplitDialog v-if="splitting" :bill="splitting" :currency="data.settings.currency" :busy="busy" :message="message" @close="splitting = null" @split="split" />
        <DiscountDialog v-if="discounting" :bill="discounting" :busy="busy" :errors="errors" :message="message" @close="discounting = null" @apply="applyDiscount" />

        <BaseModal v-if="confirming" :title="t('billing.confirmTitle')" @close="confirming = null">
            <form class="space-y-3" novalidate @submit.prevent="confirmPayment">
                <p>{{ t(`billing.methods.${confirming.payment.method}`) }} · <strong class="tabular-nums">{{ money(confirming.payment.amount) }}</strong></p>
                <p class="text-sm text-slate-600">{{ t('billing.confirmHint') }}</p>
                <label for="cref" class="label">{{ t('billing.reference') }}</label>
                <input id="cref" v-model.trim="confirming.reference" class="field font-mono" maxlength="100" autocomplete="off" required>
                <p v-if="errors.provider_reference || message" class="error-text" role="alert">{{ errors.provider_reference || message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="confirming = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !confirming.reference">{{ t('billing.confirmReceived') }}</button>
                </div>
            </form>
        </BaseModal>

        <BaseModal v-if="failing" :title="t('billing.failTitle')" @close="failing = null">
            <form class="space-y-3" novalidate @submit.prevent="failPayment">
                <label for="freason" class="label">{{ t('billing.failReason') }}</label>
                <input id="freason" v-model.trim="failing.reason" class="field" maxlength="255" required>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="failing = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-danger" :disabled="busy || !failing.reason">{{ t('billing.markFailed') }}</button>
                </div>
            </form>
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

        <BaseModal v-if="refunding" :title="t('reversals.markRefundedTitle')" @close="refunding = null">
            <form class="space-y-3" novalidate @submit.prevent="markRefunded">
                <p class="text-sm text-slate-600">{{ t('reversals.markRefundedHint', { amount: money(refunding.reversal.amount) }) }}</p>
                <label for="rref" class="label">{{ t('billing.reference') }}</label>
                <input id="rref" v-model.trim="refunding.reference" class="field font-mono" maxlength="100" autocomplete="off">
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="refunding = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !refunding.reference">{{ t('reversals.markRefunded') }}</button>
                </div>
            </form>
        </BaseModal>

        <BaseModal v-if="amending" :title="t('amendments.startTitle', { label: amending.bill.label })" @close="amending = null">
            <form class="space-y-3" novalidate @submit.prevent="startAmendment">
                <p class="rounded-lg bg-violet-50 p-3 text-sm text-violet-950">{{ t('amendments.startHint') }}</p>
                <label for="areason" class="label">{{ t('amendments.reason') }}</label>
                <input id="areason" v-model.trim="amending.reason" class="field" maxlength="255" :placeholder="t('amendments.reasonPlaceholder')">
                <p v-if="errors.reason || message" class="error-text" role="alert">{{ errors.reason || message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="amending = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !amending.reason">{{ t('amendments.start') }}</button>
                </div>
            </form>
        </BaseModal>

        <BaseModal v-if="preview" :title="preview.title" @close="preview = null">
            <pre class="overflow-x-auto rounded-lg bg-slate-50 p-3 font-mono text-xs leading-snug">{{ preview.lines.join('\n') }}</pre>
        </BaseModal>
    </section>
</template>
