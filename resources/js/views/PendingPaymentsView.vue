<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import { api } from '../api';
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
const time = (iso) => new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit' });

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
    <section class="max-w-3xl space-y-4">
        <h1 class="text-2xl font-bold">{{ t('pendingPayments.title') }}</h1>
        <p class="text-slate-600">{{ t('pendingPayments.intro') }}</p>
        <p v-if="message && !confirming && !failing" class="error-text" role="alert">{{ message }}</p>
        <p v-if="loaded && !payments.length" class="card text-emerald-800">{{ t('pendingPayments.none') }}</p>

        <ul class="space-y-3">
            <li v-for="p in payments" :key="p.id" class="card space-y-2 p-3 sm:p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-lg font-bold">{{ t(`billing.methods.${p.method}`) }} · <span class="tabular-nums">{{ money(p.amount) }}</span></span>
                    <span class="rounded-full px-2 py-0.5 text-xs font-bold" :class="p.status === 'expired' ? 'bg-slate-100 text-slate-700' : 'bg-amber-100 text-amber-900'">{{ t(`billing.paymentStatus.${p.status}`) }}</span>
                </div>
                <p class="text-sm text-slate-600">
                    {{ p.order.table }} #{{ p.order.number }} · {{ p.bill.label }} · {{ p.recorded_by.name }} · {{ time(p.created_at) }}
                    <template v-if="p.payer_phone"> · {{ p.payer_phone }}</template>
                    <template v-if="p.provider_reference"> · {{ p.provider_reference }}</template>
                </p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn-primary min-h-11 px-3" :disabled="busy" @click="confirming = { payment: p, reference: p.provider_reference || '' }">{{ t('billing.confirmReceived') }}</button>
                    <button type="button" class="btn-secondary min-h-11 px-3" :disabled="busy" @click="failing = { payment: p, reason: '' }">{{ t('billing.markFailed') }}</button>
                    <RouterLink :to="{ name: 'bill', params: { id: p.order.id } }" class="btn-secondary min-h-11 px-3">{{ t('pendingPayments.openBill') }}</RouterLink>
                </div>
            </li>
        </ul>

        <BaseModal v-if="confirming" :title="t('billing.confirmTitle')" @close="confirming = null">
            <form class="space-y-3" novalidate @submit.prevent="confirm">
                <p>{{ t(`billing.methods.${confirming.payment.method}`) }} · <strong class="tabular-nums">{{ money(confirming.payment.amount) }}</strong></p>
                <p class="text-sm text-slate-600">{{ t('billing.confirmHint') }}</p>
                <label for="pcref" class="label">{{ t('billing.reference') }}</label>
                <input id="pcref" v-model.trim="confirming.reference" class="field font-mono" maxlength="100" autocomplete="off">
                <p v-if="errors.provider_reference || message" class="error-text" role="alert">{{ errors.provider_reference || message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="confirming = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !confirming.reference">{{ t('billing.confirmReceived') }}</button>
                </div>
            </form>
        </BaseModal>
        <BaseModal v-if="failing" :title="t('billing.failTitle')" @close="failing = null">
            <form class="space-y-3" novalidate @submit.prevent="fail">
                <label for="pfreason" class="label">{{ t('billing.failReason') }}</label>
                <input id="pfreason" v-model.trim="failing.reason" class="field" maxlength="255">
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="failing = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-danger" :disabled="busy || !failing.reason">{{ t('billing.markFailed') }}</button>
                </div>
            </form>
        </BaseModal>
    </section>
</template>
