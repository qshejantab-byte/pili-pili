<script setup>
import { Plus, Search, Trash2 } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../BaseModal.vue';
import { api } from '../../api';
import { toast } from '../../composables/feedback';
import { useForm } from '../../composables/useForm';
import { useAuthStore } from '../../stores/auth';

/**
 * Recipes: what one sold unit of a menu item uses. Saving creates a new version; the server keeps the old ones,
 * so earlier sends still show what they used. With stock.view only, recipes can be read but not changed.
 */
const props = defineProps({ stock: { type: Array, required: true }, units: { type: Object, required: true } });
const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const items = ref([]);
const query = ref('');
const editing = ref(null); // { item, lines: [{ stock_item_id, quantity, unit }] }
const versions = ref(null);
const canEdit = computed(() => auth.can('stock.recipes'));
const stockById = computed(() => Object.fromEntries(props.stock.map((s) => [s.id, s])));
const usable = computed(() => props.stock.filter((s) => s.active));

async function load() {
    items.value = (await api.get('/recipes')).items;
}
onMounted(() => run(load));

const shown = computed(() => {
    const q = query.value.trim().toLowerCase();
    return items.value.filter((i) => !q || i.name.toLowerCase().includes(q) || (i.category ?? '').toLowerCase().includes(q));
});
const summary = (recipe) => recipe.lines.map((l) => `${l.name} ${l.quantity} ${t(`stock.units.${l.unit}`)}`).join(', ');
const time = (iso) => new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' });

async function open(item) {
    editing.value = { item, lines: (item.recipe?.lines ?? []).map((l) => ({ stock_item_id: l.stock_item_id, quantity: l.quantity, unit: l.unit })) };
    versions.value = null;
    const data = await run(() => api.get(`/recipes/${item.id}/versions`));
    if (data) versions.value = data.versions.filter((v) => v.id !== data.current_id);
}

function addLine() {
    editing.value.lines.push({ stock_item_id: '', quantity: '', unit: '' });
}

/** Choosing a stock item suggests its counting unit (g for kg items is common, so any unit of the kind is allowed). */
function chose(line) {
    const s = stockById.value[line.stock_item_id];
    if (s && !s.units.includes(line.unit)) line.unit = s.unit;
}

async function save() {
    const { item, lines } = editing.value;
    const before = item.recipe?.version ?? null;
    const done = await run(() => api.put(`/recipes/${item.id}`, { lines: lines.map((l) => ({ ...l, stock_item_id: Number(l.stock_item_id) })) }));
    if (!done) return;
    if (!done.recipe) toast(t('stock.recipes.removed'));
    else toast(done.recipe.version === before ? t('stock.recipes.unchanged') : t('stock.recipes.saved', { version: done.recipe.version }));
    editing.value = null;
    await run(load);
}
</script>

