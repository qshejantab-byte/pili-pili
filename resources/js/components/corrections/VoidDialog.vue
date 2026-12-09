<script setup>
import { Minus, Plus, TriangleAlert } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { formatMoney } from '../../money';
import { useAuthStore } from '../../stores/auth';

/**
 * Void of sent units. The reason is one from Settings or typed by the staff member ("Other reason").
 * "Back to stock" or "Wasted" is asked only when the line took counted stock (line.has_stock).
 * Everything that will happen is listed before the button.
 */
const props = defineProps({
    line: { type: Object, required: true }, // { id, item_name, active_qty, unit_price, has_stock }
    reasons: { type: Array, required: true },
    currency: { type: String, default: 'RWF' },
    busy: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
    message: { type: String, default: null },
    amendment: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'confirm']);
const { t, locale } = useI18n();
const auth = useAuthStore();

const OTHER = 'other';
const qty = ref(1);
const reasonId = ref(props.reasons.length ? null : OTHER); // nothing listed: type it
const reasonText = ref('');
const disposition = ref(null);
const note = ref('');
const hasStock = computed(() => Boolean(props.line.has_stock));
const amount = computed(() => qty.value * props.line.unit_price);
const money = (n) => formatMoney(n, props.currency, locale.value);
const reasonOk = computed(() => (reasonId.value === OTHER ? reasonText.value.length >= 3 && reasonText.value.length <= 80 : Boolean(reasonId.value)));
const ready = computed(() => qty.value >= 1 && qty.value <= props.line.active_qty && reasonOk.value && (!hasStock.value || disposition.value));
const stockLine = computed(() => {
    if (!hasStock.value) return t('voids.stockNone');
    if (!disposition.value) return t('voids.stockChoose');
    return disposition.value === 'return_to_stock' ? t('voids.stockBack', { qty: qty.value }) : t('voids.stockWaste');
});
const formId = `void-${props.line.id}`;

function confirm() {
    if (!ready.value) return;
    const other = reasonId.value === OTHER;
    emit('confirm', {
        qty: qty.value,
        void_reason_id: other ? null : reasonId.value,
        reason_text: other ? reasonText.value : null,
        disposition: hasStock.value ? disposition.value : null,
        note: note.value || null,
    });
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
                    <button v-if="reasons.length" type="button" class="chip min-h-11" data-test="void-other-reason" :aria-pressed="reasonId === OTHER" @click="reasonId = OTHER">{{ t('voids.otherReason') }}</button>
                </div>
                <p v-if="!reasons.length" class="mt-2 text-sm text-stone-600">{{ t('voids.noReasons') }}</p>
                <div v-if="reasonId === OTHER" class="mt-3">
                    <label for="vreason" class="label">{{ t('voids.reasonText') }}</label>
                    <input id="vreason" v-model.trim="reasonText" data-test="void-reason-text" class="field" maxlength="80" :placeholder="t('voids.reasonTextPlaceholder')" aria-describedby="vreason-hint">
                    <p id="vreason-hint" class="mt-1 text-xs text-stone-600">{{ t('voids.reasonTextHint') }}</p>
                    <p v-if="errors.reason_text" class="error-text">{{ errors.reason_text }}</p>
                </div>
                <p v-if="errors.void_reason_id" class="error-text">{{ errors.void_reason_id }}</p>
            </fieldset>

            <fieldset v-if="hasStock" data-test="void-disposition">
                <legend class="label">{{ t('voids.whereGoods') }}</legend>
                <p class="-mt-1 mb-2 text-sm text-stone-600">{{ t('voids.stockItem') }}</p>
                <div class="grid grid-cols-2 gap-2">
                    <button v-for="d in ['return_to_stock', 'waste']" :key="d" type="button" class="min-h-12 rounded-xl border px-3 font-semibold transition" :class="disposition === d ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 bg-white hover:border-stone-400'" :aria-pressed="disposition === d" @click="disposition = d">{{ t(`voids.disposition.${d}`) }}</button>
                </div>
            </fieldset>
            <p v-if="errors.disposition" class="error-text">{{ errors.disposition }}</p>

            <div>
                <label for="vnote" class="label">{{ t('voids.note') }}</label>
                <input id="vnote" v-model.trim="note" class="field" maxlength="255">
            </div>

            <div class="alert-warn" role="status" data-test="void-consequences">
                <TriangleAlert class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
                <div>
                    <p class="font-semibold">{{ t('voids.whatHappens') }}</p>
                    <ul class="mt-1 list-disc space-y-0.5 pl-4 text-sm">
                        <li><strong class="font-semibold">{{ t('voids.consequence', { qty, name: line.item_name, amount: money(amount) }) }}</strong></li>
                        <template v-if="amendment"><li>{{ t('voids.consequenceAmendment') }}</li></template>
                        <template v-else>
                            <li>{{ t('voids.consequenceKitchen') }}</li>
                            <li>{{ t('voids.consequenceBill') }}</li>
                        </template>
                        <li>{{ stockLine }}</li>
                        <li>{{ t('voids.recorded') }}</li>
                        <li data-test="void-review">{{ auth.user?.is_owner ? t('voids.reviewOwner') : t('voids.review') }}</li>
                    </ul>
                </div>
            </div>
            <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
        </form>
        <template #footer>
            <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
            <button type="submit" :form="formId" class="btn-danger" :disabled="busy || !ready">{{ t('voids.confirm', { qty }) }}</button>
        </template>
    </BaseModal>
</template>
