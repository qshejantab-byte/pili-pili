<script setup>
import {
    ArrowLeft, ArrowRightLeft, Ban, Check, ChefHat, CircleAlert, Clock3, Minus, PencilLine, Plus, Printer, Receipt, RotateCcw, Search, Send, Tag, Trash2, X,
} from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import BaseModal from '../components/BaseModal.vue';
import VoidDialog from '../components/corrections/VoidDialog.vue';
import TransferDialog from '../components/orders/TransferDialog.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api, ApiError } from '../api';
import { confirmAction, toast } from '../composables/feedback';
import { createSerialQueue } from '../composables/serialQueue';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';
import { uuid } from '../uuid';

const MENU_REFRESH_MS = 60000; // prices follow price rules (happy hour…); the server prices every line anyway

const { t, locale } = useI18n();
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

const orderId = computed(() => Number(route.params.id));
const order = ref(null);
const menus = ref([]);
const categoryId = ref(null);
const search = ref('');
const pane = ref('menu'); // phones: 'menu' or 'ticket'
const message = ref(null);
const notice = ref(null);
const pending = ref(0);
const flashed = ref(null);
const editing = ref(null); // { line, qty, note, unit_price }
const voiding = ref(null); // a sent line being voided
const voidReasons = ref([]);
const voidBusy = ref(false);
const voidMessage = ref(null);
const voidErrors = ref({});
let voidUuid = null;
const sendNote = ref(''); // optional note for the whole send, printed on every kitchen/bar ticket
let sendUuid = null; // kept until the server answers, so a retried Send can never send twice
let noticeTimer = null;

const can = (key) => auth.can(key);
// A billed order still takes items: the server reopens it and the next bill is a new version.
const isOpen = computed(() => ['open', 'billed'].includes(order.value?.status));
const canBill = computed(() => auth.can('bills.print', 'bills.reprint', 'payments.take', 'payments.confirm', 'orders.view_all'));
// Families (categories): the waiter picks a family, then its items.
const categories = computed(() => menus.value.flatMap((m) => m.categories));
const category = computed(() => categories.value.find((c) => c.id === categoryId.value) ?? null);
const shownItems = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return category.value?.items ?? [];
    return categories.value.flatMap((c) => c.items).filter((i) => i.name.toLowerCase().includes(q));
});
const drafts = computed(() => order.value?.lines.filter((l) => l.status === 'draft') ?? []);
const draftQty = computed(() => Object.fromEntries(drafts.value.reduce((m, l) => m.set(l.item_id, (m.get(l.item_id) ?? 0) + l.qty), new Map())));
const familyDraft = (family) => family.items.reduce((n, i) => n + (draftQty.value[i.id] ?? 0), 0);
const draftTotal = computed(() => drafts.value.reduce((sum, l) => sum + l.qty * l.unit_price, 0));
const sentBatches = computed(() => (order.value?.batches ?? []).map((b) => ({
    ...b,
    lines: order.value.lines.filter((l) => l.send_batch_id === b.id),
})).reverse());
const hasSent = computed(() => order.value?.lines.some((l) => l.status === 'sent'));
const itemCount = computed(() => (order.value?.lines ?? []).reduce((n, l) => n + (l.active_qty ?? l.qty), 0));
const money = (n) => formatMoney(n, auth.settings.currency || 'RWF', locale.value);
const time = (iso) => new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' });

function showNotice(text) {
    notice.value = text;
    toast(text); // visible on every layout (on phones the ticket with the inline notice may be hidden)
    clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => { notice.value = null; }, 2500);
}

function errorText(error) {
    if (!(error instanceof ApiError)) return t('app.offline');
    const firstField = Object.values(error.errors)[0]?.[0];
    if (error.status === 403) return error.body?.message || t('errors.forbidden');
    return firstField || error.body?.message || t('errors.generic');
}

async function reload() {
    try {
        order.value = await api.get(`/orders/${orderId.value}`);
    } catch (error) {
        message.value = errorText(error);
    }
}

