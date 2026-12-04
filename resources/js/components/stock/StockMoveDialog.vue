<script setup>
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { api } from '../../api';
import { toast } from '../../composables/feedback';
import { useForm } from '../../composables/useForm';
import { convert, fromMicro, toMicro } from '../../stock';
import { uuid } from '../../uuid';

/**
 * One stock entry: receive, adjust (+/−), waste, count or first count. A count shows the level the system
 * expects and the difference, and must be confirmed before it changes the level. The level seen when the
 * dialog opened is sent along, so a count is refused if stock moved meanwhile (the person checks again).
 */
const props = defineProps({
    item: { type: Object, required: true },
    type: { type: String, required: true }, // receive | adjust | waste | count | opening
    units: { type: Object, required: true },
});
const emit = defineEmits(['close', 'saved']);
const { t } = useI18n();
const { busy, errors, message, run } = useForm();
const requestId = uuid(); // the same id if the person presses Save again after a lost answer

const form = ref({ quantity: '', unit: props.item.unit, reason: '', reference: '' });
const confirmed = ref(false);
const counting = props.type === 'count';
const needsReason = ['adjust', 'waste', 'count'].includes(props.type);
const label = (u) => t(`stock.units.${u}`);

/** For a count: the difference with the system, in the item's unit (exact). */
const variance = computed(() => {
    if (!counting) return null;
    const counted = convert(form.value.quantity, form.value.unit, props.item.unit, props.units);
    return counted === null ? null : counted - toMicro(props.item.balance);
});
const varianceText = computed(() => (variance.value === null ? '' : `${variance.value > 0n ? '+' : ''}${fromMicro(variance.value)} ${label(props.item.unit)}`));
const canSave = computed(() => form.value.quantity !== '' && (!needsReason || form.value.reason.length >= 3) && (!counting || variance.value === 0n || confirmed.value));

async function save() {
    const body = {
        type: props.type, quantity: form.value.quantity, unit: form.value.unit, client_uuid: requestId,
        reason: form.value.reason || null, reference: form.value.reference || null,
        ...(counting ? { seen_balance: props.item.balance_base } : {}),
    };
    const done = await run(() => api.post(`/stock/items/${props.item.id}/movements`, body));
    if (done) {
        toast(t('stock.move.saved'));
        emit('saved', done.item);
    }
}
</script>

<template>
    <BaseModal :title="t(`stock.move.titles.${type}`, { name: item.name })" size="sm" @close="emit('close')">
        <form id="stock-move" class="space-y-4" novalidate @submit.prevent="save">
            <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>
            <p v-if="type === 'waste'" class="hint">{{ t('stock.move.wasteHint') }}</p>
            <p v-if="type === 'adjust'" class="hint">{{ t('stock.move.adjustHint') }}</p>
            <p v-if="item.status !== 'unknown' && type !== 'opening'" class="text-sm text-stone-600">
                {{ counting ? t('stock.move.system') + ': ' : '' }}<span class="num font-semibold">{{ counting ? `${item.balance} ${label(item.unit)}` : t('stock.move.current', { qty: `${item.balance} ${label(item.unit)}` }) }}</span>
            </p>

            <div class="grid grid-cols-[1fr_auto] gap-3">
                <div>
                    <label for="move-qty" class="label">{{ counting || type === 'opening' ? t('stock.move.counted') : t('stock.move.quantity') }}</label>
                    <input id="move-qty" v-model.trim="form.quantity" class="field num" :inputmode="type === 'adjust' ? 'text' : 'decimal'" autocomplete="off" required data-test="move-qty">
                    <p v-if="errors.quantity" class="error-text">{{ errors.quantity }}</p>
                </div>
                <div>
                    <label for="move-unit" class="label">{{ t('stock.move.unit') }}</label>
                    <select id="move-unit" v-model="form.unit" class="field" :disabled="item.units.length < 2">
                        <option v-for="u in item.units" :key="u" :value="u">{{ label(u) }}</option>
                    </select>
                    <p v-if="errors.unit" class="error-text">{{ errors.unit }}</p>
                </div>
            </div>

            <div v-if="counting && variance !== null" class="rounded-(--radius-control) bg-stone-100 p-3" data-test="variance">
                <p class="kv"><span>{{ t('stock.move.variance') }}</span><span class="num font-semibold" :class="variance < 0n ? 'text-red-700' : variance > 0n ? 'text-emerald-700' : ''">{{ varianceText }}</span></p>
                <p v-if="variance === 0n" class="text-sm text-stone-600">{{ t('stock.move.noVariance') }}</p>
                <label v-else class="mt-2 flex items-start gap-2 text-sm">
                    <input v-model="confirmed" type="checkbox" class="check mt-0.5" data-test="confirm-variance">
                    <span>{{ t('stock.move.confirmVariance', { qty: varianceText }) }}</span>
                </label>
            </div>

            <div v-if="type !== 'opening'">
                <label for="move-reason" class="label">{{ t('stock.move.reason') }}</label>
                <input id="move-reason" v-model.trim="form.reason" class="field" maxlength="255" :required="needsReason" data-test="move-reason">
                <p v-if="errors.reason" class="error-text">{{ errors.reason }}</p>
            </div>
            <div v-if="type === 'receive'">
                <label for="move-ref" class="label">{{ t('stock.move.reference') }}</label>
                <input id="move-ref" v-model.trim="form.reference" class="field" maxlength="80">
                <p class="hint">{{ t('stock.move.referenceHint') }}</p>
            </div>
        </form>
        <template #footer>
            <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
            <button type="submit" form="stock-move" class="btn-primary" :disabled="busy || !canSave" data-test="move-save">{{ t(`stock.actions.${type}`) }}</button>
        </template>
    </BaseModal>
</template>
