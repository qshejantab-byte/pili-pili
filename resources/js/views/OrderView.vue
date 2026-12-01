<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute, useRouter } from 'vue-router';
import BaseModal from '../components/BaseModal.vue';
import VoidDialog from '../components/corrections/VoidDialog.vue';
import { api, ApiError } from '../api';
import { createSerialQueue } from '../composables/serialQueue';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';
import { uuid } from '../uuid';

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
let sendUuid = null; // kept until the server answers, so a retried Send can never send twice
let noticeTimer = null;

const can = (key) => auth.can(key);
// A billed order still takes items: the server reopens it and the next bill is a new version.
const isOpen = computed(() => ['open', 'billed'].includes(order.value?.status));
const canBill = computed(() => auth.can('bills.print', 'bills.reprint', 'payments.take', 'payments.confirm', 'orders.view_all'));
const categories = computed(() => menus.value.flatMap((m) => m.categories.map((c) => ({ ...c, menuName: m.name }))));
const category = computed(() => categories.value.find((c) => c.id === categoryId.value) ?? null);
const shownItems = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return category.value?.items ?? [];
    return categories.value.flatMap((c) => c.items).filter((i) => i.name.toLowerCase().includes(q));
});
const drafts = computed(() => order.value?.lines.filter((l) => l.status === 'draft') ?? []);
const draftTotal = computed(() => drafts.value.reduce((sum, l) => sum + l.qty * l.unit_price, 0));
const sentBatches = computed(() => (order.value?.batches ?? []).map((b) => ({
    ...b,
    lines: order.value.lines.filter((l) => l.send_batch_id === b.id),
})).reverse());
const hasSent = computed(() => order.value?.lines.some((l) => l.status === 'sent'));
const money = (n) => formatMoney(n, auth.settings.currency || 'RWF', locale.value);
const time = (iso) => new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit' });

