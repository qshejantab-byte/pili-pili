<script setup>
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { formatMoney } from '../../money';

const props = defineProps({
    line: { type: Object, required: true }, // { id, item_name, active_qty, unit_price }
    reasons: { type: Array, required: true },
    currency: { type: String, default: 'RWF' },
    busy: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
    message: { type: String, default: null },
    amendment: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'confirm']);
const { t, locale } = useI18n();

const qty = ref(1);
const reasonId = ref(null);
const disposition = ref(null);
const note = ref('');
const amount = computed(() => qty.value * props.line.unit_price);
const money = (n) => formatMoney(n, props.currency, locale.value);
const ready = computed(() => qty.value >= 1 && qty.value <= props.line.active_qty && reasonId.value && disposition.value);

function confirm() {
    emit('confirm', { qty: qty.value, void_reason_id: reasonId.value, disposition: disposition.value, note: note.value || null });
}
</script>

<template>
    <BaseModal :title="t('voids.title', { name: line.item_name })" @close="emit('close')">
        <form class="space-y-4" novalidate @submit.prevent="confirm">
            <div>
                <span class="label">{{ t('voids.qty') }}</span>
                <div class="flex items-center gap-3">
                    <button type="button" class="btn-secondary min-h-12 w-12 px-0 text-xl" :disabled="qty <= 1" :aria-label="t('voids.less')" @click="qty--">−</button>
                    <span class="w-10 text-center text-2xl font-bold tabular-nums" aria-live="polite">{{ qty }}</span>
                    <button type="button" class="btn-secondary min-h-12 w-12 px-0 text-xl" :disabled="qty >= line.active_qty" :aria-label="t('voids.more')" @click="qty++">+</button>
                    <span class="text-sm text-slate-600">{{ t('voids.ofN', { n: line.active_qty }) }}</span>
                </div>
                <p v-if="errors.qty" class="error-text">{{ errors.qty }}</p>
            </div>

            <fieldset>
                <legend class="label">{{ t('voids.reason') }}</legend>
                <div class="flex flex-wrap gap-2">
                    <button v-for="r in reasons" :key="r.id" type="button" class="min-h-11 rounded-full px-4 font-medium ring-1" :class="reasonId === r.id ? 'bg-sky-700 text-white ring-sky-700' : 'bg-white ring-slate-300'" :aria-pressed="reasonId === r.id" @click="reasonId = r.id">{{ r.name }}</button>
                </div>
                <p v-if="!reasons.length" class="text-sm text-amber-800">{{ t('voids.noReasons') }}</p>
                <p v-if="errors.void_reason_id" class="error-text">{{ errors.void_reason_id }}</p>
            </fieldset>

            <fieldset>
                <legend class="label">{{ t('voids.whereGoods') }}</legend>
                <div class="grid grid-cols-2 gap-2">
                    <button v-for="d in ['return_to_stock', 'waste']" :key="d" type="button" class="min-h-12 rounded-lg px-3 font-semibold ring-1" :class="disposition === d ? 'bg-sky-700 text-white ring-sky-700' : 'bg-white ring-slate-300'" :aria-pressed="disposition === d" @click="disposition = d">{{ t(`voids.disposition.${d}`) }}</button>
                </div>
                <p v-if="errors.disposition" class="error-text">{{ errors.disposition }}</p>
            </fieldset>

            <div>
                <label for="vnote" class="label">{{ t('voids.note') }}</label>
                <input id="vnote" v-model.trim="note" class="field" maxlength="255">
            </div>

            <p class="rounded-lg bg-amber-50 p-3 text-amber-950 ring-1 ring-amber-200" role="status">
                {{ t('voids.consequence', { qty, name: line.item_name, amount: money(amount) }) }}
                {{ amendment ? t('voids.consequenceAmendment') : t('voids.consequenceKitchen') }}
            </p>
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <div class="flex justify-end gap-2">
                <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
                <button type="submit" class="btn-danger" :disabled="busy || !ready">{{ t('voids.confirm', { qty }) }}</button>
            </div>
        </form>
    </BaseModal>
</template>
