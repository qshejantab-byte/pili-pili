<script setup>
import { CircleAlert, CircleCheck, CreditCard, FlaskConical, Receipt, RefreshCw, Smartphone, Undo2 } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import { api } from '../api';
import { confirmAction, toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

/**
 * Electronic payments (phase 4b): payments in flight (automatic through MTN MoMo / Pesapal, or waiting for a
 * manual confirmation when no provider is configured), recent failures, refunds still owed, and reconciliation
 * incidents. Every action is checked and audited on the server.
 */
const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

const data = ref(null);
const tab = ref('pending');
const confirming = ref(null);
const failing = ref(null);
const refunding = ref(null);
const resolving = ref(null);
let timer = null;

const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);
const time = (iso) => (iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' }) : '');
const modalOpen = computed(() => Boolean(confirming.value || failing.value || refunding.value || resolving.value));
const counts = computed(() => ({
    pending: data.value?.pending.length ?? 0,
    failed: data.value?.failed.length ?? 0,
    refunds: data.value?.refunds.filter((r) => ['refund_due', 'refund_requested', 'refund_failed'].includes(r.refund_status)).length ?? 0,
    incidents: data.value?.incidents.filter((i) => i.status === 'open').length ?? 0,
}));
const tabs = computed(() => ['pending', 'failed', 'refunds', 'incidents'].filter((k) => k !== 'refunds' || auth.can('payments.reverse')));
const methodIcon = { momo: Smartphone, card: CreditCard };
const stateTone = { created: 'badge-pending', submitted: 'badge-pending', pending: 'badge-pending', successful: 'badge-ok', failed: 'badge-bad', reversed: 'badge-neutral', mismatch: 'badge-bad', error: 'badge-warn' };
const refundTone = { refund_due: 'badge-warn', refund_requested: 'badge-pending', refund_failed: 'badge-bad', refunded: 'badge-ok', cash_returned: 'badge-neutral' };
const providerOf = (method) => t(`epay.providers.${method === 'card' ? 'pesapal' : 'mtn_momo'}`);

async function load() {
    data.value = await api.get('/payments/electronic');
}
onMounted(() => {
    run(load);
    timer = setInterval(() => { if (!modalOpen.value && !busy.value && document.visibilityState === 'visible') load().catch(() => {}); }, 10000);
});
onUnmounted(() => clearInterval(timer));

async function act(fn, done) {
    const result = await run(fn);
    if (result !== undefined) {
        if (done) toast(done);
        await run(load);
    }
    return result;
}

const check = (p) => act(() => api.post(`/payments/${p.id}/check`));

async function cancel(p) {
    if (!await confirmAction({ title: t('epay.cancelTitle'), body: t('epay.cancelBody'), confirm: t('billing.cancelPayment'), tone: 'danger' })) return;
    await act(() => api.post(`/payments/${p.id}/cancel`));
}

async function confirmManual() {
    const c = confirming.value;
    if (await act(() => api.post(`/payments/${c.payment.id}/confirm`, { provider_reference: c.reference }), t('billing.paymentConfirmed'))) confirming.value = null;
}

async function failManual() {
    if (await act(() => api.post(`/payments/${failing.value.payment.id}/fail`, { reason: failing.value.reason }))) failing.value = null;
}

async function providerRefund(r) {
    const provider = providerOf(r.method);
    if (!await confirmAction({ title: t('epay.requestRefundTitle', { provider }), body: t('epay.requestRefundBody', { amount: money(r.amount), provider }), confirm: t('epay.requestRefund', { provider }) })) return;
    await act(() => api.post(`/reversals/${r.id}/provider-refund`), t('epay.refundRequested'));
}

async function recordRefund() {
    const r = refunding.value;
    if (await act(() => api.post(`/reversals/${r.reversal.id}/refunded`, { refund_reference: r.reference }), t('epay.refundStatus.refunded'))) refunding.value = null;
}

async function resolve() {
    const r = resolving.value;
    if (await act(() => api.post(`/incidents/${r.incident.id}/resolve`, { resolution: r.resolution, note: r.note }))) resolving.value = null;
}
</script>

<template>
    <section class="max-w-5xl">
        <PageHeader :title="t('epay.title')" :subtitle="t('epay.intro')" />

        <div v-if="data" class="mb-5 flex flex-wrap gap-2">
            <span v-for="m in ['momo', 'card']" :key="m" :class="data.automatic[m] ? 'badge-ok' : 'badge-neutral'" class="px-2.5 py-1 text-[0.8125rem]">
                <component :is="methodIcon[m]" class="size-3.5" aria-hidden="true" />{{ t(`billing.methods.${m}`) }} · {{ data.automatic[m] ? t('epay.auto') : t('epay.manual') }}
            </span>
        </div>

        <div role="tablist" class="mb-5 flex gap-1 overflow-x-auto border-b border-stone-200 [scrollbar-width:none]">
            <button v-for="k in tabs" :key="k" type="button" role="tab" :aria-selected="tab === k" class="-mb-px flex min-h-11 shrink-0 items-center gap-2 border-b-2 px-3 text-[0.9375rem] font-semibold whitespace-nowrap transition" :class="tab === k ? 'border-brand-600 text-stone-900' : 'border-transparent text-stone-500 hover:text-stone-800'" @click="tab = k">
                {{ t(`epay.tabs.${k}`) }}<span v-if="counts[k]" class="badge-neutral num">{{ counts[k] }}</span>
            </button>
        </div>

        <p v-if="message && !modalOpen" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!data && !message" :label="t('app.loading')" />

        <template v-if="data">
            <!-- In progress -->
            <div v-if="tab === 'pending'">
                <EmptyState v-if="!data.pending.length" :icon="CircleCheck" :title="t('epay.noPending')" />
                <ul class="space-y-3">
                    <li v-for="p in data.pending" :key="p.id" class="panel p-4 sm:p-5">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                            <span class="grid size-11 shrink-0 place-items-center rounded-xl" :class="p.method === 'momo' ? 'bg-amber-50 text-amber-700' : 'bg-blue-50 text-blue-700'"><component :is="methodIcon[p.method]" class="size-5" aria-hidden="true" /></span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="num text-xl font-semibold">{{ money(p.amount) }}</span>
                                    <span class="text-stone-600">{{ t(`billing.methods.${p.method}`) }}</span>
                                    <span v-if="p.provider" :class="stateTone[p.provider.state]">{{ t(`epay.state.${p.provider.state}`) }}</span>
                                    <span v-else class="badge-pending">{{ t(`billing.paymentStatus.${p.status}`) }}</span>
                                    <span v-if="p.provider?.environment === 'sandbox'" class="badge-warn"><FlaskConical class="size-3" aria-hidden="true" />{{ t('epay.sandbox') }}</span>
                                </div>
                                <p class="mt-1 text-sm text-stone-600">{{ p.order.table }} #{{ p.order.number }} · {{ p.bill }} · {{ p.recorded_by }} · {{ time(p.created_at) }}<template v-if="p.payer_phone"> · {{ p.payer_phone }}</template></p>
                                <p v-if="p.provider" class="mt-0.5 text-xs text-stone-500">{{ t(`epay.providers.${p.provider.name}`) }} · {{ p.provider.provider_reference || p.provider.merchant_reference }}<template v-if="p.provider.last_checked_at"> · {{ t('epay.lastChecked', { time: time(p.provider.last_checked_at) }) }}</template></p>
                                <p v-if="p.provider?.last_error" class="mt-1 text-sm text-amber-800">{{ t('epay.unreachable') }}</p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <RouterLink :to="{ name: 'bill', params: { id: p.order.id } }" class="btn-ghost btn-sm"><Receipt class="size-4" aria-hidden="true" />{{ t('epay.openBill') }}</RouterLink>
                                <template v-if="p.provider">
                                    <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="check(p)"><RefreshCw class="size-4" aria-hidden="true" />{{ t('epay.checkNow') }}</button>
                                    <button type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="cancel(p)">{{ t('epay.cancelRequest') }}</button>
                                </template>
                                <template v-else-if="auth.can('payments.confirm')">
                                    <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="failing = { payment: p, reason: '' }">{{ t('billing.markFailed') }}</button>
                                    <button type="button" class="btn-brand btn-sm" :disabled="busy" @click="confirming = { payment: p, reference: '' }">{{ t('billing.confirmReceived') }}</button>
                                </template>
                            </div>
                        </div>
                    </li>
                </ul>
            </div>

            <!-- Failed -->
            <div v-if="tab === 'failed'">
                <EmptyState v-if="!data.failed.length" :icon="CircleCheck" :title="t('epay.noFailed')" />
                <div v-else class="panel overflow-x-auto">
                    <table class="data-table min-w-max">
                        <thead><tr><th>{{ t('audit.when') }}</th><th>{{ t('billing.method') }}</th><th class="text-right!">{{ t('billing.amount') }}</th><th>{{ t('epay.openBill') }}</th><th>{{ t('audit.details') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="p in data.failed" :key="p.id">
                                <td class="whitespace-nowrap text-stone-600">{{ time(p.created_at) }}</td>
                                <td>{{ t(`billing.methods.${p.method}`) }} <span :class="p.status === 'failed' ? 'badge-bad' : 'badge-neutral'">{{ t(`billing.paymentStatus.${p.status}`) }}</span></td>
                                <td class="num text-right">{{ money(p.amount) }}</td>
                                <td>{{ p.order.table }} #{{ p.order.number }}</td>
                                <td class="max-w-sm text-stone-600">{{ p.failure_reason || '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Refunds -->
            <div v-if="tab === 'refunds'">
                <EmptyState v-if="!data.refunds.length" :icon="CircleCheck" :title="t('epay.noRefunds')" />
                <ul class="space-y-3">
                    <li v-for="r in data.refunds" :key="r.id" class="panel p-4 sm:p-5">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                            <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-red-50 text-red-700"><Undo2 class="size-5" aria-hidden="true" /></span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="num text-xl font-semibold">{{ money(r.amount) }}</span>
                                    <span class="text-stone-600">{{ t(`billing.methods.${r.method}`) }}</span>
                                    <span :class="refundTone[r.refund_status]">{{ t(`epay.refundStatus.${r.refund_status}`) }}</span>
                                </div>
                                <p class="mt-1 text-sm text-stone-600">{{ r.bill }} · {{ r.reason }} · {{ r.by }} · {{ time(r.created_at) }}</p>
                                <p v-if="r.refund_reference" class="mt-0.5 text-xs text-stone-500">{{ r.refund_reference }}<template v-if="r.refund_source"> · {{ t(`epay.refundSource.${r.refund_source}`) }}</template></p>
                                <p v-if="r.auto_refund_blocker" class="mt-0.5 text-xs text-stone-500">{{ t('epay.blocker', { reason: t(`epay.blockers.${r.auto_refund_blocker}`) }) }}</p>
                                <p v-if="r.provider_refund?.message && r.refund_status !== 'refunded'" class="mt-0.5 text-xs text-stone-500">{{ r.provider_refund.message }}</p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <button v-if="r.refund_status === 'refund_due' && r.auto_refund_blocker === null" type="button" class="btn-primary btn-sm" :disabled="busy" @click="providerRefund(r)">{{ t('epay.requestRefund', { provider: providerOf(r.method) }) }}</button>
                                <button v-if="['refund_due', 'refund_requested', 'refund_failed'].includes(r.refund_status)" type="button" class="btn-secondary btn-sm" :disabled="busy" @click="refunding = { reversal: r, reference: '' }">{{ t('epay.manualRefund') }}</button>
                            </div>
                        </div>
                    </li>
                </ul>
            </div>

            <!-- Incidents -->
            <div v-if="tab === 'incidents'">
                <EmptyState v-if="!data.incidents.length" :icon="CircleCheck" :title="t('epay.noIncidents')" />
                <ul class="space-y-3">
                    <li v-for="i in data.incidents" :key="i.id" class="panel p-4 sm:p-5" :class="i.status === 'open' && 'border-amber-300'">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                            <span class="grid size-11 shrink-0 place-items-center rounded-xl" :class="i.status === 'open' ? 'bg-amber-50 text-amber-700' : 'bg-stone-100 text-stone-500'"><CircleAlert class="size-5" aria-hidden="true" /></span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold">{{ t(`epay.incident.${i.kind}`) }}</span>
                                    <span :class="i.status === 'open' ? 'badge-warn' : 'badge-ok'">{{ i.status === 'open' ? t('dayClose.open') : t('epay.resolutions.' + i.resolution) }}</span>
                                    <span class="text-sm text-stone-500">{{ t(`epay.providers.${i.provider}`) }} · {{ time(i.created_at) }}</span>
                                </div>
                                <p class="mt-1 text-sm text-stone-700">{{ t(`epay.incidentHelp.${i.kind}`) }}</p>
                                <p v-if="i.payment" class="mt-1 text-sm text-stone-600">{{ t(`billing.methods.${i.payment.method}`) }} · {{ money(i.payment.amount) }} · {{ i.payment.bill }} · {{ t(`billing.paymentStatus.${i.payment.status}`) }}</p>
                                <details class="mt-2 text-xs text-stone-500">
                                    <summary class="cursor-pointer font-medium">{{ t('epay.evidence') }}</summary>
                                    <pre class="mt-1 overflow-x-auto rounded-lg bg-stone-50 p-2">{{ JSON.stringify(i.evidence, null, 2) }}</pre>
                                </details>
                                <p v-if="i.status === 'resolved'" class="mt-2 text-sm text-stone-600">{{ t('epay.resolvedBy', { name: i.resolved_by, note: i.resolution_note }) }}</p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <RouterLink v-if="i.payment?.order_id" :to="{ name: 'bill', params: { id: i.payment.order_id } }" class="btn-ghost btn-sm"><Receipt class="size-4" aria-hidden="true" />{{ t('epay.openBill') }}</RouterLink>
                                <button v-if="i.status === 'open' && auth.can('payments.confirm')" type="button" class="btn-primary btn-sm" @click="resolving = { incident: i, resolution: 'refunded_outside', note: '' }">{{ t('epay.resolve') }}</button>
                            </div>
                        </div>
                    </li>
                </ul>
            </div>
        </template>

        <BaseModal v-if="confirming" :title="t('billing.confirmTitle')" :description="t('billing.confirmHint')" size="sm" @close="confirming = null">
            <form id="pc-form" class="space-y-4" novalidate @submit.prevent="confirmManual">
                <p class="flex items-baseline justify-between rounded-xl bg-stone-100 px-4 py-3"><span>{{ t(`billing.methods.${confirming.payment.method}`) }}</span><strong class="num text-lg">{{ money(confirming.payment.amount) }}</strong></p>
                <div>
                    <label for="pcref" class="label">{{ t('billing.reference') }}</label>
                    <input id="pcref" v-model.trim="confirming.reference" class="field font-mono" maxlength="100" autocomplete="off">
                    <p v-if="errors.provider_reference || message" class="error-text" role="alert">{{ errors.provider_reference || message }}</p>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="confirming = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="pc-form" class="btn-brand" :disabled="busy || !confirming.reference">{{ t('billing.confirmReceived') }}</button>
            </template>
        </BaseModal>

        <BaseModal v-if="failing" :title="t('billing.failTitle')" size="sm" @close="failing = null">
            <form id="pf-form" class="space-y-3" novalidate @submit.prevent="failManual">
                <label for="pfreason" class="label">{{ t('billing.failReason') }}</label>
                <input id="pfreason" v-model.trim="failing.reason" class="field" maxlength="255">
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="failing = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="pf-form" class="btn-danger" :disabled="busy || !failing.reason">{{ t('billing.markFailed') }}</button>
            </template>
        </BaseModal>

        <BaseModal v-if="refunding" :title="t('reversals.markRefundedTitle')" :description="t('reversals.markRefundedHint', { amount: money(refunding.reversal.amount) })" size="sm" @close="refunding = null">
            <form id="rf-form" class="space-y-3" novalidate @submit.prevent="recordRefund">
                <label for="rfref" class="label">{{ t('billing.reference') }}</label>
                <input id="rfref" v-model.trim="refunding.reference" class="field font-mono" maxlength="100" autocomplete="off">
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="refunding = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="rf-form" class="btn-primary" :disabled="busy || !refunding.reference">{{ t('reversals.markRefunded') }}</button>
            </template>
        </BaseModal>

        <BaseModal v-if="resolving" :title="t('epay.resolveTitle')" :description="t(`epay.incidentHelp.${resolving.incident.kind}`)" @close="resolving = null">
            <form id="rs-form" class="space-y-4" novalidate @submit.prevent="resolve">
                <fieldset>
                    <legend class="label">{{ t('epay.resolution') }}</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label v-for="k in ['refunded_outside', 'handled_in_pos', 'provider_corrected', 'no_action']" :key="k" class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl border px-3 text-sm" :class="resolving.resolution === k ? 'border-stone-900 bg-stone-50' : 'border-stone-300'">
                            <input v-model="resolving.resolution" type="radio" class="check rounded-full" :value="k">{{ t(`epay.resolutions.${k}`) }}
                        </label>
                    </div>
                </fieldset>
                <div>
                    <label for="rsnote" class="label">{{ t('epay.note') }}</label>
                    <input id="rsnote" v-model.trim="resolving.note" class="field" maxlength="255" :placeholder="t('epay.notePlaceholder')">
                    <p v-if="errors.note || message" class="error-text" role="alert">{{ errors.note || message }}</p>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="resolving = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="rs-form" class="btn-primary" :disabled="busy || resolving.note.length < 3">{{ t('epay.resolve') }}</button>
            </template>
        </BaseModal>
    </section>
</template>
