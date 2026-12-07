<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Package, Plus, Printer } from 'lucide-vue-next';
import { confirmAction } from '../composables/feedback';
import BaseModal from '../components/BaseModal.vue';
import ReorderButtons from '../components/ReorderButtons.vue';
import { api } from '../api';
import { moveInList } from '../composables/reorder';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

/**
 * Products (back office): Families, then the items of each family with their price, department and, for items
 * sold as they are (drinks, packaged products), their quantity in stock. Dishes have no stock.
 */
const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

// UI hints only: the server checks the same permissions.
const canMenu = computed(() => auth.can('menu.manage'));
const canPrice = computed(() => auth.can('prices.manage'));
const canStock = computed(() => auth.can('stock.manage'));
const canPrinters = computed(() => auth.can('printers.manage'));

// Counted one by one, weighed, or measured (the server's StockUnits).
const UNIT_GROUPS = {
    counted: ['bottle', 'can', 'glass', 'cup', 'shot', 'pcs', 'plate', 'portion', 'slice', 'pack', 'box', 'carton', 'crate', 'bag', 'sachet', 'jar', 'tin', 'tray', 'roll'],
    weighed: ['kg', 'g'],
    measured: ['l', 'ml'],
};
const STATUS_BADGE = { ok: 'badge-ok', low: 'badge-warn', out: 'badge-bad', unknown: 'badge-neutral' };

const tab = ref('items');
const families = ref([]);
const departments = ref([]);
const printers = ref([]);
const familyId = ref(null);
const search = ref('');
const loaded = ref(false);

const family = computed(() => families.value.find((f) => f.id === familyId.value) ?? null);
const departmentName = (id) => departments.value.find((d) => d.id === id)?.name ?? '—';
const money = (n) => formatMoney(n, auth.settings.currency || 'RWF', locale.value);
const unit = (u) => t(`stock.units.${u}`);

const searchResults = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return [];
    return families.value.flatMap((f) => f.items.filter((i) => i.name.toLowerCase().includes(q)).map((i) => ({ ...i, family: f.name })));
});

async function load() {
    const requests = [api.get('/menu'), api.get('/departments')];
    if (canMenu.value || canPrinters.value) requests.push(api.get('/printers'));
    const [tree, depts, prn] = await Promise.all(requests);
    // Families all live in one hidden menu; the list simply shows them all.
    families.value = tree.data.flatMap((m) => m.categories);
    departments.value = depts.data;
    printers.value = prn?.data ?? [];
    if (!family.value) familyId.value = families.value[0]?.id ?? null;
    loaded.value = true;
}
onMounted(() => run(load));

// ── Editors (one open at a time) ──
const editor = ref(null); // { kind: 'family'|'item'|'department', ...fields }

function openFamily(f = null) {
    editor.value = { kind: 'family', id: f?.id ?? null, name: f?.name ?? '', active: f?.active ?? true };
}
function openItem(i = null) {
    editor.value = {
        kind: 'item',
        id: i?.id ?? null,
        category_id: i?.category_id ?? familyId.value,
        // A new item goes to the same department as the family's other items (drinks → Bar, food → Kitchen).
        department_id: i?.department_id ?? family.value?.items[0]?.department_id ?? departments.value.find((d) => d.active)?.id ?? null,
        name: i?.name ?? '',
        base_price: i?.base_price ?? '',
        active: i?.active ?? true,
        track: Boolean(i?.stock),
        unit: i?.stock?.unit ?? 'bottle',
        per_sale: i?.stock?.per_sale ?? '1',
        quantity: '',
        min_level: i?.stock?.min_level ?? '',
        balance: i?.stock?.balance ?? '',
        // The quantity is typed once (new item, or never counted); after that it changes in Stock.
        canSetQuantity: !i?.stock || i.stock.status === 'unknown',
    };
}
function openDepartment(d = null) {
    editor.value = { kind: 'department', id: d?.id ?? null, name: d?.name ?? '', printer_id: d?.printer_id ?? null, active: d?.active ?? true };
}