async function loadMenu() {
    if (!can('orders.create')) return;
    const m = await api.get('/pos/menu');
    menus.value = m.data;
    if (!categories.value.some((c) => c.id === categoryId.value)) categoryId.value = null;
}

const queue = createSerialQueue({
    onError(error) {
        message.value = errorText(error);
        // 409 = another device changed the order, network error = unknown outcome: show the truth.
        if (!(error instanceof ApiError) || error.status === 409) reload();
    },
});
queue.onChange((n) => { pending.value = n; });

function act(task) {
    message.value = null;
    return queue.push(async () => {
        const result = await task();
        if (result?.lines) order.value = result;
        return result;
    });
}

onMounted(async () => {
    try {
        const [o] = await Promise.all([api.get(`/orders/${orderId.value}`), loadMenu()]);
        order.value = o;
        if (!can('orders.create')) pane.value = 'ticket';
    } catch (error) {
        message.value = errorText(error);
    }
});

// While tickets are still waiting to print, refresh so the waiter sees "printed" or "failed".
const waitingTickets = computed(() => (order.value?.batches ?? []).some((b) => b.print_jobs.some((j) => ['queued', 'sending'].includes(j.status))));
const pollTimer = setInterval(() => {
    if (document.visibilityState === 'visible' && waitingTickets.value && pending.value === 0 && !editing.value) reload();
}, 5000);
const menuTimer = setInterval(() => {
    if (document.visibilityState === 'visible') loadMenu().catch(() => {});
}, MENU_REFRESH_MS);
onUnmounted(() => {
    clearInterval(pollTimer);
    clearInterval(menuTimer);
});

function addItem(item) {
    flashed.value = item.id;
    setTimeout(() => { if (flashed.value === item.id) flashed.value = null; }, 260);

    act(() => {
        // Another tap on the same plain item adds to its unsent line instead of a new line.
        const line = drafts.value.find((l) => l.item_id === item.id && !l.note && !l.price_overridden);
        if (line && can('orders.edit_draft')) {
            return api.patch(`/orders/${orderId.value}/items/${line.id}`, { qty: line.qty + 1 });
        }
        return api.post(`/orders/${orderId.value}/items`, { item_id: item.id, qty: 1, client_uuid: uuid() });
    });
}

function changeQty(line, delta) {
    act(() => {
        const current = order.value.lines.find((l) => l.id === line.id);
        const qty = (current?.qty ?? line.qty) + delta;
        return qty >= 1 ? api.patch(`/orders/${orderId.value}/items/${line.id}`, { qty }) : undefined;
    });
}

function removeLine(line) {
    act(() => api.delete(`/orders/${orderId.value}/items/${line.id}`));
}

function openEditor(line) {
    editing.value = { line, qty: line.qty, note: line.note ?? '', unit_price: line.unit_price };
}

function saveEditor() {
    const e = editing.value;
    const body = { qty: Number(e.qty), note: e.note.trim() || null };
    if (can('pricing.override')) body.unit_price = Number(e.unit_price);
    editing.value = null;
    act(() => api.patch(`/orders/${orderId.value}/items/${e.line.id}`, body));
}

function send() {
    sendUuid ??= uuid();
    act(async () => {
        try {
            const result = await api.post(`/orders/${orderId.value}/send`, { client_uuid: sendUuid, note: sendNote.value.trim() || null });
            sendUuid = null;
            sendNote.value = '';
            showNotice(t('order.sentNotice'));
            if (pane.value === 'ticket') pane.value = 'menu';
            return result.order;
        } catch (error) {
            // A definite answer from the server ends this attempt; a lost answer keeps the id for the retry.
            if (error instanceof ApiError) sendUuid = null;
            throw error;
        }
    });
}

/** "Send this item now": only this draft item goes to its printer; the rest waits for the next Send. */
function sendOne(line) {
    const id = uuid();
    act(async () => {
        const result = await api.post(`/orders/${orderId.value}/send`, { client_uuid: id, line_ids: [line.id] });
        showNotice(t('order.sentOneNotice', { name: line.item_name }));
        return result.order;
    });
}

