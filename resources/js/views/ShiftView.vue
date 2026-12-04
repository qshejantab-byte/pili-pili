<script setup>
import { Banknote, CircleCheck, CreditCard, History, Lock, Smartphone, Wallet } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import PageHeader from '../components/ui/PageHeader.vue';
import LoadingSpinner from '../components/ui/LoadingSpinner.vue';
import { api } from '../api';
import { confirmAction } from '../composables/feedback';
import { useForm } from '../composables/useForm';
import { formatMoney } from '../money';
import { useAuthStore } from '../stores/auth';

const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, errors, message, run } = useForm();

const shift = ref(null);
const history = ref([]);
const loaded = ref(false);
const float = ref('');
const counted = ref('');
const note = ref('');
const closedSummary = ref(null);

const money = (n) => formatMoney(n ?? 0, auth.settings.currency || 'RWF', locale.value);
const dateTime = (iso) => (iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' }) : '—');
const variance = computed(() => (counted.value === '' || !shift.value ? null : Number(counted.value) - shift.value.expected_cash));
const methodIcon = { cash: Banknote, momo: Smartphone, card: CreditCard };

async function load() {
    const [current, list] = await Promise.all([api.get('/shifts/current'), api.get('/shifts')]);
    shift.value = current.shift;
    history.value = list.data.filter((s) => s.status === 'closed');
    loaded.value = true;
}
onMounted(() => run(load));

async function open() {
    const result = await run(() => api.post('/shifts', { opening_float: Number(float.value) || 0 }));
    if (result) {
        float.value = '';
        closedSummary.value = null;
        await run(load);
    }
}

async function close() {
    const body = variance.value === 0 ? t('shift.closeConfirm') : `${t('shift.varianceIs', { amount: money(variance.value) })} ${t('shift.closeConfirm')}`;
    if (!await confirmAction({ title: t('shift.closeTitle'), body, confirm: t('shift.close'), tone: 'brand' })) return;
    const result = await run(() => api.post(`/shifts/${shift.value.id}/close`, { counted_cash: Number(counted.value), note: note.value || null }));
    if (result) {
        closedSummary.value = result.shift;
        counted.value = '';
        note.value = '';
        await run(load);
    }
}
</script>

<template>
    <section class="max-w-5xl">
        <PageHeader :title="t('shift.title')" :subtitle="shift ? t('shift.since', { time: dateTime(shift.opened_at) }) : null" />
        <p v-if="message" class="alert-bad mb-4" role="alert">{{ message }}</p>
        <LoadingSpinner v-if="!loaded && !message" :label="t('app.loading')" />

        <div v-if="closedSummary" class="alert-ok mb-5 flex-wrap" role="status">
            <CircleCheck class="size-5 shrink-0" aria-hidden="true" />
            <div class="flex-1">
                <p class="font-semibold">{{ t('shift.closed') }}</p>
                <p class="mt-1 text-sm">{{ t('shift.expected') }}: <strong class="num">{{ money(closedSummary.expected_cash) }}</strong> · {{ t('shift.counted') }}: <strong class="num">{{ money(closedSummary.counted_cash) }}</strong> ·
                    <span :class="closedSummary.variance === 0 ? '' : 'font-semibold text-red-800'">{{ t('shift.variance') }}: {{ money(closedSummary.variance) }}</span></p>
            </div>
        </div>

        <!-- No open shift -->
        <form v-if="loaded && !shift && auth.can('shifts.open_own')" class="panel max-w-lg" novalidate @submit.prevent="open">
            <div class="flex items-start gap-4 p-5">
                <span class="grid size-12 shrink-0 place-items-center rounded-xl bg-brand-50 text-brand-700"><Wallet class="size-6" aria-hidden="true" /></span>
                <div><h2 class="section-title text-lg">{{ t('shift.openTitle') }}</h2><p class="mt-1 text-sm text-stone-600">{{ t('shift.openHint') }}</p></div>
            </div>
            <div class="space-y-3 px-5 pb-5">
                <label for="sfloat" class="label">{{ t('shift.float') }}</label>
                <input id="sfloat" v-model="float" type="number" min="0" step="1" inputmode="numeric" class="field num min-h-13 text-xl" placeholder="0">
                <p v-if="errors.opening_float" class="error-text">{{ errors.opening_float }}</p>
                <button type="submit" class="btn-brand btn-lg w-full" :disabled="busy">{{ t('shift.open') }}</button>
            </div>
        </form>

        <!-- Open shift -->
        <div v-if="shift" class="grid gap-5 lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
            <div class="panel">
                <div class="panel-head"><h2 class="section-title">{{ t('shift.current') }}</h2><span class="badge-ok"><span class="size-1.5 rounded-full bg-emerald-500" aria-hidden="true" />{{ t('common.active') }}</span></div>
                <dl class="grid grid-cols-2 gap-px bg-stone-100">
                    <div class="bg-white p-4"><dt class="text-sm text-stone-600">{{ t('shift.float') }}</dt><dd class="num mt-1 text-lg font-semibold">{{ money(shift.opening_float) }}</dd></div>
                    <div v-for="m in ['cash', 'momo', 'card']" :key="m" class="bg-white p-4">
                        <dt class="flex items-center gap-1.5 text-sm text-stone-600"><component :is="methodIcon[m]" class="size-4" aria-hidden="true" />{{ t(`billing.methods.${m}`) }} <span class="num text-stone-400">({{ shift.totals[m].count }})</span></dt>
                        <dd class="num mt-1 text-lg font-semibold">{{ money(shift.totals[m].amount) }}<span v-if="shift.totals[m].tip" class="block text-xs font-normal text-stone-500">+ {{ t('billing.tip') }} {{ money(shift.totals[m].tip) }}</span></dd>
                    </div>
                </dl>
                <div class="p-4">
                    <p v-if="shift.pending" class="alert-warn mb-3 text-sm">{{ t('shift.pendingWarning', shift.pending) }}</p>
                    <div class="flex items-baseline justify-between rounded-xl bg-night-900 px-4 py-3 text-white">
                        <span class="font-semibold">{{ t('shift.expected') }}</span><span class="num text-2xl font-semibold">{{ money(shift.expected_cash) }}</span>
                    </div>
                </div>
            </div>

            <form v-if="auth.can('shifts.close_own')" class="panel" novalidate @submit.prevent="close">
                <div class="panel-head"><h2 class="section-title flex items-center gap-2"><Lock class="size-4 text-stone-500" aria-hidden="true" />{{ t('shift.closeTitle') }}</h2></div>
                <div class="space-y-4 p-4 sm:p-5">
                    <p class="text-sm text-stone-600">{{ t('shift.closeHint') }}</p>
                    <div>
                        <label for="scount" class="label">{{ t('shift.counted') }}</label>
                        <input id="scount" v-model="counted" type="number" min="0" step="1" inputmode="numeric" class="field num min-h-13 text-xl">
                    </div>
                    <p v-if="variance !== null" :class="variance === 0 ? 'alert-ok' : 'alert-bad'" class="font-semibold" role="status">
                        {{ variance === 0 ? t('shift.exact') : t('shift.varianceIs', { amount: money(variance) }) }}
                    </p>
                    <div>
                        <label for="snote" class="label">{{ t('shift.note') }}</label>
                        <input id="snote" v-model.trim="note" class="field" maxlength="255" :placeholder="t('shift.notePlaceholder')">
                        <p v-if="errors.note" class="error-text">{{ errors.note }}</p>
                    </div>
                    <button type="submit" class="btn-primary btn-lg w-full" :disabled="busy || counted === '' || (variance !== 0 && !note)">{{ t('shift.close') }}</button>
                </div>
            </form>
        </div>

        <div v-if="history.length" class="panel mt-5">
            <div class="panel-head"><h2 class="section-title flex items-center gap-2"><History class="size-4 text-stone-500" aria-hidden="true" />{{ t('shift.history') }}</h2></div>
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead><tr><th>{{ t('dayClose.drawer') }}</th><th>{{ t('shift.opened') }}</th><th>{{ t('shift.closedAt') }}</th><th class="text-right!">{{ t('dayClose.counted') }}</th><th class="text-right!">{{ t('dayClose.variance') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="s in history" :key="s.id">
                            <td class="font-medium">{{ s.user.name }}</td>
                            <td class="text-stone-600">{{ dateTime(s.opened_at) }}</td>
                            <td class="text-stone-600">{{ dateTime(s.closed_at) }}</td>
                            <td class="num text-right">{{ money(s.counted_cash) }}</td>
                            <td class="num text-right font-semibold" :class="s.variance === 0 ? 'text-emerald-700' : 'text-red-700'">{{ s.variance > 0 ? '+' : '' }}{{ money(s.variance) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</template>
