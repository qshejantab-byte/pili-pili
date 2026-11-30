<script setup>
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '../api';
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
const dateTime = (iso) => (iso ? new Date(iso).toLocaleString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—');
const variance = computed(() => (counted.value === '' || !shift.value ? null : Number(counted.value) - shift.value.expected_cash));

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
    if (!window.confirm(t('shift.closeConfirm'))) return;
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
    <section class="max-w-3xl space-y-4">
        <h1 class="text-2xl font-bold">{{ t('shift.title') }}</h1>
        <p v-if="message" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!loaded && !message" class="text-slate-600">{{ t('app.loading') }}</p>

        <div v-if="closedSummary" class="card space-y-1 bg-emerald-50 ring-emerald-200" role="status">
            <h2 class="text-lg font-semibold text-emerald-900">{{ t('shift.closed') }}</h2>
            <p>{{ t('shift.expected') }}: <strong class="tabular-nums">{{ money(closedSummary.expected_cash) }}</strong> · {{ t('shift.counted') }}: <strong class="tabular-nums">{{ money(closedSummary.counted_cash) }}</strong></p>
            <p :class="closedSummary.variance === 0 ? 'text-emerald-900' : 'font-semibold text-red-800'">{{ t('shift.variance') }}: {{ money(closedSummary.variance) }}</p>
        </div>

        <!-- No open shift -->
        <form v-if="loaded && !shift && auth.can('shifts.open_own')" class="card space-y-3" novalidate @submit.prevent="open">
            <h2 class="text-lg font-semibold">{{ t('shift.openTitle') }}</h2>
            <p class="text-sm text-slate-600">{{ t('shift.openHint') }}</p>
            <label for="sfloat" class="label">{{ t('shift.float') }}</label>
            <input id="sfloat" v-model="float" type="number" min="0" step="1" inputmode="numeric" class="field text-lg" placeholder="0">
            <p v-if="errors.opening_float" class="error-text">{{ errors.opening_float }}</p>
            <button type="submit" class="btn-primary w-full text-lg" :disabled="busy">{{ t('shift.open') }}</button>
        </form>

        <!-- Open shift -->
        <template v-if="shift">
            <div class="card space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-semibold">{{ t('shift.current') }}</h2>
                    <span class="text-sm text-slate-600">{{ t('shift.since', { time: dateTime(shift.opened_at) }) }}</span>
                </div>
                <dl class="grid gap-2 sm:grid-cols-2">
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-sm text-slate-600">{{ t('shift.float') }}</dt><dd class="text-lg font-semibold tabular-nums">{{ money(shift.opening_float) }}</dd></div>
                    <div v-for="m in ['cash', 'momo', 'card']" :key="m" class="rounded-lg bg-slate-50 p-3">
                        <dt class="text-sm text-slate-600">{{ t(`billing.methods.${m}`) }} ({{ shift.totals[m].count }})</dt>
                        <dd class="text-lg font-semibold tabular-nums">{{ money(shift.totals[m].amount) }}<span v-if="shift.totals[m].tip" class="text-sm font-normal text-slate-600"> + {{ t('billing.tip') }} {{ money(shift.totals[m].tip) }}</span></dd>
                    </div>
                </dl>
                <p v-if="shift.pending" class="rounded-lg bg-amber-50 p-2 text-sm text-amber-900">{{ t('shift.pendingWarning', shift.pending) }}</p>
                <div class="flex justify-between rounded-lg bg-slate-900 px-3 py-2 text-lg font-bold text-white">
                    <span>{{ t('shift.expected') }}</span><span class="tabular-nums">{{ money(shift.expected_cash) }}</span>
                </div>
            </div>

            <form v-if="auth.can('shifts.close_own')" class="card space-y-3" novalidate @submit.prevent="close">
                <h2 class="text-lg font-semibold">{{ t('shift.closeTitle') }}</h2>
                <p class="text-sm text-slate-600">{{ t('shift.closeHint') }}</p>
                <label for="scount" class="label">{{ t('shift.counted') }}</label>
                <input id="scount" v-model="counted" type="number" min="0" step="1" inputmode="numeric" class="field text-lg">
                <p v-if="variance !== null" class="font-semibold" :class="variance === 0 ? 'text-emerald-800' : 'text-red-800'" role="status">
                    {{ variance === 0 ? t('shift.exact') : t('shift.varianceIs', { amount: money(variance) }) }}
                </p>
                <div>
                    <label for="snote" class="label">{{ t('shift.note') }}</label>
                    <input id="snote" v-model.trim="note" class="field" maxlength="255" :placeholder="t('shift.notePlaceholder')">
                    <p v-if="errors.note" class="error-text">{{ errors.note }}</p>
                </div>
                <button type="submit" class="btn-primary w-full" :disabled="busy || counted === '' || (variance !== 0 && !note)">{{ t('shift.close') }}</button>
            </form>
        </template>

        <div v-if="history.length" class="card space-y-2">
            <h2 class="text-lg font-semibold">{{ t('shift.history') }}</h2>
            <ul class="divide-y divide-slate-100 text-sm">
                <li v-for="s in history" :key="s.id" class="flex flex-wrap justify-between gap-2 py-2">
                    <span>{{ s.user.name }} · {{ dateTime(s.opened_at) }} → {{ dateTime(s.closed_at) }}</span>
                    <span class="tabular-nums">{{ money(s.counted_cash) }} <span :class="s.variance === 0 ? 'text-emerald-700' : 'font-semibold text-red-700'">({{ s.variance > 0 ? '+' : '' }}{{ money(s.variance) }})</span></span>
                </li>
            </ul>
        </div>
    </section>
</template>