const editorTitle = computed(() => {
    const e = editor.value;
    if (!e) return '';
    return e.id ? e.name : t(`menu.add.${e.kind}`);
});

const endpoints = { family: '/categories', item: '/items', department: '/departments' };

function payload(e) {
    if (e.kind === 'family') return { name: e.name, active: e.active };
    if (e.kind === 'item') {
        const body = {
            category_id: e.category_id, department_id: e.department_id, name: e.name,
            base_price: e.base_price === '' ? null : Number(e.base_price), active: e.active,
        };
        if (canStock.value) {
            body.stock = e.track
                ? { track: true, unit: e.unit, per_sale: String(e.per_sale || '1'), quantity: e.canSetQuantity ? String(e.quantity) : null, min_level: String(e.min_level ?? '') }
                : { track: false };
        }
        return body;
    }
    const body = { name: e.name, active: e.active };
    if (canPrinters.value) body.printer_id = e.printer_id;
    return body;
}

async function save() {
    const e = editor.value;
    const url = endpoints[e.kind];
    const saved = await run(() => (e.id ? api.patch(`${url}/${e.id}`, payload(e)) : api.post(url, payload(e))));
    if (!saved) return;
    editor.value = null;
    await run(load);
    if (e.kind === 'family') familyId.value = saved.id;
    if (e.kind === 'item') familyId.value = saved.category_id;
}

async function remove() {
    const e = editor.value;
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('common.confirmDelete'), confirm: t('common.confirm'), tone: 'danger' })) return;
    const done = await run(() => api.delete(`${endpoints[e.kind]}/${e.id}`).then(() => true));
    if (done) {
        editor.value = null;
        await run(load);
    }
}

