<script setup>
import { CircleCheck, CreditCard, Receipt, Smartphone } from 'lucide-vue-next';
import { onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api } from '../api';
import { toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

const payments = ref([]);
const loaded = ref(false);
const confirming = ref(null);
const failing = ref(null);
let timer = null;

const money = (n) => formatMoney(n, auth.settings.currency || 'RWF', locale.value);
const time = (iso) => new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' });

async function load() {
    payments.value = (await api.get('/payments/pending')).data;
    loaded.value = true;
}
onMounted(() => {
    run(load);
    timer = setInterval(() => { if (!confirming.value && !failing.value && document.visibilityState === 'visible') load().catch(() => {}); }, 10000);
});
onUnmounted(() => clearInterval(timer));

async function confirm() {
    if (await run(() => api.post(`/payments/${confirming.value.payment.id}/confirm`, { provider_reference: confirming.value.reference }))) {
        confirming.value = null;
        toast(t('billing.paymentConfirmed'));
        await run(load);
    }
}

async function fail() {
    if (await run(() => api.post(`/payments/${failing.value.payment.id}/fail`, { reason: failing.value.reason }))) {
        failing.value = null;
        await run(load);
    }
}
</script>

<template>
    <section class="max-w-4xl">
        <PageHeader :title="t('pendingPayments.title')" :subtitle="t('pendingPayments.intro')" />
        <p v-if="message && !confirming && !failing" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!loaded && !message" :label="t('app.loading')" />
        <EmptyState v-if="loaded && !payments.length" :icon="CircleCheck" :title="t('pendingPayments.none')" />

        <ul class="space-y-3">
            <li v-for="p in payments" :key="p.id" class="panel flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:p-5">
                <span class="grid size-12 shrink-0 place-items-center rounded-xl" :class="p.method === 'momo' ? 'bg-amber-50 text-amber-700' : 'bg-blue-50 text-blue-700'">
                    <component :is="p.method === 'momo' ? Smartphone : CreditCard" class="size-6" aria-hidden="true" />
                </span>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="num text-xl font-semibold">{{ money(p.amount) }}</span>
                        <span class="text-stone-600">{{ t(`billing.methods.${p.method}`) }}</span>
                        <span :class="p.status === 'expired' ? 'badge-neutral' : 'badge-pending'">{{ t(`billing.paymentStatus.${p.status}`) }}</span>
                    </div>
                    <p class="mt-1 text-sm text-stone-600">
                        {{ p.order.table }} #{{ p.order.number }} · {{ p.bill.label }} · {{ p.recorded_by.name }} · {{ time(p.created_at) }}
                        <template v-if="p.payer_phone"> · {{ p.payer_phone }}</template>
                        <template v-if="p.provider_reference"> · {{ p.provider_reference }}</template>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <RouterLink :to="{ name: 'bill', params: { id: p.order.id } }" class="btn-ghost btn-sm"><Receipt class="size-4" aria-hidden="true" />{{ t('pendingPayments.openBill') }}</RouterLink>
                    <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="failing = { payment: p, reason: '' }">{{ t('billing.markFailed') }}</button>
                    <button type="button" class="btn-brand btn-sm" :disabled="busy" @click="confirming = { payment: p, reference: p.provider_reference || '' }">{{ t('billing.confirmReceived') }}</button>
                </div>
            </li>
        </ul>

        <BaseModal v-if="confirming" :title="t('billing.confirmTitle')" :description="t('billing.confirmHint')" size="sm" @close="confirming = null">
            <form id="pc-form" class="space-y-4" novalidate @submit.prevent="confirm">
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
            <form id="pf-form" class="space-y-3" novalidate @submit.prevent="fail">
                <label for="pfreason" class="label">{{ t('billing.failReason') }}</label>
                <input id="pfreason" v-model.trim="failing.reason" class="field" maxlength="255">
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="failing = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="pf-form" class="btn-danger" :disabled="busy || !failing.reason">{{ t('billing.markFailed') }}</button>
            </template>
        </BaseModal>
    </section>
</template>
