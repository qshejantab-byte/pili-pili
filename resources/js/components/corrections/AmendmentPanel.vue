<script setup>
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import VoidDialog from './VoidDialog.vue';
import { api } from '../../api';
import { formatMoney } from '../../money';

/**
 * Tools while a paid bill is being corrected: remove units, add a forgotten item, then finish once
 * the new total equals what has been paid. Collecting or giving back the difference is done on the bill below.
 */
const props = defineProps({
    amendment: { type: Object, required: true },
    bill: { type: Object, required: true }, // the current (open) version
    reasons: { type: Array, required: true },
    currency: { type: String, default: 'RWF' },
    busy: { type: Boolean, default: false },
    errors: { type: Object, default: () => ({}) },
    message: { type: String, default: null },
});
const emit = defineEmits(['remove', 'add', 'finish']);
const { t, locale } = useI18n();

const removing = ref(null);
const adding = ref(false);
const menu = ref([]);
const search = ref('');
const picked = ref(null);
const addQty = ref(1);

const money = (n) => formatMoney(n, props.currency, locale.value);
const difference = computed(() => props.bill.total - props.bill.net_paid);
const items = computed(() => {
    const q = search.value.trim().toLowerCase();
    const all = menu.value.flatMap((m) => m.categories.flatMap((c) => c.items));
    return (q ? all.filter((i) => i.name.toLowerCase().includes(q)) : all).slice(0, 30);
});

async function openAdd() {
    adding.value = true;
    picked.value = null;
    addQty.value = 1;
    if (!menu.value.length) menu.value = (await api.get('/pos/menu')).data;
}

function confirmAdd() {
    emit('add', { item_id: picked.value.id, qty: addQty.value }, () => { adding.value = false; });
}
</script>

<template>
    <section class="space-y-3 rounded-xl bg-violet-50 p-4 ring-2 ring-violet-300" aria-labelledby="amend-title">
        <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
                <h2 id="amend-title" class="text-lg font-bold text-violet-950">{{ t('amendments.title') }}</h2>
                <p class="text-sm text-violet-900">{{ t('amendments.reason') }}: {{ amendment.reason }}</p>
            </div>
        </div>

        <dl class="grid gap-2 text-sm sm:grid-cols-4">
            <div class="rounded-lg bg-white p-2"><dt class="text-slate-600">{{ t('amendments.originalTotal') }}</dt><dd class="font-semibold tabular-nums">{{ money(amendment.original_total) }}</dd></div>
            <div class="rounded-lg bg-white p-2"><dt class="text-slate-600">{{ t('amendments.newTotal') }}</dt><dd class="font-semibold tabular-nums">{{ money(bill.total) }}</dd></div>
            <div class="rounded-lg bg-white p-2"><dt class="text-slate-600">{{ t('amendments.paid') }}</dt><dd class="font-semibold tabular-nums">{{ money(bill.net_paid) }}</dd></div>
            <div class="rounded-lg p-2 font-bold" :class="difference === 0 ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-950'">
                <dt class="font-normal">{{ difference > 0 ? t('amendments.toCollect') : difference < 0 ? t('amendments.toRefund') : t('amendments.balanced') }}</dt>
                <dd class="tabular-nums">{{ money(Math.abs(difference)) }}</dd>
            </div>
        </dl>

        <div class="space-y-1">
            <h3 class="text-sm font-semibold">{{ t('amendments.items') }}</h3>
            <ul class="divide-y divide-violet-100 rounded-lg bg-white text-sm">
                <li v-for="l in bill.lines" :key="l.id" class="flex items-center justify-between gap-2 px-3 py-2">
                    <span>{{ l.qty }} × {{ l.item_name }}</span>
                    <span class="flex items-center gap-2">
                        <span class="tabular-nums">{{ money(l.line_total) }}</span>
                        <button type="button" class="btn-secondary min-h-10 px-2 text-xs text-red-700" :disabled="busy" @click="removing = { id: l.order_item_id, item_name: l.item_name, active_qty: l.qty, unit_price: l.unit_price }">{{ t('amendments.remove') }}</button>
                    </span>
                </li>
            </ul>
        </div>

        <p class="text-sm text-violet-900">{{ difference > 0 ? t('amendments.collectHint') : difference < 0 ? t('amendments.refundHint') : t('amendments.finishHint') }}</p>
        <p v-if="message && !removing && !adding" class="error-text" role="alert">{{ message }}</p>
        <div class="flex flex-wrap gap-2">
            <button type="button" class="btn-secondary" :disabled="busy" @click="openAdd">+ {{ t('amendments.addItem') }}</button>
            <button type="button" class="btn-primary ml-auto" :disabled="busy || difference !== 0 || bill.pending_total > 0" @click="emit('finish')">{{ t('amendments.finish') }}</button>
        </div>

        <VoidDialog
            v-if="removing"
            :line="removing"
            :reasons="reasons"
            :currency="currency"
            :busy="busy"
            :errors="errors"
            :message="message"
            amendment
            @close="removing = null"
            @confirm="(body) => emit('remove', removing.id, body, () => { removing = null; })"
        />

        <BaseModal v-if="adding" :title="t('amendments.addItem')" @close="adding = false">
            <div class="space-y-3">
                <label for="asearch" class="sr-only">{{ t('common.search') }}</label>
                <input id="asearch" v-model="search" type="search" class="field" :placeholder="t('menu.searchPlaceholder')">
                <ul class="grid max-h-64 gap-2 overflow-y-auto sm:grid-cols-2">
                    <li v-for="i in items" :key="i.id">
                        <button type="button" class="flex min-h-12 w-full items-center justify-between gap-2 rounded-lg px-3 text-left ring-1" :class="picked?.id === i.id ? 'bg-sky-700 text-white ring-sky-700' : 'bg-white ring-slate-300'" @click="picked = i">
                            <span>{{ i.name }}</span><span class="text-sm tabular-nums">{{ money(i.price) }}</span>
                        </button>
                    </li>
                </ul>
                <div v-if="picked" class="flex items-center gap-3">
                    <button type="button" class="btn-secondary min-h-12 w-12 px-0 text-xl" :disabled="addQty <= 1" @click="addQty--">−</button>
                    <span class="w-10 text-center text-xl font-bold tabular-nums">{{ addQty }}</span>
                    <button type="button" class="btn-secondary min-h-12 w-12 px-0 text-xl" @click="addQty++">+</button>
                    <span class="ml-auto font-semibold tabular-nums">{{ money(addQty * picked.price) }}</span>
                </div>
                <p v-if="picked" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-950">{{ t('amendments.addConsequence', { qty: addQty, name: picked.name }) }}</p>
                <p v-if="message" class="error-text" role="alert">{{ message }}</p>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="adding = false">{{ t('common.cancel') }}</button>
                    <button type="button" class="btn-primary" :disabled="busy || !picked" @click="confirmAdd">{{ t('amendments.addConfirm') }}</button>
                </div>
            </div>
        </BaseModal>
    </section>
</template>
