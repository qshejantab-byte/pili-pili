<script setup>
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { formatMoney } from '../../money';

const props = defineProps({
    payment: { type: Object, required: true }, // { id, method, amount, reversible }
    suggested: { type: Number, default: null },
    currency: { type: String, default: 'RWF' },
    busy: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
    message: { type: String, default: null },
});
const emit = defineEmits(['close', 'confirm']);
const { t, locale } = useI18n();

const amount = ref(Math.min(props.suggested ?? props.payment.reversible, props.payment.reversible));
const reason = ref('');
const money = (n) => formatMoney(n, props.currency, locale.value);
const value = computed(() => Number(amount.value) || 0);
const ready = computed(() => Number.isInteger(value.value) && value.value >= 1 && value.value <= props.payment.reversible && reason.value);
</script>

<template>
    <BaseModal :title="t('reversals.title')" @close="emit('close')">
        <form class="space-y-4" novalidate @submit.prevent="emit('confirm', { amount: value, reason })">
            <p>{{ t(`billing.methods.${payment.method}`) }} · {{ money(payment.amount) }} · {{ t('reversals.reversible', { amount: money(payment.reversible) }) }}</p>
            <div>
                <label for="ramount" class="label">{{ t('reversals.amount') }}</label>
                <input id="ramount" v-model="amount" type="number" min="1" :max="payment.reversible" step="1" inputmode="numeric" class="field text-lg">
                <p v-if="errors.amount" class="error-text">{{ errors.amount }}</p>
            </div>
            <div>
                <label for="rreason" class="label">{{ t('reversals.reason') }}</label>
                <input id="rreason" v-model.trim="reason" class="field" maxlength="255" :placeholder="t('reversals.reasonPlaceholder')">
                <p v-if="errors.reason" class="error-text">{{ errors.reason }}</p>
            </div>
            <p class="rounded-lg bg-amber-50 p-3 text-amber-950 ring-1 ring-amber-200" role="status">
                {{ payment.method === 'cash' ? t('reversals.cashConsequence', { amount: money(value) }) : t('reversals.electronicConsequence', { amount: money(value) }) }}
            </p>
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <div class="flex justify-end gap-2">
                <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
                <button type="submit" class="btn-danger" :disabled="busy || !ready">{{ t('reversals.confirm', { amount: money(value) }) }}</button>
            </div>
        </form>
    </BaseModal>
</template>
