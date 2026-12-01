<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import BaseModal from '../components/BaseModal.vue';
import ReorderButtons from '../components/ReorderButtons.vue';
import { api } from '../api';
import { moveInList } from '../composables/reorder';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

// UI hints only: the server checks the same permissions.
const canMenu = computed(() => auth.can('menu.manage'));
const canPrice = computed(() => auth.can('prices.manage'));
const canPrinters = computed(() => auth.can('printers.manage'));

const tab = ref('items');
const menus = ref([]);
const departments = ref([]);
const printers = ref([]);
const menuId = ref(null);
const categoryId = ref(null);
const search = ref('');
const loaded = ref(false);

const menu = computed(() => menus.value.find((m) => m.id === menuId.value) ?? null);
const category = computed(() => menu.value?.categories.find((c) => c.id === categoryId.value) ?? null);
const departmentName = (id) => departments.value.find((d) => d.id === id)?.name ?? '—';
const money = (n) => formatMoney(n, auth.settings.currency || 'RWF', locale.value);

const searchResults = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return [];
    return menus.value.flatMap((m) => m.categories.flatMap((c) => c.items
        .filter((i) => i.name.toLowerCase().includes(q))
        .map((i) => ({ ...i, path: `${m.name} › ${c.name}` }))));
});

async function load() {
    const requests = [api.get('/menu'), api.get('/departments')];
    if (canMenu.value || canPrinters.value) requests.push(api.get('/printers'));
    const [tree, depts, prn] = await Promise.all(requests);
    menus.value = tree.data;
    departments.value = depts.data;
    printers.value = prn?.data ?? [];

    if (!menus.value.some((m) => m.id === menuId.value)) menuId.value = menus.value[0]?.id ?? null;
    if (!menu.value?.categories.some((c) => c.id === categoryId.value)) categoryId.value = menu.value?.categories[0]?.id ?? null;
    loaded.value = true;
}
onMounted(() => run(load));

function selectMenu(id) {
    menuId.value = id;
    categoryId.value = menu.value?.categories[0]?.id ?? null;
}

// ── Editors (one open at a time) ──
const editor = ref(null); // { kind: 'menu'|'category'|'item'|'department', ...fields }

