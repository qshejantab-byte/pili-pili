<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';

const props = defineProps({
    bill: { type: Object, required: true },
    busy: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
    message: { type: String, default: null },
});
const emit = defineEmits(['close', 'apply']);
const { t } = useI18n();

const type = ref(props.bill.discount_type ?? 'percent');
const value = ref(props.bill.discount_value ?? '');
const reason = ref(props.bill.discount_reason ?? '');

function apply() {
    emit('apply', { type: type.value, value: Number(value.value), reason: reason.value });
}
</script>

<template>
    <BaseModal :title="t('billing.discountTitle', { label: bill.label })" @close="emit('close')">
        <form class="space-y-4" novalidate @submit.prevent="apply">
            <div role="radiogroup" class="grid grid-cols-2 gap-2">
                <button v-for="k in ['percent', 'amount']" :key="k" type="button" role="radio" class="min-h-12 rounded-lg font-semibold ring-1" :class="type === k ? 'bg-sky-700 text-white ring-sky-700' : 'bg-white ring-slate-300'" :aria-checked="type === k" @click="type = k">
                    {{ t(`billing.discountTypes.${k}`) }}
                </button>
            </div>
            <div>
                <label for="dvalue" class="label">{{ type === 'percent' ? t('billing.discountPercent') : t('billing.discountAmount') }}</label>
                <input id="dvalue" v-model="value" type="number" min="1" :max="type === 'percent' ? 100 : bill.subtotal" step="1" inputmode="numeric" class="field text-lg">
                <p v-if="errors.value" class="error-text">{{ errors.value }}</p>
            </div>
            <div>
                <label for="dreason" class="label">{{ t('billing.discountReason') }}</label>
                <input id="dreason" v-model.trim="reason" class="field" maxlength="120" :placeholder="t('billing.discountReasonPlaceholder')">
                <p v-if="errors.reason" class="error-text">{{ errors.reason }}</p>
            </div>
            <p class="text-sm text-slate-600">{{ t('billing.newVersionHint') }}</p>
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <div class="flex flex-wrap justify-between gap-2">
                <button v-if="bill.discount_type" type="button" class="btn-danger" :disabled="busy" @click="emit('apply', { type: null })">{{ t('billing.removeDiscount') }}</button>
                <div class="ml-auto flex gap-2">
                    <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="busy || !value || !reason">{{ t('billing.applyDiscount') }}</button>
                </div>
            </div>
        </form>
    </BaseModal>
</template>