/** Prints one sent item again, alone, headed "REPRINT". The request id makes a double tap print once. */
function reprintLine(line) {
    const id = uuid();
    act(async () => {
        const result = await api.post(`/orders/${orderId.value}/items/${line.id}/reprint`, { request_id: id });
        showNotice(t('order.reprintedOne', { name: line.item_name }));
        return result.order;
    });
}

async function openVoid(line) {
    voidMessage.value = null;
    voidErrors.value = {};
    if (!voidReasons.value.length) {
        try {
            voidReasons.value = (await api.get('/pos/void-reasons')).data;
        } catch (error) {
            message.value = errorText(error);
            return;
        }
    }
    voiding.value = { ...line, active_qty: line.active_qty ?? line.qty };
}

/** Voids sent units. The id is kept until the server answers, so a retry after a lost answer never voids twice. */
async function confirmVoid(body) {
    voidUuid ??= uuid();
    voidBusy.value = true;
    voidMessage.value = null;
    voidErrors.value = {};
    try {
        await api.post(`/orders/${orderId.value}/items/${voiding.value.id}/void`, { ...body, client_uuid: voidUuid });
        voidUuid = null;
        voiding.value = null;
        showNotice(t('voids.done'));
        await reload();
    } catch (error) {
        if (error instanceof ApiError) {
            voidUuid = null;
            voidErrors.value = Object.fromEntries(Object.entries(error.errors).map(([k, v]) => [k, v[0]]));
        }
        voidMessage.value = Object.keys(voidErrors.value).length ? null : errorText(error);
    } finally {
        voidBusy.value = false;
    }
}

async function reprint(batch) {
    if (!await confirmAction({ title: t('order.reprint'), body: t('order.reprintConfirm'), confirm: t('order.reprint') })) return;
    act(async () => {
        const result = await api.post(`/orders/${orderId.value}/batches/${batch.id}/reprint`);
        showNotice(t('order.reprinted'));
        return result.order;
    });
}

async function cancelOrder() {
    if (!await confirmAction({ title: t('order.cancel'), body: t('order.cancelConfirm'), confirm: t('order.cancelShort'), tone: 'danger' })) return;
    act(async () => {
        await api.post(`/orders/${orderId.value}/cancel`);
        router.replace({ name: 'service' });
    });
}

const jobIcon = { queued: Clock3, sending: Printer, printed: Check, dead: CircleAlert, cancelled: Ban };
const jobTone = { queued: 'badge-neutral', sending: 'badge-info', printed: 'badge-ok', dead: 'badge-bad', cancelled: 'badge-neutral' };
// Each item's own ticket: "printed", "printing", "retrying" (a try failed, it tries again) or "failed".
const lineState = (p) => (p.status === 'queued' && p.attempts > 0 ? t('order.lineRetrying') : t(`order.job.${p.status}`));
const lineTone = (p) => (p.status === 'queued' && p.attempts > 0 ? 'badge-warn' : jobTone[p.status]);
// Moving the order to a free table (orders.transfer).
const moving = ref(false);
function moved(result) {
    order.value = result;
    moving.value = false;
    toast(t('transfer.done', { table: result.table.name }));
}
const movedFrom = computed(() => order.value?.transfers?.at(-1)?.from ?? null);

const statusTone = { open: 'badge-warn', billed: 'badge-info', paid: 'badge-ok', amending: 'badge-pending', void: 'badge-neutral' };
</script>

