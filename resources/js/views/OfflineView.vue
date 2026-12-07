<script setup>
import { ArrowLeft, ArrowRightLeft, Banknote, CloudOff, LogOut, Minus, Plus, Printer, Send, Trash2 } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from '../components/BaseModal.vue';
import ConnectionStatus from '../components/ConnectionStatus.vue';
import VoidDialog from '../components/corrections/VoidDialog.vue';
import PinPad from '../components/PinPad.vue';
import AuthShell from '../components/ui/AuthShell.vue';
import ToastHost from '../components/ui/ToastHost.vue';
import { online } from '../composables/connection';
import { toast } from '../composables/feedback';
import { formatMoney, naturalCompare } from '../money';
import { agent, AgentError, agentRequest, checkAgent, loadAgentConfig, setAgentSession, uuid } from '../offline/agent';
import { setLocale } from '../i18n';

/**
 * Offline service (Phase 7): the screen staff use while the internet is down, served by the venue agent.
 * Only what is safe offline is offered; everything is saved by the agent before it answers.
 */
const { t, locale } = useI18n();
const phase = ref('checking'); // checking | not_configured | unreachable | login | ready
const busy = ref(false);
const error = ref(null);

const username = ref('');
const pin = ref('');
const tables = ref([]);
const menu = ref([]);
const businessDate = ref(null);
const order = ref(null);
const category = ref(null);
const paying = ref(null); // the bill being paid
const amount = ref(0);
const tendered = ref(0);

const user = computed(() => agent.user);
const can = (p) => !!user.value && (user.value.is_owner || user.value.permissions.includes(p));
const money = (n) => formatMoney(n, 'RWF', locale.value);
const sortedTables = computed(() => [...tables.value].sort((a, b) => naturalCompare(a.name, b.name)));
const categories = computed(() => menu.value.flatMap((m) => m.categories));
const items = computed(() => categories.value.find((c) => c.id === category.value)?.items ?? []);
const drafts = computed(() => (order.value?.lines ?? []).filter((l) => l.status === 'draft').length);
const change = computed(() => Math.max(0, (tendered.value || 0) - (amount.value || 0)));

function message(e) {
    if (e instanceof AgentError) return t(`offline.errors.${e.code}`, e.body?.message || t('offline.errors.agent_error'));
    return t('offline.errors.agent_error');
}

async function act(fn) {
    if (busy.value) return undefined;
    busy.value = true;
    error.value = null;
    try {
        return await fn();
    } catch (e) {
        error.value = message(e);
        if (e instanceof AgentError && e.status === 401 && e.code === 'unauthenticated') phase.value = 'login';
        return undefined;
    } finally {
        busy.value = false;
    }
}

async function start() {
    await loadAgentConfig();
    if (!agent.url || !agent.device) {
        phase.value = 'not_configured';
        return;
    }
    if (!await checkAgent()) {
        phase.value = 'unreachable';
        return;
    }
    if (agent.token) {
        try {
            agent.user = await agentRequest('GET', '/v1/me');
            await loadAll();
            phase.value = 'ready';
            return;
        } catch {
            setAgentSession(null, null);
        }
    }
    phase.value = 'login';
}

async function login() {
    if (!username.value || pin.value.length < 4) return;
    const result = await act(() => agentRequest('POST', '/v1/login', { username: username.value, pin: pin.value }));
    pin.value = '';
    if (!result) return;
    setAgentSession(result.token, result.user);
    setLocale(result.user.locale);
    await act(loadAll);
    phase.value = 'ready';
}

async function logout() {
    await act(() => agentRequest('POST', '/v1/logout', {}));
    setAgentSession(null, null);
    order.value = null;
    phase.value = 'login';
}

async function loadAll() {
    const [tbl, mnu] = await Promise.all([agentRequest('GET', '/v1/tables'), agentRequest('GET', '/v1/menu')]);
    tables.value = tbl.data;
    businessDate.value = tbl.business_date;
    menu.value = mnu.data;
    category.value ??= categories.value[0]?.id ?? null;
}

