<script setup>
import { CircleCheck, Minus, Plus, RotateCcw, Search, Trash2 } from 'lucide-vue-next';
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
    stockLineIds: { type: Array, default: () => [] }, // sent lines that took counted stock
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
    <section class="overflow-hidden rounded-(--radius-panel) border-2 border-violet-300 bg-white" aria-labelledby="amend-title">
        <div class="flex flex-wrap items-start gap-3 bg-violet-50 px-4 py-3 sm:px-5">
            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-violet-600 text-white"><RotateCcw class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0">
                <h2 id="amend-title" class="text-lg font-semibold text-violet-950">{{ t('amendments.title') }}</h2>
                <p class="text-sm text-violet-900">{{ t('amendments.reason') }}: {{ amendment.reason }}</p>
            </div>
        </div>

        <div class="space-y-4 p-4 sm:p-5">
            <dl class="grid grid-cols-2 gap-2 text-sm lg:grid-cols-4">
                <div class="rounded-xl border border-line px-3 py-2.5"><dt class="text-stone-600">{{ t('amendments.originalTotal') }}</dt><dd class="num mt-0.5 font-semibold">{{ money(amendment.original_total) }}</dd></div>
                <div class="rounded-xl border border-line px-3 py-2.5"><dt class="text-stone-600">{{ t('amendments.newTotal') }}</dt><dd class="num mt-0.5 font-semibold">{{ money(bill.total) }}</dd></div>
                <div class="rounded-xl border border-line px-3 py-2.5"><dt class="text-stone-600">{{ t('amendments.paid') }}</dt><dd class="num mt-0.5 font-semibold">{{ money(bill.net_paid) }}</dd></div>
                <div class="rounded-xl px-3 py-2.5 font-semibold" :class="difference === 0 ? 'bg-emerald-50 text-emerald-900 ring-1 ring-emerald-200' : 'bg-amber-50 text-amber-950 ring-1 ring-amber-300'">
                    <dt class="font-medium">{{ difference > 0 ? t('amendments.toCollect') : difference < 0 ? t('amendments.toRefund') : t('amendments.balanced') }}</dt>
                    <dd class="num mt-0.5 text-lg">{{ money(Math.abs(difference)) }}</dd>
                </div>
            </dl>

            <div>
                <h3 class="eyebrow mb-2">{{ t('amendments.items') }}</h3>
                <ul class="divide-y divide-line/70 rounded-xl border border-line text-[0.9375rem]">
                    <li v-for="l in bill.lines" :key="l.id" class="flex items-center justify-between gap-3 px-3 py-2">
                        <span><span class="num font-semibold">{{ l.qty }}</span> × {{ l.item_name }}</span>
                        <span class="flex items-center gap-2">
                            <span class="num">{{ money(l.line_total) }}</span>
                            <button type="button" class="btn-danger-soft btn-sm min-h-9" :disabled="busy" @click="removing = { id: l.order_item_id, item_name: l.item_name, active_qty: l.qty, unit_price: l.unit_price, has_stock: stockLineIds.includes(l.order_item_id) }"><Trash2 class="size-3.5" aria-hidden="true" />{{ t('amendments.remove') }}</button>
                        </span>
                    </li>
                </ul>
            </div>

            <p class="text-sm text-violet-900">{{ difference > 0 ? t('amendments.collectHint') : difference < 0 ? t('amendments.refundHint') : t('amendments.finishHint') }}</p>
            <p v-if="message && !removing && !adding" class="alert-bad text-sm" role="alert">{{ message }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="btn-secondary" :disabled="busy" @click="openAdd"><Plus class="size-4" aria-hidden="true" />{{ t('amendments.addItem') }}</button>
                <button type="button" class="btn-brand ml-auto" :disabled="busy || difference !== 0 || bill.pending_total > 0" @click="emit('finish')"><CircleCheck class="size-5" aria-hidden="true" />{{ t('amendments.finish') }}</button>
            </div>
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
            <div class="space-y-4">
                <div class="relative">
                    <label for="asearch" class="sr-only">{{ t('common.search') }}</label>
                    <Search class="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-stone-400" aria-hidden="true" />
                    <input id="asearch" v-model="search" type="search" class="field pl-10" :placeholder="t('menu.searchPlaceholder')">
                </div>
                <ul class="grid max-h-64 gap-2 overflow-y-auto sm:grid-cols-2">
                    <li v-for="i in items" :key="i.id">
                        <button type="button" class="flex min-h-12 w-full items-center justify-between gap-2 rounded-xl border px-3 text-left transition" :class="picked?.id === i.id ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 bg-white hover:border-stone-400'" @click="picked = i">
                            <span>{{ i.name }}</span><span class="num text-sm">{{ money(i.price) }}</span>
                        </button>
                    </li>
                </ul>
                <div v-if="picked" class="flex items-center gap-3">
                    <div class="flex items-center rounded-xl border border-stone-300 bg-white">
                        <button type="button" class="grid size-11 place-items-center rounded-l-xl disabled:opacity-35" :disabled="addQty <= 1" :aria-label="t('voids.less')" @click="addQty--"><Minus class="size-4" aria-hidden="true" /></button>
                        <span class="num w-10 text-center text-lg font-semibold">{{ addQty }}</span>
                        <button type="button" class="grid size-11 place-items-center rounded-r-xl" :aria-label="t('voids.more')" @click="addQty++"><Plus class="size-4" aria-hidden="true" /></button>
                    </div>
                    <span class="num ml-auto text-lg font-semibold">{{ money(addQty * picked.price) }}</span>
                </div>
                <p v-if="picked" class="alert-warn text-sm">{{ t('amendments.addConsequence', { qty: addQty, name: picked.name }) }}</p>
                <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
            </div>
            <template #footer>
                <button type="button" class="btn-secondary" @click="adding = false">{{ t('common.cancel') }}</button>
                <button type="button" class="btn-primary" :disabled="busy || !picked" @click="confirmAdd">{{ t('amendments.addConfirm') }}</button>
            </template>
        </BaseModal>
    </section>
</template>
