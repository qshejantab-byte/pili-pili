<script setup>
import {
    CalendarClock, CalendarDays, CircleAlert, CircleCheck, Handshake, History, Pencil, Plus, Power, Search, Tag, Trash2, TriangleAlert,
} from 'lucide-vue-next';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api, ApiError } from '../api';
import { confirmAction, toast } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();
const clearErrors = () => { Object.keys(errors).forEach((k) => delete errors[k]); message.value = null; };

const tabs = computed(() => [
    { key: 'rules', perm: 'prices.manage', icon: Tag },
    { key: 'events', perm: 'events.manage', icon: CalendarDays },
    { key: 'sponsors', perm: 'sponsors.manage', icon: Handshake },
].filter((x) => auth.can(x.perm)));
const tab = ref(null);

const rules = ref([]);
const events = ref([]);
const sponsors = ref([]);
const targets = ref({ categories: [], items: [] });
const loaded = ref(false);
const filter = ref('all');
const search = ref('');

const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);
const loc = computed(() => (locale.value === 'fr' ? 'fr-FR' : 'en-GB'));
// Rules run on venue time: show it whatever the device's own timezone is.
const dateTime = (iso) => (iso ? new Date(iso).toLocaleString(loc.value, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' }) : '—');
const DAYS = [1, 2, 3, 4, 5, 6, 7]; // ISO weekdays
const dayBit = (d) => 1 << (d - 1);
const dayName = (d) => new Date(2026, 10, 29 + d).toLocaleDateString(loc.value, { weekday: 'short' }); // 30 Nov 2026 is a Monday

async function loadAll() {
    const jobs = [];
    if (auth.can('prices.manage')) {
        jobs.push(api.get('/price-rules').then((r) => { rules.value = r.data; }));
        jobs.push(api.get('/price-rules/targets').then((r) => { targets.value = r; }));
    }
    if (auth.can('prices.manage', 'events.manage')) jobs.push(api.get('/events').then((r) => { events.value = r.data; }));
    if (auth.can('prices.manage', 'sponsors.manage')) jobs.push(api.get('/sponsors').then((r) => { sponsors.value = r.data; }));
    await Promise.all(jobs);
    loaded.value = true;
}
onMounted(() => {
    tab.value = tabs.value[0]?.key ?? null;
    run(loadAll);
});

// ── Rule list ──
const statusTone = { active: 'badge-ok', scheduled: 'badge-info', upcoming: 'badge-pending', expired: 'badge-neutral', disabled: 'badge-neutral' };
const FILTERS = ['all', 'active', 'scheduled', 'upcoming', 'expired', 'disabled'];
const counts = computed(() => Object.fromEntries(FILTERS.map((f) => [f, f === 'all' ? rules.value.length : rules.value.filter((r) => r.status === f).length])));
const shownRules = computed(() => {
    const q = search.value.trim().toLowerCase();
    return rules.value
        .filter((r) => filter.value === 'all' || r.status === filter.value)
        .filter((r) => !q || r.name.toLowerCase().includes(q) || (r.target.name || '').toLowerCase().includes(q));
});

function effect(r) {
    if (r.type === 'percent') return `−${(r.value / 100).toLocaleString(loc.value)} %`;
    if (r.type === 'fixed') return `−${money(r.value)}`;
    return `= ${money(r.value)}`;
}

function daysLabel(mask) {
    if (mask === 127) return t('pricing.everyDay');
    if (mask === 31) return t('pricing.weekdays');
    if (mask === 96) return t('pricing.weekend');
    return DAYS.filter((d) => mask & dayBit(d)).map(dayName).join(', ');
}

function schedule(r) {
    if (r.event) return `${r.event.name} · ${dateTime(r.event.starts_at)} → ${dateTime(r.event.ends_at)}`;
    const range = r.valid_from || r.valid_until ? ` · ${r.valid_from ?? '…'} → ${r.valid_until ?? '…'}` : '';
    return `${daysLabel(r.days)} · ${r.start_time}–${r.end_time}${range}`;
}

async function toggleRule(r) {
    const turningOff = r.active;
    if (turningOff && !await confirmAction({ title: t('pricing.deactivateTitle', { name: r.name }), body: t('pricing.deactivateBody'), confirm: t('pricing.deactivate'), tone: 'danger' })) return;
    const saved = await run(() => api.patch(`/price-rules/${r.id}`, { version: r.version, active: !r.active }));
    if (saved) {
        toast(saved.active ? t('pricing.activated') : t('pricing.deactivated'));
        await run(loadAll);
    }
}

// ── Rule editor ──
const editor = ref(null);
const preview = ref(null);
const previewBusy = ref(false);
const history = ref([]);
const editorTab = ref('edit');
let previewTimer = null;
let previewSeq = 0;

function blankRule() {
    return {
        id: null, version: null, name: '', target: 'item', item_id: null, category_id: null,
        mode: 'weekly', days: 127, start_time: '17:00', end_time: '19:00', valid_from: '', valid_until: '', event_id: null,
        type: 'percent', percent: '', amount: '', sponsor_id: null, priority: 0, active: true,
    };
}

async function openRule(r = null) {
    clearErrors();
    preview.value = null;
    history.value = [];
    editorTab.value = 'edit';
    targetSearch.value = '';
    if (!r) {
        editor.value = blankRule();
        return;
    }
    editor.value = reactive({
        id: r.id, version: r.version, name: r.name, target: r.item_id ? 'item' : 'category', item_id: r.item_id, category_id: r.category_id,
        mode: r.event_id ? 'event' : 'weekly', days: r.days ?? 127, start_time: r.start_time ?? '17:00', end_time: r.end_time ?? '19:00',
        valid_from: r.valid_from ?? '', valid_until: r.valid_until ?? '', event_id: r.event_id,
        type: r.type, percent: r.type === 'percent' ? r.value / 100 : '', amount: r.type !== 'percent' ? r.value : '',
        sponsor_id: r.sponsor_id, priority: r.priority, active: r.active,
    });
    const detail = await run(() => api.get(`/price-rules/${r.id}`));
    if (detail) history.value = detail.history;
}

function payload(e) {
    const body = {
        name: e.name.trim(), type: e.type,
        value: e.type === 'percent' ? Math.round(Number(e.percent) * 100) : Number(e.amount),
        sponsor_id: e.sponsor_id || null, priority: Number(e.priority) || 0, active: e.active,
        item_id: e.target === 'item' ? e.item_id : null, category_id: e.target === 'category' ? e.category_id : null,
    };
    if (e.mode === 'event') {
        Object.assign(body, { event_id: e.event_id, days: null, start_time: null, end_time: null, valid_from: null, valid_until: null });
    } else {
        Object.assign(body, { event_id: null, days: e.days, start_time: e.start_time, end_time: e.end_time, valid_from: e.valid_from || null, valid_until: e.valid_until || null });
    }
    return body;
}

const complete = computed(() => {
    const e = editor.value;
    if (!e) return false;
    const value = e.type === 'percent' ? Number(e.percent) : Number(e.amount);
    return Boolean(e.name.trim()) && Boolean(e.target === 'item' ? e.item_id : e.category_id)
        && (e.mode === 'event' ? Boolean(e.event_id) : e.days > 0 && e.start_time && e.end_time && e.start_time !== e.end_time)
        && (e.type === 'percent' ? e.percent !== '' : e.amount !== '') && Number.isFinite(value) && value >= (e.type === 'price' ? 0 : 0.01);
});

// The preview is computed by the server from the same code that prices orders.
watch(editor, () => {
    clearTimeout(previewTimer);
    if (!editor.value || !complete.value) {
        preview.value = null;
        return;
    }
    previewTimer = setTimeout(async () => {
        const seq = ++previewSeq;
        previewBusy.value = true;
        try {
            const result = await api.post('/price-rules/preview', { ...payload(editor.value), id: editor.value.id });
            if (seq === previewSeq) preview.value = result;
        } catch {
            if (seq === previewSeq) preview.value = null;
        } finally {
            if (seq === previewSeq) previewBusy.value = false;
        }
    }, 350);
}, { deep: true });

async function saveRule() {
    const e = editor.value;
    const body = payload(e);
    const conflicts = preview.value?.conflicts?.filter((c) => c.winner === 'other') ?? [];
    if (conflicts.length && !await confirmAction({
        title: t('pricing.overlapTitle'),
        body: t('pricing.overlapBody', { names: conflicts.map((c) => c.rule.name).join(', ') }),
        confirm: t('pricing.saveAnyway'),
    })) return;
    const saved = await run(async () => {
        try {
            return e.id ? await api.patch(`/price-rules/${e.id}`, { ...body, version: e.version }) : await api.post('/price-rules', body);
        } catch (error) {
            if (error instanceof ApiError && error.code === 'stale_rule') await loadAll();
            throw error;
        }
    });
    if (saved) {
        editor.value = null;
        toast(t('pricing.saved'));
        await run(loadAll);
    }
}

async function deleteRule() {
    const e = editor.value;
    if (!await confirmAction({ title: t('pricing.deleteTitle', { name: e.name }), body: t('pricing.deleteBody'), confirm: t('common.delete'), tone: 'danger' })) return;
    if (await run(() => api.delete(`/price-rules/${e.id}`)) !== undefined) {
        editor.value = null;
        toast(t('pricing.deleted'));
        await run(loadAll);
    }
}

const targetSearch = ref('');
const targetOptions = computed(() => {
    const e = editor.value;
    if (!e) return [];
    const q = targetSearch.value.trim().toLowerCase();
    const list = e.target === 'item'
        ? targets.value.items.map((i) => ({ id: i.id, name: i.name, hint: money(i.base_price), active: i.active }))
        : targets.value.categories.map((c) => ({ id: c.id, name: c.name, hint: `${c.menu?.name ?? ''} · ${t('menu.itemsCount', c.items_count)}`, active: c.active }));
    return list.filter((o) => !q || o.name.toLowerCase().includes(q)).slice(0, 60);
});
const selectedTarget = computed(() => {
    const e = editor.value;
    if (!e) return null;
    return e.target === 'item' ? targets.value.items.find((i) => i.id === e.item_id) : targets.value.categories.find((c) => c.id === e.category_id);
});
function toggleDay(d) {
    editor.value.days ^= dayBit(d);
}
const warningText = { no_change: 'pricing.warn.noChange', higher: 'pricing.warn.higher', free: 'pricing.warn.free' };

// ── Events ──
const eventEditor = ref(null);
const toLocalInput = (iso) => (iso ? iso.slice(0, 16) : '');
function openEvent(e = null) {
    clearErrors();
    eventEditor.value = e
        ? { id: e.id, name: e.name, starts_at: toLocalInput(e.starts_at.replace(' ', 'T')), ends_at: toLocalInput(e.ends_at.replace(' ', 'T')), note: e.note ?? '', active: e.active }
        : { id: null, name: '', starts_at: '', ends_at: '', note: '', active: true };
}
async function saveEvent() {
    const e = eventEditor.value;
    const body = { name: e.name, starts_at: e.starts_at, ends_at: e.ends_at, note: e.note || null, active: e.active };
    if (await run(() => (e.id ? api.patch(`/events/${e.id}`, body) : api.post('/events', body)))) {
        eventEditor.value = null;
        toast(t('pricing.saved'));
        await run(loadAll);
    }
}
async function deleteEvent() {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('common.confirmDelete'), confirm: t('common.delete'), tone: 'danger' })) return;
    if (await run(() => api.delete(`/events/${eventEditor.value.id}`)) !== undefined) {
        eventEditor.value = null;
        await run(loadAll);
    }
}
const eventTone = { live: 'badge-ok', upcoming: 'badge-pending', ended: 'badge-neutral', disabled: 'badge-neutral' };

