<script setup>
import { ChartColumn, History, Package } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import PageHeader from '../components/ui/PageHeader.vue';
import StockHistory from '../components/stock/StockHistory.vue';
import StockLevels from '../components/stock/StockLevels.vue';
import StockReport from '../components/stock/StockReport.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { useAuthStore } from '../stores/auth';

/**
 * Stock (docs/STOCK.md): levels with receive / adjust / waste / count, the movement history and the stock report.
 * What is counted is set on each item in Products ("Count the stock of this item"). Each tab and action appears only with its permission; the server checks them all.
 */
const { t } = useI18n();
const auth = useAuthStore();
const { message, run } = useForm();
const items = ref([]);
const units = ref({});
const loaded = ref(false);

const tabs = computed(() => [
    { key: 'levels', icon: Package, show: true },
    { key: 'movements', icon: History, show: auth.can('stock.view', 'reports.stock') },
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
        <PageHeader :title="t('stock.title')" :subtitle="t('stock.intro')" />
        <p v-if="message" class="alert-bad mb-4" role="alert">{{ message }}</p>

        <div v-if="tabs.length > 1" role="tablist" class="mb-5 flex gap-1 overflow-x-auto border-b border-line [scrollbar-width:none]">
            <button
                v-for="x in tabs" :key="x.key" type="button" role="tab" :aria-selected="tab === x.key" :data-test="`tab-${x.key}`"
                class="-mb-px flex min-h-11 shrink-0 items-center gap-2 border-b-2 px-3 text-[0.9375rem] font-semibold whitespace-nowrap transition"
                :class="tab === x.key ? 'border-brand-600 text-stone-900' : 'border-transparent text-stone-600 hover:text-stone-900'" @click="tab = x.key"
            >
                <component :is="x.icon" class="size-4" aria-hidden="true" />{{ t(`stock.tabs.${x.key}`) }}
            </button>
        </div>

        <template v-if="loaded">
            <StockLevels v-if="tab === 'levels'" :items="items" :units="units" @updated="updated" />
            <StockHistory v-else-if="tab === 'movements'" :items="items" />
            <StockReport v-else-if="tab === 'report'" />
        </template>

    </section>
</template>
