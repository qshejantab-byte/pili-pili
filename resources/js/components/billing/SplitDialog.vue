<script setup>
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { formatMoney } from '../../money';

const MAX_PARTS = 6;

const props = defineProps({
    bill: { type: Object, required: true },
    currency: { type: String, default: 'RWF' },
    busy: { type: Boolean, default: false },
    message: { type: String, default: null },
});
const emit = defineEmits(['close', 'split']);
const { t, locale } = useI18n();
const money = (n) => formatMoney(n, props.currency, locale.value);

const parts = ref(2);
// qty[lineId][partIndex]; everything starts on the first bill.
const qty = reactive(Object.fromEntries(props.bill.lines.map((l) => [l.id, Array.from({ length: MAX_PARTS }, (_, i) => (i === 0 ? l.qty : 0))])));

const left = (line) => line.qty - qty[line.id].slice(0, parts.value).reduce((a, b) => a + b, 0);
const partSubtotal = (p) => props.bill.lines.reduce((sum, l) => sum + qty[l.id][p] * l.unit_price, 0);
const partEmpty = (p) => props.bill.lines.every((l) => qty[l.id][p] === 0);
const valid = computed(() => props.bill.lines.every((l) => left(l) === 0)
    && Array.from({ length: parts.value }, (_, p) => !partEmpty(p)).every(Boolean));

function move(line, p, delta) {
    const from = delta > 0 ? 0 : p;
    const to = delta > 0 ? p : 0;
    if (p === 0 || qty[line.id][from] <= 0) return;
    qty[line.id][from] -= 1;
    qty[line.id][to] += 1;
}

function addPart() {
    if (parts.value < MAX_PARTS) parts.value += 1;
}

/** Puts one unit of each line on each bill in turn: a quick even split. */
function spreadEvenly() {
    props.bill.lines.forEach((l) => {
        const row = Array(MAX_PARTS).fill(0);
        for (let i = 0; i < l.qty; i++) row[i % parts.value] += 1;
        qty[l.id].splice(0, MAX_PARTS, ...row);
    });
}

function submit() {
    const payload = Array.from({ length: parts.value }, (_, p) => props.bill.lines
        .filter((l) => qty[l.id][p] > 0)
        .map((l) => ({ line_id: l.id, qty: qty[l.id][p] })));
    emit('split', payload);
}
</script>

<template>
    <BaseModal :title="t('billing.splitTitle', { label: bill.label })" @close="emit('close')">
        <div class="space-y-3">
            <p class="text-sm text-slate-600">{{ t('billing.splitIntro') }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn-secondary min-h-10 px-3 text-sm" :disabled="parts >= MAX_PARTS" @click="addPart">+ {{ t('billing.addPart') }}</button>
                <button type="button" class="btn-secondary min-h-10 px-3 text-sm" @click="spreadEvenly">{{ t('billing.spreadEvenly') }}</button>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full min-w-max text-sm">
                    <thead>
                        <tr class="text-left text-slate-600">
                            <th class="py-2 pr-2 font-medium">{{ t('billing.item') }}</th>
                            <th v-for="p in parts" :key="p" class="px-1 py-2 text-center font-medium">{{ t('billing.partN', { n: p }) }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="line in bill.lines" :key="line.id" class="border-t border-slate-100">
                            <td class="py-2 pr-2">
                                <div class="font-medium">{{ line.qty }} × {{ line.item_name }}</div>
                                <div v-if="left(line) !== 0" class="text-xs font-semibold text-red-700">{{ t('billing.left', { n: left(line) }) }}</div>
                            </td>
                            <td v-for="(_, p) in parts" :key="p" class="px-1 py-2">
                                <div class="flex items-center justify-center gap-1">
                                    <button v-if="p > 0" type="button" class="btn-secondary min-h-10 w-9 px-0" :disabled="qty[line.id][p] === 0" :aria-label="t('billing.lessOn', { name: line.item_name, n: p + 1 })" @click="move(line, p, -1)">−</button>
                                    <span class="w-6 text-center font-bold tabular-nums">{{ qty[line.id][p] }}</span>
                                    <button v-if="p > 0" type="button" class="btn-secondary min-h-10 w-9 px-0" :disabled="qty[line.id][0] === 0" :aria-label="t('billing.moreOn', { name: line.item_name, n: p + 1 })" @click="move(line, p, 1)">+</button>
                                </div>
                            </td>
                        </tr>
                        <tr class="border-t-2 border-slate-300 font-semibold">
                            <td class="py-2">{{ t('billing.itemsTotal') }}</td>
                            <td v-for="(_, p) in parts" :key="p" class="px-1 py-2 text-center tabular-nums">{{ money(partSubtotal(p)) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-slate-500">{{ t('billing.splitShares') }}</p>
            <p v-if="message" class="error-text" role="alert">{{ message }}</p>
            <div class="flex justify-end gap-2">
                <button type="button" class="btn-secondary" @click="emit('close')">{{ t('common.cancel') }}</button>
                <button type="button" class="btn-primary" :disabled="busy || !valid" @click="submit">{{ t('billing.splitInto', { n: parts }) }}</button>
            </div>
        </div>
    </BaseModal>
</template>