/** Phase 8: the stock estimate (stock.view). Loaded when opened; the agent never claims it is the real level. */
const stock = ref(null);
const time = (iso) => new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Africa/Kigali' });
async function loadStock() {
    stock.value = (await act(() => agentRequest('GET', '/v1/stock'))) ?? stock.value;
}

async function refreshTables() {
    const tbl = await agentRequest('GET', '/v1/tables');
    tables.value = tbl.data;
}

async function openTable(table) {
    const doc = await act(() => (table.order
        ? agentRequest('GET', `/v1/orders/${table.order.key}`)
        : agentRequest('POST', `/v1/tables/${table.id}/order`, { uuid: uuid() })));
    if (doc) order.value = doc;
}

async function applyChange(path, body, done) {
    const doc = await act(() => agentRequest(path.method, path.url, { ...body, uuid: uuid() }));
    if (doc) {
        order.value = doc;
        if (done) toast(done, 'ok');
    }
    return doc;
}

const base = () => `/v1/orders/${order.value.key}`;
const add = (item) => applyChange({ method: 'POST', url: `${base()}/lines` }, { item_id: item.id, qty: 1 });
const setQty = (line, qty) => (qty < 1
    ? applyChange({ method: 'POST', url: `${base()}/lines/${line.key}/remove` }, {})
    : applyChange({ method: 'PATCH', url: `${base()}/lines/${line.key}` }, { qty }));
const remove = (line) => applyChange({ method: 'POST', url: `${base()}/lines/${line.key}/remove` }, {});
const sendNote = ref('');
async function send() {
    const doc = await applyChange({ method: 'POST', url: `${base()}/send` }, { note: sendNote.value || null }, t('offline.sentToast'));
    if (doc) sendNote.value = '';
}
const bill = () => applyChange({ method: 'POST', url: `${base()}/bill` }, {}, t('offline.billToast'));

function startPay(b) {
    paying.value = b;
    amount.value = b.balance;
    tendered.value = b.balance;
}

async function pay() {
    const doc = await applyChange({ method: 'POST', url: `${base()}/bills/${paying.value.key}/cash` }, { amount: amount.value, tendered: tendered.value }, t('offline.paidToast'));
    if (doc) paying.value = null;
}

/** Void of sent units (orders.void_sent), only while the order has no bill. Same dialog and rules as online. */
const voiding = ref(null);
const voidReasons = ref([]);
const voidErrors = ref({});
let voidUuid = null;
let voidLine = null;
const canVoid = computed(() => can('orders.void_sent') && order.value?.status === 'open' && !order.value?.bills.length);
async function openVoid(line) {
    voidErrors.value = {};
    error.value = null;
    // The request id is kept only to retry the same line after a lost answer: another line is another void.
    if (voidLine !== line.key) voidUuid = null;
    voidLine = line.key;
    if (!voidReasons.value.length) voidReasons.value = (await act(() => agentRequest('GET', '/v1/void-reasons')))?.data ?? [];
    voiding.value = { id: line.key, item_name: line.item_name, active_qty: line.qty, unit_price: line.unit_price, has_stock: !!line.has_stock };
}
async function confirmVoid(body) {
    voidUuid ??= uuid();
    voidErrors.value = {};
    const doc = await act(() => agentRequest('POST', `${base()}/lines/${voiding.value.id}/void`, { ...body, uuid: voidUuid }));
    if (doc) {
        order.value = doc;
        voiding.value = null;
        voidUuid = null;
        toast(t('offline.voidedToast'), 'ok');
        if (doc.status === 'void') await back(); // everything was voided: the order is closed and the table is free
    }
}

/** Move to a free table (orders.transfer). No ticket prints; the cloud records it when it syncs. */
const moving = ref(false);
const moveTable = ref(null);
const moveReason = ref('');
const freeTables = computed(() => sortedTables.value.filter((tb) => tb.status === 'free' && tb.can_serve && tb.id !== order.value?.table.id));
async function startMove() {
    await act(refreshTables);
    moveTable.value = null;
    moveReason.value = '';
    moving.value = true;
}
async function move() {
    const to = freeTables.value.find((tb) => tb.id === moveTable.value);
    const doc = await applyChange({ method: 'POST', url: `${base()}/transfer` }, { table_id: moveTable.value, reason: moveReason.value }, t('offline.movedToast', { table: to?.name ?? '' }));
    if (doc) moving.value = false;
}

