<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { confirmAction } from '../composables/feedback';
import BaseModal from '../components/BaseModal.vue';
import { api } from '../api';
import { useForm } from '../composables/useForm';
import { useAuthStore } from '../stores/auth';

const REFRESH_MS = 10000;

const { t, locale } = useI18n();
const auth = useAuthStore();
const { busy, message, run } = useForm();

const health = ref(null);
const preview = ref(null); // { job, lines }
const moving = ref(null); // job being moved
let timer = null;

const canManage = computed(() => auth.can('printers.manage'));
const canRetry = computed(() => auth.can('printers.manage', 'orders.reprint'));
const onlineAgents = computed(() => health.value?.agents.filter((a) => a.online) ?? []);
const time = (iso) => (iso ? new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' }) : '—');

async function load() {
    health.value = await api.get('/printers/health');
}
function refresh() {
    if (document.visibilityState === 'visible' && !preview.value && !moving.value) load().catch(() => {});
}
onMounted(() => {
    run(load);
    timer = setInterval(refresh, REFRESH_MS);
});
onUnmounted(() => clearInterval(timer));

async function retry(job, printerId = null) {
    if (await run(() => api.post(`/print-jobs/${job.id}/retry`, printerId ? { printer_id: printerId } : {}))) {
        moving.value = null;
        await run(load);
    }
}

async function cancel(job) {
    if (!await confirmAction({ title: t('common.areYouSure'), body: t('printStatus.cancelConfirm'), confirm: t('common.confirm'), tone: 'danger' })) return;
    if (await run(() => api.post(`/print-jobs/${job.id}/cancel`))) await run(load);
}

async function showPreview(job) {
    const data = await run(() => api.get(`/print-jobs/${job.id}/preview`));
    if (data) preview.value = { job, lines: data.lines };
}

const stateClass = {
    online: 'bg-emerald-50 text-emerald-800 ring-emerald-200',
    offline: 'bg-red-50 text-red-800 ring-red-200',
    paper_out: 'bg-amber-50 text-amber-800 ring-amber-200',
    unknown: 'bg-stone-100 text-stone-700',
};
</script>

<template>
    <section class="space-y-4">
        <h1 class="text-[1.5rem] leading-tight font-semibold sm:text-[1.75rem]">{{ t('printStatus.title') }}</h1>
        <p v-if="message" class="error-text" role="alert">{{ message }}</p>
        <p v-if="!health && !message" class="text-stone-600">{{ t('app.loading') }}</p>

        <template v-if="health">
            <!-- Print service -->
            <div class="card space-y-2">
                <h2 class="section-title text-lg">{{ t('printStatus.service') }}</h2>
                <p v-if="!health.agents.length" class="rounded-lg bg-amber-50 p-3 text-amber-900">{{ t('printStatus.noAgent') }}</p>
                <p v-else-if="!onlineAgents.length" class="alert-bad font-semibold" role="alert">{{ t('printStatus.agentOffline') }}</p>
                <ul class="divide-y divide-stone-100">
                    <li v-for="a in health.agents" :key="a.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span class="font-medium">{{ a.name }} <span v-if="a.hostname" class="text-sm text-stone-500">({{ a.hostname }})</span></span>
                        <span class="text-sm">
                            <span class="rounded-full px-2 py-0.5 font-semibold" :class="a.online ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-red-50 text-red-800 ring-red-200'">
                                {{ a.online ? t('printStatus.online') : t('printStatus.offline') }}
                            </span>
                            · {{ t('printStatus.lastSeen', { time: time(a.last_seen_at) }) }}
                            <template v-if="a.outbox_pending"> · {{ t('printStatus.outbox', { n: a.outbox_pending }) }}</template>
                        </span>
                    </li>
                </ul>
            </div>

            <!-- Printers -->
            <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <li v-for="p in health.printers" :key="p.id" class="card space-y-1 p-3 sm:p-4" :class="!p.active && 'opacity-60'">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold">{{ p.name }}</span>
                        <span class="badge" :class="stateClass[p.state]">{{ t(`printStatus.state.${p.state}`) }}</span>
                    </div>
                    <p v-if="p.detail && p.state !== 'online'" class="text-sm text-stone-600">{{ p.detail }}</p>
                    <p class="text-sm text-stone-600">
                        {{ t('printStatus.queue', { queued: p.queued, sending: p.sending }) }}<span v-if="p.dead" class="font-semibold text-red-700"> · {{ t('printStatus.dead', { n: p.dead }) }}</span>
                    </p>
                    <p class="text-xs text-stone-500">{{ t('printStatus.checked', { time: time(p.checked_at) }) }}</p>
                </li>
            </ul>

            <!-- Problem tickets -->
            <div class="card space-y-3">
                <h2 class="section-title text-lg">{{ t('printStatus.problems') }}</h2>
                <p v-if="!health.problems.length" class="text-emerald-800">{{ t('printStatus.noProblems') }}</p>
                <ul class="divide-y divide-stone-100">
                    <li v-for="job in health.problems" :key="job.id" class="space-y-2 py-3">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-semibold">{{ job.summary }} <span v-if="job.copy_no" class="text-sm text-stone-500">({{ t('order.copy', { n: job.copy_no }) }})</span></div>
                                <div class="text-sm text-stone-600">{{ job.printer?.name }} · {{ t(`order.job.${job.status}`) }} · {{ t('printStatus.attempts', { n: job.attempts }) }} · {{ time(job.created_at) }}</div>
                                <div v-if="job.last_error" class="text-sm break-words text-red-700">{{ job.last_error }}</div>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="btn-secondary btn-sm" :disabled="busy" @click="showPreview(job)">{{ t('printStatus.view') }}</button>
                            <button v-if="canRetry" type="button" class="btn-primary btn-sm" :disabled="busy" @click="retry(job)">{{ t('printStatus.retry') }}</button>
                            <button v-if="canRetry" type="button" class="btn-secondary btn-sm" :disabled="busy" @click="moving = job">{{ t('printStatus.move') }}</button>
                            <button v-if="canManage" type="button" class="btn-danger-soft btn-sm" :disabled="busy" @click="cancel(job)">{{ t('printStatus.cancel') }}</button>
                        </div>
                    </li>
                </ul>
            </div>
        </template>

        <BaseModal v-if="moving" :title="t('printStatus.moveTitle')" @close="moving = null">
            <p class="mb-3 text-stone-600">{{ moving.summary }}</p>
            <div class="grid gap-2 sm:grid-cols-2">
                <button
                    v-for="p in health.printers.filter((x) => x.active && x.id !== moving.printer?.id)"
                    :key="p.id"
                    type="button"
                    class="btn-secondary justify-between"
                    :disabled="busy"
                    @click="retry(moving, p.id)"
                >
                    <span>{{ p.name }}</span>
                    <span class="text-sm" :class="p.state === 'online' ? 'text-emerald-700' : 'text-stone-500'">{{ t(`printStatus.state.${p.state}`) }}</span>
                </button>
            </div>
            <p v-if="message" class="error-text mt-2" role="alert">{{ message }}</p>
        </BaseModal>

        <BaseModal v-if="preview" :title="preview.job.summary" @close="preview = null">
            <pre class="overflow-x-auto rounded-lg bg-stone-50 p-3 font-mono text-xs leading-snug">{{ preview.lines.join('\n') }}</pre>
        </BaseModal>
    </section>
</template>