function openMenu(m = null) {
    editor.value = { kind: 'menu', id: m?.id ?? null, name: m?.name ?? '', active: m?.active ?? true };
}
function openCategory(c = null) {
    editor.value = { kind: 'category', id: c?.id ?? null, menu_id: c?.menu_id ?? menuId.value, name: c?.name ?? '', active: c?.active ?? true };
}
function openItem(i = null) {
    editor.value = {
        kind: 'item',
        id: i?.id ?? null,
        category_id: i?.category_id ?? categoryId.value,
        department_id: i?.department_id ?? departments.value.find((d) => d.active)?.id ?? null,
        name: i?.name ?? '',
        base_price: i?.base_price ?? '',
        track_stock: i?.track_stock ?? false,
        active: i?.active ?? true,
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

const endpoints = { menu: '/menus', category: '/categories', item: '/items', department: '/departments' };

function payload(e) {
    switch (e.kind) {
        case 'menu': return { name: e.name, active: e.active };
        case 'category': return { menu_id: e.menu_id, name: e.name, active: e.active };
        case 'item': return {
            category_id: e.category_id, department_id: e.department_id, name: e.name,
            base_price: e.base_price === '' ? null : Number(e.base_price), track_stock: e.track_stock, active: e.active,
        };
        default: {
            const body = { name: e.name, active: e.active };
            if (canPrinters.value) body.printer_id = e.printer_id;
            return body;
        }
    }
}

async function save() {
    const e = editor.value;
    const url = endpoints[e.kind];
    const saved = await run(() => (e.id ? api.patch(`${url}/${e.id}`, payload(e)) : api.post(url, payload(e))));
    if (!saved) return;
    editor.value = null;
    await run(load);
    if (e.kind === 'menu' && !e.id) selectMenu(saved.id);
    if (e.kind === 'category') {
        menuId.value = saved.menu_id;
        categoryId.value = saved.id;
    }
    if (e.kind === 'item' && saved.category_id !== categoryId.value) {
        menuId.value = menus.value.find((m) => m.categories.some((c) => c.id === saved.category_id))?.id ?? menuId.value;
        categoryId.value = saved.category_id;
    }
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
    menu: (i, d) => moveInList(menus.value, i, d, '/menus/order', run),
    category: (i, d) => moveInList(menu.value.categories, i, d, `/menus/${menuId.value}/categories/order`, run),
    item: (i, d) => moveInList(category.value.items, i, d, `/categories/${categoryId.value}/items/order`, run),
    department: (i, d) => moveInList(departments.value, i, d, '/departments/order', run),
};
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('menu.title') }}</h1>
            <div role="tablist" class="inline-flex overflow-hidden rounded-lg ring-1 ring-stone-300">
                <button
                    v-for="name in ['items', 'departments']"
                    :key="name"
                    type="button"
                    role="tab"
                    class="min-h-11 px-4 font-semibold"
                    :class="tab === name ? 'bg-stone-800 text-white' : 'bg-white text-stone-700'"
                    :aria-selected="tab === name"
                    @click="tab = name"
                >
                    {{ t(`menu.tabs.${name}`) }}
                </button>
            </div>
        </div>
        <p v-if="message && !editor" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!loaded && !message" class="text-stone-600">{{ t('app.loading') }}</p>

        <!-- ── Items ── -->
        <template v-if="loaded && tab === 'items'">
            <p v-if="!departments.length" class="alert-warn">
                {{ t('menu.needDepartment') }}
                <button type="button" class="font-semibold underline" @click="tab = 'departments'">{{ t('menu.tabs.departments') }}</button>
            </p>

            <label for="msearch" class="sr-only">{{ t('common.search') }}</label>
            <input id="msearch" v-model="search" type="search" class="field" :placeholder="t('menu.searchPlaceholder')">

            <div v-if="search.trim()" class="card">
                <p v-if="!searchResults.length" class="text-stone-600">{{ t('menu.noResults') }}</p>
                <ul class="divide-y divide-stone-100">
                    <li v-for="i in searchResults" :key="i.id">
                        <button type="button" class="flex min-h-12 w-full items-center justify-between gap-3 py-2 text-left" @click="openItem(i)">
                            <span>
                                <span class="font-medium" :class="!i.active && 'text-stone-400 line-through'">{{ i.name }}</span>
                                <span class="block text-sm text-stone-500">{{ i.path }}</span>
                            </span>
                            <span class="font-semibold num">{{ money(i.base_price) }}</span>
                        </button>
                    </li>
                </ul>
            </div>

            <div v-else class="grid grid-cols-1 gap-4 lg:grid-cols-[16rem_minmax(0,1fr)]">
                <!-- Menus and categories -->
                <div class="min-w-0 space-y-4">
                    <div class="card space-y-2 p-3 sm:p-4">
                        <div class="flex items-center justify-between">
                            <h2 class="section-title">{{ t('menu.menus') }}</h2>
                            <button v-if="canMenu" type="button" class="btn-secondary btn-sm" @click="openMenu()">+ {{ t('common.add') }}</button>
                        </div>
                        <p v-if="!menus.length" class="text-sm text-stone-600">{{ t('menu.noMenus') }}</p>
                        <ul class="flex gap-2 overflow-x-auto lg:flex-col">
                            <li v-for="m in menus" :key="m.id" class="shrink-0">
                                <button
                                    type="button"
                                    class="min-h-11 w-full rounded-lg px-3 text-left font-medium"
                                    :class="[m.id === menuId ? 'bg-stone-900 text-white' : 'bg-stone-100 hover:bg-stone-200', !m.active && 'opacity-60']"
                                    @click="selectMenu(m.id)"
                                >
                                    {{ m.name }}
                                </button>
                            </li>
                        </ul>
                        <div v-if="menu && canMenu" class="flex flex-wrap gap-2 pt-1">
                            <button type="button" class="btn-secondary btn-sm" @click="openMenu(menu)">{{ t('common.edit') }}</button>
                            <ReorderButtons
                                :label="menu.name"
                                :first="menus[0]?.id === menu.id"
                                :last="menus.at(-1)?.id === menu.id"
                                :disabled="busy"
                                @move="reorder.menu(menus.indexOf(menu), $event)"
                            />
                        </div>
                    </div>

                    <div v-if="menu" class="card space-y-2 p-3 sm:p-4">
                        <div class="flex items-center justify-between">
                            <h2 class="section-title">{{ t('menu.categories') }}</h2>
                            <button v-if="canMenu" type="button" class="btn-secondary btn-sm" @click="openCategory()">+ {{ t('common.add') }}</button>
                        </div>
                        <p v-if="!menu.categories.length" class="text-sm text-stone-600">{{ t('menu.noCategories') }}</p>
                        <ul class="flex gap-2 overflow-x-auto lg:flex-col">
                            <li v-for="c in menu.categories" :key="c.id" class="shrink-0">
                                <button
                                    type="button"
                                    class="flex min-h-11 w-full items-center justify-between gap-2 rounded-lg px-3 text-left font-medium"
                                    :class="[c.id === categoryId ? 'bg-stone-900 text-white' : 'bg-stone-100 hover:bg-stone-200', !c.active && 'opacity-60']"
                                    @click="categoryId = c.id"
                                >
                                    <span>{{ c.name }}</span>
                                    <span class="text-sm opacity-75">{{ c.items.length }}</span>
                                </button>
                            </li>
                        </ul>
                        <div v-if="category && canMenu" class="flex flex-wrap gap-2 pt-1">
                            <button type="button" class="btn-secondary btn-sm" @click="openCategory(category)">{{ t('common.edit') }}</button>
                            <ReorderButtons
                                :label="category.name"
                                :first="menu.categories[0]?.id === category.id"
                                :last="menu.categories.at(-1)?.id === category.id"
                                :disabled="busy"
                                @move="reorder.category(menu.categories.indexOf(category), $event)"
                            />
                        </div>
                    </div>
                </div>

                <!-- Items of the selected category -->
                <div v-if="category" class="card min-w-0 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="section-title text-lg">{{ category.name }}</h2>
                        <button v-if="canMenu && canPrice" type="button" class="btn-primary" :disabled="!departments.length" @click="openItem()">+ {{ t('menu.add.item') }}</button>
                    </div>
                    <p v-if="canMenu && !canPrice" class="text-sm text-stone-600">{{ t('menu.addNeedsPrice') }}</p>
                    <p v-if="!category.items.length" class="text-stone-600">{{ t('menu.noItems') }}</p>
                    <ul class="divide-y divide-stone-100">
                        <li v-for="(i, index) in category.items" :key="i.id" class="flex items-center gap-2 py-2">
                            <button type="button" class="flex min-h-12 min-w-0 flex-1 items-center justify-between gap-3 rounded-lg px-2 text-left hover:bg-stone-50" @click="openItem(i)">
                                <span class="min-w-0">
                                    <span class="block truncate font-medium" :class="!i.active && 'text-stone-400 line-through'">{{ i.name }}</span>
                                    <span class="block text-sm text-stone-500">
                                        {{ departmentName(i.department_id) }}<template v-if="i.track_stock"> · {{ t('menu.stockTracked') }}</template><template v-if="!i.active"> · {{ t('common.inactive') }}</template>
                                    </span>
                                </span>
                                <span class="shrink-0 font-semibold num">{{ money(i.base_price) }}</span>
                            </button>
                            <ReorderButtons
                                v-if="canMenu"
                                :label="i.name"
                                :first="index === 0"
                                :last="index === category.items.length - 1"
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
                <button v-if="canMenu" type="button" class="btn-primary" @click="openDepartment()">+ {{ t('menu.add.department') }}</button>
            </div>
            <p v-if="!departments.length" class="text-stone-600">{{ t('menu.noDepartments') }}</p>
            <ul class="divide-y divide-stone-100">
                <li v-for="(d, index) in departments" :key="d.id" class="flex items-center gap-2 py-2">
                    <button type="button" class="flex min-h-12 min-w-0 flex-1 items-center justify-between gap-3 rounded-lg px-2 text-left hover:bg-stone-50" :disabled="!canMenu && !canPrinters" @click="openDepartment(d)">
                        <span>
                            <span class="block font-medium" :class="!d.active && 'text-stone-400 line-through'">{{ d.name }}</span>
                            <span class="block text-sm text-stone-500">{{ t('menu.itemsCount', d.items_count) }}</span>
                        </span>
                        <span class="text-sm" :class="d.printer ? 'text-stone-700' : 'font-semibold text-amber-800'">
                            🖨 {{ d.printer?.name ?? t('menu.noPrinter') }}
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

                <div v-if="editor.kind === 'category'">
                    <label for="emenu" class="label">{{ t('menu.menu') }}</label>
                    <select id="emenu" v-model="editor.menu_id" class="field">
                        <option v-for="m in menus" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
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
                            <label for="ecat" class="label">{{ t('menu.category') }}</label>
                            <select id="ecat" v-model="editor.category_id" class="field" :disabled="!canMenu">
                                <optgroup v-for="m in menus" :key="m.id" :label="m.name">
                                    <option v-for="c in m.categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                                </optgroup>
                            </select>
                            <p v-if="errors.category_id" class="error-text">{{ errors.category_id }}</p>
                        </div>
                        <div>
                            <label for="edept" class="label">{{ t('menu.department') }}</label>
                            <select id="edept" v-model="editor.department_id" class="field" :disabled="!canMenu">
                                <option v-for="d in departments" :key="d.id" :value="d.id" :disabled="!d.active && d.id !== editor.department_id">{{ d.name }}</option>
                            </select>
                            <p v-if="errors.department_id" class="error-text">{{ errors.department_id }}</p>
                        </div>
                    </div>
                    <label class="flex min-h-11 items-center gap-3">
                        <input v-model="editor.track_stock" type="checkbox" class="check" :disabled="!canMenu">
                        <span>{{ t('menu.trackStock') }}</span>
                    </label>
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