async function back() {
    order.value = null;
    sendNote.value = '';
    error.value = null;
    await act(refreshTables);
}

function returnOnline() {
    window.location.assign('/');
}

let poll = null;
onMounted(() => {
    start();
    // Keep the table list fresh (another device may be working too).
    poll = setInterval(() => {
        if (phase.value === 'ready' && !order.value && !busy.value) refreshTables().catch(() => {});
    }, 15000);
});
onUnmounted(() => clearInterval(poll));
watch(() => agent.reachable, (now) => {
    if (now && phase.value === 'unreachable') start();
});
</script>

<template>
    <div class="min-h-dvh bg-stone-100">
        <!-- Sign-in and set-up states -->
        <AuthShell v-if="phase !== 'ready'" :venue="t('offline.title')" :tagline="t('offline.intro')">
            <div class="space-y-5">
                <div class="flex items-center justify-between gap-2">
                    <h1 class="text-[1.5rem] font-semibold">{{ t('offline.signIn') }}</h1>
                    <ConnectionStatus />
                </div>
                <p v-if="online" class="alert-ok text-sm" role="status">
                    {{ t('offline.backOnline') }}
                    <button type="button" class="btn-secondary btn-sm mt-2" @click="returnOnline">{{ t('offline.returnOnline') }}</button>
                </p>
                <p v-if="phase === 'checking'" class="text-stone-600">{{ t('offline.checking') }}</p>
                <p v-else-if="phase === 'not_configured'" class="alert-warn" role="alert">{{ t('offline.notConfigured') }}</p>
                <div v-else-if="phase === 'unreachable'" class="space-y-3">
                    <p class="alert-bad" role="alert">{{ t('offline.unreachable') }}</p>
                    <button type="button" class="btn-secondary" @click="start">{{ t('app.retry') }}</button>
                </div>
                <form v-else class="space-y-5" novalidate @submit.prevent="login">
                    <div>
                        <label for="off-username" class="label">{{ t('login.username') }}</label>
                        <input id="off-username" v-model.trim="username" class="field" autocomplete="username" autocapitalize="none" spellcheck="false" required>
                    </div>
                    <PinPad id="off-pin" v-model="pin" :label="t('login.pin')" @submit="login" />
                    <p v-if="error" class="alert-bad text-sm" role="alert">{{ error }}</p>
                    <button type="submit" class="btn-brand btn-lg w-full" :disabled="busy || !username || pin.length < 4">{{ t('login.submit') }}</button>
                </form>
            </div>
        </AuthShell>

        <!-- Working offline -->
        <div v-else class="mx-auto max-w-[90rem] px-4 pt-4 pb-28 sm:px-6 md:px-8">
            <header class="mb-4 flex flex-wrap items-center gap-2">
                <CloudOff class="size-5 text-amber-700" aria-hidden="true" />
                <h1 class="text-lg font-semibold">{{ t('offline.title') }}</h1>
                <ConnectionStatus />
                <span class="ml-auto text-sm text-stone-600">{{ user?.name }}</span>
                <button type="button" class="btn-ghost btn-sm" @click="logout"><LogOut class="size-4" aria-hidden="true" />{{ t('offline.signOut') }}</button>
            </header>
            <p v-if="online" class="alert-ok mb-4 flex flex-wrap items-center gap-3 text-sm" role="status">
                <span class="flex-1">{{ t('offline.backOnline') }}</span>
                <button type="button" class="btn-secondary btn-sm" @click="returnOnline">{{ t('offline.returnOnline') }}</button>
            </p>
            <p v-else class="alert-warn mb-4 text-sm">{{ t('offline.unavailable') }}</p>
            <p v-if="error" class="alert-bad mb-4 text-sm" role="alert">{{ error }}</p>

            <!-- Tables -->
            <section v-if="!order" :aria-label="t('offline.tables')">
                <h2 class="section-title mb-3">{{ t('offline.tables') }} <span v-if="businessDate" class="text-sm font-normal text-stone-500">· {{ businessDate }}</span></h2>
                <ul class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    <li v-for="tb in sortedTables" :key="tb.id">
                        <button
                            type="button"
                            class="card flex h-24 w-full flex-col items-start justify-between text-left disabled:opacity-50"
                            :class="tb.status === 'open' ? 'ring-2 ring-sky-400' : tb.status === 'billed' ? 'ring-2 ring-amber-400' : ''"
                            :disabled="busy || (!tb.order && !(tb.can_serve && can('orders.create')))"
                            :data-test="`table-${tb.name}`"
                            @click="openTable(tb)"
                        >
                            <span class="text-lg font-semibold">{{ tb.name }}</span>
                            <span class="text-sm text-stone-600">
                                {{ t(`offline.${tb.status}`) }}<template v-if="tb.order"> · #{{ tb.order.number }} · {{ money(tb.order.total) }}</template>
                            </span>
                        </button>
                    </li>
                </ul>

                <!-- Phase 8: stock as an estimate only (last level from the cloud − what was used here since) -->
                <details v-if="can('stock.view')" class="panel mt-6" data-test="offline-stock" @toggle="$event.target.open && loadStock()">
                    <summary class="cursor-pointer px-4 py-3 font-semibold">{{ t('stock.offline.title') }}</summary>
                    <div v-if="stock" class="border-t border-line px-4 py-3">
                        <p class="text-sm text-stone-700">{{ stock.as_of ? t('stock.offline.asOf', { time: time(stock.as_of) }) : '' }}</p>
                        <p class="hint mb-2">{{ t('stock.offline.note') }}</p>
                        <div class="overflow-x-auto">
                            <table class="data-table">
                                <thead><tr><th /><th class="text-right!">{{ t('stock.offline.lastKnown') }}</th><th class="text-right!">{{ t('stock.offline.usedOffline') }}</th><th class="text-right!">{{ t('stock.offline.estimate') }}</th></tr></thead>
                                <tbody>
                                    <tr v-for="s in stock.items" :key="s.id">
                                        <td class="font-medium">{{ s.name }} <span class="text-stone-400">({{ t(`stock.units.${s.unit}`) }})</span></td>
                                        <td class="num text-right">{{ s.status_then === 'unknown' ? t('stock.offline.unknown') : s.last_known }}</td>
                                        <td class="num text-right">{{ s.used_offline }}</td>
                                        <td class="num text-right" :class="{ 'font-semibold text-amber-800': s.low }">{{ s.estimate ?? '—' }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </details>
            </section>

            <!-- One order -->
            <section v-else class="grid gap-4 lg:grid-cols-[1fr_24rem]">
                <div class="panel order-2 p-4 lg:order-1">
                    <h2 class="section-title mb-3">{{ t('offline.menu') }}</h2>
                    <div class="scroll-row mb-3 flex gap-2">
                        <button
                            v-for="c in categories"
                            :key="c.id"
                            type="button"
                            class="btn-sm shrink-0"
                            :class="c.id === category ? 'btn-primary' : 'btn-secondary'"
                            @click="category = c.id"
                        >{{ c.name }}</button>
                    </div>
                    <ul class="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4">
                        <li v-for="it in items" :key="it.id">
                            <button type="button" class="card w-full p-3 text-left" :disabled="busy || !can('orders.create') || order.status === 'paid'" :data-test="`item-${it.name}`" @click="add(it)">
                                <span class="block font-medium">{{ it.name }}</span>
                                <span class="num text-sm text-stone-600">{{ money(it.unit_price) }}</span>
                                <span v-if="it.price_rule" class="badge-brand mt-1">{{ it.price_rule }}</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <aside class="panel order-1 p-4 lg:order-2">
                    <div class="mb-3 flex items-center gap-2">
                        <button type="button" class="btn-ghost btn-sm" @click="back"><ArrowLeft class="size-4" aria-hidden="true" />{{ t('offline.back') }}</button>
                        <h2 class="section-title flex-1 text-right">{{ order.table.name }} · {{ t('offline.order', { number: order.number }) }}</h2>
                    </div>
                    <p v-if="!order.id" class="badge-warn mb-3">{{ t('offline.orderOffline') }}</p>
                    <p v-if="!order.lines.length" class="text-sm text-stone-600">{{ t('offline.noItems') }}</p>
                    <ul class="divide-y divide-line/70">
                        <li v-for="l in order.lines" :key="l.key" class="flex items-center gap-2 py-2" :data-test="`line-${l.item_name}`">
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium">{{ l.qty }} × {{ l.item_name }}</p>
                                <p class="text-xs" :class="l.status === 'draft' ? 'text-amber-700' : 'text-stone-500'">
                                    {{ l.status === 'draft' ? t('offline.draft') : t('offline.sent') }} · {{ money(l.unit_price) }}
                                    <template v-if="l.price_rule"> · {{ l.price_rule }}</template>
                                </p>
                            </div>
                            <template v-if="l.status === 'draft'">
                                <button type="button" class="btn-icon btn-secondary" :aria-label="t('offline.less')" :disabled="busy || !can('orders.edit_draft')" @click="setQty(l, l.qty - 1)"><Minus class="size-4" /></button>
                                <button type="button" class="btn-icon btn-secondary" :aria-label="t('offline.more')" :disabled="busy || !can('orders.edit_draft')" @click="setQty(l, l.qty + 1)"><Plus class="size-4" /></button>
                                <button type="button" class="btn-icon btn-danger-soft" :aria-label="t('offline.remove')" :disabled="busy || !can('orders.void_draft')" @click="remove(l)"><Trash2 class="size-4" /></button>
                            </template>
                            <template v-else>
                                <span class="num text-sm">{{ money(l.qty * l.unit_price) }}</span>
                                <button v-if="canVoid" type="button" class="btn-danger-soft btn-sm min-h-9 px-2.5" :data-test="`void-${l.item_name}`" :aria-label="t('offline.voidItem', { name: l.item_name })" :disabled="busy" @click="openVoid(l)">{{ t('offline.void') }}</button>
                            </template>
                        </li>
                    </ul>
                    <div class="mt-3 flex justify-between border-t border-line pt-3 font-semibold">
                        <span>{{ t('offline.total') }}</span><span class="num">{{ money(order.total) }}</span>
                    </div>

                    <div v-for="b in order.bills" :key="b.key" class="mt-3 rounded-lg bg-surface-2 p-3 text-sm">
                        <p class="font-medium">{{ b.label }} <span class="badge-neutral ml-1">{{ t(`offline.${b.status === 'paid' ? 'paid' : 'billed'}`) }}</span></p>
                        <p class="flex justify-between"><span>{{ t('offline.subtotal') }}</span><span class="num">{{ money(b.subtotal) }}</span></p>
                        <p v-if="b.service_charge" class="flex justify-between"><span>{{ t('offline.service', { percent: b.service_charge_bp / 100 }) }}</span><span class="num">{{ money(b.service_charge) }}</span></p>
                        <p class="flex justify-between font-semibold"><span>{{ t('offline.balance') }}</span><span class="num">{{ money(b.balance) }}</span></p>
                        <p v-if="b.offline" class="mt-1 text-xs text-stone-500">{{ t('offline.billLater') }}</p>
                        <button v-if="b.status === 'open' && can('payments.take')" type="button" class="btn-brand mt-2 w-full" :disabled="busy || !user.has_open_shift" @click="startPay(b)">
                            <Banknote class="size-4" aria-hidden="true" />{{ t('offline.pay') }}
                        </button>
                        <p v-if="b.status === 'open' && can('payments.take') && !user.has_open_shift" class="mt-1 text-xs text-amber-800">{{ t('offline.noShift') }}</p>
                    </div>

                    <p v-if="can('orders.void_sent') && order.bills.length && order.lines.some((l) => l.status === 'sent')" class="mt-2 text-xs text-stone-500">{{ t('offline.voidNeedsBill') }}</p>
                    <div v-if="drafts && can('orders.send')" class="mt-4">
                        <label for="off-send-note" class="label">{{ t('offline.sendNote') }}</label>
                        <input id="off-send-note" v-model.trim="sendNote" class="field" maxlength="200" data-test="send-note" :placeholder="t('offline.sendNotePlaceholder')">
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-2">
                        <button type="button" class="btn-brand" :disabled="busy || !drafts || !can('orders.send')" data-test="send" @click="send">
                            <Send class="size-4" aria-hidden="true" />{{ t('offline.send') }}<span v-if="drafts"> ({{ drafts }})</span>
                        </button>
                        <button type="button" class="btn-secondary" :disabled="busy || drafts > 0 || !order.lines.length || order.bills.length > 0 || !can('bills.print')" data-test="bill" @click="bill">
                            <Printer class="size-4" aria-hidden="true" />{{ t('offline.bill') }}
                        </button>
                    </div>
                    <button v-if="can('orders.transfer') && ['open', 'billed'].includes(order.status)" type="button" class="btn-ghost btn-sm mt-2 w-full" data-test="move" :disabled="busy" @click="startMove">
                        <ArrowRightLeft class="size-4" aria-hidden="true" />{{ t('offline.move') }}
                    </button>
                </aside>
            </section>
        </div>

        <BaseModal v-if="paying" :title="t('offline.pay')" size="sm" @close="paying = null">
            <form id="off-pay" class="space-y-3" novalidate @submit.prevent="pay">
                <p class="text-lg font-semibold">{{ t('offline.balance') }}: <span class="num">{{ money(paying.balance) }}</span></p>
                <div>
                    <label for="off-amount" class="label">{{ t('offline.amount') }}</label>
                    <input id="off-amount" v-model.number="amount" type="number" inputmode="numeric" min="1" :max="paying.balance" class="field num">
                </div>
                <div>
                    <label for="off-tendered" class="label">{{ t('offline.tendered') }}</label>
                    <input id="off-tendered" v-model.number="tendered" type="number" inputmode="numeric" min="1" class="field num">
                </div>
                <p class="text-lg font-semibold" data-test="change">{{ t('offline.change', { amount: money(change) }) }}</p>
                <p v-if="error" class="alert-bad text-sm" role="alert">{{ error }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="paying = null">{{ t('common.cancel') }}</button>
                <button type="submit" form="off-pay" class="btn-brand" :disabled="busy || !amount || tendered < amount">{{ t('offline.confirmPay') }}</button>
            </template>
        </BaseModal>
        <VoidDialog v-if="voiding" :line="voiding" :reasons="voidReasons" :busy="busy" :errors="voidErrors" :message="error" @close="voiding = null" @confirm="confirmVoid" />

        <BaseModal v-if="moving" :title="t('offline.moveTitle', { number: order?.number })" size="sm" @close="moving = false">
            <form id="off-move" class="space-y-4" novalidate @submit.prevent="move">
                <fieldset>
                    <legend class="label">{{ t('offline.moveTo') }}</legend>
                    <div v-if="freeTables.length" class="flex flex-wrap gap-2">
                        <button v-for="tb in freeTables" :key="tb.id" type="button" class="chip min-h-11" :aria-pressed="moveTable === tb.id" :data-test="`move-${tb.name}`" @click="moveTable = tb.id">{{ tb.name }}</button>
                    </div>
                    <p v-else class="text-sm text-stone-600">{{ t('offline.moveNone') }}</p>
                </fieldset>
                <div>
                    <label for="off-move-reason" class="label">{{ t('offline.moveReason') }}</label>
                    <input id="off-move-reason" v-model.trim="moveReason" class="field" maxlength="255" data-test="move-reason" :placeholder="t('offline.moveReasonPlaceholder')">
                </div>
                <p v-if="error" class="alert-bad text-sm" role="alert">{{ error }}</p>
            </form>
            <template #footer>
                <button type="button" class="btn-secondary" @click="moving = false">{{ t('common.cancel') }}</button>
                <button type="submit" form="off-move" class="btn-brand" :disabled="busy || !moveTable || moveReason.length < 3">{{ t('offline.moveConfirm') }}</button>
            </template>
        </BaseModal>
        <ToastHost />
    </div>
</template>