// ── Sponsors ──
const sponsorEditor = ref(null);
function openSponsor(s = null) {
    clearErrors();
    sponsorEditor.value = s ? { id: s.id, name: s.name, contact: s.contact ?? '', active: s.active } : { id: null, name: '', contact: '', active: true };
}
async function saveSponsor() {
    const s = sponsorEditor.value;
    const body = { name: s.name, contact: s.contact || null, active: s.active };
    if (await run(() => (s.id ? api.patch(`/sponsors/${s.id}`, body) : api.post('/sponsors', body)))) {
        sponsorEditor.value = null;
        toast(t('pricing.saved'));
        await run(loadAll);
    }
}
async function deleteSponsor() {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('common.confirmDelete'), confirm: t('common.delete'), tone: 'danger' })) return;
    if (await run(() => api.delete(`/sponsors/${sponsorEditor.value.id}`)) !== undefined) {
        sponsorEditor.value = null;
        await run(loadAll);
    }
}

const historyLabel = (a) => t(`pricing.history.${a.action.split('.')[1]}`);
</script>

<template>
    <section>
        <PageHeader :title="t('pricing.title')" :subtitle="t('pricing.intro')">
            <template #actions>
                <button v-if="tab === 'rules'" type="button" class="btn-brand w-full sm:w-auto" @click="openRule()"><Plus class="size-5" aria-hidden="true" />{{ t('pricing.addRule') }}</button>
                <button v-else-if="tab === 'events'" type="button" class="btn-primary w-full sm:w-auto" @click="openEvent()"><Plus class="size-5" aria-hidden="true" />{{ t('pricing.addEvent') }}</button>
                <button v-else-if="tab === 'sponsors'" type="button" class="btn-primary w-full sm:w-auto" @click="openSponsor()"><Plus class="size-5" aria-hidden="true" />{{ t('pricing.addSponsor') }}</button>
            </template>
        </PageHeader>

        <div v-if="tabs.length > 1" role="tablist" class="mb-5 flex gap-1 overflow-x-auto border-b border-stone-200 [scrollbar-width:none]">
            <button v-for="x in tabs" :key="x.key" type="button" role="tab" :aria-selected="tab === x.key" class="-mb-px flex min-h-11 shrink-0 items-center gap-2 border-b-2 px-3 text-[0.9375rem] font-semibold whitespace-nowrap transition" :class="tab === x.key ? 'border-brand-600 text-stone-900' : 'border-transparent text-stone-500 hover:text-stone-800'" @click="tab = x.key">
                <component :is="x.icon" class="size-4" aria-hidden="true" />{{ t(`pricing.tabs.${x.key}`) }}
            </button>
        </div>

        <p v-if="message && !editor && !eventEditor && !sponsorEditor" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!loaded && !message" :label="t('app.loading')" />

        <!-- ── Rules ── -->
        <div v-if="loaded && tab === 'rules'">
            <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center">
                <div class="scroll-row flex-1">
                    <button v-for="f in FILTERS" :key="f" type="button" class="chip" :aria-pressed="filter === f" @click="filter = f">
                        {{ t(`pricing.filter.${f}`) }} <span class="num opacity-60">{{ counts[f] }}</span>
                    </button>
                </div>
                <div class="relative lg:w-72">
                    <label for="rsearch" class="sr-only">{{ t('common.search') }}</label>
                    <Search class="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-stone-400" aria-hidden="true" />
                    <input id="rsearch" v-model="search" type="search" class="field pl-10" :placeholder="t('pricing.searchRules')">
                </div>
            </div>

            <EmptyState v-if="!rules.length" :icon="Tag" :title="t('pricing.noRules')" :text="t('pricing.noRulesHint')">
                <button type="button" class="btn-brand" @click="openRule()"><Plus class="size-5" aria-hidden="true" />{{ t('pricing.addRule') }}</button>
            </EmptyState>
            <p v-else-if="!shownRules.length" class="text-stone-600">{{ t('pricing.noMatch') }}</p>

            <ul v-else class="panel divide-y divide-stone-100">
                <li v-for="r in shownRules" :key="r.id" class="flex flex-col gap-3 px-4 py-4 sm:px-5 md:flex-row md:items-center">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold">{{ r.name }}</span>
                            <span :class="statusTone[r.status]">{{ t(`pricing.status.${r.status}`) }}</span>
                            <span v-if="r.sponsor" class="badge-brand"><Handshake class="size-3" aria-hidden="true" />{{ r.sponsor.name }}</span>
                        </div>
                        <p class="mt-1 text-sm text-stone-600">
                            <span class="font-medium text-stone-800">{{ r.target.type === 'item' ? t('pricing.item') : t('pricing.category') }}: {{ r.target.name }}</span>
                            · {{ schedule(r) }}
                        </p>
                        <p v-if="r.next && r.status !== 'active'" class="mt-0.5 text-xs text-stone-500">{{ t('pricing.nextAt', { at: dateTime(r.next.from) }) }}</p>
                    </div>
                    <div class="flex items-center justify-between gap-4 md:justify-end">
                        <span class="num min-w-24 text-right text-lg font-semibold" :class="r.type === 'price' ? 'text-stone-900' : 'text-brand-700'">{{ effect(r) }}</span>
                        <span class="hidden w-20 text-right text-xs text-stone-500 sm:block">{{ t('pricing.usesN', r.uses) }}</span>
                        <div class="flex gap-1">
                            <button type="button" class="btn-ghost btn-icon" :aria-label="r.active ? t('pricing.deactivate') : t('pricing.activate')" :title="r.active ? t('pricing.deactivate') : t('pricing.activate')" :disabled="busy" @click="toggleRule(r)">
                                <Power class="size-5" :class="r.active ? 'text-emerald-600' : 'text-stone-400'" aria-hidden="true" />
                            </button>
                            <button type="button" class="btn-secondary btn-sm" @click="openRule(r)"><Pencil class="size-4" aria-hidden="true" />{{ t('common.edit') }}</button>
                        </div>
                    </div>
                </li>
            </ul>
            <p class="hint mt-4">{{ t('pricing.orderExplained') }}</p>
        </div>

        <!-- ── Events ── -->
        <div v-if="loaded && tab === 'events'">
            <EmptyState v-if="!events.length" :icon="CalendarDays" :title="t('pricing.noEvents')" :text="t('pricing.noEventsHint')" />
            <ul v-else class="panel divide-y divide-stone-100">
                <li v-for="e in events" :key="e.id">
                    <button type="button" class="flex w-full flex-col gap-1 px-4 py-4 text-left hover:bg-stone-50 sm:flex-row sm:items-center sm:gap-4 sm:px-5" @click="openEvent(e)">
                        <span class="flex flex-1 items-center gap-3">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-stone-100 text-stone-600"><CalendarClock class="size-5" aria-hidden="true" /></span>
                            <span class="min-w-0"><span class="block font-semibold">{{ e.name }}</span><span class="block text-sm text-stone-600">{{ dateTime(e.starts_at) }} → {{ dateTime(e.ends_at) }}</span></span>
                        </span>
                        <span class="flex items-center gap-3 pl-13 sm:pl-0"><span class="text-sm text-stone-500">{{ t('pricing.rulesN', e.rules_count) }}</span><span :class="eventTone[e.status]">{{ t(`pricing.eventStatus.${e.status}`) }}</span></span>
                    </button>
                </li>
            </ul>
        </div>

        <!-- ── Sponsors ── -->
        <div v-if="loaded && tab === 'sponsors'">
            <EmptyState v-if="!sponsors.length" :icon="Handshake" :title="t('pricing.noSponsors')" :text="t('pricing.noSponsorsHint')" />
            <ul v-else class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <li v-for="s in sponsors" :key="s.id">
                    <button type="button" class="card flex w-full items-center gap-3 text-left transition hover:border-stone-300 hover:shadow-(--shadow-raise)" :class="!s.active && 'opacity-60'" @click="openSponsor(s)">
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><Handshake class="size-5" aria-hidden="true" /></span>
                        <span class="min-w-0 flex-1"><span class="block truncate font-semibold">{{ s.name }}</span><span class="block truncate text-sm text-stone-600">{{ s.contact || '—' }}</span></span>
                        <span v-if="!s.active" class="badge-neutral">{{ t('common.inactive') }}</span>
                    </button>
                </li>
            </ul>
            <p class="hint mt-4">{{ t('pricing.sponsorExplained') }}</p>
        </div>

        <!-- ── Rule editor ── -->
        <BaseModal v-if="editor" :title="editor.id ? editor.name || t('pricing.editRule') : t('pricing.addRule')" size="xl" @close="editor = null">
            <div v-if="editor.id" role="tablist" class="segmented mb-4">
                <button type="button" role="tab" class="segment" :aria-pressed="editorTab === 'edit'" :aria-selected="editorTab === 'edit'" @click="editorTab = 'edit'">{{ t('common.edit') }}</button>
                <button type="button" role="tab" class="segment" :aria-pressed="editorTab === 'history'" :aria-selected="editorTab === 'history'" @click="editorTab = 'history'"><History class="mr-1 inline size-4" aria-hidden="true" />{{ t('pricing.historyTab') }}</button>
            </div>

            <div v-if="editorTab === 'history'">
                <p v-if="!history.length" class="text-stone-500">{{ t('audit.empty') }}</p>
                <ol class="space-y-3">
                    <li v-for="h in history" :key="h.id" class="rounded-xl border border-stone-200 p-3 text-sm">
                        <p class="flex flex-wrap justify-between gap-2"><span class="font-semibold">{{ historyLabel(h) }}</span><span class="text-stone-500">{{ h.user?.name }} · {{ dateTime(h.created_at) }}</span></p>
                        <dl v-if="h.after && h.action !== 'price_rule.created'" class="mt-2 grid gap-1 text-[0.8125rem]">
                            <div v-for="(v, k) in h.after" :key="k" class="flex flex-wrap gap-2"><dt class="font-mono text-stone-500">{{ k }}</dt><dd><span class="text-stone-400 line-through">{{ h.before?.[k] ?? '—' }}</span> → <span class="font-medium">{{ v ?? '—' }}</span></dd></div>
                        </dl>
                    </li>
                </ol>
            </div>

            <div v-else class="grid gap-6 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,1fr)]">
                <form id="rule-form" class="space-y-6" novalidate @submit.prevent="saveRule">
                    <!-- 1. Name -->
                    <div>
                        <label for="rname" class="label">{{ t('pricing.name') }}</label>
                        <input id="rname" v-model="editor.name" class="field" maxlength="80" :placeholder="t('pricing.namePlaceholder')">
                        <p v-if="errors.name" class="error-text">{{ errors.name }}</p>
                    </div>

                    <!-- 2. What -->
                    <fieldset>
                        <legend class="eyebrow mb-2">1 · {{ t('pricing.what') }}</legend>
                        <div class="segmented mb-3">
                            <button type="button" class="segment" :aria-pressed="editor.target === 'item'" @click="editor.target = 'item'; targetSearch = ''">{{ t('pricing.oneItem') }}</button>
                            <button type="button" class="segment" :aria-pressed="editor.target === 'category'" @click="editor.target = 'category'; targetSearch = ''">{{ t('pricing.wholeCategory') }}</button>
                        </div>
                        <div v-if="selectedTarget" class="mb-2 flex items-center justify-between gap-2 rounded-xl border border-stone-900 bg-stone-50 px-3 py-2">
                            <span class="font-semibold">{{ selectedTarget.name }}</span>
                            <span v-if="editor.target === 'item'" class="num text-sm text-stone-600">{{ money(selectedTarget.base_price) }}</span>
                        </div>
                        <div class="relative">
                            <label for="tsearch" class="sr-only">{{ t('common.search') }}</label>
                            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-stone-400" aria-hidden="true" />
                            <input id="tsearch" v-model="targetSearch" type="search" class="field min-h-10 pl-9 text-sm" :placeholder="editor.target === 'item' ? t('pricing.findItem') : t('pricing.findCategory')">
                        </div>
                        <ul class="mt-2 max-h-44 overflow-y-auto rounded-xl border border-stone-200">
                            <li v-for="o in targetOptions" :key="o.id">
                                <button type="button" class="flex min-h-10 w-full items-center justify-between gap-2 px-3 text-left text-sm hover:bg-stone-50" :class="(editor.target === 'item' ? editor.item_id : editor.category_id) === o.id && 'bg-brand-50 font-semibold'" @click="editor.target === 'item' ? (editor.item_id = o.id) : (editor.category_id = o.id)">
                                    <span :class="!o.active && 'text-stone-400'">{{ o.name }}</span><span class="num text-xs text-stone-500">{{ o.hint }}</span>
                                </button>
                            </li>
                        </ul>
                        <p v-if="errors.item_id || errors.category_id" class="error-text">{{ errors.item_id || errors.category_id }}</p>
                    </fieldset>

                    <!-- 3. When -->
                    <fieldset>
                        <legend class="eyebrow mb-2">2 · {{ t('pricing.when') }}</legend>
                        <div class="segmented mb-3">
                            <button type="button" class="segment" :aria-pressed="editor.mode === 'weekly'" @click="editor.mode = 'weekly'">{{ t('pricing.weekly') }}</button>
                            <button type="button" class="segment" :aria-pressed="editor.mode === 'event'" @click="editor.mode = 'event'">{{ t('pricing.duringEvent') }}</button>
                        </div>
                        <template v-if="editor.mode === 'weekly'">
                            <div class="flex flex-wrap gap-1.5">
                                <button v-for="d in DAYS" :key="d" type="button" class="num grid h-10 min-w-12 place-items-center rounded-[0.625rem] border px-2 text-sm font-semibold capitalize transition" :class="editor.days & dayBit(d) ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 bg-white text-stone-600'" :aria-pressed="Boolean(editor.days & dayBit(d))" @click="toggleDay(d)">{{ dayName(d) }}</button>
                            </div>
                            <div class="mt-2 flex flex-wrap gap-2 text-sm">
                                <button type="button" class="btn-ghost btn-sm" @click="editor.days = 127">{{ t('pricing.everyDay') }}</button>
                                <button type="button" class="btn-ghost btn-sm" @click="editor.days = 31">{{ t('pricing.weekdays') }}</button>
                                <button type="button" class="btn-ghost btn-sm" @click="editor.days = 96">{{ t('pricing.weekend') }}</button>
                            </div>
                            <div class="mt-3 grid grid-cols-2 gap-3">
                                <div><label for="rstart" class="label">{{ t('pricing.from') }}</label><input id="rstart" v-model="editor.start_time" type="time" class="field num"></div>
                                <div><label for="rend" class="label">{{ t('pricing.to') }}</label><input id="rend" v-model="editor.end_time" type="time" class="field num"></div>
                            </div>
                            <p v-if="editor.end_time && editor.start_time && editor.end_time < editor.start_time" class="hint">{{ t('pricing.pastMidnight') }}</p>
                            <p v-if="errors.end_time || errors.days" class="error-text">{{ errors.end_time || errors.days }}</p>
                            <div class="mt-3 grid grid-cols-2 gap-3">
                                <div><label for="rvfrom" class="label">{{ t('pricing.validFrom') }}</label><input id="rvfrom" v-model="editor.valid_from" type="date" class="field num"></div>
                                <div><label for="rvuntil" class="label">{{ t('pricing.validUntil') }}</label><input id="rvuntil" v-model="editor.valid_until" type="date" class="field num"></div>
                            </div>
                            <p class="hint">{{ t('pricing.kigaliTime') }}</p>
                            <p v-if="errors.valid_until" class="error-text">{{ errors.valid_until }}</p>
                        </template>
                        <template v-else>
                            <label for="revent" class="label">{{ t('pricing.event') }}</label>
                            <select id="revent" v-model="editor.event_id" class="field">
                                <option :value="null" disabled>{{ t('pricing.chooseEvent') }}</option>
                                <option v-for="e in events.filter((x) => x.status !== 'ended' || x.id === editor.event_id)" :key="e.id" :value="e.id">{{ e.name }} · {{ dateTime(e.starts_at) }}</option>
                            </select>
                            <p v-if="!events.length" class="hint">{{ t('pricing.noEventsHint') }}</p>
                            <p v-if="errors.event_id" class="error-text">{{ errors.event_id }}</p>
                        </template>
                    </fieldset>

                    <!-- 4. Price -->
                    <fieldset>
                        <legend class="eyebrow mb-2">3 · {{ t('pricing.price') }}</legend>
                        <div class="segmented mb-3 grid w-full grid-cols-3">
                            <button v-for="k in ['percent', 'fixed', 'price']" :key="k" type="button" class="segment" :aria-pressed="editor.type === k" @click="editor.type = k">{{ t(`pricing.types.${k}`) }}</button>
                        </div>
                        <div v-if="editor.type === 'percent'">
                            <label for="rpercent" class="label">{{ t('pricing.percentOff') }}</label>
                            <input id="rpercent" v-model="editor.percent" type="number" min="0.01" max="100" step="0.01" inputmode="decimal" class="field num text-lg">
                        </div>
                        <div v-else>
                            <label for="ramount" class="label">{{ editor.type === 'fixed' ? t('pricing.amountOff', { currency: auth.settings.currency || 'RWF' }) : t('pricing.setPrice', { currency: auth.settings.currency || 'RWF' }) }}</label>
                            <input id="ramount" v-model="editor.amount" type="number" min="0" step="1" inputmode="numeric" class="field num text-lg">
                        </div>
                        <p v-if="errors.value" class="error-text">{{ errors.value }}</p>

                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <div>
                                <label for="rsponsor" class="label">{{ t('pricing.sponsor') }}</label>
                                <select id="rsponsor" v-model="editor.sponsor_id" class="field">
                                    <option :value="null">{{ t('pricing.noSponsor') }}</option>
                                    <option v-for="s in sponsors.filter((x) => x.active || x.id === editor.sponsor_id)" :key="s.id" :value="s.id">{{ s.name }}</option>
                                </select>
                                <p v-if="errors.sponsor_id" class="error-text">{{ errors.sponsor_id }}</p>
                            </div>
                            <div>
                                <label for="rpriority" class="label">{{ t('pricing.priority') }}</label>
                                <input id="rpriority" v-model="editor.priority" type="number" min="-100" max="100" step="1" class="field num">
                            </div>
                        </div>
                        <p class="hint">{{ t('pricing.priorityHint') }}</p>
                        <label class="mt-3 flex min-h-11 items-center gap-3"><input v-model="editor.active" type="checkbox" class="check"><span>{{ t('pricing.activeHint') }}</span></label>
                    </fieldset>
                    <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
                </form>

                <!-- Preview -->
                <aside class="lg:sticky lg:top-0 lg:self-start" aria-live="polite">
                    <div class="rounded-(--radius-panel) border border-stone-200 bg-stone-50/70">
                        <div class="flex items-center justify-between gap-2 border-b border-stone-200 px-4 py-3">
                            <h3 class="section-title">{{ t('pricing.preview') }}</h3>
                            <LoadingSpinner v-if="previewBusy" />
                            <span v-else-if="preview" :class="statusTone[preview.status]">{{ t(`pricing.status.${preview.status}`) }}</span>
                        </div>
                        <p v-if="!preview && !previewBusy" class="px-4 py-6 text-sm text-stone-500">{{ t('pricing.previewEmpty') }}</p>
                        <div v-if="preview" class="space-y-4 p-4">
                            <div>
                                <h4 class="eyebrow mb-2">{{ t('pricing.affected', preview.items.length) }}</h4>
                                <ul class="max-h-52 divide-y divide-stone-100 overflow-y-auto rounded-xl border border-stone-200 bg-white text-sm">
                                    <li v-for="i in preview.items" :key="i.id" class="px-3 py-2">
                                        <div class="flex items-baseline justify-between gap-2">
                                            <span :class="!i.active && 'text-stone-400'">{{ i.name }}</span>
                                            <span class="num whitespace-nowrap"><span class="text-stone-400 line-through">{{ money(i.base_price) }}</span> <span class="font-semibold">{{ money(i.price) }}</span></span>
                                        </div>
                                        <p v-if="i.sponsor_share" class="num text-xs text-brand-700">{{ t('pricing.sponsorPays', { amount: money(i.sponsor_share) }) }}</p>
                                        <p v-if="i.warning" class="mt-0.5 flex items-center gap-1 text-xs font-medium text-amber-800"><TriangleAlert class="size-3" aria-hidden="true" />{{ t(warningText[i.warning]) }}</p>
                                    </li>
                                </ul>
                            </div>
                            <div>
                                <h4 class="eyebrow mb-2">{{ t('pricing.nextPeriods') }}</h4>
                                <p v-if="!preview.next.length" class="text-sm text-amber-800">{{ t('pricing.neverApplies') }}</p>
                                <ul class="space-y-1 text-sm">
                                    <li v-for="(p, i) in preview.next" :key="i" class="flex items-center gap-2"><CalendarClock class="size-4 text-stone-400" aria-hidden="true" />{{ dateTime(p.from) }} → {{ dateTime(p.to) }}</li>
                                </ul>
                            </div>
                            <div>
                                <h4 class="eyebrow mb-2">{{ t('pricing.overlaps') }}</h4>
                                <p v-if="!preview.conflicts.length" class="flex items-center gap-2 text-sm text-emerald-800"><CircleCheck class="size-4" aria-hidden="true" />{{ t('pricing.noOverlap') }}</p>
                                <ul class="space-y-2">
                                    <li v-for="c in preview.conflicts" :key="c.rule.id" :class="c.winner === 'other' ? 'alert-warn' : 'alert-info'" class="text-sm">
                                        <CircleAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                        <span>
                                            <strong>{{ c.rule.name }}</strong> — {{ t('pricing.overlapOn', { items: c.items.join(', '), at: dateTime(c.overlap_from) }) }}
                                            <span class="mt-1 block font-semibold">{{ c.winner === 'this' ? t('pricing.thisWins') : t('pricing.otherWins', { name: c.rule.name }) }} ({{ t(`pricing.reason.${c.reason}`) }})</span>
                                        </span>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </aside>
            </div>

            <template v-if="editorTab === 'edit'" #footer>
                <button v-if="editor.id" type="button" class="btn-danger-soft mr-auto" :disabled="busy" @click="deleteRule"><Trash2 class="size-4" aria-hidden="true" />{{ t('common.delete') }}</button>
                <button type="button" class="btn-secondary" @click="editor = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="rule-form" class="btn-brand" :disabled="busy || !complete">{{ t('pricing.saveRule') }}</button>
            </template>
        </BaseModal>

        <!-- ── Event editor ── -->
        <BaseModal v-if="eventEditor" :title="eventEditor.id ? eventEditor.name : t('pricing.addEvent')" @close="eventEditor = null">
            <form id="event-form" class="space-y-4" novalidate @submit.prevent="saveEvent">
                <div><label for="ename" class="label">{{ t('pricing.eventName') }}</label><input id="ename" v-model.trim="eventEditor.name" class="field" maxlength="80" :placeholder="t('pricing.eventPlaceholder')"><p v-if="errors.name" class="error-text">{{ errors.name }}</p></div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div><label for="estart" class="label">{{ t('pricing.starts') }}</label><input id="estart" v-model="eventEditor.starts_at" type="datetime-local" class="field num"><p v-if="errors.starts_at" class="error-text">{{ errors.starts_at }}</p></div>
                    <div><label for="eend" class="label">{{ t('pricing.ends') }}</label><input id="eend" v-model="eventEditor.ends_at" type="datetime-local" class="field num"><p v-if="errors.ends_at" class="error-text">{{ errors.ends_at }}</p></div>
                </div>
                <p class="hint -mt-2">{{ t('pricing.kigaliTime') }}</p>
                <div><label for="enote" class="label">{{ t('pricing.note') }}</label><input id="enote" v-model.trim="eventEditor.note" class="field" maxlength="255"></div>
                <label class="flex min-h-11 items-center gap-3"><input v-model="eventEditor.active" type="checkbox" class="check"><span>{{ t('pricing.eventActive') }}</span></label>
                <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button v-if="eventEditor.id" type="button" class="btn-danger-soft mr-auto" :disabled="busy" @click="deleteEvent">{{ t('common.delete') }}</button>
                <button type="button" class="btn-secondary" @click="eventEditor = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="event-form" class="btn-primary" :disabled="busy || !eventEditor.name || !eventEditor.starts_at || !eventEditor.ends_at">{{ t('common.save') }}</button>
            </template>
        </BaseModal>

        <!-- ── Sponsor editor ── -->
        <BaseModal v-if="sponsorEditor" :title="sponsorEditor.id ? sponsorEditor.name : t('pricing.addSponsor')" size="sm" @close="sponsorEditor = null">
            <form id="sponsor-form" class="space-y-4" novalidate @submit.prevent="saveSponsor">
                <div><label for="sname" class="label">{{ t('pricing.sponsorName') }}</label><input id="sname" v-model.trim="sponsorEditor.name" class="field" maxlength="80"><p v-if="errors.name" class="error-text">{{ errors.name }}</p></div>
                <div><label for="scontact" class="label">{{ t('pricing.contact') }}</label><input id="scontact" v-model.trim="sponsorEditor.contact" class="field" maxlength="120"></div>
                <label class="flex min-h-11 items-center gap-3"><input v-model="sponsorEditor.active" type="checkbox" class="check"><span>{{ t('pricing.sponsorActive') }}</span></label>
                <p v-if="message" class="alert-bad text-sm" role="alert">{{ message }}</p>
            </form>
            <template #footer>
                <button v-if="sponsorEditor.id" type="button" class="btn-danger-soft mr-auto" :disabled="busy" @click="deleteSponsor">{{ t('common.delete') }}</button>
                <button type="button" class="btn-secondary" @click="sponsorEditor = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="sponsor-form" class="btn-primary" :disabled="busy || !sponsorEditor.name">{{ t('common.save') }}</button>
            </template>
        </BaseModal>
    </section>
</template>
