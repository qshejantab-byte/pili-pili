<script setup>
import { History } from 'lucide-vue-next';
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import EmptyState from '../ui/EmptyState.vue';
import { api } from '../../api';
import { useForm } from '../../composables/useForm';

/** The stock ledger, newest first, by business date, stock item and type. Nothing here can be edited. */
const props = defineProps({ items: { type: Array, required: true } });
const { t, locale } = useI18n();
const { busy, message, run } = useForm();
const TYPES = ['sale', 'void_return', 'waste', 'receive', 'adjust', 'count', 'opening'];
const filters = ref({ from: '', to: '', stock_item_id: '', type: '' });
const rows = ref([]);
const page = ref(1);
const lastPage = ref(1);

async function load(more = false) {
    page.value = more ? page.value + 1 : 1;
    const params = new URLSearchParams(Object.entries({ ...filters.value, page: page.value }).filter(([, v]) => v !== ''));
    const data = await run(() => api.get(`/stock/movements?${params}`));
    if (data) {
        rows.value = more ? [...rows.value, ...data.data] : data.data;
        lastPage.value = data.last_page;
    }
}
onMounted(() => load());
watch(filters, () => load(), { deep: true });

const time = (iso) => new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' });
const signed = (q) => (q.startsWith('-') ? q : `+${q}`);
const unit = (u) => t(`stock.units.${u}`);
const TONE = { sale: 'text-stone-800', void_return: 'text-emerald-700', receive: 'text-emerald-700', waste: 'text-red-700' };
</script>

<template>
    <div class="space-y-4">
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <div>
                <label for="h-from" class="label">{{ t('stock.history.from') }}</label>
                <input id="h-from" v-model="filters.from" type="date" class="field">
            </div>
            <div>
                <label for="h-to" class="label">{{ t('stock.history.to') }}</label>
                <input id="h-to" v-model="filters.to" type="date" class="field">
            </div>
            <div>
                <label for="h-item" class="label">{{ t('stock.history.item') }}</label>
                <select id="h-item" v-model="filters.stock_item_id" class="field" data-test="history-item">
                    <option value="">{{ t('stock.history.anyItem') }}</option>
                    <option v-for="i in props.items" :key="i.id" :value="i.id">{{ i.name }}</option>
                </select>
            </div>
            <div>
                <label for="h-type" class="label">{{ t('stock.history.type') }}</label>
                <select id="h-type" v-model="filters.type" class="field">
                    <option value="">{{ t('stock.history.anyType') }}</option>
                    <option v-for="x in TYPES" :key="x" :value="x">{{ t(`stock.types.${x}`) }}</option>
                </select>
            </div>
        </div>
        <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>
        <EmptyState v-if="!busy && !rows.length" :icon="History" :title="t('stock.history.empty')" />

        <ul v-if="rows.length" class="panel divide-y divide-stone-100" data-test="history">
            <li v-for="m in rows" :key="m.id" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 px-4 py-3">
                <div class="min-w-0 flex-1 basis-60">
                    <p class="font-medium">{{ m.stock_item }} · <span class="text-stone-600">{{ t(`stock.types.${m.type}`) }}</span></p>
                    <p class="text-sm text-stone-600">
                        {{ time(m.occurred_at) }} · {{ t('stock.history.by', { name: m.user ?? '—' }) }}<template v-if="m.order_id"> · {{ t('stock.history.order', { id: m.order_id }) }}</template>
                    </p>
                    <p v-if="m.reason" class="text-sm text-stone-700">{{ m.reason }}</p>
                    <p v-if="m.reference || m.entered" class="text-xs text-stone-500">
                        <template v-if="m.entered">{{ t('stock.history.entered', { text: m.entered }) }}</template><template v-if="m.reference"> · {{ m.reference }}</template>
                    </p>
                    <p v-if="m.counted_in_id" class="text-xs text-amber-800">{{ t('stock.history.countedIn') }}</p>
                    <p v-else-if="m.balance_change === '0' && m.type === 'waste' && m.void_id" class="text-xs text-stone-500">{{ t('stock.history.noEffect') }}</p>
                </div>
                <div class="text-right">
                    <p class="num font-semibold" :class="TONE[m.type]">{{ signed(m.quantity) }} {{ unit(m.unit) }}</p>
                    <p class="num text-xs text-stone-500">{{ t('stock.history.after', { qty: `${m.balance_after} ${unit(m.unit)}` }) }}</p>
                </div>
            </li>
        </ul>
        <button v-if="page < lastPage" type="button" class="btn-secondary w-full" :disabled="busy" @click="load(true)">{{ t('stock.history.loadMore') }}</button>
    </div>
</template>
