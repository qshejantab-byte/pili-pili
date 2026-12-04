<script setup>
import { BookOpenCheck, ChartColumn, History, Package, Plus } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import PageHeader from '../components/ui/PageHeader.vue';
import RecipesPanel from '../components/stock/RecipesPanel.vue';
import StockHistory from '../components/stock/StockHistory.vue';
import StockItemDialog from '../components/stock/StockItemDialog.vue';
import StockLevels from '../components/stock/StockLevels.vue';
import StockReport from '../components/stock/StockReport.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { useAuthStore } from '../stores/auth';

/**
 * Stock (phase 8, docs/STOCK.md): levels with receive / adjust / waste / count, the movement history, recipes
 * and the stock report. Each tab and action appears only with its permission; the server checks them all.
 */
const { t } = useI18n();
const auth = useAuthStore();
const { message, run } = useForm();
const items = ref([]);
const units = ref({});
const loaded = ref(false);
const editing = ref(null); // a stock item, or {} for a new one

const tabs = computed(() => [
    { key: 'levels', icon: Package, show: true },
    { key: 'movements', icon: History, show: auth.can('stock.view', 'reports.stock') },
    { key: 'recipes', icon: BookOpenCheck, show: auth.can('stock.recipes', 'stock.view') },
    { key: 'report', icon: ChartColumn, show: auth.can('reports.stock') },
].filter((x) => x.show));
const route = useRoute();
const tab = ref(tabs.value.some((x) => x.key === route?.query.tab) ? route.query.tab : 'levels');

async function load() {
    const data = await api.get('/stock');
    items.value = data.items;
    units.value = data.units;
    loaded.value = true;
}
onMounted(() => run(load));

/** An item changed (saved, received, counted…): replace it in the list. */
function updated(item) {
    const i = items.value.findIndex((x) => x.id === item.id);
    if (i >= 0) items.value.splice(i, 1, item);
    else items.value = [...items.value, item].sort((a, b) => a.name.localeCompare(b.name));
}
</script>

<template>
    <section>
        <PageHeader :title="t('stock.title')" :subtitle="t('stock.intro')">
            <template v-if="tab === 'levels' && auth.can('stock.manage')" #actions>
                <button type="button" class="btn-brand w-full sm:w-auto" data-test="new-stock-item" @click="editing = {}"><Plus class="size-5" aria-hidden="true" />{{ t('stock.newItem') }}</button>
            </template>
        </PageHeader>
        <p v-if="message" class="alert-bad mb-4" role="alert">{{ message }}</p>

        <div v-if="tabs.length > 1" role="tablist" class="mb-5 flex gap-1 overflow-x-auto border-b border-stone-200 [scrollbar-width:none]">
            <button
                v-for="x in tabs" :key="x.key" type="button" role="tab" :aria-selected="tab === x.key" :data-test="`tab-${x.key}`"
                class="-mb-px flex min-h-11 shrink-0 items-center gap-2 border-b-2 px-3 text-[0.9375rem] font-semibold whitespace-nowrap transition"
                :class="tab === x.key ? 'border-brand-600 text-stone-900' : 'border-transparent text-stone-500 hover:text-stone-800'" @click="tab = x.key"
            >
                <component :is="x.icon" class="size-4" aria-hidden="true" />{{ t(`stock.tabs.${x.key}`) }}
            </button>
        </div>

        <template v-if="loaded">
            <StockLevels v-if="tab === 'levels'" :items="items" :units="units" @edit="editing = $event" @updated="updated" />
            <StockHistory v-else-if="tab === 'movements'" :items="items" />
            <RecipesPanel v-else-if="tab === 'recipes'" :stock="items" :units="units" />
            <StockReport v-else-if="tab === 'report'" />
        </template>

        <StockItemDialog v-if="editing" :item="editing" :units="units" @close="editing = null" @saved="updated($event); editing = null" />
    </section>
</template>