function showNotice(text) {
    notice.value = text;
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
        const [o, m] = await Promise.all([api.get(`/orders/${orderId.value}`), can('orders.create') ? api.get('/pos/menu') : { data: [] }]);
        order.value = o;
        menus.value = m.data;
        categoryId.value = categories.value[0]?.id ?? null;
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
onUnmounted(() => clearInterval(pollTimer));

function addItem(item) {
    flashed.value = item.id;
    setTimeout(() => { if (flashed.value === item.id) flashed.value = null; }, 250);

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
            const result = await api.post(`/orders/${orderId.value}/send`, { client_uuid: sendUuid });
            sendUuid = null;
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

function reprint(batch) {
    if (!window.confirm(t('order.reprintConfirm'))) return;
    act(async () => {
        const result = await api.post(`/orders/${orderId.value}/batches/${batch.id}/reprint`);
        showNotice(t('order.reprinted'));
        return result.order;
    });
}

function cancelOrder() {
    if (!window.confirm(t('order.cancelConfirm'))) return;
    act(async () => {
        await api.post(`/orders/${orderId.value}/cancel`);
        router.replace({ name: 'service' });
    });
}
</script>

<template>
    <section class="pb-28 lg:pb-0">
        <div class="mb-3 flex flex-wrap items-center gap-3">
            <RouterLink :to="{ name: 'service' }" class="btn-secondary px-3">← {{ t('order.backToTables') }}</RouterLink>
            <div v-if="order" class="min-w-0">
                <h1 class="truncate text-2xl font-bold">{{ order.table.name }} <span class="text-lg font-semibold text-slate-500">#{{ order.number }}</span></h1>
                <p class="text-sm text-slate-600">{{ order.waiter.name }} · {{ t(`order.status.${order.status}`) }}</p>
            </div>
            <span v-if="pending" class="ml-auto text-sm text-slate-500" role="status">{{ t('order.saving') }}</span>
            <RouterLink v-if="order && canBill && (hasSent || order.status !== 'open')" :to="{ name: 'bill', params: { id: orderId } }" class="btn-primary ml-auto px-4">🧾 {{ t('order.billAndPay') }}</RouterLink>
        </div>

        <p v-if="message" class="mb-3 rounded-lg bg-red-50 p-3 text-red-800 ring-1 ring-red-200" role="alert">{{ message }}</p>
        <p v-if="notice" class="mb-3 rounded-lg bg-emerald-50 p-3 font-semibold text-emerald-800 ring-1 ring-emerald-200" role="status">{{ notice }}</p>
        <p v-if="order && !isOpen" class="mb-3 rounded-lg bg-slate-100 p-3 text-slate-700">{{ t('order.closed') }}</p>
        <p v-if="order?.status === 'billed'" class="mb-3 rounded-lg bg-sky-50 p-3 text-sky-900 ring-1 ring-sky-200">{{ t('order.billedHint') }}</p>

        <div v-if="order" class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_24rem]">
            <!-- ── Menu ── -->
            <div v-if="can('orders.create') && isOpen" class="min-w-0 space-y-3" :class="pane === 'menu' ? 'block' : 'hidden lg:block'">
                <label for="osearch" class="sr-only">{{ t('common.search') }}</label>
                <input id="osearch" v-model="search" type="search" class="field" :placeholder="t('menu.searchPlaceholder')" autocomplete="off">
                <div v-if="!search.trim()" class="flex gap-2 overflow-x-auto pb-1">
                    <button
                        v-for="c in categories"
                        :key="c.id"
                        type="button"
                        class="min-h-11 shrink-0 rounded-full px-4 font-medium"
                        :class="c.id === categoryId ? 'bg-sky-700 text-white' : 'bg-white ring-1 ring-slate-300'"
                        @click="categoryId = c.id"
                    >
                        {{ c.name }}
                    </button>
                </div>
                <p v-if="!categories.length" class="card text-slate-600">{{ t('order.menuEmpty') }}</p>
                <p v-else-if="search.trim() && !shownItems.length" class="text-slate-600">{{ t('menu.noResults') }}</p>
                <ul class="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4">
                    <li v-for="item in shownItems" :key="item.id">
                        <button
                            type="button"
                            class="flex min-h-20 w-full flex-col justify-between rounded-xl bg-white p-3 text-left shadow-sm ring-1 ring-slate-200 transition select-none active:scale-[0.97]"
                            :class="flashed === item.id && 'bg-sky-100 ring-2 ring-sky-500'"
                            @click="addItem(item)"
                        >
                            <span class="font-semibold leading-tight break-words">{{ item.name }}</span>
                            <span class="mt-1 text-sm text-slate-600 tabular-nums">{{ money(item.price) }}</span>
                        </button>
                    </li>
                </ul>
            </div>

            <!-- ── Ticket ── -->
            <aside class="min-w-0 lg:sticky lg:top-4 lg:self-start" :class="pane === 'ticket' || !can('orders.create') || !isOpen ? 'block' : 'hidden lg:block'">
                <div class="card space-y-4 p-3 sm:p-4">
                    <div v-if="drafts.length">
                        <h2 class="mb-2 font-semibold text-red-700">{{ t('order.notSent') }}</h2>
                        <ul class="divide-y divide-slate-100">
                            <li v-for="line in drafts" :key="line.id" class="py-2">
                                <div class="flex items-start justify-between gap-2">
                                    <button type="button" class="min-w-0 text-left" :disabled="!isOpen || !can('orders.edit_draft')" @click="openEditor(line)">
                                        <span class="block font-medium break-words">{{ line.item_name }}</span>
                                        <span v-if="line.note" class="block text-sm text-amber-800 italic">“{{ line.note }}”</span>
                                        <span v-if="line.price_overridden" class="block text-xs text-slate-500">{{ t('order.manualPrice') }}</span>
                                    </button>
                                    <span class="shrink-0 font-semibold tabular-nums">{{ money(line.qty * line.unit_price) }}</span>
                                </div>
                                <div v-if="isOpen" class="mt-2 flex items-center gap-2">
                                    <button type="button" class="btn-secondary min-h-11 w-11 px-0 text-xl" :disabled="!can('orders.edit_draft') || line.qty <= 1" :aria-label="t('order.less', { name: line.item_name })" @click="changeQty(line, -1)">−</button>
                                    <span class="w-8 text-center text-lg font-bold tabular-nums" :aria-label="t('order.qty')">{{ line.qty }}</span>
                                    <button type="button" class="btn-secondary min-h-11 w-11 px-0 text-xl" :disabled="!can('orders.edit_draft')" :aria-label="t('order.more', { name: line.item_name })" @click="changeQty(line, 1)">+</button>
                                    <button v-if="can('orders.edit_draft')" type="button" class="btn-secondary min-h-11 px-3 text-sm" @click="openEditor(line)">{{ t('order.note') }}</button>
                                    <button v-if="can('orders.void_draft')" type="button" class="btn-secondary ml-auto min-h-11 px-3 text-red-700" :aria-label="t('order.remove', { name: line.item_name })" @click="removeLine(line)">✕</button>
                                </div>
                            </li>
                        </ul>
                        <button
                            v-if="isOpen && can('orders.send')"
                            type="button"
                            class="btn-primary mt-3 hidden w-full text-lg lg:flex"
                            :disabled="pending > 0"
                            @click="send"
                        >
                            {{ t('order.send', drafts.length) }} · {{ money(draftTotal) }}
                        </button>
                    </div>
                    <p v-else-if="isOpen && !hasSent" class="text-slate-600">{{ t('order.empty') }}</p>

                    <div v-for="batch in sentBatches" :key="batch.id" class="rounded-lg bg-slate-50 p-3">
                        <div class="mb-1 flex items-center justify-between gap-2 text-sm text-slate-600">
                            <span>{{ t('order.sentAt', { time: time(batch.sent_at), name: batch.sent_by.name }) }}</span>
                            <button v-if="can('orders.reprint')" type="button" class="btn-secondary min-h-10 px-3 text-sm" :disabled="pending > 0" @click="reprint(batch)">{{ t('order.reprint') }}</button>
                        </div>
                        <ul>
                            <li v-for="line in batch.lines" :key="line.id" class="flex items-center justify-between gap-2 py-0.5">
                                <span class="min-w-0 break-words" :class="line.active_qty === 0 && 'text-slate-400 line-through'">
                                    <span class="font-semibold tabular-nums">{{ line.active_qty ?? line.qty }}×</span> {{ line.item_name }}<span v-if="line.note" class="text-sm text-amber-800 italic"> “{{ line.note }}”</span>
                                    <span v-if="line.voided_qty" class="ml-1 text-xs font-semibold text-red-700 no-underline">{{ t('voids.voidedN', { n: line.voided_qty }) }}</span>
                                </span>
                                <span class="flex shrink-0 items-center gap-2">
                                    <span class="tabular-nums">{{ money((line.active_qty ?? line.qty) * line.unit_price) }}</span>
                                    <button v-if="can('orders.void_sent') && isOpen && (line.active_qty ?? line.qty) > 0" type="button" class="btn-secondary min-h-10 px-2 text-xs text-red-700" :aria-label="t('voids.voidItem', { name: line.item_name })" @click="openVoid(line)">{{ t('voids.void') }}</button>
                                </span>
                            </li>
                        </ul>
                        <p class="mt-1 text-xs text-slate-500">
                            🖨 <span v-for="(job, i) in batch.print_jobs" :key="job.id">{{ i ? ', ' : '' }}{{ job.printer }}<template v-if="job.copy_no"> ({{ t('order.copy', { n: job.copy_no }) }})</template> — <span :class="job.status === 'dead' && 'font-semibold text-red-700'">{{ t(`order.job.${job.status}`) }}</span></span>
                        </p>
                    </div>

                    <div class="flex items-center justify-between border-t border-slate-200 pt-3 text-lg font-bold">
                        <span>{{ t('order.total') }}</span>
                        <span class="tabular-nums">{{ money(order.total) }}</span>
                    </div>

                    <button v-if="isOpen && !hasSent && can('orders.void_draft')" type="button" class="w-full text-sm text-red-700 underline" @click="cancelOrder">{{ t('order.cancel') }}</button>
                </div>
            </aside>
        </div>

        <!-- ── Phone bottom bar ── -->
        <div v-if="order && isOpen" class="fixed inset-x-0 bottom-0 z-30 flex gap-2 border-t border-slate-200 bg-white p-2 shadow-lg lg:hidden">
            <button
                type="button"
                class="btn-secondary flex-1 px-2"
                @click="pane = pane === 'menu' ? 'ticket' : 'menu'"
            >
                <template v-if="pane === 'menu'">{{ t('order.viewOrder', { n: order.lines.length }) }} · {{ money(order.total) }}</template>
                <template v-else>{{ t('order.backToMenu') }}</template>
            </button>
            <button v-if="can('orders.send')" type="button" class="btn-primary flex-1 px-2" :disabled="!drafts.length || pending > 0" @click="send">
                {{ drafts.length ? t('order.send', drafts.length) : t('order.nothingToSend') }}
            </button>
        </div>

        <BaseModal v-if="editing" :title="editing.line.item_name" @close="editing = null">
            <form class="space-y-4" novalidate @submit.prevent="saveEditor">
                <div>
                    <label for="lqty" class="label">{{ t('order.qty') }}</label>
                    <input id="lqty" v-model="editing.qty" type="number" min="1" max="999" inputmode="numeric" class="field text-lg">
                </div>
                <div>
                    <label for="lnote" class="label">{{ t('order.noteLabel') }}</label>
                    <input id="lnote" v-model="editing.note" class="field" maxlength="120" :placeholder="t('order.notePlaceholder')">
                </div>
                <div v-if="can('pricing.override')">
                    <label for="lprice" class="label">{{ t('order.unitPrice', { currency: auth.settings.currency || 'RWF' }) }}</label>
                    <input id="lprice" v-model="editing.unit_price" type="number" min="0" step="1" inputmode="numeric" class="field">
                    <p class="mt-1 text-sm text-slate-500">{{ t('order.menuPrice', { price: money(editing.line.base_price) }) }}</p>
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" class="btn-secondary" @click="editing = null">{{ t('common.cancel') }}</button>
                    <button type="submit" class="btn-primary" :disabled="!editing.qty || Number(editing.qty) < 1">{{ t('common.save') }}</button>
                </div>
            </form>
        </BaseModal>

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