const reorder = {
    family: (i, d) => moveInList(families.value, i, d, `/menus/${family.value.menu_id}/categories/order`, run),
    item: (i, d) => moveInList(family.value.items, i, d, `/categories/${familyId.value}/items/order`, run),
    department: (i, d) => moveInList(departments.value, i, d, '/departments/order', run),
};
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h1 class="page-title">{{ t('menu.title') }}</h1>
                <p class="text-stone-600">{{ t('menu.intro') }}</p>
            </div>
            <div class="segmented" role="group" :aria-label="t('menu.title')">
                <button v-for="name in ['items', 'departments']" :key="name" type="button" class="segment" :aria-pressed="tab === name" @click="tab = name">
                    {{ t(`menu.tabs.${name}`) }}
                </button>
            </div>
        </div>
        <p v-if="message && !editor" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!loaded && !message" class="text-stone-600">{{ t('app.loading') }}</p>

        <!-- ── Families and their items ── -->
        <template v-if="loaded && tab === 'items'">
            <p v-if="!departments.length" class="alert-warn">
                {{ t('menu.needDepartment') }}
                <button type="button" class="font-semibold underline" @click="tab = 'departments'">{{ t('menu.tabs.departments') }}</button>
            </p>

            <label for="msearch" class="sr-only">{{ t('common.search') }}</label>
            <input id="msearch" v-model="search" type="search" class="field" :placeholder="t('menu.searchPlaceholder')">

            <div v-if="search.trim()" class="card">
                <p v-if="!searchResults.length" class="text-stone-600">{{ t('menu.noResults') }}</p>
                <ul class="divide-y divide-line/70">
                    <li v-for="i in searchResults" :key="i.id">
                        <button type="button" class="flex min-h-12 w-full items-center justify-between gap-3 py-2 text-left" @click="openItem(i)">
                            <span>
                                <span class="font-medium" :class="!i.active && 'text-stone-400 line-through'">{{ i.name }}</span>
                                <span class="block text-sm text-stone-500">{{ i.family }}</span>
                            </span>
                            <span class="font-semibold num">{{ money(i.base_price) }}</span>
                        </button>
                    </li>
                </ul>
            </div>

            <div v-else class="grid grid-cols-1 gap-4 lg:grid-cols-[17rem_minmax(0,1fr)]">
                <!-- Families -->
                <div class="card min-w-0 space-y-2 self-start p-3 sm:p-4" data-test="families">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="section-title">{{ t('menu.families') }}</h2>
                        <button v-if="canMenu" type="button" class="btn-secondary btn-sm" data-test="add-family" @click="openFamily()">
                            <Plus class="size-4" aria-hidden="true" /> {{ t('menu.add.family') }}
                        </button>
                    </div>
                    <p v-if="!families.length" class="text-sm text-stone-600">{{ t('menu.noFamilies') }}</p>
                    <ul class="flex gap-2 overflow-x-auto lg:flex-col">
                        <li v-for="f in families" :key="f.id" class="shrink-0">
                            <button
                                type="button"
                                class="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg px-3 text-left font-medium"
                                :class="[f.id === familyId ? 'bg-stone-900 text-white' : 'bg-stone-100 hover:bg-stone-200', !f.active && 'opacity-60']"
                                :aria-pressed="f.id === familyId"
                                @click="familyId = f.id"
                            >
                                <span>{{ f.name }}</span>
                                <span class="text-sm opacity-75">{{ f.items.length }}</span>
                            </button>
                        </li>
                    </ul>
                    <div v-if="family && canMenu" class="flex flex-wrap gap-2 pt-1">
                        <button type="button" class="btn-secondary btn-sm" @click="openFamily(family)">{{ t('menu.editFamily') }}</button>
                        <ReorderButtons
                            :label="family.name"
                            :first="families[0]?.id === family.id"
                            :last="families.at(-1)?.id === family.id"
                            :disabled="busy"
                            @move="reorder.family(families.indexOf(family), $event)"
                        />
                    </div>
                </div>

                <!-- Items of the selected family -->
                <div v-if="family" class="card min-w-0 space-y-3" data-test="family-items">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="section-title text-lg">{{ family.name }}</h2>
                        <button v-if="canMenu && canPrice" type="button" class="btn-primary" data-test="add-item" :disabled="!departments.length" @click="openItem()">
                            <Plus class="size-4" aria-hidden="true" /> {{ t('menu.add.item') }}
                        </button>
                    </div>
                    <p v-if="canMenu && !canPrice" class="text-sm text-stone-600">{{ t('menu.addNeedsPrice') }}</p>
                    <p v-if="!family.items.length" class="text-stone-600">{{ t('menu.noItems') }}</p>
                    <ul class="divide-y divide-line/70">
                        <li v-for="(i, index) in family.items" :key="i.id" class="flex items-center gap-2 py-2">
                            <button type="button" class="flex min-h-12 min-w-0 flex-1 items-center justify-between gap-3 rounded-lg px-2 text-left hover:bg-surface-2" @click="openItem(i)">
                                <span class="min-w-0">
                                    <span class="block truncate font-medium" :class="!i.active && 'text-stone-400 line-through'">{{ i.name }}</span>
                                    <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-stone-500">
                                        <span>{{ departmentName(i.department_id) }}</span>
                                        <span v-if="!i.active">· {{ t('common.inactive') }}</span>
                                        <span v-if="i.stock" :class="STATUS_BADGE[i.stock.status]" data-test="item-stock">
                                            <Package class="size-3.5" aria-hidden="true" />
                                            {{ i.stock.status === 'unknown' ? t('stock.status.unknown') : `${i.stock.balance} ${unit(i.stock.unit)}` }}
                                        </span>
                                    </span>
                                </span>
                                <span class="shrink-0 font-semibold num">{{ money(i.base_price) }}</span>
                            </button>
                            <ReorderButtons
                                v-if="canMenu"
                                :label="i.name"
                                :first="index === 0"
                                :last="index === family.items.length - 1"
                                :disabled="busy"
                                @move="reorder.item(index, $event)"
                            />
                        </li>
                    </ul>
                </div>
            </div>
        </template>

        <!-- ── Departments ── -->
        <div v-if="loaded && tab === 'departments'" class="card space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-stone-600">{{ t('menu.departmentsIntro') }}</p>
                <button v-if="canMenu" type="button" class="btn-primary" @click="openDepartment()">
                    <Plus class="size-4" aria-hidden="true" /> {{ t('menu.add.department') }}
                </button>
            </div>
            <p v-if="!departments.length" class="text-stone-600">{{ t('menu.noDepartments') }}</p>
            <ul class="divide-y divide-line/70">
                <li v-for="(d, index) in departments" :key="d.id" class="flex items-center gap-2 py-2">
                    <button type="button" class="flex min-h-12 min-w-0 flex-1 items-center justify-between gap-3 rounded-lg px-2 text-left hover:bg-surface-2" :disabled="!canMenu && !canPrinters" @click="openDepartment(d)">
                        <span>
                            <span class="block font-medium" :class="!d.active && 'text-stone-400 line-through'">{{ d.name }}</span>
                            <span class="block text-sm text-stone-500">{{ t('menu.itemsCount', d.items_count) }}</span>
                        </span>
                        <span class="inline-flex items-center gap-1.5 text-sm" :class="d.printer ? 'text-stone-700' : 'font-semibold text-amber-800'">
                            <Printer class="size-4" aria-hidden="true" /> {{ d.printer?.name ?? t('menu.noPrinter') }}
                        </span>
                    </button>
                    <ReorderButtons
                        v-if="canMenu"
                        :label="d.name"
                        :first="index === 0"
                        :last="index === departments.length - 1"
                        :disabled="busy"
                        @move="reorder.department(index, $event)"
                    />
                </li>
            </ul>
        </div>

        <!-- ── Editor ── -->
        <BaseModal v-if="editor" :title="editorTitle" @close="editor = null">
            <form class="space-y-4" novalidate @submit.prevent="save">
                <div>
                    <label for="ename" class="label">{{ t('menu.name') }}</label>
                    <input id="ename" v-model.trim="editor.name" class="field" :maxlength="editor.kind === 'item' ? 80 : 60" :disabled="!canMenu" required>
                    <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
                </div>

                <template v-if="editor.kind === 'item'">
                    <div>
                        <label for="eprice" class="label">{{ t('menu.price', { currency: auth.settings.currency || 'RWF' }) }}</label>
                        <input id="eprice" v-model="editor.base_price" type="number" min="0" step="1" inputmode="numeric" class="field text-lg font-semibold" :disabled="!canPrice" required>
                        <p v-if="errors.base_price" class="error-text">{{ errors.base_price }}</p>
                        <p v-else-if="!canPrice" class="hint">{{ t('menu.priceLocked') }}</p>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="ecat" class="label">{{ t('menu.family') }}</label>
                            <select id="ecat" v-model="editor.category_id" class="field" :disabled="!canMenu">
                                <option v-for="f in families" :key="f.id" :value="f.id">{{ f.name }}</option>
                            </select>
                            <p v-if="errors.category_id" class="error-text">{{ errors.category_id }}</p>
                        </div>
                        <div>
                            <label for="edept" class="label">{{ t('menu.department') }}</label>
                            <select id="edept" v-model="editor.department_id" class="field" :disabled="!canMenu">
                                <option v-for="d in departments" :key="d.id" :value="d.id" :disabled="!d.active && d.id !== editor.department_id">{{ d.name }}</option>
                            </select>
                            <p v-if="errors.department_id" class="error-text">{{ errors.department_id }}</p>
                            <p v-else class="hint" data-test="prints-on">{{ t('menu.printsOn', { printer: departments.find((d) => d.id === editor.department_id)?.printer?.name ?? t('menu.noPrinter') }) }}</p>
                        </div>
                    </div>

                    <!-- Stock: only for items sold as they are -->
                    <fieldset class="space-y-3 rounded-xl border border-line p-3" :disabled="!canStock" data-test="stock-part">
                        <label class="flex min-h-11 items-center gap-3">
                            <input v-model="editor.track" type="checkbox" class="check" data-test="track-stock">
                            <span>
                                <span class="block font-medium">{{ t('menu.stock.track') }}</span>
                                <span class="block text-sm text-stone-500">{{ t('menu.stock.trackHint') }}</span>
                            </span>
                        </label>
                        <div v-if="editor.track" class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label for="eunit" class="label">{{ t('menu.stock.unit') }}</label>
                                <select id="eunit" v-model="editor.unit" class="field">
                                    <optgroup v-for="(units, group) in UNIT_GROUPS" :key="group" :label="t(`menu.stock.groups.${group}`)">
                                        <option v-for="u in units" :key="u" :value="u">{{ t(`stock.unitNames.${u}`) }}</option>
                                    </optgroup>
                                </select>
                                <p v-if="errors['stock.unit']" class="error-text">{{ errors['stock.unit'] }}</p>
                            </div>
                            <div>
                                <label for="epersale" class="label">{{ t('menu.stock.perSale') }}</label>
                                <div class="flex items-center gap-2">
                                    <input id="epersale" v-model="editor.per_sale" inputmode="decimal" class="field" data-test="stock-per-sale">
                                    <span class="shrink-0 text-sm text-stone-600">{{ unit(editor.unit) }}</span>
                                </div>
                                <p v-if="errors['stock.per_sale']" class="error-text">{{ errors['stock.per_sale'] }}</p>
                            </div>
                            <div>
                                <label for="eqty" class="label">{{ t('menu.stock.quantity') }}</label>
                                <input v-if="editor.canSetQuantity" id="eqty" v-model="editor.quantity" inputmode="decimal" class="field" data-test="stock-quantity">
                                <p v-else id="eqty" class="field flex items-center bg-surface-2 font-semibold num">{{ editor.balance }} {{ unit(editor.unit) }}</p>
                                <p v-if="errors['stock.quantity']" class="error-text">{{ errors['stock.quantity'] }}</p>
                            </div>
                            <div>
                                <label for="emin" class="label">{{ t('menu.stock.alert') }}</label>
                                <input id="emin" v-model="editor.min_level" inputmode="decimal" class="field">
                                <p v-if="errors['stock.min_level']" class="error-text">{{ errors['stock.min_level'] }}</p>
                            </div>
                        </div>
                        <p v-if="editor.track" class="hint">{{ t('menu.stock.perSaleHint', { qty: editor.per_sale || '1', unit: unit(editor.unit) }) }} {{ editor.canSetQuantity ? t('menu.stock.quantityHint') : t('menu.stock.changeInStock') }}</p>
                        <p v-if="!canStock" class="hint">{{ t('menu.stock.locked') }}</p>
                    </fieldset>
                </template>

                <div v-if="editor.kind === 'department'">
                    <label for="eprinter" class="label">{{ t('menu.printer') }}</label>
                    <select id="eprinter" v-model="editor.printer_id" class="field" :disabled="!canPrinters">
                        <option :value="null">{{ t('menu.noPrinter') }}</option>
                        <option v-for="p in printers" :key="p.id" :value="p.id">{{ p.name }}{{ p.active ? '' : ` (${t('common.inactive')})` }}</option>
                    </select>
                    <p v-if="!canPrinters" class="hint">{{ t('menu.printerLocked') }}</p>
                    <p v-if="errors.printer_id" class="error-text">{{ errors.printer_id }}</p>
                </div>

                <label class="flex min-h-11 items-center gap-3">
                    <input v-model="editor.active" type="checkbox" class="check" :disabled="!canMenu">
                    <span>{{ t(`menu.activeHint.${editor.kind}`) }}</span>
                </label>

                <p v-if="message" class="error-text" role="alert">{{ message }}</p>

                <div class="flex flex-wrap justify-between gap-2">
                    <button v-if="editor.id && canMenu" type="button" class="btn-danger" :disabled="busy" @click="remove">{{ t('common.delete') }}</button>
                    <div class="ml-auto flex gap-2">
                        <button type="button" class="btn-secondary" @click="editor = null">{{ t('common.cancel') }}</button>
                        <button type="submit" class="btn-primary" :disabled="busy || !editor.name">{{ t('common.save') }}</button>
                    </div>
                </div>
            </form>
        </BaseModal>
    </section>
</template>