<template>
    <section class="-mx-4 -mt-5 sm:-mx-6 md:-mx-8 md:-mt-8">
        <!-- ── Header ── -->
        <header class="sticky top-14 z-20 flex items-center gap-3 border-b border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:px-6 md:top-0 md:px-8">
            <RouterLink :to="{ name: 'service' }" class="btn-secondary btn-icon size-11 shrink-0 rounded-full" :aria-label="t('order.backToTables')"><ArrowLeft class="size-5" aria-hidden="true" /></RouterLink>
            <div v-if="order" class="min-w-0 flex-1">
                <h1 class="flex items-baseline gap-2 truncate text-[1.5rem] leading-tight font-semibold tracking-[-0.025em] sm:text-[1.75rem]">
                    {{ order.table.name }} <span class="num text-base font-medium tracking-normal text-stone-600">#{{ order.number }}</span>
                </h1>
                <p class="mt-0.5 flex items-center gap-2 text-sm text-stone-600">
                    <span class="truncate">{{ order.waiter.name }}</span>
                    <span :class="statusTone[order.status]">{{ t(`order.status.${order.status}`) }}</span>
                    <span v-if="movedFrom" class="hidden items-center gap-1 text-stone-500 sm:inline-flex" data-test="moved-from"><ArrowRightLeft class="size-3.5" aria-hidden="true" />{{ t('transfer.from', { table: movedFrom }) }}</span>
                    <span v-if="pending" class="inline-flex items-center gap-1 text-stone-500" role="status"><LoadingSpinner />{{ t('order.saving') }}</span>
                </p>
            </div>
            <div v-else class="flex-1"><LoadingSpinner /></div>
            <button v-if="order && can('orders.transfer') && ['open', 'billed'].includes(order.status)" type="button" class="btn-secondary btn-icon shrink-0 sm:px-4" :aria-label="t('transfer.move')" data-test="move-order" @click="moving = true">
                <ArrowRightLeft class="size-5" aria-hidden="true" /><span class="hidden sm:inline">{{ t('transfer.move') }}</span>
            </button>
            <RouterLink v-if="order && canBill && (hasSent || order.status !== 'open')" :to="{ name: 'bill', params: { id: orderId } }" class="btn-primary shrink-0">
                <Receipt class="size-5" aria-hidden="true" /><span class="hidden sm:inline">{{ t('order.billAndPay') }}</span><span class="sm:hidden">{{ t('billing.title') }}</span>
            </RouterLink>
        </header>

        <div class="px-4 pt-4 sm:px-6 md:px-8">
            <p v-if="message" class="alert-bad mb-3" role="alert"><CircleAlert class="size-5 shrink-0" aria-hidden="true" /><span>{{ message }}</span></p>
            <p v-if="order && !isOpen" class="alert-neutral mb-3">{{ t('order.closed') }}</p>
            <p v-if="order?.status === 'billed'" class="alert-info mb-3">{{ t('order.billedHint') }}</p>
        </div>

        <div v-if="order" class="grid grid-cols-1 gap-4 px-4 pb-4 sm:px-6 md:grid-cols-[minmax(0,1fr)_19rem] md:px-8 lg:grid-cols-[minmax(0,1fr)_23rem] xl:grid-cols-[minmax(0,1fr)_24rem]">
            <!-- ── Menu ── -->
            <div v-if="can('orders.create') && isOpen" class="min-w-0 space-y-3" :class="pane === 'menu' ? 'block' : 'hidden md:block'">
                <div class="relative">
                    <label for="osearch" class="sr-only">{{ t('common.search') }}</label>
                    <Search class="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-stone-400" aria-hidden="true" />
                    <input id="osearch" v-model="search" type="search" class="field pl-10" :placeholder="t('menu.searchPlaceholder')" autocomplete="off">
                </div>
                <p v-if="!categories.length" class="alert-neutral">{{ t('order.menuEmpty') }}</p>
                <p v-else-if="search.trim() && !shownItems.length" class="text-stone-600">{{ t('menu.noResults') }}</p>

                <!-- Step 1: the families -->
                <template v-if="!search.trim() && !category && categories.length">
                    <h2 class="section-title">{{ t('order.chooseFamily') }}</h2>
                    <ul class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4" data-test="families">
                        <li v-for="c in categories" :key="c.id">
                            <button
                                type="button"
                                class="surface-night relative flex min-h-[5.5rem] w-full flex-col justify-between gap-1 rounded-2xl p-3.5 text-left text-white shadow-(--shadow-card) transition-transform duration-150 select-none active:scale-[0.97]"
                                @click="categoryId = c.id"
                            >
                                <span class="pr-7 text-base leading-snug font-semibold tracking-tight [overflow-wrap:break-word]">{{ c.name }}</span>
                                <span class="text-sm text-night-400">{{ t('order.itemsN', c.items.length) }}</span>
                                <span v-if="familyDraft(c)" class="num absolute top-2.5 right-2.5 grid size-7 place-items-center rounded-full bg-brand-600 text-xs font-bold text-white" :aria-label="t('order.inTicket', { n: familyDraft(c) })">{{ familyDraft(c) }}</span>
                            </button>
                        </li>
                    </ul>
                </template>

                <!-- Step 2: the items of the family -->
                <div v-if="!search.trim() && category" class="flex items-center gap-2">
                    <button type="button" class="btn-secondary btn-sm min-h-11" data-test="back-to-families" @click="categoryId = null">
                        <ArrowLeft class="size-4" aria-hidden="true" />{{ t('order.allFamilies') }}
                    </button>
                    <h2 class="section-title truncate text-lg">{{ category.name }}</h2>
                </div>
                <ul class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                    <li v-for="item in shownItems" :key="item.id">
                        <button
                            type="button"
                            class="relative flex min-h-[6.5rem] w-full flex-col justify-between gap-2 rounded-2xl bg-white p-3.5 text-left shadow-(--shadow-card) transition-[box-shadow,transform] duration-150 select-none hover:shadow-(--shadow-raise) active:scale-[0.97]"
                            :class="flashed === item.id ? 'animate-pop ring-2 ring-brand-500' : (draftQty[item.id] ? 'bg-brand-50/50 ring-2 ring-brand-500/45' : 'ring-1 ring-line hover:ring-line-strong')"
                            @click="addItem(item)"
                        >
                            <span class="pr-7 text-[0.9375rem] leading-snug font-semibold tracking-tight text-stone-900 [overflow-wrap:break-word] hyphens-auto">{{ item.name }}</span>
                            <span class="flex flex-wrap items-baseline gap-x-2">
                                <span class="num text-base font-semibold" :class="item.rule ? 'text-brand-700' : 'text-stone-600'">{{ money(item.price) }}</span>
                                <span v-if="item.rule && item.base_price !== item.price" class="num text-xs text-stone-400 line-through">{{ money(item.base_price) }}</span>
                            </span>
                            <span v-if="item.rule" class="inline-flex max-w-full items-center gap-1 truncate text-[0.6875rem] font-semibold text-brand-700"><Tag class="size-3 shrink-0" aria-hidden="true" /><span class="truncate">{{ item.rule.name }}</span></span>
                            <span v-if="draftQty[item.id]" class="num absolute top-2.5 right-2.5 grid size-7 place-items-center rounded-full bg-brand-600 text-xs font-bold text-white shadow-(--shadow-ember)" :aria-label="t('order.inTicket', { n: draftQty[item.id] })">{{ draftQty[item.id] }}</span>
                        </button>
                    </li>
                </ul>
            </div>

            <!-- ── Ticket ── -->
            <aside class="min-w-0 md:sticky md:top-24 md:self-start" :class="pane === 'ticket' || !can('orders.create') || !isOpen ? 'block' : 'hidden md:block'" :aria-label="t('order.ticket')">
                <div class="panel flex flex-col overflow-hidden md:max-h-[calc(100dvh-7.5rem)]">
                    <div class="surface-night flex items-center justify-between gap-3 px-4 py-3.5">
                        <h2 class="flex items-center gap-2 font-semibold tracking-tight text-white"><ChefHat class="size-5 text-brand-400" aria-hidden="true" />{{ t('order.ticket') }} · {{ order.table.name }}</h2>
                        <span class="text-sm text-night-400">{{ t('order.itemsN', itemCount) }}</span>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto">
                        <p v-if="notice" class="sr-only" role="status">{{ notice }}</p>

                        <!-- Not sent -->
                        <div v-if="drafts.length" class="p-3">
                            <h3 class="mb-1 flex items-center gap-2 px-1 text-sm font-semibold text-brand-700"><span class="size-2 rounded-full bg-brand-500" aria-hidden="true" />{{ t('order.notSent') }}</h3>
                            <ul class="divide-y divide-line/70">
                                <li v-for="line in drafts" :key="line.id" class="px-1 py-2.5">
                                    <div class="flex items-start justify-between gap-3">
                                        <button type="button" class="min-w-0 text-left" :disabled="!isOpen || !can('orders.edit_draft')" @click="openEditor(line)">
                                            <span class="block leading-snug font-medium break-words">{{ line.item_name }}</span>
                                            <span v-if="line.note" class="mt-0.5 block text-sm text-amber-800 italic">“{{ line.note }}”</span>
                                            <span v-if="line.price_overridden" class="mt-0.5 block text-xs text-stone-500">{{ t('order.manualPrice') }}</span>
                                            <span v-else-if="line.price_rule" class="mt-0.5 inline-flex items-center gap-1 text-xs font-medium text-brand-700"><Tag class="size-3" aria-hidden="true" />{{ line.price_rule }}</span>
                                        </button>
                                        <span class="num shrink-0 font-semibold">{{ money(line.qty * line.unit_price) }}</span>
                                    </div>
                                    <div v-if="isOpen" class="mt-2 flex items-center gap-1.5">
                                        <div class="flex items-center rounded-xl border border-line-strong bg-white shadow-(--shadow-card)">
                                            <button type="button" class="grid size-11 place-items-center rounded-l-xl text-stone-700 hover:bg-surface-2 active:bg-stone-100 disabled:opacity-35" :disabled="!can('orders.edit_draft') || line.qty <= 1" :aria-label="t('order.less', { name: line.item_name })" @click="changeQty(line, -1)"><Minus class="size-4" aria-hidden="true" /></button>
                                            <span class="num w-8 text-center text-base font-semibold" :aria-label="t('order.qty')">{{ line.qty }}</span>
                                            <button type="button" class="grid size-11 place-items-center rounded-r-xl text-stone-700 hover:bg-surface-2 active:bg-stone-100 disabled:opacity-35" :disabled="!can('orders.edit_draft')" :aria-label="t('order.more', { name: line.item_name })" @click="changeQty(line, 1)"><Plus class="size-4" aria-hidden="true" /></button>
                                        </div>
                                        <button v-if="can('orders.edit_draft')" type="button" class="btn-ghost btn-sm min-h-10" @click="openEditor(line)"><PencilLine class="size-4" aria-hidden="true" />{{ t('order.note') }}</button>
                                        <button v-if="isOpen && can('orders.send') && drafts.length > 1" type="button" class="btn-ghost btn-sm min-h-10" :disabled="pending > 0" data-test="send-one" @click="sendOne(line)"><Send class="size-4" aria-hidden="true" />{{ t('order.sendOne') }}</button>
                                        <button v-if="can('orders.void_draft')" type="button" class="btn-ghost btn-icon ml-auto min-h-10 min-w-10 text-red-700 hover:bg-red-50" :aria-label="t('order.remove', { name: line.item_name })" @click="removeLine(line)"><Trash2 class="size-4" aria-hidden="true" /></button>
                                    </div>
                                </li>
                            </ul>
                            <div v-if="isOpen && can('orders.send')" class="mt-2 px-1">
                                <label for="send-note" class="label text-sm">{{ t('order.sendNote') }}</label>
                                <input id="send-note" v-model="sendNote" maxlength="200" class="field min-h-10 text-sm" :placeholder="t('order.sendNotePlaceholder')" data-test="send-note">
                            </div>
                        </div>
                        <div v-else-if="isOpen && !hasSent" class="px-6 py-10 text-center">
                            <span class="mx-auto mb-3 grid size-14 place-items-center rounded-2xl bg-surface-2 text-stone-400 ring-1 ring-line"><Plus class="size-6" aria-hidden="true" /></span>
                            <p class="text-stone-600">{{ t('order.empty') }}</p>
                        </div>

                        <!-- Sent -->
                        <div v-for="batch in sentBatches" :key="batch.id" class="border-t border-line/70 p-3">
                            <div class="mb-1.5 flex items-center justify-between gap-2 px-1">
                                <span class="flex items-center gap-1.5 text-sm text-stone-600"><Send class="size-3.5" aria-hidden="true" />{{ t('order.sentAt', { time: time(batch.sent_at), name: batch.sent_by.name }) }}</span>
                                <button v-if="can('orders.reprint')" type="button" class="btn-ghost btn-sm min-h-9" :disabled="pending > 0" @click="reprint(batch)"><RotateCcw class="size-3.5" aria-hidden="true" />{{ t('order.reprint') }}</button>
                            </div>
                            <p v-if="batch.note" class="mb-1 px-1 text-sm text-amber-800 italic" data-test="batch-note">“{{ batch.note }}”</p>
                            <ul>
                                <li v-for="line in batch.lines" :key="line.id" class="flex items-center justify-between gap-2 rounded-lg px-1 py-1.5">
                                    <span class="min-w-0 break-words" :class="line.active_qty === 0 && 'text-stone-400 line-through'">
                                        <span class="num font-semibold">{{ line.active_qty ?? line.qty }}×</span> {{ line.item_name }}<span v-if="line.note" class="text-sm text-amber-800 italic"> “{{ line.note }}”</span>
                                        <span v-if="line.voided_qty" class="badge-bad ml-1.5 no-underline">{{ t('voids.voidedN', { n: line.voided_qty }) }}</span>
                                        <span v-if="line.price_rule && !line.price_overridden" class="ml-1.5 inline-flex items-center gap-0.5 text-xs font-medium text-brand-700 no-underline"><Tag class="size-3" aria-hidden="true" />{{ line.price_rule }}</span>
                                    </span>
                                    <span class="flex shrink-0 items-center gap-1.5">
                                        <span
                                            v-if="line.print"
                                            :class="[lineTone(line.print), 'whitespace-nowrap']"
                                            :title="[line.print.printer, line.print.error].filter(Boolean).join(' · ')"
                                            data-test="line-print"
                                        ><component :is="jobIcon[line.print.status]" class="size-3" aria-hidden="true" />{{ lineState(line.print) }}</span>
                                        <button
                                            v-if="can('orders.reprint') && line.print && (line.active_qty ?? line.qty) > 0"
                                            type="button"
                                            class="btn-ghost btn-icon min-h-9 min-w-9"
                                            :disabled="pending > 0"
                                            :aria-label="t('order.reprintOne', { name: line.item_name })"
                                            :title="t('order.reprintOne', { name: line.item_name })"
                                            data-test="reprint-one"
                                            @click="reprintLine(line)"
                                        ><RotateCcw class="size-3.5" aria-hidden="true" /></button>
                                        <span class="num text-sm">{{ money((line.active_qty ?? line.qty) * line.unit_price) }}</span>
                                        <button v-if="can('orders.void_sent') && isOpen && (line.active_qty ?? line.qty) > 0" type="button" class="btn-danger-soft btn-sm min-h-9 px-2.5" :aria-label="t('voids.voidItem', { name: line.item_name })" @click="openVoid(line)">{{ t('voids.void') }}</button>
                                    </span>
                                </li>
                            </ul>
                            <ul class="mt-1.5 flex flex-wrap gap-1.5 px-1">
                                <li v-for="job in batch.print_jobs" :key="job.id" :class="jobTone[job.status]">
                                    <component :is="jobIcon[job.status]" class="size-3" aria-hidden="true" />{{ job.printer }}<template v-if="job.copy_no"> ({{ t('order.copy', { n: job.copy_no }) }})</template> — {{ t(`order.job.${job.status}`) }}
                                </li>
                            </ul>
                        </div>
                    </div>

                    <!-- Totals and Send -->
                    <div class="border-t border-dashed border-line-strong bg-surface-2/70 p-4">
                        <div class="flex items-baseline justify-between px-1">
                            <span class="font-medium text-stone-500">{{ t('order.total') }}</span>
                            <span class="display-num text-[1.75rem] sm:text-[1.875rem]">{{ money(order.total) }}</span>
                        </div>
                        <button
                            v-if="drafts.length && isOpen && can('orders.send')"
                            type="button"
                            class="btn-brand btn-lg mt-3 hidden w-full md:flex"
                            :disabled="pending > 0"
                            @click="send"
                        >
                            <Send class="size-5" aria-hidden="true" />{{ t('order.send', drafts.length) }} · <span class="num">{{ money(draftTotal) }}</span>
                        </button>
                        <button v-if="isOpen && !hasSent && can('orders.void_draft')" type="button" class="mt-2 flex min-h-10 w-full items-center justify-center gap-1.5 text-sm font-medium text-red-700 hover:underline" @click="cancelOrder"><X class="size-4" aria-hidden="true" />{{ t('order.cancel') }}</button>
                    </div>
                </div>
            </aside>
        </div>

        <!-- ── Phone action bar ── -->
        <div v-if="order && isOpen" class="surface-night fixed inset-x-3 bottom-[max(0.75rem,env(safe-area-inset-bottom))] z-30 flex gap-2 rounded-[1.375rem] p-2 shadow-(--shadow-float) ring-1 ring-white/10 md:hidden">
            <button type="button" class="btn min-h-13 min-w-0 flex-1 bg-white/10 px-3 text-white ring-1 ring-white/15 active:bg-white/15" @click="pane = pane === 'menu' ? 'ticket' : 'menu'">
                <template v-if="pane === 'menu'"><ChefHat class="size-5 shrink-0" aria-hidden="true" /><span class="truncate">{{ t('order.viewOrder', { n: itemCount }) }} · <span class="num">{{ money(order.total) }}</span></span></template>
                <template v-else><ArrowLeft class="size-5" aria-hidden="true" />{{ t('order.backToMenu') }}</template>
            </button>
            <button v-if="can('orders.send')" type="button" class="btn-brand min-h-13 min-w-0 flex-1 px-3" :disabled="!drafts.length || pending > 0" @click="send">
                <Send class="size-5 shrink-0" aria-hidden="true" /><span class="truncate">{{ drafts.length ? t('order.send', drafts.length) : t('order.nothingToSend') }}</span>
            </button>
        </div>

        <BaseModal v-if="editing" :title="editing.line.item_name" size="sm" @close="editing = null">
            <form id="line-editor" class="space-y-4" novalidate @submit.prevent="saveEditor">
                <div>
                    <label for="lqty" class="label">{{ t('order.qty') }}</label>
                    <input id="lqty" v-model="editing.qty" type="number" min="1" max="999" inputmode="numeric" class="field num text-lg">
                </div>
                <div>
                    <label for="lnote" class="label">{{ t('order.noteLabel') }}</label>
                    <input id="lnote" v-model="editing.note" class="field" maxlength="120" :placeholder="t('order.notePlaceholder')">
                </div>
                <div v-if="can('pricing.override')">
                    <label for="lprice" class="label">{{ t('order.unitPrice', { currency: auth.settings.currency || 'RWF' }) }}</label>
                    <input id="lprice" v-model="editing.unit_price" type="number" min="0" step="1" inputmode="numeric" class="field num">
                    <p class="hint">{{ t('order.menuPrice', { price: money(editing.line.base_price) }) }}<template v-if="editing.line.price_rule"> · {{ t('order.rulePrice', { rule: editing.line.price_rule }) }}</template></p>
                </div>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="editing = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="line-editor" class="btn-primary" :disabled="!editing.qty || Number(editing.qty) < 1">{{ t('common.save') }}</button>
            </template>
        </BaseModal>

        <TransferDialog v-if="moving && order" :order="order" @close="moving = false" @moved="moved" />

        <VoidDialog
            v-if="voiding"
            :line="voiding"
            :reasons="voidReasons"
            :currency="auth.settings.currency || 'RWF'"
            :busy="voidBusy"
            :errors="voidErrors"
            :message="voidMessage"
            @close="voiding = null"
            @confirm="confirmVoid"
        />
    </section>
</template>
