<script setup>
import { Package, Pencil, Search } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import EmptyState from '../ui/EmptyState.vue';
import StockMoveDialog from './StockMoveDialog.vue';
import { useAuthStore } from '../../stores/auth';

/** The stock levels: status first (low, out, not counted), with the actions each person may take. */
const props = defineProps({ items: { type: Array, required: true }, units: { type: Object, required: true } });
const emit = defineEmits(['edit', 'updated']);
const { t, locale } = useI18n();
const auth = useAuthStore();
const query = ref('');
const filter = ref('all');
const moving = ref(null); // { item, type }

const STATUS_BADGE = { ok: 'badge-ok', low: 'badge-warn', out: 'badge-bad', unknown: 'badge-neutral' };
const attention = computed(() => props.items.filter((i) => i.active && ['low', 'out'].includes(i.status)).length);
const shown = computed(() => {
    const q = query.value.trim().toLowerCase();
    return props.items
        .filter((i) => !q || i.name.toLowerCase().includes(q))
        .filter((i) => filter.value === 'all' || (filter.value === 'attention' ? ['low', 'out'].includes(i.status) : i.status === 'unknown'));
});

/** The actions one person may take on one item (the server checks again). */
function actions(item) {
    if (!item.active) return [];
    return [
        auth.can('stock.receive') && 'receive',
        auth.can('stock.count') && (item.status === 'unknown' ? 'opening' : 'count'),
        auth.can('stock.adjust') && 'waste',
        auth.can('stock.adjust') && 'adjust',
    ].filter(Boolean);
}

const unit = (u) => t(`stock.units.${u}`);
const time = (iso) => (iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' }) : t('stock.never'));
const negative = (item) => item.status !== 'unknown' && item.balance.startsWith('-');

function moved(item) {
    emit('updated', item);
    moving.value = null;
}
</script>

<template>
    <div class="space-y-4">
        <p v-if="attention" class="alert-warn" role="status" data-test="stock-attention">{{ t('stock.attention', attention) }}</p>

        <div class="flex flex-wrap items-center gap-2">
            <label class="relative min-w-0 flex-1 basis-56">
                <span class="sr-only">{{ t('stock.search') }}</span>
                <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-stone-400" aria-hidden="true" />
                <input v-model="query" type="search" class="field pl-9" :placeholder="t('stock.search')">
            </label>
            <div class="scroll-row flex gap-2">
                <button v-for="f in ['all', 'attention', 'unknown']" :key="f" type="button" class="chip" :aria-pressed="filter === f" @click="filter = f">{{ t(`stock.filters.${f}`) }}</button>
            </div>
        </div>

        <EmptyState v-if="!items.length" :icon="Package" :title="t('stock.empty')" :text="t('stock.emptyText')" />
        <p v-else-if="!shown.length" class="text-sm text-stone-600">{{ t('stock.noMatch') }}</p>

        <ul class="grid gap-3 lg:grid-cols-2">
            <li v-for="item in shown" :key="item.id" class="panel p-4" :class="{ 'opacity-60': !item.active }" :data-test="`stock-${item.name}`">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="truncate font-semibold">{{ item.name }}</p>
                        <p class="text-xs text-stone-500">{{ t('stock.lastMovement') }}: {{ time(item.last_movement_at) }}</p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1">
                        <span :class="STATUS_BADGE[item.status]">{{ item.active ? t(`stock.status.${item.status}`) : t('common.inactive') }}</span>
                        <button v-if="auth.can('stock.manage')" type="button" class="btn-ghost btn-icon size-10" :aria-label="`${t('common.edit')} ${item.name}`" @click="emit('edit', item)">
                            <Pencil class="size-4" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <p class="mt-2 flex flex-wrap items-baseline gap-x-3">
                    <span v-if="item.status === 'unknown'" class="text-lg font-semibold text-stone-500">—</span>
                    <span v-else class="num text-2xl font-semibold" :class="{ 'text-red-700': item.status === 'out', 'text-amber-800': item.status === 'low' }" data-test="level">{{ item.balance }} {{ unit(item.unit) }}</span>
                    <span v-if="item.min_level !== null" class="text-sm text-stone-500">{{ t('stock.minLevel') }} {{ item.min_level }} {{ unit(item.unit) }}</span>
                </p>
                <p v-if="item.status === 'unknown'" class="mt-1 text-sm text-stone-600">{{ t('stock.unknownHint') }}</p>
                <p v-else-if="negative(item)" class="mt-1 text-sm text-red-700">{{ t('stock.negativeHint') }}</p>

                <div v-if="actions(item).length" class="mt-3 flex flex-wrap gap-2">
                    <button
                        v-for="a in actions(item)" :key="a" type="button" class="btn-sm" :class="a === 'receive' || a === 'opening' ? 'btn-primary' : 'btn-secondary'"
                        :data-test="`${a}-${item.name}`" @click="moving = { item, type: a }"
                    >
                        {{ t(`stock.actions.${a}`) }}
                    </button>
                </div>
            </li>
        </ul>

        <StockMoveDialog v-if="moving" :item="moving.item" :type="moving.type" :units="units" @close="moving = null" @saved="moved" />
    </div>
</template>