<template>
    <div class="space-y-4">
        <p class="text-sm text-stone-600">{{ t('stock.recipes.intro') }}</p>
        <p v-if="message && !editing" class="alert-bad" role="alert">{{ message }}</p>
        <label class="relative block">
            <span class="sr-only">{{ t('stock.recipes.search') }}</span>
            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-stone-400" aria-hidden="true" />
            <input v-model="query" type="search" class="field pl-9" :placeholder="t('stock.recipes.search')">
        </label>

        <ul class="panel divide-y divide-stone-100">
            <li v-for="i in shown" :key="i.id">
                <button type="button" class="flex w-full flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 py-3 text-left hover:bg-stone-50" :data-test="`recipe-${i.name}`" @click="open(i)">
                    <span class="min-w-0">
                        <span class="font-medium">{{ i.name }}</span> <span class="text-sm text-stone-500">{{ i.category }}</span>
                        <span class="block text-sm" :class="i.recipe ? 'text-stone-700' : 'text-stone-500'">{{ i.recipe ? t('stock.recipes.uses', { list: summary(i.recipe) }) : t('stock.recipes.none') }}</span>
                    </span>
                    <span v-if="i.recipe" class="badge-neutral">{{ t('stock.recipes.version', { n: i.recipe.version }) }}</span>
                </button>
            </li>
        </ul>

        <BaseModal v-if="editing" :title="t('stock.recipes.editTitle', { name: editing.item.name })" size="lg" @close="editing = null">
            <form id="recipe-form" class="space-y-4" novalidate @submit.prevent="save">
                <p v-if="message" class="alert-bad" role="alert">{{ message }}</p>
                <p class="hint">{{ t('stock.recipes.directHint') }}</p>
                <p v-if="!usable.length" class="alert-info">{{ t('stock.recipes.noStock') }}</p>

                <div v-for="(line, n) in editing.lines" :key="n" class="grid grid-cols-[1fr_1fr_auto] items-end gap-2 sm:grid-cols-[1fr_6rem_6.5rem_auto]" :data-test="`recipe-line-${n}`">
                    <div class="col-span-full min-w-0 sm:col-span-1">
                        <label :for="`rl-item-${n}`" class="label">{{ t('stock.recipes.ingredient') }}</label>
                        <select :id="`rl-item-${n}`" v-model="line.stock_item_id" class="field" :disabled="!canEdit" @change="chose(line)">
                            <option value="" disabled>{{ t('stock.recipes.choose') }}</option>
                            <option v-for="s in usable" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select>
                        <p v-if="errors[`lines.${n}.stock_item_id`]" class="error-text">{{ errors[`lines.${n}.stock_item_id`] }}</p>
                    </div>
                    <div>
                        <label :for="`rl-qty-${n}`" class="label">{{ t('stock.recipes.quantity') }}</label>
                        <input :id="`rl-qty-${n}`" v-model.trim="line.quantity" class="field num" inputmode="decimal" autocomplete="off" :disabled="!canEdit">
                    </div>
                    <div>
                        <label :for="`rl-unit-${n}`" class="label">{{ t('stock.recipes.unit') }}</label>
                        <select :id="`rl-unit-${n}`" v-model="line.unit" class="field" :disabled="!canEdit || !line.stock_item_id">
                            <option v-for="u in stockById[line.stock_item_id]?.units ?? []" :key="u" :value="u">{{ t(`stock.units.${u}`) }}</option>
                        </select>
                    </div>
                    <button v-if="canEdit" type="button" class="btn-ghost btn-icon size-11" :aria-label="t('stock.recipes.removeLine', { name: stockById[line.stock_item_id]?.name ?? '' })" @click="editing.lines.splice(n, 1)">
                        <Trash2 class="size-4" aria-hidden="true" />
                    </button>
                    <p v-if="errors[`lines.${n}.quantity`] || errors[`lines.${n}.unit`]" class="error-text col-span-full">{{ errors[`lines.${n}.quantity`] || errors[`lines.${n}.unit`] }}</p>
                </div>
                <button v-if="canEdit && usable.length" type="button" class="btn-secondary btn-sm" data-test="recipe-add-line" @click="addLine"><Plus class="size-4" aria-hidden="true" />{{ t('stock.recipes.addLine') }}</button>

                <div v-if="versions?.length" class="border-t border-stone-200 pt-3">
                    <h3 class="section-title mb-2 text-sm">{{ t('stock.recipes.history') }}</h3>
                    <ul class="space-y-1 text-sm text-stone-600">
                        <li v-for="v in versions" :key="v.id">
                            <span class="font-medium text-stone-800">{{ t('stock.recipes.version', { n: v.version }) }}</span> · {{ t('stock.recipes.by', { name: v.author ?? '—', time: time(v.created_at) }) }} · {{ summary(v) }}
                        </li>
                    </ul>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="editing = null">{{ canEdit ? t('common.cancel') : t('common.close') }}</button>
                <button v-if="canEdit" type="submit" form="recipe-form" class="btn-primary" :disabled="busy" data-test="recipe-save">{{ t('common.save') }}</button>
            </template>
        </BaseModal>
    </div>
</template>
