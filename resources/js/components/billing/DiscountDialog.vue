<script setup>
import { computed, ref } from 'vue';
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
const ready = computed(() => !props.busy && value.value && reason.value);

function apply() {
    if (ready.value) emit('apply', { type: type.value, value: Number(value.value), reason: reason.value });
}
</script>

<template>
    <BaseModal :title="t('billing.discountTitle', { label: bill.label })" :description="t('billing.newVersionHint')" size="sm" @close="emit('close')">
        <form id="discount-form" class="space-y-4" novalidate @submit.prevent="apply">
            <div role="radiogroup" class="segmented grid w-full grid-cols-2">
                <button v-for="k in ['percent', 'amount']" :key="k" type="button" role="radio" class="segment min-h-10" :aria-pressed="type === k" :aria-checked="type === k" @click="type = k">
                    {{ t(`billing.discountTypes.${k}`) }}
                </button>
            </div>
            <div>
                <label for="dvalue" class="label">{{ type === 'percent' ? t('billing.discountPercent') : t('billing.discountAmount') }}</label>
                <input id="dvalue" v-model="value" type="number" min="1" :max="type === 'percent' ? 100 : bill.subtotal" step="1" inputmode="numeric" class="field num text-lg">
                <p v-if="errors.value" class="error-text">{{ errors.value }}</p>
            </div>
            <div>
                <label for="dreason" class="label">{{ t('billing.discountReason') }}</label>
                <input id="dreason" v-model.trim="reason" class="field" maxlength="120" :placeholder="t('billing.discountReasonPlaceholder')">
                <p v-if="errors.reason" class="error-text">{{ errors.reason }}</p>
            </div>
            <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
        </form>
        <template #footer>
            <button v-if="bill.discount_type" type="button" class="btn-danger-soft mr-auto" :disabled="busy" @click="emit('apply', { type: null })">{{ t('billing.removeDiscount') }}</button>
            <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
            <button type="submit" form="discount-form" class="btn-primary" :disabled="!ready">{{ t('billing.applyDiscount') }}</button>
        </template>
    </BaseModal>
</template>
