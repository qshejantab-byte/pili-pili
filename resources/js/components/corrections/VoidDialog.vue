<script setup>
import { Minus, Plus, TriangleAlert } from 'lucide-vue-next';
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
const formId = `void-${props.line.id}`;

function confirm() {
    if (ready.value) emit('confirm', { qty: qty.value, void_reason_id: reasonId.value, disposition: disposition.value, note: note.value || null });
}
</script>

<template>
    <BaseModal :title="t('voids.title', { name: line.item_name })" @close="emit('close')">
        <form :id="formId" class="space-y-5" novalidate @submit.prevent="confirm">
            <div>
                <span class="label">{{ t('voids.qty') }}</span>
                <div class="flex items-center gap-3">
                    <div class="flex items-center rounded-xl border border-stone-300 bg-white">
                        <button type="button" class="grid size-12 place-items-center rounded-l-xl hover:bg-surface-2 disabled:opacity-35" :disabled="qty <= 1" :aria-label="t('voids.less')" @click="qty--"><Minus class="size-5" aria-hidden="true" /></button>
                        <span class="num w-12 text-center text-2xl font-semibold" aria-live="polite">{{ qty }}</span>
                        <button type="button" class="grid size-12 place-items-center rounded-r-xl hover:bg-surface-2 disabled:opacity-35" :disabled="qty >= line.active_qty" :aria-label="t('voids.more')" @click="qty++"><Plus class="size-5" aria-hidden="true" /></button>
                    </div>
                    <span class="text-sm text-stone-600">{{ t('voids.ofN', { n: line.active_qty }) }}</span>
                </div>
                <p v-if="errors.qty" class="error-text">{{ errors.qty }}</p>
            </div>

            <fieldset>
                <legend class="label">{{ t('voids.reason') }}</legend>
                <div class="flex flex-wrap gap-2">
                    <button v-for="r in reasons" :key="r.id" type="button" class="chip min-h-11" :aria-pressed="reasonId === r.id" @click="reasonId = r.id">{{ r.name }}</button>
                </div>
                <p v-if="!reasons.length" class="alert-warn mt-2 text-sm">{{ t('voids.noReasons') }}</p>
                <p v-if="errors.void_reason_id" class="error-text">{{ errors.void_reason_id }}</p>
            </fieldset>

            <fieldset>
                <legend class="label">{{ t('voids.whereGoods') }}</legend>
                <div class="grid grid-cols-2 gap-2">
                    <button v-for="d in ['return_to_stock', 'waste']" :key="d" type="button" class="min-h-12 rounded-xl border px-3 font-semibold transition" :class="disposition === d ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 bg-white hover:border-stone-400'" :aria-pressed="disposition === d" @click="disposition = d">{{ t(`voids.disposition.${d}`) }}</button>
                </div>
                <p v-if="errors.disposition" class="error-text">{{ errors.disposition }}</p>
            </fieldset>

            <div>
                <label for="vnote" class="label">{{ t('voids.note') }}</label>
                <input id="vnote" v-model.trim="note" class="field" maxlength="255">
            </div>

            <p class="alert-warn" role="status">
                <TriangleAlert class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                <span>
                    <strong class="font-semibold">{{ t('voids.consequence', { qty, name: line.item_name, amount: money(amount) }) }}</strong>
                    {{ amendment ? t('voids.consequenceAmendment') : t('voids.consequenceKitchen') }}
                </span>
            </p>
            <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
            <button type="submit" :form="formId" class="btn-danger" :disabled="busy || !ready">{{ t('voids.confirm', { qty }) }}</button>
        </template>
    </BaseModal>
</template>
