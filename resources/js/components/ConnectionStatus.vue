<script setup>
import { CloudOff, RefreshCw, ServerOff, TriangleAlert, Wifi, WifiOff } from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseModal from './BaseModal.vue';
import { online } from '../composables/connection';
import { agent } from '../offline/agent';
import { state, watchConnection } from '../offline/monitor';

/** One chip that says how this device is connected, and a panel with the details (Phase 7). */
const props = defineProps({ dark: { type: Boolean, default: false } });
const { t, locale } = useI18n();
const open = ref(false);
let stop = null;
onMounted(() => { stop = watchConnection(); });
onUnmounted(() => stop?.());

const h = computed(() => agent.health ?? {});
const tone = computed(() => ({
    synced: 'ok', syncing: 'info', pending: 'warn', sync_failed: 'bad', agent_unavailable: 'warn', offline_agent: 'warn', no_connection: 'bad',
})[state.value]);
const icon = computed(() => ({
    synced: Wifi, syncing: RefreshCw, pending: CloudOff, sync_failed: TriangleAlert, agent_unavailable: ServerOff, offline_agent: WifiOff, no_connection: WifiOff,
})[state.value]);
const label = computed(() => t(`offline.states.${state.value}`, { n: state.value === 'sync_failed' ? h.value.failed : h.value.pending }));
// Nothing to say when all is well and no agent is configured.
const visible = computed(() => state.value !== 'synced' || !!agent.url);
const classes = computed(() => {
    const dark = { ok: 'bg-emerald-400/15 text-emerald-300 ring-emerald-400/30', info: 'bg-sky-400/15 text-sky-300 ring-sky-400/30', warn: 'bg-amber-400/15 text-amber-300 ring-amber-400/30', bad: 'bg-red-400/15 text-red-300 ring-red-400/30' };
    const light = { ok: 'badge-ok', info: 'badge-info', warn: 'badge-warn', bad: 'badge-bad' };
    return (props.dark ? dark : light)[tone.value];
});
const when = (iso) => (iso
    ? new Date(iso).toLocaleTimeString(locale.value === 'fr' ? 'fr-FR' : 'en-GB', { hour: '2-digit', minute: '2-digit', timeZone: 'Africa/Kigali' })
    : t('offline.panel.never'));
const jobsWaiting = computed(() => (h.value.jobs?.queued ?? 0) + (h.value.jobs?.printing ?? 0));
</script>

<template>
    <button v-if="visible" type="button" class="badge min-w-0 shrink cursor-pointer" :class="classes" :aria-label="label" data-test="connection" @click="open = true">
        <component :is="icon" class="size-3.5 shrink-0" :class="state === 'syncing' && 'animate-spin'" aria-hidden="true" />
        <span class="max-w-[14rem] truncate">{{ label }}</span>
    </button>

    <BaseModal v-if="open" :title="t('offline.panel.title')" size="sm" @close="open = false">
        <dl class="divide-y divide-line/70 text-sm">
            <div class="flex justify-between gap-3 py-2">
                <dt>{{ t('offline.panel.cloud') }}</dt>
                <dd :class="online ? 'text-emerald-700' : 'text-red-700'">{{ online ? t('offline.panel.reachable') : t('offline.panel.unreachable') }}</dd>
            </div>
            <template v-if="agent.url">
                <div class="flex justify-between gap-3 py-2">
                    <dt>{{ t('offline.panel.agent') }}</dt>
                    <dd :class="agent.reachable ? 'text-emerald-700' : 'text-red-700'">{{ agent.reachable ? t('offline.panel.reachable') : t('offline.panel.unreachable') }}</dd>
                </div>
                <template v-if="h.version">
                    <div class="flex justify-between gap-3 py-2"><dt>{{ t('offline.panel.pending') }}</dt><dd class="tabular-nums font-semibold">{{ h.pending }}</dd></div>
                    <div class="flex justify-between gap-3 py-2"><dt>{{ t('offline.panel.failed') }}</dt><dd class="tabular-nums font-semibold" :class="h.failed && 'text-red-700'">{{ h.failed }}</dd></div>
                    <div class="flex justify-between gap-3 py-2"><dt>{{ t('offline.panel.lastSync') }}</dt><dd>{{ when(h.last_sync_at) }}</dd></div>
                    <div class="flex justify-between gap-3 py-2"><dt>{{ t('offline.panel.snapshot') }}</dt><dd>{{ when(h.snapshot_at) }}</dd></div>
                    <div class="flex justify-between gap-3 py-2">
                        <dt>{{ t('offline.panel.jobs') }}</dt>
                        <dd class="text-right">
                            <span v-if="jobsWaiting">{{ t('offline.panel.jobsPrinting', { n: jobsWaiting }) }}</span>
                            <span v-if="h.jobs?.failed" class="block text-red-700">{{ t('offline.panel.jobsFailed', { n: h.jobs.failed }) }}</span>
                            <span v-if="!jobsWaiting && !h.jobs?.failed">0</span>
                        </dd>
                    </div>
                    <div class="py-2">
                        <dt class="mb-1">{{ t('offline.panel.printers') }}</dt>
                        <dd class="flex flex-wrap gap-1.5"><span v-for="p in h.printers" :key="p.id" class="chip">{{ p.name }}</span></dd>
                    </div>
                </template>
            </template>
        </dl>
        <p class="mt-3 text-xs text-stone-500">{{ t('offline.panel.duplicates') }}</p>
    </BaseModal>
</template>
