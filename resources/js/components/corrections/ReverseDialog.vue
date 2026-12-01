<script setup>
import { Banknote, TriangleAlert } from 'lucide-vue-next';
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

function submit() {
    if (ready.value) emit('confirm', { amount: value.value, reason: reason.value });
}
</script>

<template>
    <BaseModal :title="t('reversals.title')" size="sm" @close="emit('close')">
        <form id="reverse-form" class="space-y-4" novalidate @submit.prevent="submit">
            <div class="flex items-center gap-3 rounded-xl bg-stone-100 px-4 py-3">
                <Banknote class="size-5 text-stone-500" aria-hidden="true" />
                <span class="flex-1">{{ t(`billing.methods.${payment.method}`) }} · <span class="num">{{ money(payment.amount) }}</span></span>
                <span class="text-sm text-stone-600">{{ t('reversals.reversible', { amount: money(payment.reversible) }) }}</span>
            </div>
            <div>
                <label for="ramount" class="label">{{ t('reversals.amount') }}</label>
                <input id="ramount" v-model="amount" type="number" min="1" :max="payment.reversible" step="1" inputmode="numeric" class="field num text-lg">
                <p v-if="errors.amount" class="error-text">{{ errors.amount }}</p>
            </div>
            <div>
                <label for="rreason" class="label">{{ t('reversals.reason') }}</label>
                <input id="rreason" v-model.trim="reason" class="field" maxlength="255" :placeholder="t('reversals.reasonPlaceholder')">
                <p v-if="errors.reason" class="error-text">{{ errors.reason }}</p>
            </div>
            <p class="alert-warn" role="status">
                <TriangleAlert class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                <span>{{ payment.method === 'cash' ? t('reversals.cashConsequence', { amount: money(value) }) : t('reversals.electronicConsequence', { amount: money(value) }) }}</span>
            </p>
            <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
            <button type="submit" form="reverse-form" class="btn-danger" :disabled="busy || !ready">{{ t('reversals.confirm', { amount: money(value) }) }}</button>
        </template>
    </BaseModal>
</template>
